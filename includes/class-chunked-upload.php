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
		
		// Enqueue JS for session_id and total_size injection
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_scripts' ) );
		
		// Garbage collection event
		add_action( 'nexura_chunk_cleanup_event', array( __CLASS__, 'cleanup_temp_chunks' ) );
	}

	/**
	 * Enqueue admin scripts for Plupload modification.
	 */
	public static function enqueue_scripts( $hook ) {
		// Only enqueue where media uploader might be used
		wp_enqueue_script(
			'nexura-chunk-init',
			NEXURA_UPLOAD_MANAGER_URL . 'assets/js/nexura-chunk-init.js',
			array( 'jquery' ),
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
		// Set chunk size to 5MB.
		$settings['chunk_size'] = '5mb';
		
		// Ensure max_file_size is large enough to prevent plupload from blocking large files before chunking.
		$settings['max_file_size'] = '10000000000b'; // ~10GB string representation for Plupload
		
		// Enable automatic retries for failed chunks
		$settings['max_retries'] = 3;
		
		return $settings;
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
		$effective_limit = Nexura_Upload_Manager_Limits::get_effective_per_file_limit( $user_id );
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
			$wpdb->query( $wpdb->prepare( "SELECT GET_LOCK(%s, 10)", $lock_name ) );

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
					// Atomic quota check: Re-verify usage AFTER insert to prevent race condition bypass
					$post_insert_usage = Nexura_Upload_Activity_Logger::get_user_storage_usage( $user_id );
					$role_quotas = get_option( 'nexura_role_storage_quotas', array() );
					$max_quota_bytes = 0;
					foreach ( (array) wp_get_current_user()->roles as $role ) {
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

		// Prevent quota bypass by rejecting chunks that exceed expected size exactly
		if ( (int) $session->received_size + $chunk_size > (int) $session->expected_size ) {
			wp_send_json_error( array( 'message' => 'Quota bypassed: File size exceeds expected total.' ) );
		}

		// --------------------------------------------------------
		// 3. Setup Session Directory
		// --------------------------------------------------------
		$upload_dir = wp_upload_dir();
		$temp_dir   = trailingslashit( $upload_dir['basedir'] ) . 'nexura-temp';
		$session_dir = $temp_dir . '/' . $session_id;
		
		if ( ! file_exists( $session_dir ) ) {
			wp_mkdir_p( $session_dir );
			file_put_contents( $session_dir . '/index.php', '<?php // Silence is golden.' );
			$htaccess_rules = "Require all denied\nOrder allow,deny\nDeny from all";
			file_put_contents( $session_dir . '/.htaccess', $htaccess_rules );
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
			// Update received size atomically only if file rename succeeded
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$update_result = $wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET received_size = received_size + %d WHERE session_id = %s", $chunk_size, $session_id ) );
			
			if ( false === $update_result ) {
				// DB update failed after file rename! Rollback the lock and the file to prevent inconsistent state
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete( $chunks_table, array( 'session_id' => $session_id, 'chunk_index' => $chunk ), array( '%s', '%d' ) );
				wp_delete_file( $chunk_file );
				wp_send_json_error( array( 'message' => 'Database update failed. Chunk reverted.' ) );
			}
			$session->received_size += $chunk_size;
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
			
			// Update status to processing
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET status = 'processing' WHERE session_id = %s", $session_id ) );
			
			if ( ! defined( 'NEXURA_CURRENT_PROCESSING_SESSION' ) ) {
				define( 'NEXURA_CURRENT_PROCESSING_SESSION', $session_id );
			}
			
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$out = fopen( $final_temp_file, 'wb' );
			if ( $out ) {
				for ( $i = 0; $i < $chunks; $i++ ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
					$in = fopen( $session_dir . '/' . $i . '.part', 'rb' );
					if ( $in ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
						while ( $buff = fread( $in, 4096 ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
							fwrite( $out, $buff );
						}
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						fclose( $in );
					} else {
						// Error handling if file couldn't be opened despite file_exists check
						wp_send_json_error( array( 'message' => 'Failed to read chunk during merge.' ) );
					}
					wp_delete_file( $session_dir . '/' . $i . '.part' );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $out );
			} else {
				wp_send_json_error( array( 'message' => 'Failed to create merged file.' ) );
			}

			// Validate final merged file size
			if ( filesize( $final_temp_file ) !== (int) $session->expected_size ) {
				wp_delete_file( $final_temp_file );
				wp_send_json_error( array( 'message' => 'Merged file size mismatch. Upload failed.' ) );
			}

			// Trick WordPress into processing this merged file
			$_FILES['async-upload']['tmp_name'] = $final_temp_file;
			$_FILES['async-upload']['size']     = filesize( $final_temp_file );
			$_FILES['async-upload']['name']     = $name;
			
			// Unset chunk variables so our interceptor doesn't run again
			unset( $_POST['chunk'], $_POST['chunks'] );

			// Add a prefilter to ensure test_form is false and move the file
			add_filter( 'wp_handle_upload_prefilter', function( $file ) {
				$file['test_form'] = false;
				return $file;
			} );

			// Add cleanup hook to remove session directory and mark as complete after upload is successful
			add_action( 'add_attachment', function( $post_id ) use ( $session_dir, $session_id ) {
				Nexura_Chunked_Upload::delete_dir( $session_dir );
				
				global $wpdb;
				$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';
				$chunks_table   = $wpdb->prefix . 'nexura_upload_chunks';
				// Mark session as complete
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( "UPDATE {$sessions_table} SET status = 'complete' WHERE session_id = %s", $session_id ) );
				// Clean up atomic chunk locks
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$chunks_table} WHERE session_id = %s", $session_id ) );
			});

			// Return early, letting WordPress's default wp_ajax_async-upload handle the rest!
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
		$upload_dir = wp_upload_dir();
		$temp_dir   = trailingslashit( $upload_dir['basedir'] ) . 'nexura-temp';
		
		if ( ! is_dir( $temp_dir ) ) {
			return;
		}

		global $wpdb;
		$sessions_table = $wpdb->prefix . 'nexura_upload_sessions';

		// Fetch all expired sessions from DB
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$expired_sessions = $wpdb->get_results( "SELECT session_id FROM {$sessions_table} WHERE expires_at < NOW()" );

		if ( $expired_sessions ) {
			foreach ( $expired_sessions as $session ) {
				$session_dir = $temp_dir . '/' . $session->session_id;
				if ( is_dir( $session_dir ) ) {
					self::delete_dir( $session_dir );
				}
				// Clean up DB record
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$sessions_table} WHERE session_id = %s", $session->session_id ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}nexura_upload_chunks WHERE session_id = %s", $session->session_id ) );
			}
		}

		// Fallback for orphaned directories (if any) older than 48 hours to be safe
		$session_dirs = glob( trailingslashit( $temp_dir ) . '*', GLOB_ONLYDIR );
		$now   = time();

		if ( $session_dirs ) {
			foreach ( $session_dirs as $dir ) {
				if ( $now - filemtime( $dir ) > 48 * 3600 ) {
					self::delete_dir( $dir );
				}
			}
		}
	}

	/**
	 * Helper function to recursively delete a directory.
	 */
	public static function delete_dir( $dirPath ) {
		if ( ! is_dir( $dirPath ) ) {
			return;
		}
		$files = glob( $dirPath . '*', GLOB_MARK );
		foreach ( $files as $file ) {
			if ( is_dir( $file ) ) {
				self::delete_dir( $file );
			} else {
				wp_delete_file( $file );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $dirPath );
	}
}
