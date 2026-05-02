<?php
/**
 * Email: Payment Failed (HTML)
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $payment_url
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

do_action( 'woocommerce_email_header', $email_heading, $email );

$product_id = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$campaign_state = $product_id ? WCPR_Campaign_Manager::get_campaign_state( $product_id ) : '';
$reserved_total = (float) ( $order->get_meta( '_wcpr_reserved_total' ) ?: $order->get_total() );
$deposit_paid   = (float) $order->get_meta( '_wcpr_deposit_paid' );
$balance_due    = max( 0.0, $reserved_total - $deposit_paid );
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
	<?php if ( WCPR_Campaign_Manager::STATE_ACTIVE === $campaign_state ) : ?>
		<?php
		printf(
			/* translators: campaign name */
			esc_html__( 'We could not verify and save your payment method for the "%s" preorder reservation.', 'woo-conditional-preorders' ),
			esc_html( WCPR_Campaign_Manager::get_campaign_name( $product_id ) )
		);
		?>
	<?php else : ?>
		<?php
		printf(
			/* translators: campaign name */
			esc_html__( 'The "%s" preorder campaign reached its goal — but unfortunately we were unable to process your payment.', 'woo-conditional-preorders' ),
			esc_html( WCPR_Campaign_Manager::get_campaign_name( $product_id ) )
		);
		?>
	<?php endif; ?>
</p>

<p>
	<strong><?php esc_html_e( 'Order:', 'woo-conditional-preorders' ); ?></strong>
	#<?php echo esc_html( $order->get_order_number() ); ?>
	&nbsp;&nbsp;
	<strong><?php esc_html_e( 'Amount:', 'woo-conditional-preorders' ); ?></strong>
	<?php echo wp_kses_post( wc_price( $balance_due > 0 ? $balance_due : $reserved_total ) ); ?>
</p>

<p>
	<?php esc_html_e( 'To keep your reservation, please update your payment method using the link below. If you do not update your payment method, your reservation may be cancelled.', 'woo-conditional-preorders' ); ?>
</p>

<p>
	<a href="<?php echo esc_url( $payment_url ); ?>" style="background:#e2401c;color:#fff;padding:10px 20px;text-decoration:none;border-radius:3px;">
		<?php esc_html_e( 'Update Payment Method', 'woo-conditional-preorders' ); ?>
	</a>
</p>

<?php do_action( 'woocommerce_email_footer', $email ); ?>
