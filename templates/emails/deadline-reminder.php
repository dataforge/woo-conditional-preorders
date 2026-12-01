<?php
/**
 * Email: Deadline Reminder (HTML)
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
$deadline      = WCPR_Campaign_Manager::get_deadline( $product_id );
$progress      = WCPR_Campaign_Manager::get_progress( $product_id );
$goal_type     = WCPR_Campaign_Manager::get_goal_type( $product_id );
$pct           = WCPR_Campaign_Manager::get_progress_percent( $product_id );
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
		esc_html__( 'This is a friendly reminder that the %s preorder campaign deadline is approaching.', 'woo-conditional-preorders' ),
		'<strong>' . esc_html( $campaign_name ) . '</strong>'
	);
	?>
</p>

<table cellspacing="0" cellpadding="6" style="width:100%;border:1px solid #eee;">
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Campaign', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;"><?php echo esc_html( $campaign_name ); ?></td>
	</tr>
	<?php if ( $deadline ) : ?>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Deadline', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;"><?php echo esc_html( wp_date( get_option( 'date_format' ), $deadline ) ); ?></td>
	</tr>
	<?php endif; ?>
	<tr>
		<th style="text-align:left;padding:9px;border-bottom:1px solid #eee;"><?php esc_html_e( 'Progress', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;border-bottom:1px solid #eee;">
			<?php if ( 'revenue' === $goal_type ) : ?>
				<?php echo wp_kses_post( wc_price( $progress['revenue'] ) ); ?>
				<?php esc_html_e( 'of', 'woo-conditional-preorders' ); ?>
				<?php echo wp_kses_post( wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) ) ); ?>
			<?php elseif ( 'both' === $goal_type ) : ?>
				<?php
				echo wp_kses_post( sprintf(
					/* translators: 1: current quantity, 2: quantity goal, 3: goal unit label, 4: current revenue, 5: revenue goal */
					__( '%1$s of %2$s %3$s and %4$s of %5$s', 'woo-conditional-preorders' ),
					esc_html( number_format_i18n( $progress['quantity'] ) ),
					esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) ),
					esc_html( WCPR_Campaign_Manager::get_goal_unit_label( $product_id ) ),
					wc_price( $progress['revenue'] ),
					wc_price( WCPR_Campaign_Manager::get_goal_revenue( $product_id ) )
				) );
				?>
			<?php else : ?>
				<?php
				printf(
					/* translators: 1: current quantity, 2: quantity goal, 3: goal unit label */
					esc_html__( '%1$s of %2$s %3$s', 'woo-conditional-preorders' ),
					esc_html( number_format_i18n( $progress['quantity'] ) ),
					esc_html( number_format_i18n( WCPR_Campaign_Manager::get_goal_quantity( $product_id ) ) ),
					esc_html( WCPR_Campaign_Manager::get_goal_unit_label( $product_id ) )
				);
				?>
			<?php endif; ?>
			(<?php echo esc_html( number_format_i18n( $pct, 0 ) ); ?>%)
		</td>
	</tr>
	<tr>
		<th style="text-align:left;padding:9px;"><?php esc_html_e( 'Your Order', 'woo-conditional-preorders' ); ?></th>
		<td style="padding:9px;">#<?php echo esc_html( $order->get_order_number() ); ?></td>
	</tr>
</table>

<?php
/**
 * Fires after the deadline-reminder email's details table.
 *
 * @param WC_Order $order
 * @param int      $product_id
 * @param bool     $plain_text
 */
do_action( 'wcpr_email_deadline_reminder_after_details', $order, $product_id, false );
?>

<p>
	<?php
	$wcpr_deposit_paid = (float) $order->get_meta( '_wcpr_deposit_paid' );
	echo $wcpr_deposit_paid > 0
		? esc_html__( 'If the campaign reaches its goal before the deadline, the remaining balance will be charged to your saved payment method.', 'woo-conditional-preorders' )
		: esc_html__( 'If the campaign reaches its goal before the deadline, your saved payment method will be charged.', 'woo-conditional-preorders' );
	echo ' ' . esc_html( WCPR_Campaign_Manager::missed_goal_sentence( $product_id, $wcpr_deposit_paid > 0 ) );
	echo ' ' . esc_html__( 'No action is needed on your part.', 'woo-conditional-preorders' );
	?>
</p>

<?php $wcpr_share_url = 'publish' === get_post_status( $product_id ) ? get_permalink( $product_id ) : ''; ?>
<?php if ( $wcpr_share_url ) : ?>
<p>
	<?php
	printf(
		/* translators: %s: product page link */
		esc_html__( 'Know someone who would want one? Sharing the campaign helps it reach its goal: %s', 'woo-conditional-preorders' ),
		'<a href="' . esc_url( $wcpr_share_url ) . '">' . esc_html( $wcpr_share_url ) . '</a>'
	);
	?>
</p>
<?php endif; ?>

<p>
	<a href="<?php echo esc_url( $order->get_view_order_url() ); ?>" style="background:#7f54b3;color:#fff;padding:10px 20px;text-decoration:none;border-radius:3px;">
		<?php esc_html_e( 'View Your Reservation', 'woo-conditional-preorders' ); ?>
	</a>
</p>

<?php do_action( 'woocommerce_email_footer', $email ); ?>
