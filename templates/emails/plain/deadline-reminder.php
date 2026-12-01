<?php
/**
 * Email: Deadline Reminder (plain text)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$product_id    = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$campaign_name = WCPR_Campaign_Manager::get_campaign_name( $product_id );
$deadline      = WCPR_Campaign_Manager::get_deadline( $product_id );
$progress      = WCPR_Campaign_Manager::get_progress( $product_id );
$goal_type     = WCPR_Campaign_Manager::get_goal_type( $product_id );
$pct           = WCPR_Campaign_Manager::get_progress_percent( $product_id );

echo esc_html( $email_heading ) . "\n\n";

printf(
	/* translators: customer first name */
	esc_html__( 'Hi %s,', 'woo-conditional-preorders' ) . "\n\n",
	esc_html( $order->get_billing_first_name() )
);

printf(
	esc_html__( 'This is a friendly reminder that the %s preorder campaign deadline is approaching.', 'woo-conditional-preorders' ) . "\n\n",
	esc_html( $campaign_name )
);

printf( esc_html__( 'Campaign: %s', 'woo-conditional-preorders' ) . "\n", esc_html( $campaign_name ) );

if ( $deadline ) {
	printf( esc_html__( 'Deadline: %s', 'woo-conditional-preorders' ) . "\n", esc_html( wp_date( get_option( 'date_format' ), $deadline ) ) );
}

if ( 'revenue' === $goal_type ) {
	printf(
		esc_html__( 'Progress: %1$s of %2$s (%3$s%%)', 'woo-conditional-preorders' ) . "\n",
		esc_html( strip_tags( wc_price( $progress['revenue'] ) ) ),
		esc_html( strip_tags( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) ) ),
		esc_html( number_format_i18n( $pct, 0 ) )
	);
} elseif ( 'both' === $goal_type ) {
	printf(
		esc_html__( 'Progress: %1$s of %2$s %6$s and %3$s of %4$s (%5$s%%)', 'woo-conditional-preorders' ) . "\n",
		esc_html( number_format_i18n( $progress['quantity'] ) ),
		esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) ),
		esc_html( strip_tags( wc_price( $progress['revenue'] ) ) ),
		esc_html( strip_tags( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) ) ),
		esc_html( number_format_i18n( $pct, 0 ) ),
		wp_strip_all_tags( WCPR_Campaign_Manager::get_goal_unit_label( $product_id ) )
	);
} else {
	printf(
		esc_html__( 'Progress: %1$s of %2$s %4$s (%3$s%%)', 'woo-conditional-preorders' ) . "\n",
		esc_html( number_format_i18n( $progress['quantity'] ) ),
		esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) ),
		esc_html( number_format_i18n( $pct, 0 ) ),
		wp_strip_all_tags( WCPR_Campaign_Manager::get_goal_unit_label( $product_id ) )
	);
}

printf( esc_html__( 'Your Order: #%s', 'woo-conditional-preorders' ) . "\n\n", esc_html( $order->get_order_number() ) );

/** This action is documented in templates/emails/deadline-reminder.php */
do_action( 'wcpr_email_deadline_reminder_after_details', $order, $product_id, true );

$wcpr_deposit = (float) $order->get_meta( '_wcpr_deposit_paid' ) > 0;
echo ( $wcpr_deposit
	? esc_html__( 'If the campaign reaches its goal before the deadline, the remaining balance will be charged to your saved payment method.', 'woo-conditional-preorders' )
	: esc_html__( 'If the campaign reaches its goal before the deadline, your saved payment method will be charged.', 'woo-conditional-preorders' ) )
	. ' ' . WCPR_Campaign_Manager::missed_goal_sentence( $product_id, $wcpr_deposit )
	. ' ' . esc_html__( 'No action is needed.', 'woo-conditional-preorders' ) . "\n\n";

$wcpr_share_url = 'publish' === get_post_status( $product_id ) ? get_permalink( $product_id ) : '';
if ( $wcpr_share_url ) {
	printf(
		/* translators: %s: product page URL */
		esc_html__( 'Know someone who would want one? Sharing the campaign helps it reach its goal: %s', 'woo-conditional-preorders' ) . "\n\n",
		esc_url( $wcpr_share_url )
	);
}

printf( esc_html__( 'View your reservation: %s', 'woo-conditional-preorders' ) . "\n", esc_url( $order->get_view_order_url() ) );

echo "\n\n" . esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
