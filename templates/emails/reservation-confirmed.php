<?php
/**
 * Email: Reservation Confirmed (HTML)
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
$deadline   = WCPR_Campaign_Manager::get_deadline( $product_id );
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

<?php if ( $deposit_paid > 0 ) : ?>
	<p>
		<?php
		printf(
			/* translators: 1: formatted deposit amount, 2: formatted balance amount */
			esc_html__( 'Your conditional preorder reservation has been confirmed. A deposit of %1$s was charged today and your payment method has been saved for the remaining balance of %2$s if the campaign succeeds.', 'woo-conditional-preorders' ),
			wp_kses_post( wc_price( $deposit_paid ) ),
			wp_kses_post( wc_price( $balance_due ) )
		);
		?>
	</p>
<?php else : ?>
	<p>
		<?php esc_html_e( 'Your conditional preorder reservation has been confirmed. Your payment method has been verified and saved, but you will not be charged today.', 'woo-conditional-preorders' ); ?>
	</p>
<?php endif; ?>
<?php
/**
 * Fires after the reservation-confirmed email's intro.
 *
 * @param WC_Order $order
 * @param int      $product_id
 * @param bool     $plain_text
 */
do_action( 'wcpr_email_reservation_confirmed_after_intro', $order, $product_id, false );
?>

<h2><?php esc_html_e( 'Reservation Details', 'woo-conditional-preorders' ); ?></h2>

<table cellspacing="0" cellpadding="6" style="width:100%;border:1px solid #eee;">
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Campaign', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;"><?php echo esc_html( WCPR_Campaign_Manager::get_campaign_name( $product_id ) ); ?></td>
	</tr>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Goal', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;">
			<?php
			$goal_type = WCPR_Campaign_Manager::get_goal_type( $product_id );
			if ( 'revenue' === $goal_type ) {
				echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
			} elseif ( 'both' === $goal_type ) {
				echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) );
				echo ' ' . esc_html__( 'reservations', 'woo-conditional-preorders' );
				echo ' &amp; ';
				echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) );
			} else {
				echo esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) );
				echo ' ' . esc_html__( 'reservations', 'woo-conditional-preorders' );
			}
			?>
		</td>
	</tr>
	<?php if ( $deadline ) : ?>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Deadline', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;"><?php echo esc_html( date_i18n( get_option( 'date_format' ), $deadline ) ); ?></td>
	</tr>
	<?php endif; ?>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Order', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;">#<?php echo esc_html( $order->get_order_number() ); ?></td>
	</tr>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Reserved Total', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;"><?php echo wp_kses_post( wc_price( $reserved_total ) ); ?></td>
	</tr>
	<?php if ( $deposit_paid > 0 ) : ?>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Deposit Paid', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;"><?php echo wp_kses_post( wc_price( $deposit_paid ) ); ?></td>
	</tr>
	<tr>
		<th style="text-align:left;padding:9px;"><?php esc_html_e( 'Balance if Funded', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;"><?php echo wp_kses_post( wc_price( $balance_due ) ); ?></td>
	</tr>
	<?php endif; ?>
</table>

<p>
	<?php
	echo $deposit_paid > 0
		? esc_html__( 'If the campaign reaches its goal, you will be charged the remaining balance using the saved payment method. If the goal is not reached before the deadline, your reservation will be cancelled and your deposit will be refunded.', 'woo-conditional-preorders' )
		: esc_html__( 'If the campaign reaches its goal, you will be charged the full amount using the payment method you provided. If the goal is not reached before the deadline, your reservation will be cancelled and you will not be charged.', 'woo-conditional-preorders' );
	?>
</p>

<p>
	<a href="<?php echo esc_url( $order->get_view_order_url() ); ?>" style="background:#7f54b3;color:#fff;padding:10px 20px;text-decoration:none;border-radius:3px;">
		<?php esc_html_e( 'View Your Reservation', 'woo-conditional-preorders' ); ?>
	</a>
</p>

<?php do_action( 'woocommerce_email_footer', $email ); ?>
