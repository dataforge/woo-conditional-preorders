<?php
/**
 * Email: Campaign Failed (plain text)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$deposit_paid = (float) $order->get_meta( '_wcpr_deposit_paid' );
$deposit_refunded = 'yes' === $order->get_meta( '_wcpr_deposit_refunded' );

echo esc_html( $email_heading ) . "\n\n";

printf(
	esc_html__( 'Hi %s,', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_billing_first_name()
);

printf(
	esc_html__( 'Unfortunately, the "%s" preorder campaign did not reach its goal before the deadline.', 'woo-conditional-preorders' ) . "\n\n",
	WCPR_Campaign_Manager::get_campaign_name( $product_id )
);

if ( $deposit_paid > 0 && $deposit_refunded ) {
	printf(
		/* translators: %s: formatted deposit amount */
		esc_html__( 'Your reservation has been cancelled and your deposit of %s has been refunded. No action is required.', 'woo-conditional-preorders' ) . "\n\n",
		strip_tags( wc_price( $deposit_paid ) )
	);
} elseif ( $deposit_paid > 0 ) {
	printf(
		/* translators: %s: formatted deposit amount */
		esc_html__( 'Your reservation has been cancelled. We attempted to refund your deposit of %s; please contact the store if you do not see the refund.', 'woo-conditional-preorders' ) . "\n\n",
		strip_tags( wc_price( $deposit_paid ) )
	);
} else {
	echo esc_html__( 'Your reservation has been cancelled and your payment method has not been charged. No action is required.', 'woo-conditional-preorders' ) . "\n\n";
}

printf(
	esc_html__( 'Order: #%s', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_order_number()
);

echo "\n\n" . esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
