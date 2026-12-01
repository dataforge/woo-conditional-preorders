<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Order_Statuses {

	public static function init(): void {
		add_action( 'init', [ __CLASS__, 'register_statuses' ] );
		add_filter( 'wc_order_statuses', [ __CLASS__, 'add_to_wc_statuses' ] );
		add_filter( 'woocommerce_valid_order_statuses_for_cancel', [ __CLASS__, 'add_cancellable_statuses' ], 10, 2 );
	}

	public static function register_statuses(): void {
		foreach ( self::get_statuses() as $slug => $label ) {
			register_post_status(
				'wc-' . $slug,
				[
					'label'                     => $label,
					'public'                    => true,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					// translators: %s: count placeholder
					'label_count'               => _n_noop(
						$label . ' <span class="count">(%s)</span>',
						$label . ' <span class="count">(%s)</span>',
						'woo-conditional-preorders'
					),
				]
			);
		}
	}

	/**
	 * Insert our statuses after 'wc-cancelled' in the WC status list.
	 *
	 * @param array<string,string> $statuses
	 * @return array<string,string>
	 */
	public static function add_to_wc_statuses( array $statuses ): array {
		$new = [];
		foreach ( self::get_statuses() as $slug => $label ) {
			$new[ 'wc-' . $slug ] = $label;
		}

		$position = array_search( 'wc-cancelled', array_keys( $statuses ), true );
		if ( false !== $position ) {
			$before = array_slice( $statuses, 0, $position + 1, true );
			$after  = array_slice( $statuses, $position + 1, null, true );
			return array_merge( $before, $new, $after );
		}

		return array_merge( $statuses, $new );
	}

	/**
	 * Allow cancellation of preorder statuses that haven't been charged.
	 *
	 * @param string[] $statuses
	 * @return string[]
	 */
	public static function add_cancellable_statuses( array $statuses, $order = null ): array {
		// A charged order can sit in a reservation status if its status was reverted
		// (e.g. a stale edit screen); it must not be cancellable as a reservation.
		if ( $order instanceof WC_Order && 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			return $statuses;
		}
		return array_merge( $statuses, [
			'wcpr-reserved',
			'wcpr-goal-met',
			'wcpr-charge-fail',
		] );
	}

	/**
	 * Returns status slug (without wc- prefix) => label pairs.
	 *
	 * Slugs MUST be 17 characters or fewer: WooCommerce stores them with a
	 * "wc-" prefix in varchar(20) columns (wc_orders.status / posts.post_status).
	 * A longer slug is truncated (non-strict MySQL) or rejected (strict mode),
	 * leaving orders in an unregistered status.
	 *
	 * @return array<string,string>
	 */
	public static function get_statuses(): array {
		return [
			'wcpr-reserved'    => __( 'Preorder Reserved', 'woo-conditional-preorders' ),
			'wcpr-goal-met'    => __( 'Preorder Goal Met', 'woo-conditional-preorders' ),
			'wcpr-charging'    => __( 'Preorder Charge Pending', 'woo-conditional-preorders' ),
			'wcpr-charge-fail' => __( 'Preorder Charge Failed', 'woo-conditional-preorders' ),
			'wcpr-camp-failed' => __( 'Preorder Campaign Failed', 'woo-conditional-preorders' ),
			'wcpr-cancelled'   => __( 'Preorder Cancelled', 'woo-conditional-preorders' ),
		];
	}
}
