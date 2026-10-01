<?php
/**
 * Handles Large File Engine via Plupload chunking.
 *
 * @package Nexura_Upload_Limits_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Nexura_Chunked_Upload Class
 */
class Nexura_Chunked_Upload {

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		// Intercept async-upload for chunking before default WordPress handler
		add_action( 'wp_ajax_async-upload', array( __CLASS__, 'intercept_chunk' ), 1 );
		
		// Modify plupload default settings to enable chunking
		add_filter( 'plupload_default_settings', array( __CLASS__, 'enable_chunking' ) );
		
		// Enqueue JS for session_id and total_size injection.
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		add_action( 'wp_enqueue_media', array( __CLASS__, 'enqueue_scripts' ) );
		
		// Garbage collection event
		add_action( 'nexura_chunk_cleanup_event', array( __CLASS__, 'cleanup_temp_chunks' ) );
	}

	/**
	 * Enqueue admin scripts for Plupload modification.
	 */
	public static function enqueue_scripts() {
		wp_enqueue_script(
			'nexura-chunk-init',
			NEXURA_UPLOAD_MANAGER_URL . 'assets/js/nexura-chunk-init.js',
			array( 'jquery', 'wp-plupload' ),
			NEXURA_UPLOAD_MANAGER_VERSION,
			true
		);
	}

	/**
	 * Enable chunking in Plupload settings.
	 *
	 * @param array $settings Plupload settings.
	 * @return array
	 */
	public static function enable_chunking( $settings ) {
		$settings['chunk_size']  = self::get_chunk_size_bytes() . 'b';
		$settings['max_retries'] = 3;

		if ( class_exists( 'Nexura_Upload_Manager_Limits' ) ) {
			$limit = Nexura_Upload_Manager_Limits::get_enforced_per_file_limit();
			if ( PHP_INT_MAX === $limit ) {
				$settings['max_file_size'] = '1024gb';
			} elseif ( $limit > 0 ) {
				$settings['max_file_size'] = $limit . 'b';
			}
		}

		return $settings;
	}

	/**
	 * Chunk size that fits under post_max_size, capped at 5MB.
	 *
	 * @return int
	 */
	private static function get_chunk_size_bytes() {
		$target   = 5 * MB_IN_BYTES;
		$post_max = wp_convert_hr_to_bytes( ini_get( 'post_max_size' ) );
		if ( $post_max > 0 ) {
			$safe   = (int) floor( $post_max * 0.75 );
			$target = min( $target, max( 102400, $safe ) );
		}
		return (int) $target;
	}

	/**
	 * Intercept chunked upload.
	 */
	public static function intercept_chunk() {
		// Check if this is a chunked upload
		if ( ! isset( $_POST['chunk'] ) || ! isset( $_POST['chunks'] ) || ! isset( $_POST['name'] ) || ! isset( $_FILES['async-upload'] ) ) {
			return; // Not a chunked upload, let WordPress handle it normally
		}

		// Plupload chunk variables
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$chunk  = isset( $_POST['chunk'] ) ? (int) $_POST['chunk'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$chunks = isset( $_POST['chunks'] ) ? (int) $_POST['chunks'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$name   = isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '';
		
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$total_size = isset( $_POST['nexura_total_size'] ) ? (int) $_POST['nexura_total_size'] : 0;
		
		$user_id = get_current_user_id();

		// Use the deterministic resume string from JS to generate a persistent session ID
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['nexura_resume_id'] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$resume_string = wp_unslash( $_POST['nexura_resume_id'] );
			$session_id    = 'nexura_' . md5( $user_id . '_' . $resume_string );
		} else {
			$session_id    = 'nexura_' . md5( $user_id . '_' . $name . '_' . $total_size );
		}

		// Verify nonce
		check_ajax_referer( 'media-form' );
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions' ) );
		}
		
		// --------------------------------------------------------
		// 1. Strict Validation
		// --------------------------------------------------------
		if ( $chunks < 1 || $chunks > 10000 ) {
			wp_send_json_error( array( 'message' => 'Invalid chunk count.' ) );
		}
		if ( ! preg_match( '/^nexura_[a-z0-9]+$/', $session_id ) ) {
			wp_send_json_error( array( 'message' => 'Invalid session ID.' ) );
		}
		if ( $total_size <= 0 ) {
			wp_send_json_error( array( 'message' => 'Invalid total size.' ) );
		}

		// Enforce per-file upload limit (Global/Role based)
		if ( ! class_exists( 'Nexura_Upload_Manager_Limits' ) ) {
			require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/class-upload-limits.php';
		}
		$effective_limit = Nexura_Upload_Manager_Limits::get_enforced_per_file_limit( $user_id );
		if ( $effective_limit > 0 && $total_size > $effective_limit ) {
			wp_send_json_error( array( 'message' => sprintf( 'File size exceeds your per-file upload limit (%s).', size_format( $effective_limit ) ) ) );
		}
		
		// File data
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$file_data = $_FILES['async-upload'];
		if ( ! isset( $file_data['tmp_name'] ) || ! file_exists( $file_data['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => 'File data missing.' ) );
		}
		$chunk_size = filesize( $file_data['tmp_name'] );

		// Validate chunk index
		if ( $chunk < 0 || $chunk >= $chunks ) {
			wp_send_json_error( array( 'message' => 'Invalid chunk index.' ) );
		}
		
		global $wpdb;
		$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';
		$user_id = get_current_user_id();

		// --------------------------------------------------------
		// 2. Quota Reservation & Session Management
		// --------------------------------------------------------
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$session = $wpdb->get_row( $wpdb->prepare( "SELECT id, expected_size, received_size FROM {$sessions_table} WHERE session_id = %s AND user_id = %d AND status = 'uploading'", $session_id, $user_id ) );

		if ( ! $session ) {
			$lock_name = 'nexura_quota_' . $user_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$got_lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) );
			if ( '1' !== (string) $got_lock ) {
				wp_send_json_error( array( 'message' => 'Upload is busy. Please retry.' ) );
			}

			// Re-check session inside lock to prevent race condition
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$session = $wpdb->get_row( $wpdb->prepare( "SELECT id, expected_size, received_size FROM {$sessions_table} WHERE session_id = %s AND user_id = %d AND status = 'uploading'", $session_id, $user_id ) );

			if ( ! $session ) {
				require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/class-upload-limits.php';
				
				$file_type_check = wp_check_filetype( $name );
				if ( empty( $file_type_check['ext'] ) || empty( $file_type_check['type'] ) ) {
					// Release lock before error
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->query( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
					wp_send_json_error( array( 'message' => 'Sorry, you are not allowed to upload this file type.' ) );
				}
				
				// Mock a file array with the total size to pass to our quota checker
				$mock_file = array( 'size' => $total_size, 'name' => $name );
				$quota_check = Nexura_Upload_Manager_Limits::check_storage_quota( $mock_file );
				
				if ( isset( $quota_check['error'] ) ) {
					// Release lock before error
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->query( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
					wp_send_json_error( array( 'message' => $quota_check['error'] ) );
				}
				
				// Insert session to reserve quota persistently. 
				// If two out-of-order chunks arrive simultaneously, the UNIQUE(session_id) constraint will fail the second one.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$inserted = $wpdb->insert(
					$sessions_table,
					array(
						'session_id'    => $session_id,
						'user_id'       => $user_id,
						'file_name'     => $name,
						'expected_size' => $total_size,
						'received_size' => 0,
						'total_chunks'  => $chunks,
						'status'        => 'uploading',
						'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 86400 ) // expires in 1 day
					),
					array( '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%s' )
				);

				if ( ! $inserted ) {
					// Another concurrent chunk created the session exactly at the same time. Just fetch it and proceed!
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$session = $wpdb->get_row( $wpdb->prepare( "SELECT id, expected_size, received_size FROM {$sessions_table} WHERE session_id = %s AND user_id = %d AND status = 'uploading'", $session_id, $user_id ) );
					if ( ! $session ) {
						// Release lock before error
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->query( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
						wp_send_json_error( array( 'message' => 'Upload session invalid or expired.' ) );
					}
				} else {
					// Atomic quota check: Re-verify usage AFTER insert to prevent race condition bypass.
					$post_insert_usage = Nexura_Upload_Activity_Logger::get_user_storage_usage( $user_id );
					$quota_state       = Nexura_Upload_Manager_Limits::get_user_quota_state( $user_id );
					$max_quota_bytes   = ( ! empty( $quota_state['enforced'] ) ) ? (int) $quota_state['bytes'] : 0;
					if ( $max_quota_bytes > 0 && $post_insert_usage > $max_quota_bytes ) {
						// Rollback
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
						$wpdb->query( $wpdb->prepare( "DELETE FROM {$sessions_table} WHERE session_id = %s", $session_id ) );
						// Release lock before error
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->query( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
						wp_send_json_error( array( 'message' => 'Quota bypassed via concurrent upload. Request blocked.' ) );
					}
					
					// Manually construct the session object for the rest of the script
					$session = (object) array(
						'expected_size' => $total_size,
						'received_size' => 0,
					);
				}
			}

			// Release lock after everything is done
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "SELECT RELEASE_LOCK(%s)", $lock_name ) );
		}

		// --------------------------------------------------------
		// 3. Setup Session Directory
		// --------------------------------------------------------
		$temp_dir = self::get_temp_base_dir();
		if ( ! $temp_dir ) {
			wp_send_json_error( array( 'message' => 'Temporary upload directory is not writable.' ) );
		}
		$session_dir = $temp_dir . '/' . $session_id;
		
		if ( ! file_exists( $session_dir ) ) {
			wp_mkdir_p( $session_dir );
			self::protect_dir( $session_dir );
		}

		$chunk_file = $session_dir . '/' . $chunk . '.part';

		// If chunk already exists (retry duplicate), skip DB update and rename
		if ( file_exists( $chunk_file ) ) {
			wp_send_json_success( array( 'message' => 'Chunk already received.' ) );
		}

		// --------------------------------------------------------
		// 4. Save Chunk (Out-of-order safe, Atomic DB Lock)
		// --------------------------------------------------------
		$chunks_table = $wpdb->prefix . 'nexura_upload_chunks';
		
		// Attempt to atomically reserve this specific chunk index for this session.
		// If two requests for the same chunk arrive simultaneously, the UNIQUE(session_id, chunk_index)
		// constraint will cause the second insert to fail, preventing double-counting.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$chunks_table,
			array(
				'session_id'  => $session_id,
				'chunk_index' => $chunk,
				'chunk_size'  => $chunk_size,
			),
			array( '%s', '%d', '%d' )
		);

		if ( ! $inserted ) {
			// A DB lock exists for this chunk. But does the file actually exist?
			if ( file_exists( $chunk_file ) ) {
				// Perfect, the concurrent request successfully saved the file.
				wp_send_json_success( array( 'message' => 'Chunk already received concurrently.' ) );
			}
			
			// The file does NOT exist. This means either:
			// 1. A concurrent request is actively saving it right now.
			// 2. A previous request crashed while saving, leaving a stale lock.
			
			// Fetch the lock to check how old it is.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$lock = $wpdb->get_row( $wpdb->prepare( "SELECT created_at FROM {$chunks_table} WHERE session_id = %s AND chunk_index = %d", $session_id, $chunk ) );
			
			// If lock is older than 15 minutes, it's definitely a stale crash lock.
			if ( $lock && ( time() - strtotime( $lock->created_at ) > 900 ) ) {
				// Delete the stale lock
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $chunks_table, array( 'session_id' => $session_id, 'chunk_index' => $chunk ), array( '%s', '%d' ) );
			}
			
			// Return an error so Plupload instantly retries this chunk. 
			// If it was a concurrent request, the file will exist on the next retry.
			// If it was a stale lock, it was just deleted and the lock will succeed on the next retry.
			wp_send_json_error( array( 'message' => 'Chunk lock conflict or stale lock. Retrying...' ) );
		}

		// We use native PHP stream functions instead of WP_Filesystem to prevent memory exhaustion on large files.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( rename( $file_data['tmp_name'], $chunk_file ) ) {
			// Count this chunk only while the running total stays within the reserved size.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$update_result = $wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET received_size = received_size + %d WHERE session_id = %s AND status = 'uploading' AND received_size + %d <= expected_size", $chunk_size, $session_id, $chunk_size ) );

			if ( ! $update_result ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $chunks_table, array( 'session_id' => $session_id, 'chunk_index' => $chunk ), array( '%s', '%d' ) );
				wp_delete_file( $chunk_file );
				wp_send_json_error( array( 'message' => 'File size exceeds the reserved upload size.' ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$session->received_size = (int) $wpdb->get_var( $wpdb->prepare( "SELECT received_size FROM {$sessions_table} WHERE session_id = %s", $session_id ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$session->expected_size = (int) $wpdb->get_var( $wpdb->prepare( "SELECT expected_size FROM {$sessions_table} WHERE session_id = %s", $session_id ) );
		} else {
			// Release the atomic lock so the chunk can be retried
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $chunks_table, array( 'session_id' => $session_id, 'chunk_index' => $chunk ), array( '%s', '%d' ) );
			wp_send_json_error( array( 'message' => 'Failed to move chunk to temporary directory.' ) );
		}

		// --------------------------------------------------------
		// 5. Check if all chunks have arrived
		// --------------------------------------------------------
		if ( (int) $session->received_size === (int) $session->expected_size ) {
			// SECURITY CHECK: Verify DB chunk count matches total chunks
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$db_chunk_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM {$chunks_table} WHERE session_id = %s", $session_id ) );
			if ( $db_chunk_count !== $chunks ) {
				wp_send_json_error( array( 'message' => 'Chunk count mismatch in database. Upload failed.' ) );
			}

			// SECURITY CHECK: Verify all chunk files actually exist on disk
			for ( $i = 0; $i < $chunks; $i++ ) {
				if ( ! file_exists( $session_dir . '/' . $i . '.part' ) ) {
					wp_send_json_error( array( 'message' => 'Missing chunk file. Merge aborted.' ) );
				}
			}

			$final_temp_file = $session_dir . '/merged_' . $name;

			// Only one request may merge. Others are told the upload is finishing.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET status = 'processing' WHERE session_id = %s AND status = 'uploading' AND received_size = expected_size", $session_id ) );
			if ( ! $claimed ) {
				wp_send_json_success( array( 'message' => 'Upload is being finalized.' ) );
			}

			if ( ! defined( 'NEXURA_CURRENT_PROCESSING_SESSION' ) ) {
				define( 'NEXURA_CURRENT_PROCESSING_SESSION', $session_id );
			}

			$merged = self::merge_chunks( $session_dir, $chunks, $final_temp_file );
			if ( is_wp_error( $merged ) ) {
				self::reset_session_uploading( $session_id );
				wp_delete_file( $final_temp_file );
				wp_send_json_error( array( 'message' => $merged->get_error_message() ) );
			}

			$merged_size = file_exists( $final_temp_file ) ? filesize( $final_temp_file ) : 0;
			if ( $merged_size !== (int) $session->expected_size ) {
				self::reset_session_uploading( $session_id );
				wp_delete_file( $final_temp_file );
				wp_send_json_error( array( 'message' => 'Merged file size mismatch. Upload failed.' ) );
			}

			for ( $i = 0; $i < $chunks; $i++ ) {
				wp_delete_file( $session_dir . '/' . $i . '.part' );
			}

			// Trick WordPress into processing this merged file.
			$_FILES['async-upload']['tmp_name'] = $final_temp_file;
			$_FILES['async-upload']['size']     = $merged_size;
			$_FILES['async-upload']['name']     = $name;

			// Unset chunk variables so our interceptor doesn't run again.
			unset( $_POST['chunk'], $_POST['chunks'] );

			add_filter(
				'wp_handle_upload_prefilter',
				function( $file ) {
					$file['test_form'] = false;
					return $file;
				}
			);

			add_filter(
				'wp_handle_upload',
				function( $upload ) use ( $session_dir, $session_id ) {
					if ( isset( $upload['error'] ) ) {
						Nexura_Chunked_Upload::fail_session( $session_id, $session_dir );
					}
					return $upload;
				}
			);

			add_action(
				'add_attachment',
				function() use ( $session_dir, $session_id ) {
					Nexura_Chunked_Upload::delete_dir( $session_dir );

					global $wpdb;
					$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';
					$chunks_table   = $wpdb->prefix . 'nexura_upload_chunks';
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET status = 'complete' WHERE session_id = %s", $session_id ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
					$wpdb->query( $wpdb->prepare( "DELETE FROM {$chunks_table} WHERE session_id = %s", $session_id ) );
				}
			);

			// Let WordPress's default wp_ajax_async-upload handler finish the request.
			return;
		}

		// If not all chunks are here yet, return a success response to Plupload to send the next chunk.
		wp_send_json_success( array(
			'message' => 'Chunk uploaded successfully.',
			'chunk'   => $chunk,
		) );
		exit;
	}

	/**
	 * Garbage collection for temporary chunks.
	 */
	public static function cleanup_temp_chunks() {
		global $wpdb;
		$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';
		$temp_dir       = self::get_temp_base_dir();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$expired_sessions = $wpdb->get_results( "SELECT session_id FROM {$sessions_table} WHERE expires_at < NOW()" );

		if ( $expired_sessions ) {
			foreach ( $expired_sessions as $session ) {
				if ( ! preg_match( '/^nexura_[a-z0-9]+$/', $session->session_id ) ) {
					continue;
				}
				if ( $temp_dir ) {
					$session_dir = $temp_dir . '/' . $session->session_id;
					if ( is_dir( $session_dir ) ) {
						self::delete_dir( $session_dir );
					}
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$sessions_table} WHERE session_id = %s", $session->session_id ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}nexura_upload_chunks WHERE session_id = %s", $session->session_id ) );
			}
		}

		$dirs = array();
		if ( $temp_dir && is_dir( $temp_dir ) ) {
			$dirs[] = $temp_dir;
		}
		$upload_dir = wp_upload_dir();
		if ( empty( $upload_dir['error'] ) ) {
			$legacy = trailingslashit( $upload_dir['basedir'] ) . 'nexura-temp';
			if ( is_dir( $legacy ) ) {
				$dirs[] = $legacy;
			}
		}

		$now = time();
		foreach ( $dirs as $dir ) {
			$session_dirs = glob( trailingslashit( $dir ) . 'nexura_*', GLOB_ONLYDIR );
			if ( ! $session_dirs ) {
				continue;
			}
			foreach ( $session_dirs as $session_dir ) {
				if ( $now - filemtime( $session_dir ) > 48 * 3600 ) {
					self::delete_dir( $session_dir );
				}
			}
		}
	}

	/**
	 * Writable directory for chunk parts, outside the web root when possible.
	 *
	 * @return string
	 */
	public static function get_temp_base_dir() {
		$hash = substr( md5( defined( 'AUTH_KEY' ) ? AUTH_KEY : 'nexura-upload' ), 0, 12 );
		$candidates = array();

		$sys = rtrim( sys_get_temp_dir(), '/\\' );
		if ( $sys && is_dir( $sys ) && self::is_path_writable( $sys ) ) {
			$candidates[] = $sys . '/nexura-chunks-' . $hash;
		}

		$upload_dir = wp_upload_dir();
		if ( empty( $upload_dir['error'] ) ) {
			$candidates[] = trailingslashit( $upload_dir['basedir'] ) . 'nexura-temp-' . $hash;
		}

		foreach ( $candidates as $dir ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			if ( is_dir( $dir ) && self::is_path_writable( $dir ) ) {
				self::protect_dir( $dir );
				return $dir;
			}
		}

		return '';
	}

	/**
	 * Whether a path is writable through the WordPress filesystem API.
	 *
	 * @param string $path File or directory path.
	 * @return bool
	 */
	private static function is_path_writable( $path ) {
		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		return ( $wp_filesystem && $wp_filesystem->is_writable( $path ) );
	}

	/**
	 * Block direct web access to a chunk directory.
	 *
	 * @param string $dir Directory path.
	 */
	private static function protect_dir( $dir ) {
		$dir   = trailingslashit( $dir );
		$index = $dir . 'index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		$htaccess = $dir . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess, "Require all denied\nOrder allow,deny\nDeny from all\n" );
		}
	}

	/**
	 * Put a failed merge back so the client can retry.
	 *
	 * @param string $session_id Session ID.
	 */
	public static function reset_session_uploading( $session_id ) {
		global $wpdb;
		$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET status = 'uploading' WHERE session_id = %s", $session_id ) );
	}

	/**
	 * Drop a session after WordPress rejects the merged file, freeing the reserved quota.
	 *
	 * @param string $session_id  Session ID.
	 * @param string $session_dir Session directory.
	 */
	public static function fail_session( $session_id, $session_dir ) {
		global $wpdb;
		$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';
		$chunks_table   = $wpdb->prefix . 'nexura_upload_chunks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $sessions_table, array( 'session_id' => $session_id ), array( '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$chunks_table} WHERE session_id = %s", $session_id ) );
		self::delete_dir( $session_dir );
	}

	/**
	 * Concatenate chunk parts without deleting them.
	 *
	 * @param string $session_dir     Session directory.
	 * @param int    $chunks          Chunk count.
	 * @param string $final_temp_file Destination file.
	 * @return true|WP_Error
	 */
	private static function merge_chunks( $session_dir, $chunks, $final_temp_file ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = fopen( $final_temp_file, 'wb' );
		if ( ! $out ) {
			return new WP_Error( 'nexura_merge', 'Failed to create merged file.' );
		}

		for ( $i = 0; $i < $chunks; $i++ ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$in = fopen( $session_dir . '/' . $i . '.part', 'rb' );
			if ( ! $in ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				return new WP_Error( 'nexura_merge', 'Failed to read chunk during merge.' );
			}
			$copied = stream_copy_to_stream( $in, $out );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $in );
			if ( false === $copied ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
				return new WP_Error( 'nexura_merge', 'Failed to write merged file.' );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $out );
		return true;
	}

	/**
	 * Helper function to recursively delete a directory.
	 *
	 * @param string $dirPath Directory path.
	 */
	public static function delete_dir( $dirPath ) {
		if ( ! is_dir( $dirPath ) ) {
			return;
		}
		$items = scandir( $dirPath );
		if ( ! is_array( $items ) ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dirPath . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) ) {
				self::delete_dir( $path );
			} else {
				wp_delete_file( $path );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dirPath );
	}
}
