<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Email_Reservation_Confirmed extends WC_Email {

	public function __construct() {
		$this->id             = 'wcpr_reservation_confirmed';
		$this->title          = __( 'Conditional Preorder — Reservation Confirmed', 'woo-conditional-preorders' );
		$this->description    = __( 'Sent to the customer when their conditional preorder reservation is confirmed and payment method is saved.', 'woo-conditional-preorders' );
		$this->heading        = __( 'Your Preorder Reservation is Confirmed', 'woo-conditional-preorders' );
		$this->subject        = __( 'Your preorder reservation for {order_number}', 'woo-conditional-preorders' );
		$this->template_html  = 'emails/reservation-confirmed.php';
		$this->template_plain = 'emails/plain/reservation-confirmed.php';
		$this->template_base  = WCPR_PLUGIN_DIR . 'templates/';
		$this->customer_email = true;

		$this->placeholders = [
			'{order_number}'    => '',
			'{order_date}'      => '',
			'{campaign_name}'   => '',
			'{goal}'            => '',
			'{deadline}'        => '',
		];

		parent::__construct();
	}

	public function trigger( $order_id ): void {
		$this->setup_locale();

		$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
		if ( ! $order ) {
			$this->restore_locale();
			return;
		}

		$this->object = $order;

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );

		$this->placeholders['{order_number}']  = $order->get_order_number();
		$this->placeholders['{order_date}']    = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{campaign_name}'] = WCPR_Campaign_Manager::get_campaign_name( $product_id );

		$goal_type = WCPR_Campaign_Manager::get_goal_type( $product_id );
		if ( 'revenue' === $goal_type ) {
			$this->placeholders['{goal}'] = strip_tags( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
		} elseif ( 'both' === $goal_type ) {
			$this->placeholders['{goal}'] = number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) )
				. ' ' . WCPR_Campaign_Manager::get_goal_unit_label( $product_id )
				. ' & ' . strip_tags( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
		} else {
			$this->placeholders['{goal}'] = number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) )
				. ' ' . WCPR_Campaign_Manager::get_goal_unit_label( $product_id );
		}

		$deadline                          = WCPR_Campaign_Manager::get_deadline( $product_id );
		$this->placeholders['{deadline}']  = $deadline ? wp_date( get_option( 'date_format' ), $deadline ) : '';

		$this->recipient = $order->get_billing_email();

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send(
				$this->get_recipient(),
				$this->get_subject(),
				$this->get_content(),
				$this->get_headers(),
				$this->get_attachments()
			);
		}

		$this->restore_locale();
	}

	public function get_content_html(): string {
		return wc_get_template_html(
			$this->template_html,
			[
				'order'         => $this->object,
				'email_heading' => $this->get_heading(),
				'sent_to_admin' => false,
				'plain_text'    => false,
				'email'         => $this,
			],
			'woo-conditional-preorders/',
			$this->template_base
		);
	}

	public function get_content_plain(): string {
		return wc_get_template_html(
			$this->template_plain,
			[
				'order'         => $this->object,
				'email_heading' => $this->get_heading(),
				'sent_to_admin' => false,
				'plain_text'    => true,
				'email'         => $this,
			],
			'woo-conditional-preorders/',
			$this->template_base
		);
	}
}
