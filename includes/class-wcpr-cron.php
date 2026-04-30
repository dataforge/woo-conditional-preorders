<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scheduled jobs via Action Scheduler.
 */
class WCPR_Cron {

	public static function init(): void {
		// Register Action Scheduler callbacks.
		add_action( 'wcpr_check_campaign_deadlines', [ __CLASS__, 'check_campaign_deadlines' ] );
		add_action( 'wcpr_as_charge_campaign', [ __CLASS__, 'as_charge_campaign' ] );

		// Schedule the recurring deadline check when the plugin loads (idempotent).
		add_action( 'init', [ __CLASS__, 'schedule_recurring_jobs' ] );

		// Trigger goal check immediately on new reservation.
		add_action( 'wcpr_order_reserved', [ __CLASS__, 'schedule_goal_check_on_reservation' ], 20, 2 );

		// Auto-charge when goal is reached (if configured).
		add_action( 'wcpr_campaign_goal_reached', [ __CLASS__, 'maybe_schedule_auto_charge' ] );
	}

	// -------------------------------------------------------------------------
	// Scheduling
	// -------------------------------------------------------------------------

	public static function schedule_recurring_jobs(): void {
		if ( ! as_has_scheduled_action( 'wcpr_check_campaign_deadlines', [], WCPR_AS_GROUP ) ) {
			as_schedule_recurring_action(
				time(),
				HOUR_IN_SECONDS,
				'wcpr_check_campaign_deadlines',
				[],
				WCPR_AS_GROUP
			);
		}
	}

	/**
	 * After a reservation, immediately re-evaluate goal progress.
	 * We use Action Scheduler so the checkout response isn't slowed.
	 */
	public static function schedule_goal_check_on_reservation( int $order_id, int $product_id ): void {
		// The goal check already ran synchronously in WCPR_Campaign_Manager::on_order_reserved.
		// This is a safety net to re-check in the background.
		if ( ! as_has_scheduled_action( 'wcpr_check_campaign_deadlines', [], WCPR_AS_GROUP ) ) {
			as_schedule_single_action( time() + 5, 'wcpr_check_campaign_deadlines', [], WCPR_AS_GROUP );
		}
	}

	public static function maybe_schedule_auto_charge( int $product_id ): void {
		$trigger = get_post_meta( $product_id, '_wcpr_charge_trigger', true );
		if ( 'auto' !== $trigger ) {
			return;
		}

		if ( ! as_has_scheduled_action( 'wcpr_as_charge_campaign', [ 'product_id' => $product_id ], WCPR_AS_GROUP ) ) {
			as_schedule_single_action(
				time(),
				'wcpr_as_charge_campaign',
				[ 'product_id' => $product_id ],
				WCPR_AS_GROUP
			);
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
		WCPR_Payment_Manager::charge_campaign( $product_id );
	}
}
