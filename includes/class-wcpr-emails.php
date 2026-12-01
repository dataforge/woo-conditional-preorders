<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and triggers transactional emails.
 */
class WCPR_Emails {

	public static function init(): void {
		add_filter( 'woocommerce_email_classes', [ __CLASS__, 'register_email_classes' ] );

		// Trigger hooks.
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'trigger_reservation_confirmed' ], 30, 2 );
		add_action( 'wcpr_reservation_cancelled_campaign_failed', [ __CLASS__, 'trigger_campaign_failed' ], 10, 2 );
		add_action( 'wcpr_reservation_cancelled_admin', [ __CLASS__, 'trigger_campaign_cancelled_admin' ], 10, 2 );
		add_action( 'wcpr_send_payment_failed_email', [ __CLASS__, 'trigger_payment_failed' ], 10, 2 );
		add_action( 'wcpr_campaign_progress_alert', [ __CLASS__, 'trigger_goal_progress' ], 10, 2 );
		// Priority 5: before the automatic charge is scheduled (priority 10), so the
		// "you're being charged" email arrives first.
		add_action( 'wcpr_campaign_goal_reached', [ __CLASS__, 'trigger_goal_reached' ], 5, 1 );
		add_action( 'wcpr_as_send_progress_alert', [ __CLASS__, 'as_send_progress_alert' ], 10, 3 );
		add_action( 'wcpr_as_send_goal_reached', [ __CLASS__, 'as_send_goal_reached' ], 10, 1 );
	}

	const EMAIL_BATCH_SIZE = 50;
	const SEND_LOCK_TTL    = 900;

	/** @return string|null Lock token if acquired. */
	private static function acquire_send_lock( int $product_id ): ?string {
		$key = '_wcpr_email_send_lock_' . $product_id;
		if ( ! WCPR_Campaign_Manager::acquire_timed_lock( $key, self::SEND_LOCK_TTL ) ) {
			return null;
		}
		return (string) self::read_lock( $key );
	}

	/** Uncached read, so a takeover by another process is seen. */
	private static function read_lock( string $key ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	}

	/** Still ours (not taken over as stale by another worker)? */
	private static function still_own_lock( int $product_id, string $token ): bool {
		return self::read_lock( '_wcpr_email_send_lock_' . $product_id ) === $token;
	}

	/** Release only if still ours. */
	private static function release_send_lock( int $product_id, string $token ): void {
		global $wpdb;
		$key = '_wcpr_email_send_lock_' . $product_id;
		$wpdb->delete( $wpdb->options, [ 'option_name' => $key, 'option_value' => $token ] );
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Backers still waiting to be charged.
	 *
	 * @param string[] $statuses Order statuses to include.
	 * @return WC_Order[]
	 */
	private static function backer_orders( int $product_id, array $statuses ): array {
		$orders = [];
		foreach ( WCPR_Campaign_Manager::get_reserved_orders( $product_id ) as $order ) {
			if ( 'yes' === $order->get_meta( '_wcpr_charge_succeeded' ) || ! in_array( $order->get_status(), $statuses, true ) ) {
				continue;
			}
			$orders[] = $order;
		}
		return $orders;
	}

	/**
	 * Queue the "almost there" email (sent in the background, in batches, so a
	 * large campaign never slows or times out the checkout that crossed the line).
	 */
	public static function trigger_goal_progress( int $product_id, int $threshold ): void {
		$args = [ 'product_id' => $product_id, 'threshold' => $threshold, 'since' => time() ];
		if ( ! WCPR_Cron::schedule_single_action_if_missing( 'wcpr_as_send_progress_alert', $args ) ) {
			// No Action Scheduler: send now (waiting briefly if another send is running).
			for ( $i = 0; $i < 10 && self::send_progress_alert_batch( $product_id, $threshold, $args['since'], 0 ); $i++ ) {
				sleep( 2 );
			}
		}
	}

	/** Action Scheduler callback. */
	public static function as_send_progress_alert( int $product_id, int $threshold, int $since ): void {
		if ( self::send_progress_alert_batch( $product_id, $threshold, $since, self::EMAIL_BATCH_SIZE ) ) {
			as_schedule_single_action( time() + 5, 'wcpr_as_send_progress_alert', [ 'product_id' => $product_id, 'threshold' => $threshold, 'since' => $since ], WCPR_AS_GROUP );
		}
	}

	/**
	 * Send the alert to backers who haven't had it (reserved before it fired).
	 *
	 * @param int $limit 0 = no limit.
	 * @return bool True if more remain to be sent.
	 */
	private static function send_progress_alert_batch( int $product_id, int $threshold, int $since, int $limit ): bool {
		$token = self::acquire_send_lock( $product_id );
		if ( null === $token ) {
			return true; // Another worker is sending for this campaign: try again shortly.
		}
		try {
			return self::do_send_progress_alert_batch( $product_id, $threshold, $since, $limit, $token );
		} finally {
			self::release_send_lock( $product_id, $token );
		}
	}

	private static function do_send_progress_alert_batch( int $product_id, int $threshold, int $since, int $limit, string $token ): bool {
		$emails = WC()->mailer()->get_emails();
		if ( ! isset( $emails['WCPR_Email_Goal_Progress'] ) ) {
			return false;
		}
		// Only while the campaign is still collecting: an alert queued just before the
		// goal was met must not arrive after the "goal reached" email.
		if ( WCPR_Campaign_Manager::STATE_ACTIVE !== WCPR_Campaign_Manager::get_campaign_state( $product_id ) ) {
			return false;
		}
		$sent_key = '_wcpr_progress_alert_' . $threshold;
		$sent     = 0;
		// Reserved backers only (they have a saved card; failed card checks don't).
		foreach ( self::backer_orders( $product_id, [ 'wcpr-reserved' ] ) as $order ) {
			if ( $order->get_meta( $sent_key ) ) {
				continue;
			}
			// Reserved after this alert fired: they never saw the earlier progress.
			$created = $order->get_date_created();
			if ( $created && $created->getTimestamp() > $since ) {
				continue;
			}
			if ( ( $limit && $sent >= $limit ) || ! self::still_own_lock( $product_id, $token ) ) {
				return true; // Batch done, or another worker took over: continue later.
			}
			$order->update_meta_data( $sent_key, time() );
			$order->save();
			$emails['WCPR_Email_Goal_Progress']->trigger( $order );
			$sent++;
		}
		return false;
	}

	/**
	 * Queue the "goal reached" email. The charge job also sends any still pending
	 * before it charges (see send_pending_goal_reached()), so nobody is charged
	 * before being told.
	 */
	public static function trigger_goal_reached( int $product_id ): void {
		if ( ! WCPR_Cron::schedule_single_action_if_missing( 'wcpr_as_send_goal_reached', [ 'product_id' => $product_id ] ) ) {
			self::send_goal_reached_batch( $product_id, 0 );
		}
	}

	/** Action Scheduler callback. */
	public static function as_send_goal_reached( int $product_id ): void {
		if ( self::send_goal_reached_batch( $product_id, self::EMAIL_BATCH_SIZE ) ) {
			as_schedule_single_action( time() + 5, 'wcpr_as_send_goal_reached', [ 'product_id' => $product_id ], WCPR_AS_GROUP );
		}
	}

	/** Send every remaining "goal reached" email now (used right before charging). */
	/**
	 * @return bool True when every backer has been emailed; false if another worker
	 *              is still sending (the caller should try again later).
	 */
	public static function send_pending_goal_reached( int $product_id ): bool {
		// If the background batch is mid-send, wait for it (up to ~60s) so nobody is
		// charged before being told and nobody gets the email twice.
		for ( $i = 0; $i < 30; $i++ ) {
			if ( ! self::send_goal_reached_batch( $product_id, 0 ) ) {
				return true;
			}
			sleep( 2 );
		}
		return false;
	}

	/**
	 * Only backers who are about to be charged (reserved / goal-met); orders whose
	 * card check already failed are not in the charge run.
	 *
	 * @param int $limit 0 = no limit.
	 * @return bool True if more remain to be sent.
	 */
	private static function send_goal_reached_batch( int $product_id, int $limit ): bool {
		$token = self::acquire_send_lock( $product_id );
		if ( null === $token ) {
			return true; // Another worker is sending for this campaign: try again shortly.
		}
		try {
			return self::do_send_goal_reached_batch( $product_id, $limit, $token );
		} finally {
			self::release_send_lock( $product_id, $token );
		}
	}

	private static function do_send_goal_reached_batch( int $product_id, int $limit, string $token ): bool {
		$emails = WC()->mailer()->get_emails();
		if ( ! isset( $emails['WCPR_Email_Goal_Reached'] ) ) {
			return false;
		}
		$sent = 0;
		foreach ( self::backer_orders( $product_id, [ 'wcpr-reserved', 'wcpr-goal-met' ] ) as $order ) {
			if ( $order->get_meta( '_wcpr_goal_reached_emailed' ) ) {
				continue;
			}
			if ( ( $limit && $sent >= $limit ) || ! self::still_own_lock( $product_id, $token ) ) {
				return true; // Batch done, or another worker took over: continue later.
			}
			$order->update_meta_data( '_wcpr_goal_reached_emailed', time() );
			$order->save();
			$emails['WCPR_Email_Goal_Reached']->trigger( $order );
			$sent++;
		}
		return false;
	}

	/** Plain-text money (no HTML), for email sentences. */
	private static function money( float $amount, string $currency = '' ): string {
		$args = $currency ? [ 'currency' => $currency ] : [];
		return html_entity_decode( wp_strip_all_tags( wc_price( round( $amount, wc_get_price_decimals() ), $args ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Progress for emails, e.g. "14 of 15 Blu-rays (93%)".
	 */
	public static function progress_text( int $product_id ): string {
		$type     = WCPR_Campaign_Manager::get_goal_type( $product_id );
		$progress = WCPR_Campaign_Manager::get_progress( $product_id );
		$pct      = number_format_i18n( WCPR_Campaign_Manager::get_progress_percent( $product_id ), 0 );
		$label    = WCPR_Campaign_Manager::get_goal_unit_label( $product_id );

		if ( 'revenue' === $type ) {
			/* translators: 1: amount reserved, 2: revenue goal, 3: percent */
			return sprintf( __( '%1$s of %2$s (%3$s%%)', 'woo-conditional-preorders' ), self::money( (float) $progress['revenue'] ), self::money( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ), $pct );
		}
		if ( 'both' === $type ) {
			/* translators: 1: quantity, 2: quantity goal, 3: goal unit label, 4: amount reserved, 5: revenue goal, 6: percent */
			return sprintf( __( '%1$s of %2$s %3$s and %4$s of %5$s (%6$s%%)', 'woo-conditional-preorders' ), number_format_i18n( $progress['quantity'] ), number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ), $label, self::money( (float) $progress['revenue'] ), self::money( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ), $pct );
		}
		/* translators: 1: quantity, 2: quantity goal, 3: goal unit label, 4: percent */
		return sprintf( __( '%1$s of %2$s %3$s (%4$s%%)', 'woo-conditional-preorders' ), number_format_i18n( $progress['quantity'] ), number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ), $label, $pct );
	}

	/** [ amount to be charged, whether it's the balance after a deposit ] for an order. */
	private static function amount_due( WC_Order $order ): array {
		// Same basis as the charge: reserved total minus any deposit already paid.
		$total   = (float) ( $order->get_meta( '_wcpr_reserved_total' ) ?: $order->get_meta( '_wcpr_reserved_amount' ) ?: $order->get_total() );
		$deposit = (float) $order->get_meta( '_wcpr_deposit_paid' );
		return [ round( max( 0.0, $total - $deposit ), wc_get_price_decimals() ), $deposit > 0 ];
	}

	/**
	 * The heads-up sentence in the almost-there email.
	 */
	public static function progress_charge_sentence( WC_Order $order ): string {
		[ $due ] = self::amount_due( $order );
		if ( $due <= 0 ) {
			return __( 'Your order is already paid in full, so nothing more will be charged when the goal is reached.', 'woo-conditional-preorders' );
		}
		/* translators: %s: what will be charged, e.g. "your saved card will be charged $40.00" */
		return sprintf( __( 'Heads up: as soon as the goal is reached, %s. No action is needed, but please make sure your card details are up to date.', 'woo-conditional-preorders' ), self::charge_clause( $order ) );
	}

	/**
	 * e.g. "your saved card will be charged $40.00".
	 */
	public static function charge_clause( WC_Order $order ): string {
		[ $due, $is_balance ] = self::amount_due( $order );
		if ( $due <= 0 ) {
			return __( 'nothing more will be charged', 'woo-conditional-preorders' );
		}
		return $is_balance
			/* translators: %s: remaining balance */
			? sprintf( __( 'the remaining balance of %s will be charged to your saved card', 'woo-conditional-preorders' ), self::money( $due, $order->get_currency() ) )
			/* translators: %s: amount */
			: sprintf( __( 'your saved card will be charged %s', 'woo-conditional-preorders' ), self::money( $due, $order->get_currency() ) );
	}

	/**
	 * The "goal reached" charge sentence: now (automatic charging) or shortly (manual).
	 */
	public static function goal_reached_charge_sentence( WC_Order $order ): string {
		[ $due, $is_balance ] = self::amount_due( $order );
		if ( $due <= 0 ) {
			return __( 'Your order is already paid in full, so there is nothing more to pay.', 'woo-conditional-preorders' );
		}
		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		$automatic  = 'auto' === get_post_meta( $product_id, '_wcpr_charge_trigger', true );
		if ( $automatic ) {
			return $is_balance
				/* translators: %s: remaining balance */
				? sprintf( __( 'The remaining balance of %s is being charged to your saved card now.', 'woo-conditional-preorders' ), self::money( $due, $order->get_currency() ) )
				/* translators: %s: amount */
				: sprintf( __( 'Your saved card is being charged %s now.', 'woo-conditional-preorders' ), self::money( $due, $order->get_currency() ) );
		}
		return $is_balance
			/* translators: %s: remaining balance */
			? sprintf( __( 'The remaining balance of %s will be charged to your saved card shortly.', 'woo-conditional-preorders' ), self::money( $due, $order->get_currency() ) )
			/* translators: %s: amount */
			: sprintf( __( 'Your saved card will be charged %s shortly.', 'woo-conditional-preorders' ), self::money( $due, $order->get_currency() ) );
	}

	public static function register_email_classes( array $emails ): array {
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-reservation-confirmed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-campaign-failed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-payment-failed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-deadline-reminder.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-goal-progress.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-goal-reached.php';

		$emails['WCPR_Email_Reservation_Confirmed'] = new WCPR_Email_Reservation_Confirmed();
		$emails['WCPR_Email_Campaign_Failed']        = new WCPR_Email_Campaign_Failed();
		$emails['WCPR_Email_Payment_Failed']         = new WCPR_Email_Payment_Failed();
		$emails['WCPR_Email_Deadline_Reminder']      = new WCPR_Email_Deadline_Reminder();
		$emails['WCPR_Email_Goal_Progress']          = new WCPR_Email_Goal_Progress();
		$emails['WCPR_Email_Goal_Reached']           = new WCPR_Email_Goal_Reached();

		return $emails;
	}

	public static function trigger_reservation_confirmed( int $order_id, int $product_id ): void {
		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( isset( $emails['WCPR_Email_Reservation_Confirmed'] ) ) {
			$emails['WCPR_Email_Reservation_Confirmed']->trigger( $order_id );
		}
	}

	public static function trigger_campaign_failed( WC_Order $order, int $product_id ): void {
		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( isset( $emails['WCPR_Email_Campaign_Failed'] ) ) {
			$emails['WCPR_Email_Campaign_Failed']->trigger( $order->get_id() );
		}
	}

	public static function trigger_campaign_cancelled_admin( WC_Order $order, int $product_id ): void {
		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( ! isset( $emails['WCPR_Email_Campaign_Failed'] ) ) {
			return;
		}

		// Override heading via a one-time filter so the customer sees "Cancelled"
		// rather than "Did Not Reach Its Goal", without mutating the shared singleton.
		$cancelled_heading = __( 'Your Preorder Reservation Has Been Cancelled', 'woo-conditional-preorders' );
		$filter = function() use ( $cancelled_heading ) {
			return $cancelled_heading;
		};
		add_filter( 'woocommerce_email_heading_wcpr_campaign_failed', $filter );
		$emails['WCPR_Email_Campaign_Failed']->trigger( $order->get_id() );
		remove_filter( 'woocommerce_email_heading_wcpr_campaign_failed', $filter );
	}

	public static function trigger_payment_failed( WC_Order $order, bool $force = false ): void {
		// Rate-limit: don't send more than one payment-failed email per 24 hours per order.
		$last_sent = (int) $order->get_meta( '_wcpr_payment_failed_email_sent_at' );
		if ( ! $force && $last_sent && ( time() - $last_sent ) < DAY_IN_SECONDS ) {
			return;
		}

		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( isset( $emails['WCPR_Email_Payment_Failed'] ) ) {
			$emails['WCPR_Email_Payment_Failed']->trigger( $order->get_id() );
			$order->update_meta_data( '_wcpr_payment_failed_email_sent_at', time() );
			$order->save();
		}
	}
}
