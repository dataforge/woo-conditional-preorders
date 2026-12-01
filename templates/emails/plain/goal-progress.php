<?php
/**
 * Email: Campaign almost at its goal (plain text)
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

printf(
	/* translators: 1: campaign name, 2: progress */
	__( 'Good news: %1$s is almost at its goal, with %2$s so far.', 'woo-conditional-preorders' ) . "\n\n",
	WCPR_Campaign_Manager::get_campaign_name( $product_id ),
	WCPR_Emails::progress_text( $product_id )
);

echo WCPR_Emails::progress_charge_sentence( $order ) . "\n\n";

/** This action is documented in templates/emails/goal-progress.php */
do_action( 'wcpr_email_goal_progress_after_details', $order, $product_id, true );

$wcpr_share_url = 'publish' === get_post_status( $product_id ) ? get_permalink( $product_id ) : '';
if ( $wcpr_share_url ) {
	/* translators: %s: product page URL */
	printf( __( 'Know someone who would want one? Sharing the campaign helps it get over the line: %s', 'woo-conditional-preorders' ) . "\n\n", esc_url( $wcpr_share_url ) );
}

/* translators: %s: order URL */
printf( __( 'View your reservation: %s', 'woo-conditional-preorders' ) . "\n\n", esc_url( $order->get_view_order_url() ) );

echo wp_strip_all_tags( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
