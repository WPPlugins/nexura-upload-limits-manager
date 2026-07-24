<?php
/**
 * Fired when the plugin is uninstalled.
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove server config rules (.htaccess / .user.ini)
require_once plugin_dir_path( __FILE__ ) . 'includes/class-upload-limits.php';
if ( class_exists( 'Nexura_Upload_Manager_Limits' ) ) {
	Nexura_Upload_Manager_Limits::remove_server_config();
}

// Delete plugin options
delete_option( 'nexura_global_upload_limit' );
delete_option( 'nexura_max_execution_time' );
delete_option( 'nexura_memory_limit' );
delete_option( 'nexura_role_upload_limits' );

// Delete transients
delete_transient( 'nexura_storage_stats' );

// Drop custom database table
global $wpdb;
$nexura_upload_table_name = $wpdb->prefix . 'nexura_upload_logs';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
$wpdb->query( "DROP TABLE IF EXISTS `{$nexura_upload_table_name}`" );
