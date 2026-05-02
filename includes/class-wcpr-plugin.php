<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Plugin {

	private static ?WCPR_Plugin $instance = null;

	public static function get_instance(): WCPR_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function init(): void {
		$this->maybe_run_migrations();
		$this->includes();
		$this->init_modules();
		add_action( 'init', [ $this, 'load_textdomain' ] );
	}

	private function maybe_run_migrations(): void {
		$installed = get_option( '_wcpr_db_version', '0' );
		if ( version_compare( $installed, WCPR_DB_VERSION, '>=' ) ) {
			return;
		}
		// Placeholder: add versioned migration routines here as the schema evolves.
		update_option( '_wcpr_db_version', WCPR_DB_VERSION );
	}

	public function load_textdomain(): void {
		load_plugin_textdomain(
			'woo-conditional-preorders',
			false,
			dirname( plugin_basename( WCPR_PLUGIN_FILE ) ) . '/languages'
		);
	}

	private function includes(): void {
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-logger.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-order-statuses.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-campaign-manager.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-product-fields.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-cart-checkout.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-payment-manager.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-emails.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-cron.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-payment-update.php';
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-shortcode.php';

		if ( is_admin() ) {
			require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-admin.php';
		}
	}

	private function init_modules(): void {
		WCPR_Order_Statuses::init();
		WCPR_Campaign_Manager::init();
		WCPR_Product_Fields::init();
		WCPR_Cart_Checkout::init();
		WCPR_Payment_Manager::init();
		WCPR_Emails::init();
		WCPR_Cron::init();
		WCPR_Payment_Update::init();
		WCPR_Shortcode::init();

		if ( is_admin() ) {
			WCPR_Admin::init();
		}

		// Enqueue frontend assets.
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend_assets' ] );
	}

	public function enqueue_frontend_assets(): void {
		if ( ! is_product() && ! is_checkout() && ! is_account_page() ) {
			return;
		}
		wp_enqueue_style(
			'wcpr-frontend',
			WCPR_PLUGIN_URL . 'assets/css/frontend.css',
			[],
			(string) filemtime( WCPR_PLUGIN_DIR . 'assets/css/frontend.css' )
		);

		if ( is_checkout() ) {
			wp_enqueue_script(
				'wcpr-frontend',
				WCPR_PLUGIN_URL . 'assets/js/frontend.js',
				[],
				(string) filemtime( WCPR_PLUGIN_DIR . 'assets/js/frontend.js' ),
				true
			);
		}
	}
}
