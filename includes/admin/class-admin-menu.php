<?php
/**
 * Admin Menu & Settings Page Class.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Nexura_Upload_Manager_Admin {

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_nexura_install_security', array( $this, 'ajax_install_security' ) );
	}



	/**
	 * Register Admin Menu.
	 */
	public function register_menu() {
		add_menu_page(
			'Upload Manager',
			'Upload Manager',
			'manage_options',
			'nexura-upload-manager',
			array( $this, 'render_page' ),
			'dashicons-upload',
			80
		);
	}

	/**
	 * Enqueue assets — upload-notice.js on all admin pages,
	 * heavy assets (Chart.js, admin.js) only on plugin's own page.
	 *
	 * @param string $hook The current admin page hook.
	 */
	public function enqueue_assets( $hook ) {

		// --- Global: upload badge on ALL admin pages (media uploader) ---
		wp_enqueue_script(
			'nexura-upload-notice',
			NEXURA_UPLOAD_MANAGER_URL . 'assets/js/upload-notice.js',
			array( 'jquery' ),
			NEXURA_UPLOAD_MANAGER_VERSION,
			true
		);
		wp_localize_script(
			'nexura-upload-notice',
			'nexura_upload_notice',
			array(
				'settings_url'  => admin_url( 'admin.php?page=nexura-upload-manager&tab=global' ),
				'label_btn'     => esc_html__( 'Increase Limit', 'nexura-upload-limits-manager' ),
				'label_tooltip' => esc_html__( 'Click to increase your maximum upload file size', 'nexura-upload-limits-manager' ),
			)
		);

		// --- Plugin page only: Chart.js, CSS, admin.js ---
		if ( 'toplevel_page_nexura-upload-manager' !== $hook ) {
			return;
		}

		wp_enqueue_script( 'chart-js', NEXURA_UPLOAD_MANAGER_URL . 'assets/js/chart.min.js', array(), '4.4.0', true );
		wp_enqueue_style( 'nexura-upload-admin', NEXURA_UPLOAD_MANAGER_URL . 'assets/css/admin.css', array(), NEXURA_UPLOAD_MANAGER_VERSION );

		$stats = Nexura_Upload_Activity_Logger::get_storage_stats();

		$admin_vars = array(
			'install_nonce'  => wp_create_nonce( 'nexura_install_security_nonce' ),
			'settings_url'   => admin_url( 'admin.php?page=nexura-upload-manager' ),
			'chart_labels'   => array(),
			'chart_data_size' => array(),
			'chart_colors'   => array(),
		);

		foreach ( $stats['categories'] as $name => $data ) {
			$admin_vars['chart_labels'][]     = $name;
			$admin_vars['chart_data_size'][]  = $data['size'];
			$admin_vars['chart_colors'][]     = $data['color'];
		}

		wp_enqueue_script( 'nexura-upload-admin-js', NEXURA_UPLOAD_MANAGER_URL . 'assets/js/admin.js', array( 'jquery' ), NEXURA_UPLOAD_MANAGER_VERSION, true );
		wp_localize_script( 'nexura-upload-admin-js', 'nexura_admin_vars', $admin_vars );
	}


	/**
	 * AJAX handler to install Nexura Security in background.
	 */
	public function ajax_install_security() {
		check_ajax_referer( 'nexura_install_security_nonce', 'nonce' );

		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error( array( 'message' => 'Insufficient permissions' ) );
		}

		$plugin_file = 'nexura-security/nexura-security.php';

		// If already installed, just activate it and return!
		if ( file_exists( WP_PLUGIN_DIR . '/' . $plugin_file ) ) {
			$result = activate_plugin( $plugin_file );
			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}
			delete_transient( 'fs_plugin_nexura-security_activated' );
			wp_send_json_success( array( 'message' => 'Activated' ) );
		}

		include_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		include_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$plugin_slug = 'nexura-security';
		$api = plugins_api( 'plugin_information', array( 'slug' => $plugin_slug, 'fields' => array( 'sections' => false ) ) );
		
		if ( is_wp_error( $api ) ) {
			wp_send_json_error( array( 'message' => 'Plugin not found' ) );
		}

		$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		$installed = $upgrader->install( $api->download_link );

		if ( $installed === true || is_wp_error( $installed ) ) {
			$plugin_file = 'nexura-security/nexura-security.php';
			activate_plugin( $plugin_file );
			// Prevent Freemius from redirecting
			delete_transient( 'fs_plugin_nexura-security_activated' );
			wp_send_json_success( array( 'message' => 'Installed' ) );
		} else {
			wp_send_json_error( array( 'message' => 'Install failed' ) );
		}
	}

	/**
	 * Render the Settings Page.
	 */
	public function render_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_tab = isset( $_GET['tab'] ) ? sanitize_text_field( wp_unslash( $_GET['tab'] ) ) : 'global';
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Nexura Upload Limits Manager - Maximum Upload File Size', 'nexura-upload-limits-manager' ); ?></h1>
			<hr class="wp-header-end">
			<?php settings_errors( 'nexura_upload_messages' ); ?>
			
			<div id="poststuff">
				<div id="post-body" class="metabox-holder <?php echo $current_tab === 'support' ? 'columns-1' : 'columns-2'; ?>">
					
					<!-- Main Content -->
					<div id="post-body-content">
						
						<h2 class="nav-tab-wrapper" style="margin-bottom: 20px;">
							<a href="?page=nexura-upload-manager&tab=global" class="nav-tab <?php echo $current_tab === 'global' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Global Limit', 'nexura-upload-limits-manager' ); ?></a>
							<a href="?page=nexura-upload-manager&tab=roles" class="nav-tab <?php echo $current_tab === 'roles' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Role-Based Limit', 'nexura-upload-limits-manager' ); ?></a>
							<a href="?page=nexura-upload-manager&tab=status" class="nav-tab <?php echo $current_tab === 'status' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'System Status', 'nexura-upload-limits-manager' ); ?></a>
							<a href="?page=nexura-upload-manager&tab=support" class="nav-tab <?php echo $current_tab === 'support' ? 'nav-tab-active' : ''; ?>"><?php esc_html_e( 'Support', 'nexura-upload-limits-manager' ); ?></a>
						</h2>
						
						<?php if ( $current_tab === 'support' ) : ?>
							<?php include NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/views/support.php'; ?>
						<?php else : ?>
							<div class="postbox" style="padding: 20px;">
							<?php
							switch ( $current_tab ) {
								case 'status':
									include NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/views/status.php';
									break;
								case 'roles':
									include NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/views/role-limit.php';
									break;
								default:
									include NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/views/global-limit.php';
									break;
							}
							?>
						</div>
						<?php endif; ?>
					</div>
					
					<?php if ( $current_tab !== 'support' ) : ?>
					<!-- Sidebar -->
					<div id="postbox-container-1" class="postbox-container">
						<?php include NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/views/sidebar-widget.php'; ?>
						<?php include NEXURA_UPLOAD_MANAGER_DIR . 'includes/admin/views/storage-analysis.php'; ?>
					</div>
					<?php endif; ?>
					
				</div>
			</div>
		</div>
		<?php
	}
}

new Nexura_Upload_Manager_Admin();
