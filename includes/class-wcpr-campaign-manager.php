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
		'wcpr-charging',
		'wcpr-charge-fail',
		'processing',
		'completed',
	];

	/** Statuses eligible for a fresh charge batch (excludes wcpr-charging to prevent double-charging interrupted batches). */
	const CHARGEABLE_STATUSES = [
		'wcpr-reserved',
		'wcpr-goal-met',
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

	/** Time-to-live for campaign locks (seconds). */
	const LOCK_TTL_SECONDS = 300;

	/** Time-to-live for charge locks (seconds). */
	const CHARGE_LOCK_TTL_SECONDS = 1800;

	public static function init(): void {
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'on_order_reserved' ], 10, 2 );
		// Bust progress cache when a reservation changes.
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'bust_progress_cache' ], 5, 2 );
		add_action( 'wcpr_order_charge_failed', [ __CLASS__, 'bust_progress_cache_from_order' ], 5, 4 );
		add_action( 'wcpr_reservation_cancelled_campaign_failed', [ __CLASS__, 'bust_progress_cache_from_order' ], 5, 2 );
		add_action( 'wcpr_reservation_cancelled_admin', [ __CLASS__, 'bust_progress_cache_from_order' ], 5, 2 );
		add_action( 'wcpr_reservation_cancelled_customer', [ __CLASS__, 'bust_progress_cache_from_order' ], 5, 2 );
		add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'on_order_status_changed' ], 10, 4 );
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
		$transient_key = 'wcpr_campaign_progress_' . $product_id;
		$cached        = get_transient( $transient_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$orders = self::query_orders_by_campaign( $product_id, self::COUNTABLE_STATUSES );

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
			$quantity        += max( 0, $reserved_qty );
			$revenue         += max( 0.0, $reserved_amount );
		}

		$result = compact( 'quantity', 'revenue' );
		set_transient( $transient_key, $result, 60 );
		return $result;
	}

	public static function bust_progress_cache( int $order_id, int $product_id ): void {
		delete_transient( 'wcpr_campaign_progress_' . $product_id );
	}

	public static function bust_progress_cache_from_order( WC_Order $order, int $product_id ): void {
		delete_transient( 'wcpr_campaign_progress_' . $product_id );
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
	 * For 'both' goal type, returns the lower of the two percentages since both must be met.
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

		if ( 'both' === $goal_type ) {
			$qty_goal = self::get_goal_quantity( $product_id );
			$rev_goal = self::get_goal_revenue( $product_id );
			$qty_pct  = $qty_goal ? min( 100.0, round( ( $progress['quantity'] / $qty_goal ) * 100, 1 ) ) : 0.0;
			$rev_pct  = $rev_goal ? min( 100.0, round( ( $progress['revenue'] / $rev_goal ) * 100, 1 ) ) : 0.0;
			return min( $qty_pct, $rev_pct );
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
				$goal = self::get_goal_revenue( $product_id );
				return $goal > 0 && $progress['revenue'] >= $goal;

			case 'both':
				$qty_goal = self::get_goal_quantity( $product_id );
				$rev_goal = self::get_goal_revenue( $product_id );
				return $qty_goal > 0 && $rev_goal > 0
					&& $progress['quantity'] >= $qty_goal
					&& $progress['revenue'] >= $rev_goal;

			case 'quantity':
			default:
				$goal = self::get_goal_quantity( $product_id );
				return $goal > 0 && $progress['quantity'] >= $goal;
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

		// Acquire a goal-met lock (atomic INSERT IGNORE) so two simultaneous checkouts
		// that both reach the goal boundary only fire the transition once. Without this,
		// both would pass is_goal_met() and both would fire wcpr_campaign_goal_reached,
		// resulting in duplicate emails and duplicate auto-charge scheduling attempts.
		$lock_key = '_wcpr_goal_met_lock_' . $product_id;
		if ( ! self::acquire_timed_lock( $lock_key, self::LOCK_TTL_SECONDS ) ) {
			return;
		}

		try {
			// Re-read state: another concurrent request may have already transitioned
			// this campaign between is_goal_met() above and the lock acquisition.
			if ( self::STATE_ACTIVE !== self::get_campaign_state( $product_id ) ) {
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
		} finally {
			delete_option( $lock_key );
		}
	}

	/**
	 * Handles customer/admin cancellation through WooCommerce's native cancel flow.
	 *
	 * @param int      $order_id
	 * @param string   $from
	 * @param string   $to
	 * @param WC_Order $order
	 */
	public static function on_order_status_changed( int $order_id, string $from, string $to, WC_Order $order ): void {
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		if ( $product_id ) {
			delete_transient( 'wcpr_campaign_progress_' . $product_id );
		}

		if ( 'cancelled' !== $to ) {
			return;
		}

		if ( ! in_array( $from, [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ], true ) ) {
			return;
		}

		if ( ! $product_id ) {
			return;
		}

		// A charged order can carry a pre-charge "from" status (e.g. reverted by a
		// stale edit screen). Cancelling it is a normal paid-order cancel, not a
		// reservation cancel: no deposit refund, no reservation-cancelled event.
		if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) ) {
			return;
		}

		if ( ! WCPR_Payment_Manager::acquire_order_charge_lock( $order_id ) ) {
			$order->set_status( $from );
			$order->add_order_note( __( 'Cancellation was blocked because a conditional preorder charge attempt is currently running. Please try again after the charge attempt finishes.', 'woo-conditional-preorders' ) );
			$order->save();
			return;
		}

		try {
			WCPR_Cron::cancel_scheduled_order_charge( $order_id );
			$order->add_order_note( __( 'Conditional preorder reservation cancelled through WooCommerce order cancellation.', 'woo-conditional-preorders' ) );

			do_action( 'wcpr_reservation_cancelled_customer', $order, $product_id );
		} finally {
			WCPR_Payment_Manager::release_order_charge_lock( $order_id );
		}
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
		// Acquire a deadline lock to prevent two concurrent AS workers from both
		// transitioning the same campaign when the hourly job fires with overlap.
		$lock_key = '_wcpr_deadline_lock_' . $product_id;
		if ( ! self::acquire_timed_lock( $lock_key, self::LOCK_TTL_SECONDS ) ) {
			return;
		}

		try {
			// Re-read state: another process may have already transitioned this campaign
			// (e.g. a concurrent reservation that just met the goal) between when the
			// get_posts() query ran and now. Bail if no longer ACTIVE to avoid double-firing.
			if ( self::STATE_ACTIVE !== self::get_campaign_state( $product_id ) ) {
				return;
			}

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
				// Expired "pending/manual review" campaigns must not remain ACTIVE because that
				// creates mixed state semantics (expired by date, yet active by state).
				self::set_campaign_state( $product_id, self::STATE_CANCELLED );
				WCPR_Logger::info( sprintf( 'Campaign deadline passed without goal — moved to cancelled for manual review. Product #%d', $product_id ) );
			}
		} finally {
			delete_option( $lock_key );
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
		$statuses = [ 'wcpr-reserved', 'wcpr-goal-met', 'wcpr-charging', 'wcpr-charge-fail' ];
		$orders   = self::query_orders_by_campaign( $product_id, $statuses );

		foreach ( $orders as $order ) {
			WCPR_Cron::cancel_scheduled_order_charge( $order->get_id() );
			$order->set_status( 'wcpr-camp-failed' );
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
		return self::query_orders_by_campaign( $product_id, self::COUNTABLE_STATUSES );
	}

	// -------------------------------------------------------------------------
	// Locking
	// -------------------------------------------------------------------------

	/**
	 * Acquires a charge lock for a campaign. Returns false if already locked.
	 *
	 * Uses add_option() which maps to INSERT IGNORE at the DB level, making the
	 * check-and-set atomic and safe against concurrent admin requests.
	 */
	public static function acquire_charge_lock( int $product_id ): bool {
		$option_key = '_wcpr_charge_lock_' . $product_id;
		return self::acquire_timed_lock( $option_key, self::CHARGE_LOCK_TTL_SECONDS );
	}

	public static function release_charge_lock( int $product_id ): void {
		delete_option( '_wcpr_charge_lock_' . $product_id );
	}

	/**
	 * Acquire a lock stored in wp_options with a timeout.
	 *
	 * @param string $lock_key
	 * @param int    $ttl_seconds
	 * @return bool
	 */
	private static function acquire_timed_lock( string $lock_key, int $ttl_seconds ): bool {
		$now = time();
		if ( add_option( $lock_key, $now, '', 'no' ) ) {
			return true;
		}

		$lock_time = (int) get_option( $lock_key );
		if ( ! $lock_time ) {
			// Corrupt/empty lock values are treated as stale so one caller can recover.
			update_option( $lock_key, $now, 'no' );
			return true;
		}

		if ( $now - $lock_time <= $ttl_seconds ) {
			return false;
		}

		global $wpdb;
		$updated = $wpdb->update(
			$wpdb->options,
			[ 'option_value' => (string) $now ],
			[
				'option_name'  => $lock_key,
				'option_value' => (string) $lock_time,
			],
			[ '%s' ],
			[ '%s', '%s' ]
		);

		return (bool) $updated;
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

	public static function get_charge_mode( int $product_id ): string {
		return get_post_meta( $product_id, '_wcpr_charge_mode', true ) ?: 'save_charge_later';
	}

	public static function get_charge_trigger( int $product_id ): string {
		return get_post_meta( $product_id, '_wcpr_charge_trigger', true ) ?: 'manual';
	}

	/**
	 * Returns orders eligible for a new charge batch.
	 * Excludes wcpr-charging to prevent double-charging if a prior batch was interrupted.
	 *
	 * @return WC_Order[]
	 */
	public static function get_chargeable_orders( int $product_id ): array {
		return self::query_orders_by_campaign( $product_id, self::CHARGEABLE_STATUSES );
	}

	/**
	 * Fetch campaign orders in bounded pages to avoid a single unbounded query.
	 *
	 * @param int      $product_id Campaign product ID.
	 * @param string[] $statuses   WooCommerce order statuses without wc- prefix.
	 * @return WC_Order[]
	 */
	private static function query_orders_by_campaign( int $product_id, array $statuses ): array {
		$orders = [];
		$page   = 1;
		$limit  = 100;

		do {
			$batch = wc_get_orders( [
				'status'     => $statuses,
				'limit'      => $limit,
				'paged'      => $page,
				'return'     => 'objects',
				'meta_query' => [
					[
						'key'   => '_wcpr_campaign_product_id',
						'value' => $product_id,
					],
				],
			] );

			foreach ( $batch as $order ) {
				if ( $order instanceof WC_Order ) {
					$orders[] = $order;
				}
			}

			$page++;
		} while ( count( $batch ) === $limit );

		return $orders;
	}
}
