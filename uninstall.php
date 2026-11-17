<?php
/**
 * Uninstall: remove options, log table and scheduled actions. Order meta is kept so
 * Click & Drop identifiers remain on historic orders (prevents duplicates on reinstall).
 *
 * @package OrderSyncForClickDrop
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'parcelflare_settings', 'parcelflare_db_version', 'parcelflare_problem_orders', 'parcelflare_auth_failed', 'parcelflare_service_codes', 'parcelflare_installed_at', 'parcelflare_synced_count' ) as $parcelflare_option ) {
	delete_option( $parcelflare_option );
}
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'parcelflare\\_lock\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
delete_metadata( 'user', 0, 'parcelflare_dismissed_setup_notice', '', true );
delete_metadata( 'user', 0, 'parcelflare_dismissed_pro_notice', '', true );
delete_metadata( 'user', 0, 'parcelflare_dismissed_pro_order_tip', '', true );
delete_metadata( 'user', 0, 'parcelflare_dismissed_review_notice', '', true );
delete_metadata( 'user', 0, 'parcelflare_review_snooze_until', '', true );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}parcelflare_log" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'parcelflare' );
}
