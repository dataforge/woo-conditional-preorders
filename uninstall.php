<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Only delete data if the store owner explicitly opted in.
if ( 'yes' !== get_option( '_wcpr_remove_data_on_uninstall' ) ) {
	return;
}

delete_option( '_wcpr_db_version' );
delete_option( '_wcpr_installed_at' );
delete_option( '_wcpr_remove_data_on_uninstall' );

// Remove product meta.
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '_wcpr_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
