<?php
/**
 * Campaign progress box displayed on the product page.
 *
 * Overridable by themes via: woocommerce/product/campaign-box.php
 *
 * @var int    $product_id
 * @var string $campaign_name
 * @var int    $goal_quantity
 * @var float  $goal_revenue
 * @var string $goal_type       'quantity' | 'revenue' | 'both'
 * @var array  $progress        { quantity: int, revenue: float }
 * @var float  $progress_percent
 * @var int    $deadline        Unix timestamp or 0
 * @var string $campaign_state  WCPR_Campaign_Manager state constant
 * @var string $charge_mode     'save_charge_later' | 'deposit'
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$charge_mode = $charge_mode ?? WCPR_Campaign_Manager::get_charge_mode( (int) $product_id );
?>

<div class="wcpr-campaign-box">
	<h4 class="wcpr-campaign-box__title">
		<?php esc_html_e( 'Conditional Preorder', 'woo-conditional-preorders' ); ?>
	</h4>

	<ul class="wcpr-campaign-box__details">
		<?php if ( 'revenue' === $goal_type ) : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Goal:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value"><?php echo wp_kses_post( wc_price( $goal_revenue ) ); ?></span>
			</li>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Reserved:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value"><?php echo wp_kses_post( wc_price( $progress['revenue'] ) ); ?></span>
			</li>
		<?php elseif ( 'both' === $goal_type ) : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Goal:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value">
					<?php
					printf(
						/* translators: 1: quantity, 2: revenue amount */
						esc_html__( '%1$s and %2$s', 'woo-conditional-preorders' ),
						esc_html( number_format_i18n( $goal_quantity ) . ' ' . WCPR_Campaign_Manager::get_goal_unit_label( (int) $product_id ) ),
						wp_kses_post( wc_price( $goal_revenue ) )
					);
					?>
				</span>
			</li>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Reserved:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value">
					<?php
					printf(
						/* translators: 1: current quantity, 2: goal quantity, 3: current revenue */
						esc_html__( '%1$s of %2$s — %3$s', 'woo-conditional-preorders' ),
						number_format_i18n( $progress['quantity'] ),
						number_format_i18n( $goal_quantity ),
						wp_kses_post( wc_price( $progress['revenue'] ) )
					);
					?>
				</span>
			</li>
		<?php else : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Goal:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value">
					<?php
					echo esc_html( number_format_i18n( $goal_quantity ) . ' ' . WCPR_Campaign_Manager::get_goal_unit_label( (int) $product_id ) );
					?>
				</span>
			</li>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Reserved:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value">
					<?php
					printf(
						/* translators: 1: current, 2: goal */
						esc_html__( '%1$s of %2$s', 'woo-conditional-preorders' ),
						number_format_i18n( $progress['quantity'] ),
						number_format_i18n( $goal_quantity )
					);
					?>
				</span>
			</li>
		<?php endif; ?>

		<?php if ( $deadline ) : ?>
			<li>
				<span class="wcpr-label"><?php esc_html_e( 'Deadline:', 'woo-conditional-preorders' ); ?></span>
				<span class="wcpr-value"><?php echo esc_html( wp_date( get_option( 'date_format' ), $deadline ) ); ?></span>
			</li>
		<?php endif; ?>

		<li>
			<span class="wcpr-label"><?php esc_html_e( 'Status:', 'woo-conditional-preorders' ); ?></span>
			<?php if ( isset( $campaign_state ) && 'goal_met' === $campaign_state ) : ?>
				<span class="wcpr-value wcpr-status-goal-met"><?php esc_html_e( 'Goal reached — campaign funded!', 'woo-conditional-preorders' ); ?></span>
			<?php else : ?>
				<span class="wcpr-value wcpr-status-active"><?php esc_html_e( 'Campaign active', 'woo-conditional-preorders' ); ?></span>
			<?php endif; ?>
		</li>
	</ul>

	<?php if ( $progress_percent > 0 || $goal_quantity > 0 || $goal_revenue > 0 ) : ?>
		<div class="wcpr-progress">
			<div class="wcpr-progress__bar">
				<div class="wcpr-progress__fill" style="width: <?php echo esc_attr( $progress_percent ); ?>%"></div>
			</div>
			<p class="wcpr-progress__label">
				<?php if ( 'revenue' === $goal_type ) : ?>
					<?php
					printf(
						/* translators: 1: current revenue, 2: goal revenue, 3: percentage */
						esc_html__( '%1$s of %2$s — %3$s%% funded', 'woo-conditional-preorders' ),
						wp_kses_post( wc_price( $progress['revenue'] ) ),
						wp_kses_post( wc_price( $goal_revenue ) ),
						number_format_i18n( $progress_percent, 0 )
					);
					?>
				<?php elseif ( 'both' === $goal_type ) : ?>
					<?php
					printf(
						/* translators: 1: current quantity, 2: goal quantity, 3: current revenue, 4: goal revenue, 5: percentage, 6: goal unit label */
						esc_html__( '%1$s / %2$s %6$s and %3$s / %4$s — %5$s%% funded', 'woo-conditional-preorders' ),
						number_format_i18n( $progress['quantity'] ),
						number_format_i18n( $goal_quantity ),
						wp_kses_post( wc_price( $progress['revenue'] ) ),
						wp_kses_post( wc_price( $goal_revenue ) ),
						number_format_i18n( $progress_percent, 0 ),
						esc_html( WCPR_Campaign_Manager::get_goal_unit_label( (int) $product_id ) )
					);
					?>
				<?php else : ?>
					<?php
					printf(
						/* translators: 1: current quantity, 2: goal quantity, 3: percentage, 4: goal unit label */
						esc_html__( '%1$s / %2$s %4$s — %3$s%% funded', 'woo-conditional-preorders' ),
						number_format_i18n( $progress['quantity'] ),
						number_format_i18n( $goal_quantity ),
						number_format_i18n( $progress_percent, 0 ),
						esc_html( WCPR_Campaign_Manager::get_goal_unit_label( (int) $product_id ) )
					);
					?>
				<?php endif; ?>
			</p>
		</div>
	<?php endif; ?>

	<p class="wcpr-campaign-box__notice">
		<?php
		$wcpr_takes_deposit = WCPR_Campaign_Manager::takes_deposit( (int) $product_id );
		if ( $deadline ) {
			echo $wcpr_takes_deposit
				? esc_html__( 'A deposit is charged today and your payment method is saved for the remaining balance, which is charged if the campaign reaches its goal before the deadline.', 'woo-conditional-preorders' )
				: esc_html__( 'Your payment method will be verified and saved today. You will only be charged if the campaign reaches its goal before the deadline.', 'woo-conditional-preorders' );
		} else {
			echo $wcpr_takes_deposit
				? esc_html__( 'A deposit is charged today and your payment method is saved for the remaining balance, which is charged when the campaign reaches its goal.', 'woo-conditional-preorders' )
				: esc_html__( 'Your payment method will be verified and saved today. You will only be charged when the campaign reaches its goal.', 'woo-conditional-preorders' );
		}
		echo ' ' . esc_html( WCPR_Campaign_Manager::missed_goal_sentence( (int) $product_id, $wcpr_takes_deposit ) );
		?>
	</p>
	<?php
	/**
	 * Fires after the campaign box's payment notice, for add-ons that deliver
	 * something once the campaign charges (e.g. digital access).
	 *
	 * @param int    $product_id
	 * @param string $charge_mode
	 */
	do_action( 'wcpr_campaign_box_after_notice', (int) $product_id, $charge_mode );
	?>
</div>
