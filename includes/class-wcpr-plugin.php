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
		require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-logger.php';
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
		if ( version_compare( $installed, '1.0.1', '<' ) ) {
			self::migrate_truncated_order_statuses();
		}

		update_option( '_wcpr_db_version', WCPR_DB_VERSION );
	}

	/**
	 * 1.0.1: before 1.0.3 three status slugs were longer than WooCommerce's
	 * varchar(20) status column once prefixed with "wc-". Non-strict MySQL stored
	 * them truncated (strict mode refused the write), leaving orders in an
	 * unregistered status that no preorder query matched. Map them to the new slugs.
	 */
	private static function migrate_truncated_order_statuses(): void {
		global $wpdb;

		$map = [
			'wc-wcpr-charge-pendi' => 'wc-wcpr-charging',
			'wc-wcpr-charge-faile' => 'wc-wcpr-charge-fail',
			'wc-wcpr-campaign-fai' => 'wc-wcpr-camp-failed',
		];

		$table_exists = static function ( string $table ) use ( $wpdb ): bool {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		};

		// [ table, status column, scope, id column, meta table, meta id column ]
		$targets = [
			[ $wpdb->prefix . 'wc_orders', 'status', "type = 'shop_order'", 'id', $wpdb->prefix . 'wc_orders_meta', 'order_id' ],
			[ $wpdb->posts, 'post_status', "post_type IN ('shop_order', 'shop_order_placehold')", 'ID', $wpdb->postmeta, 'post_id' ],
			[ $wpdb->prefix . 'wc_order_stats', 'status', '1=1', 'order_id', $wpdb->prefix . 'wc_orders_meta', 'order_id' ],
		];

		$changed = 0;
		foreach ( $targets as [ $table, $column, $where, $id_col, $meta_table, $meta_id_col ] ) {
			if ( ! $table_exists( $table ) ) {
				continue;
			}

			// Under 1.0.2 an order whose save truncated to charge-pendi was then refused by
			// charge_order() as "not chargeable", i.e. never sent to the gateway. Move such
			// orders (no idempotency key, not charged) straight to charge-fail: that is
			// reachable from every campaign state including FUNDED (admin Retry action,
			// retry cron, payment-update portal), and a fresh key is safe because nothing
			// was ever sent. (goal-met would strand them once the campaign is FUNDED.) The
			// rest become wcpr-charging and go through stale-pending recovery.
			if ( $table_exists( $meta_table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$changed += (int) $wpdb->query( $wpdb->prepare(
					"UPDATE `{$table}` t SET t.`{$column}` = %s WHERE t.`{$column}` = %s AND {$where}
					AND NOT EXISTS ( SELECT 1 FROM `{$meta_table}` m WHERE m.`{$meta_id_col}` = t.`{$id_col}`
						AND m.meta_key IN ( '_wcpr_charge_idempotency_key', '_wcpr_charge_succeeded' ) AND m.meta_value <> '' )",
					'wc-wcpr-charge-fail',
					'wc-wcpr-charge-pendi'
				) );
			}

			foreach ( $map as $old => $new ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$result = $wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET `{$column}` = %s WHERE `{$column}` = %s AND {$where}", $new, $old ) );
				$changed += (int) $result;
			}
		}

		if ( $changed > 0 ) {
			wp_cache_flush();
			if ( class_exists( 'WCPR_Logger' ) ) {
				WCPR_Logger::info( sprintf( 'Migrated %d order status row(s) from truncated pre-1.0.3 slugs.', $changed ) );
			}
		}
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
