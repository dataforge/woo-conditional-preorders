<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Only delete data if the store owner explicitly opted in.
if ( 'yes' !== get_option( '_wcpr_remove_data_on_uninstall' ) ) {
	return;
}

// Remove all Action Scheduler jobs before wiping options.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wcpr_check_campaign_deadlines', [], 'woo-conditional-preorders' );
	as_unschedule_all_actions( 'wcpr_as_charge_campaign', [], 'woo-conditional-preorders' );
	as_unschedule_all_actions( 'wcpr_charge_single_order', [], 'woo-conditional-preorders' );
	as_unschedule_all_actions( 'wcpr_retry_failed_charges', [], 'woo-conditional-preorders' );
	as_unschedule_all_actions( 'wcpr_send_deadline_reminders', [], 'woo-conditional-preorders' );
}

global $wpdb;

// -------------------------------------------------------------------------
// Plugin options.
// -------------------------------------------------------------------------
delete_option( '_wcpr_db_version' );
delete_option( '_wcpr_installed_at' );
delete_option( '_wcpr_remove_data_on_uninstall' );

// Charge lock options (_wcpr_charge_lock_{product_id}).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_wcpr\_charge\_lock\_%'" );

// Order charge lock options (_wcpr_order_charge_lock_{order_id}).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_wcpr\_order\_charge\_lock\_%'" );

// Deadline lock options (_wcpr_deadline_lock_{product_id}) — deleted in finally blocks normally,
// but may persist if a PHP process crashed mid-execution.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_wcpr\_deadline\_lock\_%'" );

// Goal-met lock options (_wcpr_goal_met_lock_{product_id}) — same crash-persistence caveat.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_wcpr\_goal\_met\_lock\_%'" );

// Transients created by the admin dashboard (result summaries, error notices).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wcpr\_%' OR option_name LIKE '\_transient\_timeout\_wcpr\_%'" );

// -------------------------------------------------------------------------
// Product meta (always in wp_postmeta).
// -------------------------------------------------------------------------
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\_wcpr\_%'" );

// -------------------------------------------------------------------------
// Order meta — standard storage (wp_postmeta for legacy orders).
// The query above already covers this table; kept explicit for clarity.
// -------------------------------------------------------------------------

// -------------------------------------------------------------------------
// Order meta — HPOS storage (wc_orders_meta, WooCommerce 7.1+).
// When HPOS is active, order meta lives in a dedicated table, not wp_postmeta.
// -------------------------------------------------------------------------
$hpos_table = $wpdb->prefix . 'wc_orders_meta';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $hpos_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
if ( $table_exists === $hpos_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$hpos_table} WHERE meta_key LIKE '\_wcpr\_%'" );
}
