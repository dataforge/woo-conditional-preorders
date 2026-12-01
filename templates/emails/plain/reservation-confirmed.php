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
$reserved_total = (float) ( $order->get_meta( '_wcpr_reserved_total' ) ?: $order->get_total() );
$deposit_paid   = (float) $order->get_meta( '_wcpr_deposit_paid' );
$balance_due    = max( 0.0, $reserved_total - $deposit_paid );

echo esc_html( $email_heading ) . "\n\n";

printf(
	/* translators: customer first name */
	esc_html__( 'Hi %s,', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_billing_first_name()
);

if ( $deposit_paid > 0 ) {
	printf(
		/* translators: 1: formatted deposit amount, 2: formatted balance amount */
		esc_html__( 'Your conditional preorder reservation has been confirmed. A deposit of %1$s was charged today and your payment method has been saved for the remaining balance of %2$s if the campaign succeeds.', 'woo-conditional-preorders' ) . "\n\n",
		strip_tags( wc_price( $deposit_paid ) ),
		strip_tags( wc_price( $balance_due ) )
	);
} else {
	echo esc_html__( 'Your conditional preorder reservation has been confirmed. Your payment method has been verified and saved, but you will not be charged today.', 'woo-conditional-preorders' ) . "\n\n";
}

/** This action is documented in templates/emails/reservation-confirmed.php */
do_action( 'wcpr_email_reservation_confirmed_after_intro', $order, $product_id, true );

$goal_type     = WCPR_Campaign_Manager::get_goal_type( $product_id );
$goal_quantity = WCPR_Campaign_Manager::get_goal_quantity( $product_id );
$goal_revenue  = WCPR_Campaign_Manager::get_goal_revenue( $product_id );

if ( 'revenue' === $goal_type ) {
	$goal_text = esc_html( strip_tags( wc_price( $goal_revenue ) ) );
} elseif ( 'both' === $goal_type ) {
	$goal_text = sprintf(
		/* translators: 1: quantity, 2: revenue, 3: goal unit label */
		esc_html__( '%1$s %3$s and %2$s', 'woo-conditional-preorders' ),
		number_format_i18n( $goal_quantity ),
		strip_tags( wc_price( $goal_revenue ) ),
		wp_strip_all_tags( WCPR_Campaign_Manager::get_goal_unit_label( $product_id ) )
	);
} else {
	$goal_text = number_format_i18n( $goal_quantity ) . ' ' . wp_strip_all_tags( WCPR_Campaign_Manager::get_goal_unit_label( $product_id ) );
}

printf(
	esc_html__( 'Campaign: %s', 'woo-conditional-preorders' ) . "\n",
	WCPR_Campaign_Manager::get_campaign_name( $product_id )
);

printf(
	esc_html__( 'Goal: %s', 'woo-conditional-preorders' ) . "\n",
	$goal_text
);

if ( $deadline ) {
	printf(
		esc_html__( 'Deadline: %s', 'woo-conditional-preorders' ) . "\n",
		wp_date( get_option( 'date_format' ), $deadline )
	);
}

printf(
	esc_html__( 'Order: #%s', 'woo-conditional-preorders' ) . "\n\n",
	$order->get_order_number()
);

printf(
	esc_html__( 'Reserved total: %s', 'woo-conditional-preorders' ) . "\n",
	strip_tags( wc_price( $reserved_total ) )
);

if ( $deposit_paid > 0 ) {
	printf(
		esc_html__( 'Deposit paid: %s', 'woo-conditional-preorders' ) . "\n",
		strip_tags( wc_price( $deposit_paid ) )
	);
	printf(
		esc_html__( 'Balance if funded: %s', 'woo-conditional-preorders' ) . "\n\n",
		strip_tags( wc_price( $balance_due ) )
	);
	echo esc_html__( 'When the campaign reaches its goal, you will be charged the remaining balance.', 'woo-conditional-preorders' ) . ' ' . WCPR_Campaign_Manager::missed_goal_sentence( $product_id, true ) . "\n\n";
} else {
	echo "\n" . esc_html__( 'When the campaign reaches its goal, you will be charged the full amount.', 'woo-conditional-preorders' ) . ' ' . WCPR_Campaign_Manager::missed_goal_sentence( $product_id, false ) . "\n\n";
}

printf(
	esc_html__( 'View your reservation: %s', 'woo-conditional-preorders' ) . "\n",
	$order->get_view_order_url()
);

echo "\n\n" . esc_html( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
