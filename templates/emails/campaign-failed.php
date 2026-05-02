<?php
/**
 * Email: Campaign Failed / Cancelled (HTML)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

do_action( 'woocommerce_email_header', $email_heading, $email );

$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$deposit_paid = (float) $order->get_meta( '_wcpr_deposit_paid' );
$deposit_refunded = 'yes' === $order->get_meta( '_wcpr_deposit_refunded' );
?>

<p>
	<?php
	printf(
		/* translators: customer first name */
		esc_html__( 'Hi %s,', 'woo-conditional-preorders' ),
		esc_html( $order->get_billing_first_name() )
	);
	?>
</p>

<p>
	<?php
	printf(
		/* translators: campaign name */
		esc_html__( 'Unfortunately, the "%s" preorder campaign did not reach its goal before the deadline.', 'woo-conditional-preorders' ),
		esc_html( WCPR_Campaign_Manager::get_campaign_name( $product_id ) )
	);
	?>
</p>

<p>
	<?php
	if ( $deposit_paid > 0 && $deposit_refunded ) {
		printf(
			/* translators: %s: formatted deposit amount */
			esc_html__( 'Your reservation has been cancelled and your deposit of %s has been refunded. No action is required on your part.', 'woo-conditional-preorders' ),
			wp_kses_post( wc_price( $deposit_paid ) )
		);
	} elseif ( $deposit_paid > 0 ) {
		printf(
			/* translators: %s: formatted deposit amount */
			esc_html__( 'Your reservation has been cancelled. We attempted to refund your deposit of %s; please contact the store if you do not see the refund.', 'woo-conditional-preorders' ),
			wp_kses_post( wc_price( $deposit_paid ) )
		);
	} else {
		esc_html_e( 'Your reservation has been cancelled and your payment method has not been charged. No action is required on your part.', 'woo-conditional-preorders' );
	}
	?>
</p>

<p>
	<strong><?php esc_html_e( 'Order:', 'woo-conditional-preorders' ); ?></strong>
	#<?php echo esc_html( $order->get_order_number() ); ?>
</p>

<p>
	<?php esc_html_e( 'We appreciate your interest and hope to offer this product again in the future.', 'woo-conditional-preorders' ); ?>
</p>

<?php do_action( 'woocommerce_email_footer', $email ); ?>
