<?php
/**
 * Plugin Name:       Nexura Upload Limits Manager – Increase Maximum Upload File Size
 * Plugin URI:        https://wordpress.org/plugins/nexura-upload-limits-manager
 * Description:       Easily increase the maximum upload file size, PHP memory limit, and execution time in WordPress. Supports role-based upload limits and storage analytics dashboard.
 * Version:           1.0.2
 * Author:            Nexura Security
 * Author URI:        https://nexurasecurity.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nexura-upload-limits-manager
 * Domain Path:       /languages
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Tested up to:      7.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define Plugin Constants
define( 'NEXURA_UPLOAD_MANAGER_VERSION', '1.0.2' );
define( 'NEXURA_UPLOAD_MANAGER_FILE', __FILE__ );
define( 'NEXURA_UPLOAD_MANAGER_DIR', plugin_dir_path( __FILE__ ) );
define( 'NEXURA_UPLOAD_MANAGER_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main plugin class.
 */
class Nexura_Upload_Manager {

	/**
	 * Instance of this class.
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->includes();
		$this->init_hooks();
	}

	/**
	 * Include required files.
	 */
	private function includes() {
		require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/class-server-status.php';
		require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/class-upload-limits.php';
		require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/class-activity-logger.php';
		
		if ( is_admin() ) {
			require_once NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/class-admin-menu.php';
		}
	}

	/**
	 * Hook into actions and filters.
	 */
	private function init_hooks() {
		register_activation_hook( NEXURA_UPLOAD_MANAGER_FILE, array( $this, 'activate' ) );
		register_deactivation_hook( NEXURA_UPLOAD_MANAGER_FILE, array( $this, 'deactivate' ) );
	}

	/**
	 * Runs on plugin activation.
	 *
	 * @since 1.0.0
	 */
	public function activate() {
		// Initialize the DB schema for activity logs
		Nexura_Upload_Activity_Logger::create_tables();
	}

	/**
	 * Runs on plugin deactivation.
	 * Removes server configuration overrides (.htaccess / .user.ini).
	 *
	 * @since 1.0.1
	 */
	public function deactivate() {
		Nexura_Upload_Manager_Limits::remove_server_config();
	}
}

// Initialize the plugin
function nexura_upload_manager_init() {
	Nexura_Upload_Manager::get_instance();
}
add_action( 'plugins_loaded', 'nexura_upload_manager_init' );
