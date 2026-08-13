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
	}

	/**
	 * Clear the storage stats transient cache.
	 */
	public static function clear_stats_cache() {
		delete_transient( 'nexura_storage_stats' );
	}

	/**
	 * Remove log on attachment deletion.
	 */
	public static function remove_log( $attachment_id ) {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table_name,
			array( 'attachment_id' => $attachment_id ),
			array( '%d' )
		);
	}

	/**
	 * Sync existing media items into the logs table (Runs once if table is empty).
	 */
	public static function sync_existing_media() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'nexura_upload_logs';
		
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachments = $wpdb->get_results(
			"SELECT p.ID as attachment_id, p.post_author as user_id, p.post_mime_type, p.post_date as upload_date, pm.meta_value as file_path 
			 FROM {$wpdb->posts} p 
			 LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attached_file' 
			 WHERE p.post_type = 'attachment'
			 LIMIT 2000",
			ARRAY_A
		);
		if ( empty( $attachments ) ) {
			return;
		}

		$upload_dir = wp_upload_dir();
		$basedir    = $upload_dir['basedir'];
		
		foreach ( $attachments as $att ) {
			$file_path = $att['file_path'];
			$full_path = $basedir . '/' . $file_path;
			
			$file_size = 0;
			if ( $file_path && file_exists( $full_path ) ) {
				$file_size = filesize( $full_path );
			}
			
			$category  = self::get_category( $att['post_mime_type'] );
			$file_name = basename( $file_path ? $file_path : 'unknown' );
			$user_id   = $att['user_id'] ? (int) $att['user_id'] : 1;
			
			// Use WordPress standard insert method (satisfies strict Plugin Check rules).
			// We check if attachment exists first since $wpdb->insert does not support IGNORE.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table_name}` WHERE attachment_id = %d LIMIT 1", (int) $att['attachment_id'] ) );
			
			if ( ! $exists ) {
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
	}

	/**
	 * Get storage usage stats for the Donut chart (with transient cache).
	 *
	 * @return array
	 */
	public static function get_storage_stats() {
		$cached = get_transient( 'nexura_storage_stats' );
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

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_count = (int) $wpdb->get_var( "SELECT COUNT(id) FROM `{$safe_table}`" );
		if ( 0 === $total_count ) {
			self::sync_existing_media();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results( "SELECT category, SUM(file_size) as total_size, COUNT(id) as total_files FROM `{$safe_table}` GROUP BY category", ARRAY_A );
		
		$stats = array(
			'Images'   => array( 'size' => 0, 'files' => 0, 'color' => '#36A2EB' ),
			'Video'    => array( 'size' => 0, 'files' => 0, 'color' => '#B829D9' ),
			'Audio'    => array( 'size' => 0, 'files' => 0, 'color' => '#00B859' ),
			'Archives' => array( 'size' => 0, 'files' => 0, 'color' => '#FF0066' ),
			'Others'   => array( 'size' => 0, 'files' => 0, 'color' => '#FFCE56' ),
		);

		$total_size  = 0;
		$total_files = 0;

		if ( is_array( $results ) ) {
			foreach ( $results as $row ) {
				$cat = $row['category'];
				if ( isset( $stats[ $cat ] ) ) {
					$stats[ $cat ]['size']  = (int) $row['total_size'];
					$stats[ $cat ]['files'] = (int) $row['total_files'];
				} else {
					$stats['Others']['size']  += (int) $row['total_size'];
					$stats['Others']['files'] += (int) $row['total_files'];
				}
				$total_size  += (int) $row['total_size'];
				$total_files += (int) $row['total_files'];
			}
		}

		$result = array(
			'categories'  => $stats,
			'total_size'  => $total_size,
			'total_files' => $total_files,
		);

		set_transient( 'nexura_storage_stats', $result, HOUR_IN_SECONDS );

		return $result;
	}
}

Nexura_Upload_Activity_Logger::init();
