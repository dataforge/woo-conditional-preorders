<?php
/**
 * Plugin Name: Woo Conditional Preorders
 * Plugin URI:  https://video.dataforge.us
 * Description: Conditional preorder campaigns for WooCommerce. Customers reserve a product; payment is only charged if the campaign goal is met before the deadline.
 * Version:     1.0.5
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author:      Dataforge
 * License:     GPL-2.0-or-later
 * Text Domain: woo-conditional-preorders
 * Domain Path: /languages
 * WC requires at least: 7.0
 * WC tested up to: 10.7
 * Update URI:  https://github.com/dataforge/woo-conditional-preorders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'get_file_data' ) ) {
	require_once ABSPATH . 'wp-includes/functions.php';
}
$wcpr_plugin_header = get_file_data( __FILE__, [ 'Version' => 'Version' ] );

define( 'WCPR_VERSION', $wcpr_plugin_header['Version'] ?: '0.0.0' );
define( 'WCPR_DB_VERSION', '1.0.1' );
define( 'WCPR_PLUGIN_FILE', __FILE__ );
define( 'WCPR_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'WCPR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCPR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'WCPR_AS_GROUP', 'woo-conditional-preorders' );

require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-updater.php';
WCPR_Updater::init();

// Declare HPOS and Checkout Blocks compatibility.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

add_action( 'woocommerce_blocks_loaded', function () {
	if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
		return;
	}
	require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-blocks-integration.php';
	add_action( 'woocommerce_blocks_checkout_block_registration', function ( $integration_registry ) {
		$integration_registry->register( new WCPR_Blocks_Integration() );
	} );
} );

register_activation_hook( __FILE__, 'wcpr_activate' );
register_deactivation_hook( __FILE__, 'wcpr_deactivate' );

function wcpr_activate(): void {
	// Register the My Account endpoint so it is included in the freshly-flushed
	// rewrite rules. The plugin's init hook hasn't fired yet during activation
	// (the plugin wasn't loaded for the current request until now), so we must
	// call this explicitly here rather than relying on WCPR_Payment_Update::init().
	add_rewrite_endpoint( 'wcpr-update-payment', EP_ROOT | EP_PAGES );

	// add_option: never overwrite an existing install's version, or a reactivation
	// would skip pending migrations (maybe_run_migrations() runs them on load).
	add_option( '_wcpr_db_version', WCPR_DB_VERSION );
	if ( ! get_option( '_wcpr_installed_at' ) ) {
		update_option( '_wcpr_installed_at', time() );
	}
	flush_rewrite_rules();
}

function wcpr_deactivate(): void {
	flush_rewrite_rules();

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'wcpr_check_campaign_deadlines', [], WCPR_AS_GROUP );
		as_unschedule_all_actions( 'wcpr_as_charge_campaign', [], WCPR_AS_GROUP );
		as_unschedule_all_actions( 'wcpr_charge_single_order', [], WCPR_AS_GROUP );
		as_unschedule_all_actions( 'wcpr_retry_failed_charges', [], WCPR_AS_GROUP );
		as_unschedule_all_actions( 'wcpr_send_deadline_reminders', [], WCPR_AS_GROUP );
	}
}

add_action( 'plugins_loaded', function () {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>' .
				esc_html__( 'Woo Conditional Preorders requires WooCommerce to be active.', 'woo-conditional-preorders' ) .
				'</p></div>';
		} );
		return;
	}

	require_once WCPR_PLUGIN_DIR . 'includes/class-wcpr-plugin.php';
	WCPR_Plugin::get_instance()->init();
} );
