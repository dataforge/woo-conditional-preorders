<?php
/**
 * Email: Payment Failed (plain text)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $payment_url
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );

echo esc_html( $email_heading ) . "\n\n";

printf(
	esc_html__( 'Hi %s,', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_billing_first_name()
);

printf(
	esc_html__( 'The "%s" preorder campaign reached its goal, but we were unable to process your payment.', 'woo-conditional-preorders' ) . "\n\n",
	WCPR_Campaign_Manager::get_campaign_name( $product_id )
);

echo esc_html__( 'Please update your payment method to keep your reservation:', 'woo-conditional-preorders' ) . "\n";

echo esc_url( $payment_url ) . "\n\n";

printf(
	esc_html__( 'Order: #%s', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_order_number()
);

echo "\n\n" . esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
