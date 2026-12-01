<?php
/**
 * Email: Campaign reached its goal (HTML) — sent just before the charge.
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var WC_Email $email
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

do_action( 'woocommerce_email_header', $email_heading, $email );

$product_id    = (int) $order->get_meta( '_wcpr_campaign_product_id' );
$campaign_name = WCPR_Campaign_Manager::get_campaign_name( $product_id );
?>

<p><?php printf( /* translators: customer first name */ esc_html__( 'Hi %s,', 'woo-conditional-preorders' ), esc_html( $order->get_billing_first_name() ) ); ?></p>

<p>
	<?php
	printf(
		/* translators: %s: campaign name */
		esc_html__( 'Great news: %s reached its goal! Thank you for helping make it happen.', 'woo-conditional-preorders' ),
		'<strong>' . esc_html( $campaign_name ) . '</strong>'
	);
	?>
</p>

<p><?php echo esc_html( WCPR_Emails::goal_reached_charge_sentence( $order ) ); ?></p>

<?php
/**
 * Fires after the main text of the "goal reached" email.
 *
 * @param WC_Order $order
 * @param int      $product_id
 * @param bool     $plain_text
 */
do_action( 'wcpr_email_goal_reached_after_details', $order, $product_id, false );
?>

<p>
	<a href="<?php echo esc_url( $order->get_view_order_url() ); ?>" style="background:#7f54b3;color:#fff;padding:10px 20px;text-decoration:none;border-radius:3px;"><?php esc_html_e( 'View Your Order', 'woo-conditional-preorders' ); ?></a>
</p>

<?php
do_action( 'woocommerce_email_footer', $email );
