<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WCPR_Email_Deadline_Reminder extends WC_Email {

	public function __construct() {
		$this->id             = 'wcpr_deadline_reminder';
		$this->title          = __( 'Conditional Preorder — Deadline Reminder', 'woo-conditional-preorders' );
		$this->description    = __( 'Sent to customers with active reservations before the campaign deadline.', 'woo-conditional-preorders' );
		$this->heading        = __( 'Reminder: Your Preorder Campaign Ends Soon', 'woo-conditional-preorders' );
		$this->subject        = __( 'Reminder: {campaign_name} preorder deadline is {deadline}', 'woo-conditional-preorders' );
		$this->template_html  = 'emails/deadline-reminder.php';
		$this->template_plain = 'emails/plain/deadline-reminder.php';
		$this->template_base  = WCPR_PLUGIN_DIR . 'templates/';
		$this->customer_email = true;

		$this->placeholders = [
			'{order_number}'    => '',
			'{campaign_name}'   => '',
			'{deadline}'        => '',
			'{days_remaining}'  => '',
			'{progress}'        => '',
			'{goal}'            => '',
		];

		parent::__construct();
	}

	/**
	 * @param int $order_id
	 * @param int $days_remaining Days until deadline.
	 */
	public function trigger( $order_id, int $days_remaining = 0 ): void {
		$this->setup_locale();

		$order = $order_id instanceof WC_Order ? $order_id : wc_get_order( $order_id );
		if ( ! $order ) {
			$this->restore_locale();
			return;
		}

		$this->object = $order;

		$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
		$deadline   = WCPR_Campaign_Manager::get_deadline( $product_id );
		$progress   = WCPR_Campaign_Manager::get_progress( $product_id );
		$goal_type  = WCPR_Campaign_Manager::get_goal_type( $product_id );

		if ( 'revenue' === $goal_type ) {
			$goal_text     = wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) );
			$progress_text = wc_price( $progress['revenue'] );
		} elseif ( 'both' === $goal_type ) {
			$goal_qty = WCPR_Campaign_Manager::get_goal_quantity( $product_id );
			$goal_rev = WCPR_Campaign_Manager::get_goal_revenue( $product_id );

			$goal_text = sprintf(
				/* translators: %1$s: quantity goal, %2$s: revenue goal, %3$s: goal unit label */
				__( '%1$s %3$s and %2$s', 'woo-conditional-preorders' ),
				number_format_i18n( $goal_qty ),
				wc_price( $goal_rev ),
				WCPR_Campaign_Manager::get_goal_unit_label( $product_id )
			);

			$progress_text = sprintf(
				/* translators: 1: current quantity, 2: quantity goal, 3: current revenue, 4: revenue goal, 5: goal unit label */
				__( '%1$s / %2$s %5$s and %3$s / %4$s', 'woo-conditional-preorders' ),
				number_format_i18n( $progress['quantity'] ),
				number_format_i18n( $goal_qty ),
				wc_price( $progress['revenue'] ),
				wc_price( $goal_rev ),
				WCPR_Campaign_Manager::get_goal_unit_label( $product_id )
			);
		} else {
			$goal_text     = number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) . ' ' . WCPR_Campaign_Manager::get_goal_unit_label( $product_id );
			$progress_text = number_format_i18n( $progress['quantity'] );
		}

		$this->placeholders['{order_number}']   = $order->get_order_number();
		$this->placeholders['{campaign_name}']  = WCPR_Campaign_Manager::get_campaign_name( $product_id );
		$this->placeholders['{deadline}']       = $deadline ? wp_date( get_option( 'date_format' ), $deadline ) : '';
		$this->placeholders['{days_remaining}'] = $days_remaining;
		$this->placeholders['{progress}']       = $progress_text;
		$this->placeholders['{goal}']           = $goal_text;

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
