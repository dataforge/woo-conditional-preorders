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
		add_filter( 'woocommerce_duplicate_product_exclude_meta', [ __CLASS__, 'exclude_state_from_duplicate' ] );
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

	/**
	 * Plural word for what the quantity goal counts, shown with progress numbers
	 * (e.g. "32 of 50 preorders", "32 of 50 Blu-rays"). Set per campaign.
	 */
	public static function get_goal_unit_label( int $product_id ): string {
		$label = trim( (string) get_post_meta( $product_id, '_wcpr_goal_unit_label', true ) );
		return '' !== $label ? $label : __( 'preorders', 'woo-conditional-preorders' );
	}

	/**
	 * Problems that prevent a draft campaign from starting (empty = OK).
	 * Shared by the Activate button and starting on product save.
	 *
	 * @return string[]
	 */
	public static function activation_errors( int $product_id ): array {
		$goal_type     = self::get_goal_type( $product_id );
		$goal_quantity = self::get_goal_quantity( $product_id );
		$goal_revenue  = self::get_goal_revenue( $product_id );
		$deadline      = self::get_deadline( $product_id );
		$start         = (int) get_post_meta( $product_id, '_wcpr_campaign_start', true );

		$errors = [];
		if ( 'revenue' === $goal_type && $goal_revenue <= 0 ) {
			$errors[] = __( 'A revenue goal greater than zero is required.', 'woo-conditional-preorders' );
		} elseif ( 'both' === $goal_type && ( $goal_quantity <= 0 || $goal_revenue <= 0 ) ) {
			$errors[] = __( 'Both a quantity goal and a revenue goal greater than zero are required.', 'woo-conditional-preorders' );
		} elseif ( 'quantity' === $goal_type && $goal_quantity <= 0 ) {
			$errors[] = __( 'A quantity goal greater than zero is required.', 'woo-conditional-preorders' );
		}

		// No deadline is allowed: the campaign then stays open until the goal is
		// reached (or an admin cancels it).
		if ( $deadline && $deadline <= time() ) {
			$errors[] = __( 'The campaign deadline must be in the future, or left blank for no deadline.', 'woo-conditional-preorders' );
		}
		if ( $start && $deadline && $start >= $deadline ) {
			$errors[] = __( 'The campaign start date must be earlier than the deadline.', 'woo-conditional-preorders' );
		}
		return $errors;
	}

	/**
	 * Duplicated products start as a fresh draft campaign (WooCommerce copies all
	 * meta otherwise, including a live/funded campaign state).
	 *
	 * @param string[] $meta_keys
	 * @return string[]
	 */
	public static function exclude_state_from_duplicate( $meta_keys ) {
		$meta_keys   = (array) $meta_keys;
		$meta_keys[] = '_wcpr_campaign_state';
		$meta_keys[] = '_wcpr_held_for_review';
		$meta_keys[] = '_wcpr_progress_alerts_sent';
		return $meta_keys;
	}

	/**
	 * Percentages of the goal at which backers get an "almost there" email.
	 * Saved blank = off; never saved = off (the form defaults to 80, 90).
	 *
	 * @return int[]
	 */
	public static function get_progress_alert_thresholds( int $product_id ): array {
		// Not saved yet: no alerts. New campaigns get "80, 90" from the product form
		// on their first save; campaigns from before this setting start once saved,
		// so nobody is emailed before the store has seen the setting.
		if ( ! metadata_exists( 'post', $product_id, '_wcpr_progress_alerts' ) ) {
			return [];
		}
		return self::parse_progress_thresholds( (string) get_post_meta( $product_id, '_wcpr_progress_alerts', true ) );
	}

	/** @return int[] Whole percentages 1–99, unique, ascending. */
	public static function parse_progress_thresholds( string $raw ): array {
		// Commas/spaces separate values; only a dot is a decimal point ("92.5" -> 93).
		preg_match_all( '/\d+(?:\.\d+)?/', $raw, $m );
		$values = array_filter( array_map( function ( $n ) {
			return (int) round( (float) $n );
		}, $m[0] ), function ( $v ) {
			return $v >= 1 && $v <= 99;
		} );
		$values = array_values( array_unique( $values ) );
		sort( $values );
		return $values;
	}

	/**
	 * Fire wcpr_campaign_progress_alert once for the highest newly crossed
	 * threshold (crossing several at once sends one email, not several).
	 */
	/** @return int[] Thresholds already emailed for this campaign. */
	private static function get_sent_progress_alerts( int $product_id ): array {
		$sent = get_post_meta( $product_id, '_wcpr_progress_alerts_sent', true );
		return is_array( $sent ) ? array_values( array_filter( array_map( 'intval', $sent ) ) ) : [];
	}

	public static function maybe_send_progress_alerts( int $product_id ): void {
		$thresholds = self::get_progress_alert_thresholds( $product_id );
		if ( ! $thresholds ) {
			return;
		}
		$pct = self::get_progress_percent( $product_id );
		if ( $pct >= 100 ) {
			return; // The goal-reached email covers it.
		}
		$sent    = self::get_sent_progress_alerts( $product_id );
		$crossed = array_values( array_filter( $thresholds, function ( $t ) use ( $pct, $sent ) {
			return $t <= $pct && ! in_array( $t, $sent, true );
		} ) );
		if ( ! $crossed ) {
			return;
		}

		$lock_key = '_wcpr_progress_alert_lock_' . $product_id;
		if ( ! self::acquire_timed_lock( $lock_key, self::LOCK_TTL_SECONDS ) ) {
			return;
		}
		try {
			wp_cache_delete( $product_id, 'post_meta' );
			$sent    = self::get_sent_progress_alerts( $product_id );
			$crossed = array_values( array_diff( $crossed, $sent ) );
			if ( ! $crossed ) {
				return;
			}
			update_post_meta( $product_id, '_wcpr_progress_alerts_sent', array_values( array_unique( array_merge( $sent, $crossed ) ) ) );

			/**
			 * Fires when a campaign crosses an "almost there" percentage of its goal.
			 *
			 * @param int $product_id
			 * @param int $threshold  Highest percentage newly crossed.
			 */
			do_action( 'wcpr_campaign_progress_alert', $product_id, (int) max( $crossed ) );
			WCPR_Logger::info( sprintf( 'Campaign #%d reached %d%% of its goal: almost-there emails sent.', $product_id, max( $crossed ) ) );
		} finally {
			delete_option( $lock_key );
		}
	}

	/**
	 * Mark thresholds the campaign has already passed as sent, without emailing
	 * (used when the setting is saved, so editing it never triggers old alerts).
	 */
	public static function mark_passed_progress_alerts( int $product_id ): void {
		if ( self::STATE_ACTIVE !== self::get_campaign_state( $product_id ) ) {
			return;
		}
		delete_transient( 'wcpr_campaign_progress_' . $product_id );
		$pct    = self::get_progress_percent( $product_id );
		$passed = array_filter( self::get_progress_alert_thresholds( $product_id ), function ( $t ) use ( $pct ) {
			return $t <= $pct;
		} );
		if ( $passed ) {
			update_post_meta( $product_id, '_wcpr_progress_alerts_sent', array_values( array_unique( array_merge( self::get_sent_progress_alerts( $product_id ), $passed ) ) ) );
		}
	}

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
		/* translators: %d: order number */
		self::check_goal_reached( $product_id, sprintf( __( 'order #%d', 'woo-conditional-preorders' ), $order_id ) );
	}

	/**
	 * Move an active campaign to goal-met if its goal is reached. Runs when a
	 * reservation is placed, when the campaign is saved (an admin may lower the
	 * goal), and hourly — for campaigns without a deadline nothing else would
	 * catch a missed transition.
	 *
	 * @param int    $product_id
	 * @param string $trigger    For the log.
	 */
	public static function check_goal_reached( int $product_id, string $trigger = '' ): void {
		// A disabled campaign never transitions (and so never schedules a charge).
		if ( 'yes' !== get_post_meta( $product_id, '_wcpr_enabled', true ) ) {
			return;
		}
		if ( self::STATE_ACTIVE !== self::get_campaign_state( $product_id ) ) {
			return;
		}

		self::maybe_send_progress_alerts( $product_id );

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
			// Drop the in-process meta cache first, or this re-read sees the old value.
			wp_cache_delete( $product_id, 'post_meta' );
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

			WCPR_Logger::info( sprintf( 'Campaign goal reached for product #%d (triggered by %s).', $product_id, $trigger ?: 'check' ) );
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
			// Campaign state decides, not post status. Trashed products still expire
			// (reservations cancelled, deposits refunded) but are never promoted to
			// goal-met below, which could trigger an automatic charge.
			'post_status'    => [ 'publish', 'private', 'draft', 'pending', 'future', 'trash' ],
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
				// A blank deadline stored as 0 means "no deadline", never "expired".
				[
					'key'     => '_wcpr_campaign_end',
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				],
			],
		] );

		foreach ( $products as $product_id ) {
			try {
				// A trashed (deleted) product is never charged: its campaign ends like a
				// missed goal — reservations cancelled, deposits refunded.
				self::handle_expired_campaign( (int) $product_id, 'trash' === get_post_status( (int) $product_id ) );
			} catch ( \Throwable $e ) {
				WCPR_Logger::error( sprintf( 'Deadline processing failed for product #%d: %s', (int) $product_id, $e->getMessage() ) );
			}
		}

		// Safety net: active campaigns whose goal is already met (e.g. the goal was
		// lowered, or a goal-met transition failed on checkout). Campaigns without a
		// deadline have no other sweep. Trashed products are left alone here: never
		// promote (and possibly auto-charge) a campaign the merchant deleted.
		$active = get_posts( [
			'post_type'      => 'product',
			'post_status'    => [ 'publish', 'private', 'draft', 'pending', 'future' ],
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
			],
		] );
		foreach ( $active as $product_id ) {
			try {
				self::check_goal_reached( (int) $product_id, 'hourly check' );
			} catch ( \Throwable $e ) {
				WCPR_Logger::error( sprintf( 'Goal check failed for product #%d: %s', (int) $product_id, $e->getMessage() ) );
			}
		}

		// A goal-met transition that was interrupted after the state change never
		// scheduled its automatic charge. Re-request it; scheduling is idempotent
		// (schedule_single_action_if_missing) and charging re-checks state and locks.
		$goal_met = get_posts( [
			'post_type'      => 'product',
			'post_status'    => [ 'publish', 'private', 'draft', 'pending', 'future' ],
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
					'value' => self::STATE_GOAL_MET,
				],
			],
		] );
		foreach ( $goal_met as $product_id ) {
			if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( 'wcpr_as_charge_campaign', [ 'product_id' => (int) $product_id ], WCPR_AS_GROUP ) ) {
				continue; // Already queued.
			}
			try {
				WCPR_Cron::maybe_schedule_auto_charge( (int) $product_id );
			} catch ( \Throwable $e ) {
				WCPR_Logger::error( sprintf( 'Auto-charge scheduling failed for product #%d: %s', (int) $product_id, $e->getMessage() ) );
			}
		}
	}

	/**
	 * Whether checkout actually takes a deposit for this campaign: deposit mode
	 * with a real deposit configured (otherwise the card is saved and charged in
	 * full later).
	 */
	public static function takes_deposit( int $product_id ): bool {
		return 'deposit' === self::get_charge_mode( $product_id )
			&& 'none' !== ( get_post_meta( $product_id, '_wcpr_deposit_type', true ) ?: 'none' )
			&& (float) get_post_meta( $product_id, '_wcpr_deposit_amount', true ) > 0;
	}

	/**
	 * Customer-facing sentence for what happens if the goal is not reached,
	 * matching the campaign's actual deadline and deadline behaviour.
	 *
	 * @param int  $product_id
	 * @param bool $deposit    Whether a deposit is (or will be) charged up front.
	 */
	public static function missed_goal_sentence( int $product_id, bool $deposit ): string {
		if ( ! self::get_deadline( $product_id ) ) {
			return $deposit
				? __( 'If the campaign is cancelled before the goal is reached, your reservation is cancelled and your deposit is refunded.', 'woo-conditional-preorders' )
				: __( 'If the campaign is cancelled before the goal is reached, your reservation is cancelled and you will not be charged.', 'woo-conditional-preorders' );
		}
		if ( 'pending' === ( get_post_meta( $product_id, '_wcpr_deadline_behavior', true ) ?: 'cancel' ) ) {
			return __( 'If the goal is not reached by the deadline, nothing is charged automatically and the store will contact you about your reservation.', 'woo-conditional-preorders' );
		}
		return $deposit
			? __( 'If the goal is not reached by the deadline, your reservation is cancelled and your deposit is refunded.', 'woo-conditional-preorders' )
			: __( 'If the goal is not reached by the deadline, your reservation is cancelled and you will not be charged.', 'woo-conditional-preorders' );
	}

	private static function handle_expired_campaign( int $product_id, bool $product_trashed = false ): void {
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
			wp_cache_delete( $product_id, 'post_meta' );
			if ( self::STATE_ACTIVE !== self::get_campaign_state( $product_id ) ) {
				return;
			}

			if ( ! $product_trashed && self::is_goal_met( $product_id ) ) {
				self::set_campaign_state( $product_id, self::STATE_GOAL_MET );
				self::transition_reserved_orders_to_goal_met( $product_id );
				do_action( 'wcpr_campaign_goal_reached', $product_id );
				WCPR_Logger::info( sprintf( 'Campaign deadline passed — goal met. Product #%d', $product_id ) );
				return;
			}

			$behavior = $product_trashed ? 'cancel' : ( get_post_meta( $product_id, '_wcpr_deadline_behavior', true ) ?: 'cancel' );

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
				// Marks "ended at the deadline, reservations held for review" (as opposed
				// to an admin cancelling the campaign, which also uses STATE_CANCELLED).
				update_post_meta( $product_id, '_wcpr_held_for_review', time() );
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
	public static function acquire_timed_lock( string $lock_key, int $ttl_seconds ): bool {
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
