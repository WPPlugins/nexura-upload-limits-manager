<?php
/**
 * Server Status Check Class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nexura_Upload_Manager_Server_Status {

	/**
	 * Get WordPress Status details.
	 *
	 * @return array
	 */
	public static function get_wp_status() {
		global $wp_version;

		// WooCommerce active check
		$wc_version = 'Not Active';
		$wc_status = 'warning';
		if ( class_exists( 'WooCommerce' ) ) {
			$wc_version = WC()->version;
			$wc_status = 'ok';
		}

		$wp_max_upload = wp_max_upload_size();

		return array(
			'wp_version' => array(
				'title'   => 'WordPress Version',
				'status'  => 'ok',
				'message' => $wp_version . ' - ok',
			),
			'wc_version' => array(
				'title'   => 'WooCommerce Version',
				'status'  => $wc_status,
				'message' => $wc_status === 'warning' ? 'Not Active WooCommerce<br><small>Recommend: 3.2</small>' : $wc_version . ' - ok',
			),
			'wp_max_upload' => array(
				'title'   => 'Maximum Upload Limit set by WordPress',
				'status'  => 'ok',
				'message' => size_format( $wp_max_upload ) . ' - ok',
			),
			'host_max_upload' => array(
				'title'   => 'Maximum Upload Limit Set By Hosting Provider',
				'status'  => 'ok',
				'message' => size_format( wp_convert_hr_to_bytes( ini_get( 'upload_max_filesize' ) ) ) . ' - ok',
			),
			'php_limit_time' => array(
				'title'   => 'PHP Limit Time',
				'status'  => 'ok',
				'message' => 'Current Limit Time: ' . ini_get( 'max_execution_time' ) . ' - ok',
			),
		);
	}

	/**
	 * Get Server & PHP Status details.
	 *
	 * @return array
	 */
	public static function get_server_status() {
		$status = array();

		// PHP Version
		$status['php_version'] = array(
			'title'   => 'PHP Version',
			'status'  => version_compare( PHP_VERSION, '7.4', '>=' ) ? 'ok' : 'error',
			'message' => version_compare( PHP_VERSION, '7.4', '>=' ) ? PHP_VERSION . ' - ok' : PHP_VERSION . ' - Needs attention (7.4+ required)',
		);

		// Server Software
		$status['server_software'] = array(
			'title'   => 'Server Software',
			'status'  => 'ok',
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			'message' => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) . ' - ok' : 'Unknown',
		);

		// Memory Limit
		$status['memory_limit'] = array(
			'title'   => 'Memory Limit',
			'status'  => 'ok',
			'message' => ini_get( 'memory_limit' ) . ' - ok',
		);

		// Max Execution Time
		$status['max_execution_time'] = array(
			'title'   => 'Max Execution Time',
			'status'  => 'ok',
			'message' => ini_get( 'max_execution_time' ) . 's - ok',
		);

		// Max Input Vars
		$status['max_input_vars'] = array(
			'title'   => 'Max Input Vars',
			'status'  => 'ok',
			'message' => ini_get( 'max_input_vars' ) . ' - ok',
		);

		// Post Max Size
		$status['post_max_size'] = array(
			'title'   => 'Post Max Size',
			'status'  => 'ok',
			'message' => ini_get( 'post_max_size' ) . ' - ok',
		);

		// Upload Max Filesize
		$status['upload_max_filesize'] = array(
			'title'   => 'Upload Max Filesize',
			'status'  => 'ok',
			'message' => ini_get( 'upload_max_filesize' ) . ' - ok',
		);

		// Display Errors
		$display_errors = ini_get( 'display_errors' );
		$status['display_errors'] = array(
			'title'   => 'Display Errors',
			'status'  => ( $display_errors && strtolower( $display_errors ) !== 'off' ) ? 'warning' : 'ok',
			'message' => ( $display_errors && strtolower( $display_errors ) !== 'off' ) ? 'On<br><small>Needs attention</small>' : 'Off - ok',
		);

		// cURL
		$status['curl'] = array(
			'title'   => 'cURL Enabled',
			'status'  => function_exists( 'curl_version' ) ? 'ok' : 'error',
			'message' => function_exists( 'curl_version' ) ? 'Yes - ok' : 'No - Needs attention',
		);

		// MBString
		$status['mbstring'] = array(
			'title'   => 'MBString Enabled',
			'status'  => extension_loaded( 'mbstring' ) ? 'ok' : 'error',
			'message' => extension_loaded( 'mbstring' ) ? 'Yes - ok' : 'No - Needs attention',
		);

		// OpenSSL
		$status['openssl'] = array(
			'title'   => 'OpenSSL Enabled',
			'status'  => extension_loaded( 'openssl' ) ? 'ok' : 'error',
			'message' => extension_loaded( 'openssl' ) ? 'Yes - ok' : 'No - Needs attention',
		);

		// Zip
		$status['zip'] = array(
			'title'   => 'Zip Enabled',
			'status'  => extension_loaded( 'zip' ) ? 'ok' : 'error',
			'message' => extension_loaded( 'zip' ) ? 'Yes - ok' : 'No - Needs attention',
		);

		// DOM
		$status['dom'] = array(
			'title'   => 'DOM Enabled',
			'status'  => class_exists( 'DOMDocument' ) ? 'ok' : 'error',
			'message' => class_exists( 'DOMDocument' ) ? 'Yes - ok' : 'No - Needs attention',
		);

		// GD Library
		$status['gd'] = array(
			'title'   => 'GD Library',
			'status'  => extension_loaded( 'gd' ) && function_exists( 'gd_info' ) ? 'ok' : 'warning',
			'message' => extension_loaded( 'gd' ) && function_exists( 'gd_info' ) ? 'Yes - ok' : 'No<br><small>Needs attention</small>',
		);

		// Fileinfo
		$status['fileinfo'] = array(
			'title'   => 'Fileinfo Enabled',
			'status'  => extension_loaded( 'fileinfo' ) ? 'ok' : 'warning',
			'message' => extension_loaded( 'fileinfo' ) ? 'Yes - ok' : 'No<br><small>Needs attention</small>',
		);

		// Allow URL fopen
		$status['allow_url_fopen'] = array(
			'title'   => 'Allow URL fopen',
			'status'  => ini_get( 'allow_url_fopen' ) ? 'ok' : 'warning',
			'message' => ini_get( 'allow_url_fopen' ) ? 'Enabled - ok' : 'Disabled<br><small>Needs attention</small>',
		);

		return $status;
	}
}
