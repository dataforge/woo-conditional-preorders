<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scheduled jobs via Action Scheduler.
 */
class WCPR_Cron {

	/**
	 * Returns true when Action Scheduler scheduling helpers are available.
	 */
	public static function is_action_scheduler_available(): bool {
		return function_exists( 'as_has_scheduled_action' )
			&& function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_schedule_recurring_action' );
	}

	private static function is_action_unscheduler_available(): bool {
		return function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Schedules a single action once if it is not already queued.
	 */
	public static function schedule_single_action_if_missing( string $hook, array $args = [] ): bool {
		if ( ! self::is_action_scheduler_available() ) {
			WCPR_Logger::warning( sprintf( 'Action Scheduler unavailable; could not schedule `%s`.', $hook ) );
			return false;
		}

		if ( as_has_scheduled_action( $hook, $args, WCPR_AS_GROUP ) ) {
			return true;
		}

		return (bool) as_schedule_single_action( time(), $hook, $args, WCPR_AS_GROUP );
	}

	/**
	 * Unschedules all matching single actions for a hook and args.
	 *
	 * @return int Number of actions removed.
	 */
	public static function unschedule_single_action( string $hook, array $args = [] ): int {
		if ( ! self::is_action_scheduler_available() || ! self::is_action_unscheduler_available() ) {
			return 0;
		}

		return (int) as_unschedule_all_actions( $hook, $args, WCPR_AS_GROUP );
	}

	/**
	 * Cancels all scheduled campaign charge jobs for a product.
	 *
	 * @return int Number of actions removed.
	 */
	public static function cancel_scheduled_campaign_charge( int $product_id ): int {
		return self::unschedule_single_action(
			'wcpr_as_charge_campaign',
			[ 'product_id' => $product_id ]
		);
	}

	/**
	 * Cancels all scheduled single-order charge jobs for a preorder order.
	 *
	 * @return int Number of actions removed.
	 */
	public static function cancel_scheduled_order_charge( int $order_id ): int {
		return self::unschedule_single_action(
			'wcpr_charge_single_order',
			[ 'order_id' => $order_id ]
		);
	}

	public static function init(): void {
		// Register Action Scheduler callbacks.
		add_action( 'wcpr_check_campaign_deadlines', [ __CLASS__, 'check_campaign_deadlines' ] );
		add_action( 'wcpr_as_charge_campaign', [ __CLASS__, 'as_charge_campaign' ] );
		add_action( 'wcpr_charge_single_order', [ __CLASS__, 'as_charge_single_order' ] );
		add_action( 'wcpr_retry_failed_charges', [ __CLASS__, 'retry_failed_charges' ] );
		add_action( 'wcpr_send_deadline_reminders', [ __CLASS__, 'send_deadline_reminders' ] );

		// Schedule the recurring deadline check when the plugin loads (idempotent).
		add_action( 'init', [ __CLASS__, 'schedule_recurring_jobs' ] );

		// Goal check runs synchronously in WCPR_Campaign_Manager::on_order_reserved;
		// no background scheduling needed here.

		// Auto-charge when goal is reached (if configured).
		add_action( 'wcpr_campaign_goal_reached', [ __CLASS__, 'maybe_schedule_auto_charge' ] );
	}

	// -------------------------------------------------------------------------
	// Scheduling
	// -------------------------------------------------------------------------

	public static function schedule_recurring_jobs(): void {
		if ( ! self::is_action_scheduler_available() ) {
			return;
		}

		// Rate-limit to once per hour so these AS DB queries don't fire on every page load.
		if ( get_transient( 'wcpr_jobs_scheduled_check' ) ) {
			return;
		}
		set_transient( 'wcpr_jobs_scheduled_check', true, HOUR_IN_SECONDS );

		if ( ! as_has_scheduled_action( 'wcpr_check_campaign_deadlines', [], WCPR_AS_GROUP ) ) {
			as_schedule_recurring_action(
				time(),
				HOUR_IN_SECONDS,
				'wcpr_check_campaign_deadlines',
				[],
				WCPR_AS_GROUP
			);
		}

		if ( ! as_has_scheduled_action( 'wcpr_retry_failed_charges', [], WCPR_AS_GROUP ) ) {
			as_schedule_recurring_action(
				time(),
				6 * HOUR_IN_SECONDS,
				'wcpr_retry_failed_charges',
				[],
				WCPR_AS_GROUP
			);
		}

		if ( ! as_has_scheduled_action( 'wcpr_send_deadline_reminders', [], WCPR_AS_GROUP ) ) {
			as_schedule_recurring_action(
				time(),
				DAY_IN_SECONDS,
				'wcpr_send_deadline_reminders',
				[],
				WCPR_AS_GROUP
			);
		}
	}

	public static function maybe_schedule_auto_charge( int $product_id ): void {
		$trigger = get_post_meta( $product_id, '_wcpr_charge_trigger', true );
		if ( 'auto' !== $trigger ) {
			return;
		}

		if ( self::schedule_single_action_if_missing( 'wcpr_as_charge_campaign', [ 'product_id' => $product_id ] ) ) {
			WCPR_Logger::info( sprintf( 'Auto-charge job scheduled for product #%d.', $product_id ) );
		}
	}

	// -------------------------------------------------------------------------
	// Action Scheduler callbacks
	// -------------------------------------------------------------------------

	public static function check_campaign_deadlines(): void {
		WCPR_Campaign_Manager::process_expired_campaigns();
	}

	public static function as_charge_campaign( int $product_id ): void {
		// Make sure every backer has had the "goal reached" email before charging.
		if ( class_exists( 'WCPR_Emails' ) && ! WCPR_Emails::send_pending_goal_reached( $product_id ) ) {
			// Emails still being sent (or a crashed send's lock): charge a bit later.
			as_schedule_single_action( time() + 120, 'wcpr_as_charge_campaign', [ 'product_id' => $product_id ], WCPR_AS_GROUP );
			WCPR_Logger::info( sprintf( 'Campaign #%d: goal-reached emails still sending; charge postponed 2 minutes.', $product_id ) );
			return;
		}
		WCPR_Payment_Manager::charge_campaign( $product_id );
	}

	public static function as_charge_single_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$success = WCPR_Payment_Manager::charge_order( $order );
		if ( $success ) {
			$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
			if ( $product_id ) {
				WCPR_Payment_Manager::maybe_mark_campaign_funded_if_complete( $product_id );
			}
		} else {
			do_action( 'wcpr_send_payment_failed_email', $order );
		}
	}

	public static function retry_failed_charges(): void {
		WCPR_Payment_Manager::process_retry_queue();
	}

	public static function send_deadline_reminders(): void {
		$now = time();

		// Find active campaigns with reminders enabled and a deadline set.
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
					'value' => WCPR_Campaign_Manager::STATE_ACTIVE,
				],
				[
					'key'   => '_wcpr_reminder_enabled',
					'value' => 'yes',
				],
				[
					'key'     => '_wcpr_campaign_end',
					'value'   => $now,
					'compare' => '>',
					'type'    => 'NUMERIC',
				],
			],
		] );

		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( ! isset( $emails['WCPR_Email_Deadline_Reminder'] ) ) {
			return;
		}
		$email_obj = $emails['WCPR_Email_Deadline_Reminder'];

		foreach ( $products as $product_id ) {
			$product_id    = (int) $product_id;
			$deadline      = WCPR_Campaign_Manager::get_deadline( $product_id );
			$days_left     = self::days_until_deadline( $deadline, $now );
			if ( $days_left <= 0 ) {
				continue;
			}
			$reminder_days = get_post_meta( $product_id, '_wcpr_reminder_days', true );
			if ( ! is_array( $reminder_days ) ) {
				$reminder_days = (array) $reminder_days;
			}
			if ( empty( $reminder_days ) ) {
				$reminder_days = [ 7, 3, 1 ];
			}
			$reminder_days = array_values( array_unique( array_map( 'intval', $reminder_days ) ) );

			if ( ! in_array( $days_left, $reminder_days, true ) ) {
				continue;
			}

			$orders    = WCPR_Campaign_Manager::get_reserved_orders( $product_id );
			$sent_count = 0;

			foreach ( $orders as $order ) {
				// Deduplicate: skip if we already sent a reminder for this day on this order.
				$sent_key = '_wcpr_reminder_sent_' . $days_left . 'd';
				if ( 'yes' === $order->get_meta( $sent_key ) ) {
					continue;
				}

				$email_obj->trigger( $order->get_id(), $days_left );
				$sent_count++;

				$order->update_meta_data( $sent_key, 'yes' );
				$order->save();
			}

			if ( $sent_count > 0 ) {
				WCPR_Logger::info( sprintf(
					'Sent %d deadline reminder(s) for product #%d (%d days remaining).',
					$sent_count,
					$product_id,
					$days_left
				) );
			}
		}
	}

	/**
	 * Returns full days remaining until a deadline, bucketed by local calendar day.
	 *
	 * If the deadline and "now" are on the same local date, this returns 0.
	 * If deadline is tomorrow in local time, returns 1, etc.
	 */
	private static function days_until_deadline( int $deadline_ts, int $now_ts ): int {
		if ( $deadline_ts <= 0 || $now_ts <= 0 ) {
			return 0;
		}

		$tz         = wp_timezone();
		$deadline   = ( new DateTimeImmutable( '@' . $deadline_ts, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
		$current    = ( new DateTimeImmutable( '@' . $now_ts, new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
		$deadline_d = $deadline->setTime( 0, 0, 0 );
		$today_d    = $current->setTime( 0, 0, 0 );

		if ( $deadline_d->getTimestamp() <= $today_d->getTimestamp() ) {
			return 0;
		}

		return (int) $today_d->diff( $deadline_d )->days;
	}
}
