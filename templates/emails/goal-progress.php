<?php
/**
 * Email: Campaign almost at its goal (HTML)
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
		/* translators: 1: campaign name, 2: progress, e.g. "14 of 15 Blu-rays (93%)" */
		esc_html__( 'Good news: %1$s is almost at its goal, with %2$s so far.', 'woo-conditional-preorders' ),
		'<strong>' . esc_html( $campaign_name ) . '</strong>',
		esc_html( WCPR_Emails::progress_text( $product_id ) )
	);
	?>
</p>

<p>
	<?php
	echo esc_html( WCPR_Emails::progress_charge_sentence( $order ) );
	?>
</p>

<?php
/**
 * Fires after the main text of the "almost there" email.
 *
 * @param WC_Order $order
 * @param int      $product_id
 * @param bool     $plain_text
 */
do_action( 'wcpr_email_goal_progress_after_details', $order, $product_id, false );

$wcpr_share_url = 'publish' === get_post_status( $product_id ) ? get_permalink( $product_id ) : '';
if ( $wcpr_share_url ) :
	?>
<p>
	<?php
	printf(
		/* translators: %s: product page link */
		esc_html__( 'Know someone who would want one? Sharing the campaign helps it get over the line: %s', 'woo-conditional-preorders' ),
		'<a href="' . esc_url( $wcpr_share_url ) . '">' . esc_html( $wcpr_share_url ) . '</a>'
	);
	?>
</p>
<?php endif; ?>

<p>
	<a href="<?php echo esc_url( $order->get_view_order_url() ); ?>" style="background:#7f54b3;color:#fff;padding:10px 20px;text-decoration:none;border-radius:3px;"><?php esc_html_e( 'View Your Reservation', 'woo-conditional-preorders' ); ?></a>
</p>

<?php
do_action( 'woocommerce_email_footer', $email );
