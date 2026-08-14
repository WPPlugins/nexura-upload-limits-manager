<?php
/**
 * Upload Activity & Storage Logger.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nexura_Upload_Activity_Logger {

	public static function init() {
		add_action( 'add_attachment', array( __CLASS__, 'log_upload' ) );
		add_filter( 'wp_generate_attachment_metadata', array( __CLASS__, 'log_upload_footprint' ), 10, 2 );
		add_action( 'delete_attachment', array( __CLASS__, 'remove_log' ) );
		// Clear storage stats cache when media changes.
		add_action( 'add_attachment', array( __CLASS__, 'clear_stats_cache' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'clear_stats_cache' ) );
	}

	/**
	 * Create custom DB table.
	 */
	public static function create_tables() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			user_id bigint(20) NOT NULL,
			attachment_id bigint(20) NOT NULL,
			file_name varchar(255) NOT NULL,
			file_size bigint(20) NOT NULL,
			file_type varchar(100) NOT NULL,
			category varchar(50) NOT NULL,
			upload_date datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			KEY attachment_id (attachment_id),
			KEY category (category)
		) $charset_collate;
		
		CREATE TABLE {$wpdb->prefix}nexura_upload_sessions (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			file_name varchar(255) NOT NULL,
			expected_size bigint(20) unsigned NOT NULL,
			received_size bigint(20) unsigned NOT NULL DEFAULT 0,
			total_chunks int(11) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'uploading',
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_id (session_id),
			KEY user_id (user_id)
		) $charset_collate;
		
		CREATE TABLE {$wpdb->prefix}nexura_upload_chunks (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			session_id varchar(64) NOT NULL,
			chunk_index int(11) NOT NULL,
			chunk_size int(11) NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY session_chunk (session_id, chunk_index)
		) $charset_collate;";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Get file category (Video, Images, Audio, Archives).
	 */
	private static function get_category( $mime_type ) {
		if ( strpos( $mime_type, 'image/' ) === 0 ) {
			return 'Images';
		} elseif ( strpos( $mime_type, 'video/' ) === 0 ) {
			return 'Video';
		} elseif ( strpos( $mime_type, 'audio/' ) === 0 ) {
			return 'Audio';
		} elseif ( in_array( $mime_type, array( 'application/zip', 'application/x-gzip', 'application/x-tar', 'application/x-rar-compressed' ), true ) ) {
			return 'Archives';
		}
		return 'Others';
	}

	/**
	 * Log a new upload.
	 */
	public static function log_upload( $attachment_id ) {
		$file = get_attached_file( $attachment_id );
		if ( ! $file || ! file_exists( $file ) ) {
			return;
		}

		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';
		$mime_type  = get_post_mime_type( $attachment_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table_name,
			array(
				'user_id'       => get_current_user_id(),
				'attachment_id' => $attachment_id,
				'file_name'     => basename( $file ),
				'file_size'     => filesize( $file ),
				'file_type'     => (string) $mime_type,
				'category'      => self::get_category( $mime_type ),
				'upload_date'   => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%d', '%s', '%s', '%s' )
		);

		self::clear_stats_cache();
	}

	/**
	 * Clear the storage stats transient cache for all users.
	 */
	public static function clear_stats_cache() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_nexura_storage_stats%'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_nexura_storage_stats%'" );
	}

	/**
	 * Remove log on attachment deletion.
	 */
	public static function remove_log( $attachment_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';

		$attachment = get_post( $attachment_id );
		$user_id    = $attachment ? $attachment->post_author : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table_name,
			array( 'attachment_id' => $attachment_id ),
			array( '%d' )
		);

		self::clear_stats_cache();

		// Check if we need to reset 85% alert
		if ( $user_id && get_user_meta( $user_id, '_nexura_85_alert_sent', true ) ) {
			$current_usage = self::get_user_storage_usage( $user_id );
			
			$max_quota_bytes = 0;
			$role_quotas = get_option( 'nexura_role_storage_quotas', array() );
			$user = get_user_by( 'id', $user_id );
			
			if ( $user ) {
				foreach ( (array) $user->roles as $role ) {
					if ( ! empty( $role_quotas[ $role ] ) && $role_quotas[ $role ] !== 'Unlimited' ) {
						$quota_bytes = wp_convert_hr_to_bytes( $role_quotas[ $role ] );
						if ( $quota_bytes > $max_quota_bytes ) {
							$max_quota_bytes = $quota_bytes;
						}
					}
				}
				$custom_quota = get_user_meta( $user_id, 'nexura_custom_storage_quota', true );
				if ( ! empty( $custom_quota ) && $custom_quota !== 'Default' ) {
					$max_quota_bytes = wp_convert_hr_to_bytes( $custom_quota );
				}
				
				if ( $max_quota_bytes > 0 ) {
					$percentage = ( $current_usage / $max_quota_bytes ) * 100;
					if ( $percentage < 85 ) {
						delete_user_meta( $user_id, '_nexura_85_alert_sent' );
					}
				}
			}
		}
	}

	/**
	 * Sync existing media items into the logs table (Runs once if table is empty).
	 */
	public static function sync_existing_media() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';
		
		if ( get_option( 'nexura_sync_complete' ) ) {
			return;
		}

		$offset = (int) get_option( 'nexura_sync_offset', 0 );
		$batch_size = 500;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID as attachment_id, p.post_author as user_id, p.post_mime_type, p.post_date as upload_date, pm.meta_value as file_path 
				 FROM {$wpdb->posts} p 
				 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attached_file' 
				 WHERE p.post_type = 'attachment'
				 LIMIT %d, %d",
				$offset,
				$batch_size
			),
			ARRAY_A
		);
		
		if ( empty( $attachments ) ) {
			update_option( 'nexura_sync_complete', 1 );
			return;
		}

		update_option( 'nexura_sync_offset', $offset + $batch_size );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing_ids_raw = $wpdb->get_col( "SELECT attachment_id FROM `{$table_name}`" );
		$existing_ids = array_map( 'intval', $existing_ids_raw );

		$upload_dir = wp_upload_dir();
		$basedir    = $upload_dir['basedir'];
		
		foreach ( $attachments as $att ) {
			if ( in_array( (int) $att['attachment_id'], $existing_ids, true ) ) {
				continue;
			}

			$file_path = $att['file_path'];
			$full_path = $basedir . '/' . $file_path;
			
			$file_size = 0;
			if ( $file_path && file_exists( $full_path ) ) {
				$file_size = filesize( $full_path );
			}
			
			$category  = self::get_category( $att['post_mime_type'] );
			$file_name = basename( $file_path ? $file_path : 'unknown' );
			$user_id   = $att['user_id'] ? (int) $att['user_id'] : 1;
			
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert(
				$table_name,
				array(
					'user_id'       => $user_id,
					'attachment_id' => (int) $att['attachment_id'],
					'file_name'     => $file_name,
					'file_size'     => $file_size,
					'file_type'     => (string) $att['post_mime_type'],
					'category'      => $category,
					'upload_date'   => $att['upload_date'],
				),
				array( '%d', '%d', '%s', '%d', '%s', '%s', '%s' )
			);
		}
	}

	/**
	 * Recalculate storage by truncating the log table and resetting sync flags.
	 */
	public static function recalculate_storage() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';
		
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE `{$table_name}`" );
		
		delete_option( 'nexura_sync_complete' );
		delete_option( 'nexura_sync_offset' );
		
		self::clear_stats_cache();
	}

	/**
	 * Get total storage usage for a specific user.
	 *
	 * @param int $user_id
	 * @return int Total size in bytes.
	 */
	public static function get_user_storage_usage( $user_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';
		$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';

		// Get physical usage
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$usage = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(file_size) FROM `{$table_name}` WHERE user_id = %d", (int) $user_id ) );

		// Get active reserved usage from sessions table
		// Ensure table exists (for existing installs that haven't deactivated/reactivated)
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions_table ) ) === $sessions_table ) {
			// Include both uploading and processing sessions to prevent the processing window race condition
			$exclude_session = defined( 'NEXURA_CURRENT_PROCESSING_SESSION' ) ? NEXURA_CURRENT_PROCESSING_SESSION : '';
			
			if ( $exclude_session ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(expected_size) FROM `{$sessions_table}` WHERE user_id = %d AND status IN ('uploading', 'processing') AND session_id != %s", (int) $user_id, $exclude_session ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$reserved = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(expected_size) FROM `{$sessions_table}` WHERE user_id = %d AND status IN ('uploading', 'processing')", (int) $user_id ) );
			}
			$usage += $reserved;
		}

		return $usage;
	}

	/**
	 * Get storage usage stats for the Donut chart (with transient cache).
	 *
	 * @param int|null $user_id Optional user ID to filter stats.
	 * @return array
	 */
	public static function get_storage_stats( $user_id = null ) {
		$cache_key = 'nexura_storage_stats' . ( $user_id ? '_' . $user_id : '' );
		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		global $wpdb;
		$table_name     = $wpdb->prefix . 'nexura_upload_logs';
		$safe_table     = esc_sql( $table_name );

		// Ensure table exists
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			self::create_tables();
		}

		$where = '';
		if ( $user_id ) {
			$where = $wpdb->prepare( 'WHERE user_id = %d', $user_id );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total_count = (int) $wpdb->get_var( "SELECT COUNT(id) FROM `{$safe_table}` {$where}" );
		
		if ( ! get_option( 'nexura_sync_complete' ) && ! $user_id ) {
			self::sync_existing_media();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$results = $wpdb->get_results( "SELECT file_type, SUM(file_size) as total_size, COUNT(id) as total_files FROM `{$safe_table}` {$where} GROUP BY file_type", ARRAY_A );
		
		$stats = array(
			'JPG'    => array( 'size' => 0, 'files' => 0, 'color' => '#36A2EB' ), // Blue
			'PNG'    => array( 'size' => 0, 'files' => 0, 'color' => '#FF6384' ), // Pink/Red
			'PDF'    => array( 'size' => 0, 'files' => 0, 'color' => '#FF9F40' ), // Orange
			'ZIP'    => array( 'size' => 0, 'files' => 0, 'color' => '#4BC0C0' ), // Teal
			'SVG'    => array( 'size' => 0, 'files' => 0, 'color' => '#9966FF' ), // Purple
			'Others' => array( 'size' => 0, 'files' => 0, 'color' => '#C9CBCF' ), // Grey
		);

		$total_size  = 0;
		$total_files = 0;

		if ( is_array( $results ) ) {
			foreach ( $results as $row ) {
				$mime = strtolower( (string) $row['file_type'] );
				
				if ( $mime === 'image/jpeg' || $mime === 'image/jpg' ) {
					$cat = 'JPG';
				} elseif ( $mime === 'image/png' ) {
					$cat = 'PNG';
				} elseif ( $mime === 'application/pdf' ) {
					$cat = 'PDF';
				} elseif ( $mime === 'application/zip' || $mime === 'application/x-zip-compressed' ) {
					$cat = 'ZIP';
				} elseif ( $mime === 'image/svg+xml' ) {
					$cat = 'SVG';
				} else {
					$cat = 'Others';
				}

				$stats[ $cat ]['size']  += (int) $row['total_size'];
				$stats[ $cat ]['files'] += (int) $row['total_files'];
				$total_size  += (int) $row['total_size'];
				$total_files += (int) $row['total_files'];
			}
		}

		$result = array(
			'categories'  => $stats,
			'total_size'  => $total_size,
			'total_files' => $total_files,
		);

		set_transient( $cache_key, $result, HOUR_IN_SECONDS );

		return $result;
	}
}

Nexura_Upload_Activity_Logger::init();
