<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Core campaign logic: reads/writes campaign state, calculates progress,
 * detects goal met/failed, fires transition actions.
 */
class WCPR_Campaign_Manager {

	/** Valid order statuses that count toward the campaign goal. */
	const COUNTABLE_STATUSES = [
		'wcpr-reserved',
		'wcpr-goal-met',
		'wcpr-charge-pending',
		'processing',
	];

	/** Campaign state values stored in product meta. */
	const STATE_DRAFT     = 'draft';
	const STATE_ACTIVE    = 'active';
	const STATE_GOAL_MET  = 'goal_met';
	const STATE_CHARGING  = 'charging';
	const STATE_FUNDED    = 'funded';
	const STATE_FAILED    = 'failed';
	const STATE_CANCELLED = 'cancelled';
	const STATE_COMPLETED = 'completed';

	public static function init(): void {
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'on_order_reserved' ], 10, 2 );
	}

	// -------------------------------------------------------------------------
	// Campaign state helpers
	// -------------------------------------------------------------------------

	public static function get_campaign_state( int $product_id ): string {
		return get_post_meta( $product_id, '_wcpr_campaign_state', true ) ?: self::STATE_DRAFT;
	}

	public static function set_campaign_state( int $product_id, string $state ): void {
		update_post_meta( $product_id, '_wcpr_campaign_state', $state );
		WCPR_Logger::info( sprintf( 'Campaign state → %s (product #%d)', $state, $product_id ) );

		/**
		 * Fires when a campaign's state changes.
		 *
		 * @param int    $product_id
		 * @param string $state       New state slug.
		 */
		do_action( 'wcpr_campaign_state_changed', $product_id, $state );
	}

	public static function is_active( int $product_id ): bool {
		if ( 'yes' !== get_post_meta( $product_id, '_wcpr_enabled', true ) ) {
			return false;
		}
		$state = self::get_campaign_state( $product_id );
		if ( $state !== self::STATE_ACTIVE ) {
			return false;
		}
		$now   = time();
		$start = (int) get_post_meta( $product_id, '_wcpr_campaign_start', true );
		$end   = (int) get_post_meta( $product_id, '_wcpr_campaign_end', true );
		if ( $start && $now < $start ) {
			return false;
		}
		if ( $end && $now > $end ) {
			return false;
		}
		return true;
	}

	// -------------------------------------------------------------------------
	// Progress calculation
	// -------------------------------------------------------------------------

	/**
	 * Returns [ 'quantity' => int, 'revenue' => float ] for valid reservations.
	 *
	 * Respects per-variation `_wcpr_counts_toward_goal` setting:
	 * if a variation has the flag set to 'no', its quantity/revenue are excluded.
	 */
	public static function get_progress( int $product_id ): array {
		$orders = wc_get_orders( [
			'status'     => self::COUNTABLE_STATUSES,
			'limit'      => -1,
			'return'     => 'objects',
			'meta_query' => [
				[
					'key'   => '_wcpr_campaign_product_id',
					'value' => $product_id,
				],
			],
		] );

		$quantity = 0;
		$revenue  = 0.0;

		foreach ( $orders as $order ) {
			$variation_id = (int) $order->get_meta( '_wcpr_campaign_variation_id' );

			// Skip this order's contribution if the variation is excluded from the goal.
			if ( $variation_id && 'no' === get_post_meta( $variation_id, '_wcpr_counts_toward_goal', true ) ) {
				continue;
			}

			$reserved_qty    = (int) $order->get_meta( '_wcpr_reserved_quantity' );
			$reserved_amount = (float) $order->get_meta( '_wcpr_reserved_amount' );
			$quantity        += max( 1, $reserved_qty );
			$revenue         += $reserved_amount;
		}

		return compact( 'quantity', 'revenue' );
	}

	public static function get_goal_quantity( int $product_id ): int {
		return (int) get_post_meta( $product_id, '_wcpr_goal_quantity', true );
	}

	public static function get_goal_revenue( int $product_id ): float {
		return (float) get_post_meta( $product_id, '_wcpr_goal_revenue', true );
	}

	public static function get_goal_type( int $product_id ): string {
		return get_post_meta( $product_id, '_wcpr_goal_type', true ) ?: 'quantity';
	}

	/**
	 * Returns a progress percentage (0–100) for display.
	 */
	public static function get_progress_percent( int $product_id ): float {
		$goal_type = self::get_goal_type( $product_id );
		$progress  = self::get_progress( $product_id );

		if ( 'revenue' === $goal_type ) {
			$goal = self::get_goal_revenue( $product_id );
			if ( ! $goal ) {
				return 0.0;
			}
			return min( 100.0, round( ( $progress['revenue'] / $goal ) * 100, 1 ) );
		}

		$goal = self::get_goal_quantity( $product_id );
		if ( ! $goal ) {
			return 0.0;
		}
		return min( 100.0, round( ( $progress['quantity'] / $goal ) * 100, 1 ) );
	}

	// -------------------------------------------------------------------------
	// Goal detection
	// -------------------------------------------------------------------------

	/**
	 * Returns true if the campaign has met its goal based on current progress.
	 */
	public static function is_goal_met( int $product_id ): bool {
		$goal_type = self::get_goal_type( $product_id );
		$progress  = self::get_progress( $product_id );

		switch ( $goal_type ) {
			case 'revenue':
				return $progress['revenue'] >= self::get_goal_revenue( $product_id );

			case 'both':
				return $progress['quantity'] >= self::get_goal_quantity( $product_id )
					&& $progress['revenue'] >= self::get_goal_revenue( $product_id );

			case 'quantity':
			default:
				return $progress['quantity'] >= self::get_goal_quantity( $product_id );
		}
	}

	// -------------------------------------------------------------------------
	// Event handlers
	// -------------------------------------------------------------------------

	/**
	 * Called after an order is marked as Preorder Reserved.
	 *
	 * @param int $order_id
	 * @param int $product_id
	 */
	public static function on_order_reserved( int $order_id, int $product_id ): void {
		if ( self::STATE_ACTIVE !== self::get_campaign_state( $product_id ) ) {
			return;
		}

		if ( ! self::is_goal_met( $product_id ) ) {
			return;
		}

		self::set_campaign_state( $product_id, self::STATE_GOAL_MET );

		// Upgrade all reserved orders to wcpr-goal-met.
		self::transition_reserved_orders_to_goal_met( $product_id );

		/**
		 * Fires when a campaign reaches its goal.
		 *
		 * @param int $product_id
		 */
		do_action( 'wcpr_campaign_goal_reached', $product_id );

		WCPR_Logger::info( sprintf( 'Campaign goal reached for product #%d (triggered by order #%d).', $product_id, $order_id ) );
	}

	// -------------------------------------------------------------------------
	// Deadline processing
	// -------------------------------------------------------------------------

	/**
	 * Checks all active campaigns with passed deadlines and transitions them.
	 * Called by the hourly Action Scheduler job.
	 */
	public static function process_expired_campaigns(): void {
		$now = time();

		// Find products with an active campaign state whose end date has passed.
		$products = get_posts( [
			'post_type'      => 'product',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => [
				'relation' => 'AND',
				[
					'key'   => '_wcpr_enabled',
					'value' => 'yes',
				],
				[
					'key'   => '_wcpr_campaign_state',
					'value' => self::STATE_ACTIVE,
				],
				[
					'key'     => '_wcpr_campaign_end',
					'value'   => $now,
					'compare' => '<',
					'type'    => 'NUMERIC',
				],
			],
		] );

		foreach ( $products as $product_id ) {
			self::handle_expired_campaign( (int) $product_id );
		}
	}

	private static function handle_expired_campaign( int $product_id ): void {
		if ( self::is_goal_met( $product_id ) ) {
			self::set_campaign_state( $product_id, self::STATE_GOAL_MET );
			self::transition_reserved_orders_to_goal_met( $product_id );
			do_action( 'wcpr_campaign_goal_reached', $product_id );
			WCPR_Logger::info( sprintf( 'Campaign deadline passed — goal met. Product #%d', $product_id ) );
			return;
		}

		$behavior = get_post_meta( $product_id, '_wcpr_deadline_behavior', true ) ?: 'cancel';

		if ( 'cancel' === $behavior ) {
			self::set_campaign_state( $product_id, self::STATE_FAILED );
			self::cancel_reserved_orders( $product_id );

			/**
			 * Fires when a campaign fails (deadline passed, goal not met, cancellations applied).
			 *
			 * @param int $product_id
			 */
			do_action( 'wcpr_campaign_failed', $product_id );
			WCPR_Logger::info( sprintf( 'Campaign failed — reserved orders cancelled. Product #%d', $product_id ) );
		} else {
			// Leave as active for manual review — just log.
			WCPR_Logger::info( sprintf( 'Campaign deadline passed without goal — left pending for manual review. Product #%d', $product_id ) );
		}
	}

	// -------------------------------------------------------------------------
	// Batch order transitions
	// -------------------------------------------------------------------------

	private static function transition_reserved_orders_to_goal_met( int $product_id ): void {
		$orders = self::get_reserved_orders( $product_id );
		foreach ( $orders as $order ) {
			if ( 'wcpr-reserved' === $order->get_status() ) {
				$order->set_status( 'wcpr-goal-met' );
				$order->add_order_note( __( 'Preorder campaign goal reached. Order upgraded to Preorder Goal Met.', 'woo-conditional-preorders' ) );
				$order->save();
			}
		}
	}

	private static function cancel_reserved_orders( int $product_id ): void {
		$statuses = [ 'wcpr-reserved', 'wcpr-goal-met' ];
		$orders   = wc_get_orders( [
			'status'     => $statuses,
			'limit'      => -1,
			'return'     => 'objects',
			'meta_query' => [
				[
					'key'   => '_wcpr_campaign_product_id',
					'value' => $product_id,
				],
			],
		] );

		foreach ( $orders as $order ) {
			$order->set_status( 'wcpr-campaign-failed' );
			$order->add_order_note( __( 'Preorder campaign deadline passed without reaching the goal. Reservation cancelled.', 'woo-conditional-preorders' ) );
			$order->save();

			/**
			 * Fires after a single reservation order is cancelled due to campaign failure.
			 *
			 * @param WC_Order $order
			 * @param int      $product_id
			 */
			do_action( 'wcpr_reservation_cancelled_campaign_failed', $order, $product_id );
		}
	}

	/**
	 * Returns all reserved orders for a campaign in countable statuses.
	 *
	 * @return WC_Order[]
	 */
	public static function get_reserved_orders( int $product_id ): array {
		return wc_get_orders( [
			'status'     => self::COUNTABLE_STATUSES,
			'limit'      => -1,
			'return'     => 'objects',
			'meta_query' => [
				[
					'key'   => '_wcpr_campaign_product_id',
					'value' => $product_id,
				],
			],
		] );
	}

	// -------------------------------------------------------------------------
	// Locking
	// -------------------------------------------------------------------------

	/**
	 * Acquires a charge lock for a campaign. Returns false if already locked.
	 */
	public static function acquire_charge_lock( int $product_id ): bool {
		$lock_key   = '_wcpr_campaign_charge_lock';
		$lock_value = get_post_meta( $product_id, $lock_key, true );

		if ( $lock_value ) {
			// Lock held; consider stale after 30 minutes.
			$lock_time = (int) explode( ':', $lock_value )[0];
			if ( time() - $lock_time < 1800 ) {
				return false;
			}
		}

		update_post_meta( $product_id, $lock_key, time() . ':' . wp_generate_password( 8, false ) );
		return true;
	}

	public static function release_charge_lock( int $product_id ): void {
		delete_post_meta( $product_id, '_wcpr_campaign_charge_lock' );
	}

	// -------------------------------------------------------------------------
	// Meta helpers
	// -------------------------------------------------------------------------

	public static function get_campaign_name( int $product_id ): string {
		$name = get_post_meta( $product_id, '_wcpr_campaign_name', true );
		if ( $name ) {
			return $name;
		}
		$product = wc_get_product( $product_id );
		return $product ? $product->get_name() : '';
	}

	public static function get_deadline( int $product_id ): int {
		return (int) get_post_meta( $product_id, '_wcpr_campaign_end', true );
	}
}
