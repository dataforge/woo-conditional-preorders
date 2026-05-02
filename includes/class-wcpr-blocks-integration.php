<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;

class WCPR_Blocks_Integration implements IntegrationInterface {

	public function get_name() {
		return 'wcpr-checkout';
	}

	public function initialize() {
		$this->register_block_script();
		$this->extend_store_api();
	}

	public function get_script_handles() {
		return [ 'wcpr-checkout-block' ];
	}

	public function get_editor_script_handles() {
		return [];
	}

	public function get_script_data() {
		if ( ! class_exists( 'WCPR_Cart_Checkout' ) ) {
			return [ 'hasPreorder' => false ];
		}

		return WCPR_Cart_Checkout::get_blocks_checkout_data();
	}

	private function register_block_script(): void {
		wp_register_script(
			'wcpr-checkout-block',
			WCPR_PLUGIN_URL . 'assets/js/checkout-block.js',
			[ 'wp-element', 'wp-plugins', 'wp-data', 'wc-blocks-checkout', 'wc-settings', 'wp-html-entities' ],
			(string) filemtime( WCPR_PLUGIN_DIR . 'assets/js/checkout-block.js' ),
			true
		);
	}

	private function extend_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => CheckoutSchema::IDENTIFIER,
				'namespace'       => 'wcpr',
				'data_callback'   => function () {
					return [ 'termsAccepted' => false ];
				},
				'schema_callback' => function () {
					return [
						'termsAccepted' => [
							'description' => 'Whether the customer accepted conditional preorder authorization terms.',
							'type'        => 'boolean',
							'context'     => [ 'view', 'edit' ],
						],
					];
				},
				'schema_type'     => ARRAY_A,
			]
		);
	}
}
