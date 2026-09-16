<?php
/**
 * Upload Limits Class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nexura_Upload_Manager_Limits {

	public static function init() {
		add_filter( 'upload_size_limit', array( __CLASS__, 'filter_upload_size_limit' ), 999 );
		add_filter( 'wp_handle_upload_prefilter', array( __CLASS__, 'check_storage_quota' ) );
		add_action( 'admin_init', array( __CLASS__, 'save_settings' ) );
	}

	/**
	 * Save limits settings.
	 */
	public static function save_settings() {
		// Security: Verify user has permission.
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( isset( $_POST['nexura_upload_save_global'] ) && check_admin_referer( 'nexura_upload_global_nonce' ) ) {
			
			$global_limit = isset( $_POST['global_upload_limit'] ) ? sanitize_text_field( wp_unslash( $_POST['global_upload_limit'] ) ) : '40M';
			$exec_time    = isset( $_POST['max_execution_time'] ) ? intval( wp_unslash( $_POST['max_execution_time'] ) ) : 120;
			$memory_limit = isset( $_POST['memory_limit'] ) ? sanitize_text_field( wp_unslash( $_POST['memory_limit'] ) ) : '512M';

			if ( $exec_time < 30 ) {
				$exec_time = 30;
			}

			update_option( 'nexura_global_upload_limit', $global_limit );
			update_option( 'nexura_max_execution_time', $exec_time );
			update_option( 'nexura_memory_limit', $memory_limit );

			$config_success = self::write_server_config( $global_limit, $exec_time, $memory_limit );

			if ( $config_success ) {
				add_settings_error( 'nexura_upload_messages', 'nexura_upload_message', __( 'Global settings saved and server configuration updated.', 'nexura-upload-limits-manager' ), 'updated' );
			} else {
				add_settings_error( 'nexura_upload_messages', 'nexura_upload_message_error', __( 'Global settings saved, but server configuration files (.htaccess / .user.ini) are not writable. Please update them manually.', 'nexura-upload-limits-manager' ), 'error' );
			}
		}

		if ( isset( $_POST['nexura_upload_save_roles'] ) && check_admin_referer( 'nexura_upload_roles_nonce' ) ) {
			$roles = get_editable_roles();
			$role_limits = array();
			$role_quotas = array();

			foreach ( $roles as $role_key => $role_info ) {
				if ( isset( $_POST[ 'role_limit_' . $role_key ] ) ) {
					$role_limits[ $role_key ] = sanitize_text_field( wp_unslash( $_POST[ 'role_limit_' . $role_key ] ) );
				}
				if ( isset( $_POST[ 'role_quota_' . $role_key ] ) ) {
					$role_quotas[ $role_key ] = sanitize_text_field( wp_unslash( $_POST[ 'role_quota_' . $role_key ] ) );
				}
			}

			$disk_total = @disk_total_space( ABSPATH );
			if ( $disk_total !== false && $disk_total > 0 ) {
				$exceeds_disk = false;
				foreach ( $role_quotas as $role_key => $quota_val ) {
					if ( $quota_val !== 'Unlimited' && $quota_val !== 'Default' && ! empty( $quota_val ) ) {
						$quota_bytes = wp_convert_hr_to_bytes( $quota_val );
						if ( $quota_bytes > $disk_total ) {
							$exceeds_disk = true;
							break;
						}
					}
				}
				
				if ( $exceeds_disk ) {
					add_settings_error( 'nexura_upload_messages', 'nexura_upload_message_error', __( 'Error: A Role Quota cannot exceed your total hosting storage space.', 'nexura-upload-limits-manager' ), 'error' );
					return;
				}
			}

			update_option( 'nexura_role_upload_limits', $role_limits );
			update_option( 'nexura_role_storage_quotas', $role_quotas );
			add_settings_error( 'nexura_upload_messages', 'nexura_upload_message', __( 'Role-based limits and quotas saved successfully.', 'nexura-upload-limits-manager' ), 'updated' );
		}
	}

	/**
	 * Get the effective per-file upload limit for a given user.
	 * 
	 * @param int $user_id Optional user ID. Defaults to current user.
	 * @return int Max file size in bytes. 0 if no custom limit is set (use WP default).
	 */
	public static function get_effective_per_file_limit( $user_id = 0 ) {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		if ( $user_id ) {
			$user = get_userdata( $user_id );
			$role_limits = get_option( 'nexura_role_upload_limits', array() );
			$max_limit_bytes = 0;
			$has_role_limit = false;
			$has_unlimited = false;
			
			if ( $user ) {
				foreach ( (array) $user->roles as $role ) {
					if ( ! empty( $role_limits[ $role ] ) && $role_limits[ $role ] !== 'Default' ) {
						if ( $role_limits[ $role ] === 'Unlimited' ) {
							$has_unlimited = true;
						} else {
							$limit_bytes = wp_convert_hr_to_bytes( $role_limits[ $role ] );
							if ( $limit_bytes > $max_limit_bytes ) {
								$max_limit_bytes = $limit_bytes;
							}
						}
						$has_role_limit = true;
					}
				}
			}

			if ( $has_unlimited ) {
				return PHP_INT_MAX;
			}

			if ( $has_role_limit ) {
				return $max_limit_bytes;
			}
		}

		// Fallback to global limit if set
		$global_limit = get_option( 'nexura_global_upload_limit' );
		if ( ! empty( $global_limit ) && $global_limit !== 'Default' ) {
			if ( $global_limit === 'Unlimited' ) {
				return PHP_INT_MAX;
			}
			return wp_convert_hr_to_bytes( $global_limit );
		}

		return 0;
	}

	/**
	 * Filter the upload size limit for WordPress.
	 */
	public static function filter_upload_size_limit( $size ) {
		$limit = self::get_effective_per_file_limit();
		if ( $limit > 0 ) {
			return $limit;
		}
		return $size;
	}

	/**
	 * Check system disk space (runs via cron).
	 */
	public static function check_disk_space() {
		$disk_total = @disk_total_space( ABSPATH );
		$disk_free  = @disk_free_space( ABSPATH );
		if ( $disk_total !== false && $disk_free !== false && $disk_total > 0 ) {
			$disk_used    = $disk_total - $disk_free;
			$disk_percent = ( $disk_used / $disk_total ) * 100;
			
			if ( $disk_percent >= 90 ) {
				$last_sent = get_option( 'nexura_90_alert_sent', 0 );
				// Only send once every 7 days (604800 seconds)
				if ( time() - $last_sent > 604800 ) {
					$admin_email = get_option( 'admin_email' );
					$subject     = 'Server Storage Alert: 90% Full';
					$message     = sprintf(
						"Hello,\n\nYour server's total disk space is running low (%.1f%% used).\nUsed: %s / %s\n\nPlease upgrade your hosting plan to avoid downtime.",
						$disk_percent,
						size_format( $disk_used ),
						size_format( $disk_total )
					);
					wp_mail( $admin_email, $subject, $message );
					update_option( 'nexura_90_alert_sent', time() );
				}
			}
		}
	}

	/**
	 * Get the storage quota for a specific user in bytes.
	 *
	 * @param int $user_id
	 * @return int 0 if unlimited or no quota, otherwise quota in bytes.
	 */
	public static function get_user_quota( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return 0;
		}

		// Check if custom user quota is set
		$custom_quota = get_user_meta( $user_id, 'nexura_custom_storage_quota', true );
		if ( ! empty( $custom_quota ) && $custom_quota !== 'Default' ) {
			if ( $custom_quota === 'Unlimited' ) {
				return 0; // 0 represents unlimited quota in our logic
			}
			return wp_convert_hr_to_bytes( $custom_quota );
		}

		$role_quotas = get_option( 'nexura_role_storage_quotas', array() );
		$max_quota_bytes = 0;
		$has_role_quota = false;

		foreach ( (array) $user->roles as $role ) {
			if ( ! empty( $role_quotas[ $role ] ) && $role_quotas[ $role ] !== 'Unlimited' ) {
				$quota_bytes = wp_convert_hr_to_bytes( $role_quotas[ $role ] );
				if ( $quota_bytes > $max_quota_bytes ) {
					$max_quota_bytes = $quota_bytes;
				}
				$has_role_quota = true;
			}
		}

		return $has_role_quota ? $max_quota_bytes : 0;
	}

	/**
	 * Check storage quota before upload.
	 */
	public static function check_storage_quota( $file ) {
		if ( ! is_user_logged_in() || isset( $file['error'] ) ) {
			return $file;
		}

		// Check physical hosting storage first
		$disk_total = @disk_total_space( ABSPATH );
		$disk_free  = @disk_free_space( ABSPATH );
		if ( $disk_total !== false && $disk_free !== false && $disk_total > 0 ) {
			$disk_used = $disk_total - $disk_free;
			$disk_percent = ( $disk_used / $disk_total ) * 100;
			
			// Block uploads if server storage is 99% full or less than 50MB free
			if ( $disk_percent >= 99 || $disk_free < 52428800 ) {
				$file['error'] = __( 'Admin hosting storage is full. Please contact the administrator.', 'nexura-upload-limits-manager' );
				return $file;
			}
		}

		$user = wp_get_current_user();
		
		// Check custom user quota first
		$custom_quota = get_user_meta( $user->ID, 'nexura_custom_storage_quota', true );
		$has_role_quota = false;
		$max_quota_bytes = 0;
		
		if ( ! empty( $custom_quota ) && $custom_quota !== 'Default' ) {
			if ( $custom_quota === 'Unlimited' ) {
				$has_role_quota = false;
			} else {
				$has_role_quota = true;
				$max_quota_bytes = wp_convert_hr_to_bytes( $custom_quota );
			}
		} else {
			$role_quotas = get_option( 'nexura_role_storage_quotas', array() );
			foreach ( (array) $user->roles as $role ) {
				if ( ! empty( $role_quotas[ $role ] ) && $role_quotas[ $role ] !== 'Unlimited' ) {
					$quota_bytes = wp_convert_hr_to_bytes( $role_quotas[ $role ] );
					if ( $quota_bytes > $max_quota_bytes ) {
						$max_quota_bytes = $quota_bytes;
					}
					$has_role_quota = true;
				}
			}
		}

		if ( $has_role_quota && $max_quota_bytes > 0 ) {
			require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/class-activity-logger.php';
			$current_usage = Nexura_Upload_Activity_Logger::get_user_storage_usage( $user->ID );
			$incoming_size = isset( $file['size'] ) ? (int) $file['size'] : 0;
			$total_projected = $current_usage + $incoming_size;

			if ( $total_projected > $max_quota_bytes ) {
				$file['error'] = __( 'You have exceeded your storage quota. Please upgrade or delete old files.', 'nexura-upload-limits-manager' );
				return $file;
			}

			// Check 85% for email alert
			$percentage = min( 100, ( $total_projected / $max_quota_bytes ) * 100 );
			if ( $percentage >= 85 ) {
				$alert_sent = get_user_meta( $user->ID, '_nexura_85_alert_sent', true );
				if ( empty( $alert_sent ) ) {
					$admin_email = get_option( 'admin_email' );
					$user_email  = $user->user_email;
					$subject     = 'Storage Quota Alert: 85% Reached';
					$message     = sprintf(
						"Hello,\n\nUser %s (%s) has reached %d%% of their storage quota.\nUsed: %s / %s",
						$user->user_login,
						$user_email,
						$percentage,
						size_format( $total_projected ),
						size_format( $max_quota_bytes )
					);
					wp_mail( $admin_email, $subject, $message );
					wp_mail( $user_email, $subject, $message );

					update_user_meta( $user->ID, '_nexura_85_alert_sent', current_time('mysql') );
				}
			}
		}

		return $file;
	}

	/**
	 * Write rules to .htaccess or .user.ini.
	 */
	private static function write_server_config( $upload_limit, $exec_time, $memory_limit ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return false;
		}

		$home_path = get_home_path();
		$success = true;

		// Clean invalid values
		$is_valid_upload = ! empty( $upload_limit ) && $upload_limit !== 'Default';
		$is_valid_memory = ! empty( $memory_limit ) && $memory_limit !== 'Default';

		// Calculate post_max_size
		$post_max_size = $upload_limit;
		if ( $is_valid_upload ) {
			if ( $upload_limit === 'Unlimited' ) {
				$upload_limit = '1024G';
				$post_max_size = '1280G';
			} else {
				$num = (int) $upload_limit;
				$unit = strtoupper( substr( $upload_limit, -1 ) );
				if ( $num > 0 ) {
					$post_num = ceil( $num * 1.25 );
					$post_max_size = $post_num . $unit;
				}
			}
		}

		// Check if PHP is running as an Apache module (otherwise php_value in .htaccess causes 500 Error)
		$is_apache_mod = ( strpos( php_sapi_name(), 'apache' ) !== false );

		if ( $is_apache_mod ) {
			// .htaccess (Apache)
			$htaccess_file = $home_path . '.htaccess';
			$htaccess_backup = $htaccess_file . '_nexura_backup';
			
			// Backup original .htaccess if it exists and backup doesn't exist yet
			if ( $wp_filesystem->exists( $htaccess_file ) && ! $wp_filesystem->exists( $htaccess_backup ) ) {
				$wp_filesystem->copy( $htaccess_file, $htaccess_backup );
			}
			$htaccess_rules = "\n# BEGIN Nexura Upload Manager\n";
			if ( $is_valid_upload ) {
				$htaccess_rules .= "php_value upload_max_filesize {$upload_limit}\n";
				$htaccess_rules .= "php_value post_max_size {$post_max_size}\n";
			}
			if ( $exec_time > 0 ) {
				$htaccess_rules .= "php_value max_execution_time {$exec_time}\n";
				$htaccess_rules .= "php_value max_input_time {$exec_time}\n";
			}
			if ( $is_valid_memory ) {
				$htaccess_rules .= "php_value memory_limit {$memory_limit}\n";
			}
			$htaccess_rules .= "# END Nexura Upload Manager\n";

			$content = '';
			if ( $wp_filesystem->exists( $htaccess_file ) ) {
				$content = $wp_filesystem->get_contents( $htaccess_file );
				$content = preg_replace( '/\n?# BEGIN Nexura Upload Manager.*?# END Nexura Upload Manager\n?/s', '', $content );
			}
			
			if ( $wp_filesystem->is_writable( $htaccess_file ) || ( ! $wp_filesystem->exists( $htaccess_file ) && $wp_filesystem->is_writable( $home_path ) ) ) {
				$write_result = $wp_filesystem->put_contents( $htaccess_file, rtrim( $content ) . $htaccess_rules );
				if ( ! $write_result ) {
					$success = false;
				}
			} else {
				$success = false;
			}
		}

		// .user.ini (Nginx/LiteSpeed/CGI)
		$user_ini_file = $home_path . '.user.ini';
		$user_ini_backup = $user_ini_file . '_nexura_backup';
		
		// Backup original .user.ini if it exists and backup doesn't exist yet
		if ( $wp_filesystem->exists( $user_ini_file ) && ! $wp_filesystem->exists( $user_ini_backup ) ) {
			$wp_filesystem->copy( $user_ini_file, $user_ini_backup );
		}

		$user_ini_rules = "\n; BEGIN Nexura Upload Manager\n";
		if ( $is_valid_upload ) {
			$user_ini_rules .= "upload_max_filesize = {$upload_limit}\n";
			$user_ini_rules .= "post_max_size = {$post_max_size}\n";
		}
		if ( $exec_time > 0 ) {
			$user_ini_rules .= "max_execution_time = {$exec_time}\n";
			$user_ini_rules .= "max_input_time = {$exec_time}\n";
		}
		if ( $is_valid_memory ) {
			$user_ini_rules .= "memory_limit = {$memory_limit}\n";
		}
		$user_ini_rules .= "; END Nexura Upload Manager\n";

		$content_ini = '';
		if ( $wp_filesystem->exists( $user_ini_file ) ) {
			$content_ini = $wp_filesystem->get_contents( $user_ini_file );
			$content_ini = preg_replace( '/\n?; BEGIN Nexura Upload Manager.*?; END Nexura Upload Manager\n?/s', '', $content_ini );
		}
		
		if ( $wp_filesystem->is_writable( $user_ini_file ) || ( ! $wp_filesystem->exists( $user_ini_file ) && $wp_filesystem->is_writable( $home_path ) ) ) {
			$write_result = $wp_filesystem->put_contents( $user_ini_file, rtrim( $content_ini ) . $user_ini_rules );
			if ( ! $write_result ) {
				$success = false;
			}
		} else {
			$success = false;
		}

		return $success;
	}

	/**
	 * Remove rules from .htaccess and .user.ini on deactivation/uninstall.
	 */
	public static function remove_server_config() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			return;
		}

		$home_path = get_home_path();

		// Clean .htaccess (Apache)
		$htaccess_file = $home_path . '.htaccess';
		if ( $wp_filesystem->exists( $htaccess_file ) && $wp_filesystem->is_writable( $htaccess_file ) ) {
			$content = $wp_filesystem->get_contents( $htaccess_file );
			$content = preg_replace( '/\n?# BEGIN Nexura Upload Manager.*?# END Nexura Upload Manager\n?/s', '', $content );
			$wp_filesystem->put_contents( $htaccess_file, rtrim( $content ) . "\n" );
		}

		// Clean .user.ini (Nginx/LiteSpeed/CGI)
		$user_ini_file = $home_path . '.user.ini';
		if ( $wp_filesystem->exists( $user_ini_file ) && $wp_filesystem->is_writable( $user_ini_file ) ) {
			$content = $wp_filesystem->get_contents( $user_ini_file );
			$content = preg_replace( '/\n?; BEGIN Nexura Upload Manager.*?; END Nexura Upload Manager\n?/s', '', $content );
			if ( empty( trim( $content ) ) ) {
				$wp_filesystem->delete( $user_ini_file );
			} else {
				$wp_filesystem->put_contents( $user_ini_file, rtrim( $content ) . "\n" );
			}
		}
	}
}

Nexura_Upload_Manager_Limits::init();
