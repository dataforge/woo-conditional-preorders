<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Email_Payment_Failed extends WC_Email {

	public function __construct() {
		$this->id             = 'wcpr_payment_failed';
		$this->title          = __( 'Conditional Preorder — Payment Failed', 'woo-conditional-preorders' );
		$this->description    = __( 'Sent to the customer when their saved payment method could not be charged after the campaign goal was met.', 'woo-conditional-preorders' );
		$this->heading        = __( 'Action Required: Your Preorder Payment Failed', 'woo-conditional-preorders' );
		$this->subject        = __( 'Action required: payment failed for your preorder {order_number}', 'woo-conditional-preorders' );
		$this->template_html  = 'emails/payment-failed.php';
		$this->template_plain = 'emails/plain/payment-failed.php';
		$this->template_base  = WCPR_PLUGIN_DIR . 'templates/';
		$this->customer_email = true;

		$this->placeholders = [
			'{order_number}'  => '',
			'{order_date}'    => '',
			'{campaign_name}' => '',
			'{payment_url}'   => '',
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
		$this->placeholders['{payment_url}']   = WCPR_Payment_Update::get_url( $order );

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
		$payment_url = $this->object ? WCPR_Payment_Update::get_url( $this->object ) : '';
		return wc_get_template_html(
			$this->template_html,
			[
				'order'         => $this->object,
				'email_heading' => $this->get_heading(),
				'payment_url'   => $payment_url,
				'sent_to_admin' => false,
				'plain_text'    => false,
				'email'         => $this,
			],
			'woo-conditional-preorders/',
			$this->template_base
		);
	}

	public function get_content_plain(): string {
		$payment_url = $this->object ? WCPR_Payment_Update::get_url( $this->object ) : '';
		return wc_get_template_html(
			$this->template_plain,
			[
				'order'         => $this->object,
				'email_heading' => $this->get_heading(),
				'payment_url'   => $payment_url,
				'sent_to_admin' => false,
				'plain_text'    => true,
				'email'         => $this,
			],
			'woo-conditional-preorders/',
			$this->template_base
		);
	}
}
