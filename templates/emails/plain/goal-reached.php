<?php
/**
 * Email: Campaign reached its goal (plain text)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );

echo wp_strip_all_tags( $email_heading ) . "\n\n";

/* translators: customer first name */
printf( __( 'Hi %s,', 'woo-conditional-preorders' ) . "\n\n", $order->get_billing_first_name() );

/* translators: %s: campaign name */
printf( __( 'Great news: %s reached its goal! Thank you for helping make it happen.', 'woo-conditional-preorders' ) . "\n\n", WCPR_Campaign_Manager::get_campaign_name( $product_id ) );

echo WCPR_Emails::goal_reached_charge_sentence( $order ) . "\n\n";

/** This action is documented in templates/emails/goal-reached.php */
do_action( 'wcpr_email_goal_reached_after_details', $order, $product_id, true );

/* translators: %s: order URL */
printf( __( 'View your order: %s', 'woo-conditional-preorders' ) . "\n\n", esc_url( $order->get_view_order_url() ) );

echo wp_strip_all_tags( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
