<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Email_Goal_Progress extends WC_Email {

	public function __construct() {
		$this->id             = 'wcpr_goal_progress';
		$this->title          = __( 'Conditional Preorder — Almost There', 'woo-conditional-preorders' );
		$this->description    = __( "Sent to customers with active reservations when the campaign reaches one of its 'almost-there' percentages.", 'woo-conditional-preorders' );
		$this->heading        = __( 'Almost there!', 'woo-conditional-preorders' );
		$this->subject        = __( '{campaign_name} is almost at its goal', 'woo-conditional-preorders' );
		$this->template_html  = 'emails/goal-progress.php';
		$this->template_plain = 'emails/plain/goal-progress.php';
		$this->template_base  = WCPR_PLUGIN_DIR . 'templates/';
		$this->customer_email = true;

		$this->placeholders = [
			'{order_number}'  => '',
			'{campaign_name}' => '',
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
		$product_id   = (int) $order->get_meta( '_wcpr_campaign_product_id' );

		$this->placeholders['{order_number}']  = $order->get_order_number();
		$this->placeholders['{campaign_name}'] = WCPR_Campaign_Manager::get_campaign_name( $product_id );

		$this->recipient = $order->get_billing_email();

		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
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
