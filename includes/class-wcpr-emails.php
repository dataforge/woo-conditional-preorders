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
	}

	public static function register_email_classes( array $emails ): array {
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-reservation-confirmed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-campaign-failed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-payment-failed.php';
		require_once WCPR_PLUGIN_DIR . 'includes/emails/class-wcpr-email-deadline-reminder.php';

		$emails['WCPR_Email_Reservation_Confirmed'] = new WCPR_Email_Reservation_Confirmed();
		$emails['WCPR_Email_Campaign_Failed']        = new WCPR_Email_Campaign_Failed();
		$emails['WCPR_Email_Payment_Failed']         = new WCPR_Email_Payment_Failed();
		$emails['WCPR_Email_Deadline_Reminder']      = new WCPR_Email_Deadline_Reminder();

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
