<?php
/**
 * Email: Reservation Confirmed (plain text)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$deadline   = WCPR_Campaign_Manager::get_deadline( $product_id );

echo esc_html( $email_heading ) . "\n\n";

printf(
	/* translators: customer first name */
	esc_html__( 'Hi %s,', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_billing_first_name()
);

echo esc_html__( 'Your conditional preorder reservation has been confirmed. Your payment method has been verified and saved, but you will not be charged today.', 'woo-conditional-preorders' ) . "\n\n";

printf(
	esc_html__( 'Campaign: %s', 'woo-conditional-preorders' ) . "\n",
	WCPR_Campaign_Manager::get_campaign_name( $product_id )
);

printf(
	esc_html__( 'Goal: %s reservations', 'woo-conditional-preorders' ) . "\n",
	number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) )
);

if ( $deadline ) {
	printf(
		esc_html__( 'Deadline: %s', 'woo-conditional-preorders' ) . "\n",
		date_i18n( get_option( 'date_format' ), $deadline )
	);
}

printf(
	esc_html__( 'Order: #%s', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_order_number()
);

echo esc_html__( 'If the campaign reaches its goal, you will be charged the full amount. If not, your reservation will be cancelled at no charge.', 'woo-conditional-preorders' ) . "\n\n";

printf(
	esc_html__( 'View your reservation: %s', 'woo-conditional-preorders' ) . "\n",
	$order->get_view_order_url()
);

echo "\n\n" . esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
