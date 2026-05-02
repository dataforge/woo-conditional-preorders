<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides the [wcpr_campaign] shortcode for embedding campaign progress
 * boxes on any page or post.
 *
 * Usage: [wcpr_campaign product_id="123"]
 */
class WCPR_Shortcode {

	public static function init(): void {
		add_shortcode( 'wcpr_campaign', [ __CLASS__, 'render' ] );
	}

	/**
	 * @param mixed $atts Shortcode attributes.
	 * @return string     HTML output.
	 */
	public static function render( $atts ): string {
		$atts = is_array( $atts ) ? $atts : [];
		$atts = shortcode_atts( [ 'product_id' => 0 ], $atts, 'wcpr_campaign' );

		$product_id = absint( $atts['product_id'] );
		if ( ! $product_id ) {
			return '';
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return '';
		}

		if ( 'yes' !== get_post_meta( $product_id, '_wcpr_enabled', true ) ) {
			return '';
		}
		$state = WCPR_Campaign_Manager::get_campaign_state( $product_id );
		if ( ! in_array( $state, [ WCPR_Campaign_Manager::STATE_ACTIVE, WCPR_Campaign_Manager::STATE_GOAL_MET ], true ) ) {
			return '';
		}

		wp_enqueue_style(
			'wcpr-frontend',
			WCPR_PLUGIN_URL . 'assets/css/frontend.css',
			[],
			WCPR_VERSION
		);

		ob_start();
		wc_get_template(
			'product/campaign-box.php',
			[
				'product_id'       => $product_id,
				'campaign_name'    => WCPR_Campaign_Manager::get_campaign_name( $product_id ),
				'goal_quantity'    => WCPR_Campaign_Manager::get_goal_quantity( $product_id ),
				'goal_revenue'     => WCPR_Campaign_Manager::get_goal_revenue( $product_id ),
				'goal_type'        => WCPR_Campaign_Manager::get_goal_type( $product_id ),
				'progress'         => WCPR_Campaign_Manager::get_progress( $product_id ),
				'progress_percent' => WCPR_Campaign_Manager::get_progress_percent( $product_id ),
				'deadline'         => WCPR_Campaign_Manager::get_deadline( $product_id ),
				'campaign_state'   => WCPR_Campaign_Manager::get_campaign_state( $product_id ),
				'charge_mode'      => WCPR_Campaign_Manager::get_charge_mode( $product_id ),
			],
			'woo-conditional-preorders/',
			WCPR_PLUGIN_DIR . 'templates/'
		);
		return ob_get_clean();
	}
}
