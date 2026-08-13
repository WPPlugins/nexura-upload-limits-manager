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

			foreach ( $roles as $role_key => $role_info ) {
				if ( isset( $_POST[ 'role_limit_' . $role_key ] ) ) {
					$role_limits[ $role_key ] = sanitize_text_field( wp_unslash( $_POST[ 'role_limit_' . $role_key ] ) );
				}
			}

			update_option( 'nexura_role_upload_limits', $role_limits );
			add_settings_error( 'nexura_upload_messages', 'nexura_upload_message', __( 'Role-based limits saved successfully.', 'nexura-upload-limits-manager' ), 'updated' );
		}
	}

	/**
	 * Filter the upload size limit for WordPress.
	 */
	public static function filter_upload_size_limit( $size ) {
		// First check if user has a role-based limit
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			$role_limits = get_option( 'nexura_role_upload_limits', array() );
			$max_limit_bytes = 0;
			$has_role_limit = false;
			
			foreach ( (array) $user->roles as $role ) {
				if ( ! empty( $role_limits[ $role ] ) && $role_limits[ $role ] !== 'Default' ) {
					$limit_bytes = wp_convert_hr_to_bytes( $role_limits[ $role ] );
					if ( $limit_bytes > $max_limit_bytes ) {
						$max_limit_bytes = $limit_bytes;
					}
					$has_role_limit = true;
				}
			}

			if ( $has_role_limit ) {
				return $max_limit_bytes;
			}
		}

		// Fallback to global limit if set
		$global_limit = get_option( 'nexura_global_upload_limit' );
		if ( ! empty( $global_limit ) && $global_limit !== 'Default' ) {
			return wp_convert_hr_to_bytes( $global_limit );
		}

		return $size;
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

		// Check if PHP is running as an Apache module (otherwise php_value in .htaccess causes 500 Error)
		$is_apache_mod = ( strpos( php_sapi_name(), 'apache' ) !== false );

		if ( $is_apache_mod ) {
			// .htaccess (Apache)
			$htaccess_file = $home_path . '.htaccess';
			$htaccess_rules = "\n# BEGIN Nexura Upload Manager\n";
			if ( $is_valid_upload ) {
				$htaccess_rules .= "php_value upload_max_filesize {$upload_limit}\n";
				$htaccess_rules .= "php_value post_max_size {$upload_limit}\n";
			}
			if ( $exec_time > 0 ) {
				$htaccess_rules .= "php_value max_execution_time {$exec_time}\n";
				$htaccess_rules .= "php_value max_input_time {$exec_time}\n";
			}
			if ( $is_valid_memory ) {
				$htaccess_rules .= "php_value memory_limit {$memory_limit}\n";
			}
			$htaccess_rules .= "# END Nexura Upload Manager\n";

			if ( $wp_filesystem->exists( $htaccess_file ) ) {
				if ( $wp_filesystem->is_writable( $htaccess_file ) ) {
					$content = $wp_filesystem->get_contents( $htaccess_file );
					// Remove old rules
					$content = preg_replace( '/# BEGIN Nexura Upload Manager.*?# END Nexura Upload Manager/s', '', $content );
					$wp_filesystem->put_contents( $htaccess_file, rtrim( $content ) . $htaccess_rules );
				} else {
					$success = false;
				}
			}
		}

		// .user.ini (Nginx/LiteSpeed/CGI)
		$user_ini_file = $home_path . '.user.ini';
		$user_ini_rules = "\n; BEGIN Nexura Upload Manager\n";
		if ( $is_valid_upload ) {
			$user_ini_rules .= "upload_max_filesize = {$upload_limit}\n";
			$user_ini_rules .= "post_max_size = {$upload_limit}\n";
		}
		if ( $exec_time > 0 ) {
			$user_ini_rules .= "max_execution_time = {$exec_time}\n";
			$user_ini_rules .= "max_input_time = {$exec_time}\n";
		}
		if ( $is_valid_memory ) {
			$user_ini_rules .= "memory_limit = {$memory_limit}\n";
		}
		$user_ini_rules .= "; END Nexura Upload Manager\n";

		if ( $wp_filesystem->exists( $user_ini_file ) ) {
			if ( $wp_filesystem->is_writable( $user_ini_file ) ) {
				$content = $wp_filesystem->get_contents( $user_ini_file );
				$content = preg_replace( '/; BEGIN Nexura Upload Manager.*?; END Nexura Upload Manager/s', '', $content );
				$wp_filesystem->put_contents( $user_ini_file, rtrim( $content ) . $user_ini_rules );
			} else {
				$success = false;
			}
		} elseif ( $wp_filesystem->is_writable( $home_path ) ) {
			$wp_filesystem->put_contents( $user_ini_file, ltrim( $user_ini_rules ) );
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
