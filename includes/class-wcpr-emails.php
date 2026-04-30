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
		add_action( 'wcpr_send_payment_failed_email', [ __CLASS__, 'trigger_payment_failed' ], 10, 1 );
	}

	public static function register_email_classes( array $emails ): array {
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-reservation-confirmed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-campaign-failed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-payment-failed.php';

		$emails['WCPR_Email_Reservation_Confirmed'] = new WCPR_Email_Reservation_Confirmed();
		$emails['WCPR_Email_Campaign_Failed']        = new WCPR_Email_Campaign_Failed();
		$emails['WCPR_Email_Payment_Failed']         = new WCPR_Email_Payment_Failed();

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
		// Re-use the campaign-failed email for admin cancellations.
		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( isset( $emails['WCPR_Email_Campaign_Failed'] ) ) {
			$emails['WCPR_Email_Campaign_Failed']->trigger( $order->get_id() );
		}
	}

	public static function trigger_payment_failed( WC_Order $order ): void {
		$mailer = WC()->mailer();
		$emails = $mailer->get_emails();
		if ( isset( $emails['WCPR_Email_Payment_Failed'] ) ) {
			$emails['WCPR_Email_Payment_Failed']->trigger( $order->get_id() );
		}
	}
}
