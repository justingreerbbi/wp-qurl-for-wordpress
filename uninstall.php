<?php
/**
 * Fired when the plugin is uninstalled.
 *
 * @package WP_QURL
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

wp_clear_scheduled_hook( 'wp_qurl_cleanup' );
wp_clear_scheduled_hook( 'wp_qurl_sync_origin' );

// Remove custom tables.
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'qurl_tokens' );
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'qurl_access_log' );
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'qurl_grants' );

// Remove options.
delete_option( 'wp_qurl_settings' );
delete_option( 'wp_qurl_db_version' );
delete_option( 'wp_qurl_origin_sync' );
delete_option( 'wp_qurl_webhook_endpoint' );
delete_option( 'wp_qurl_webhook_events_sync' );
delete_option( 'wp_qurl_webhook_last_received' );
delete_option( 'wp_qurl_webhook_last_rejected' );
delete_option( 'wp_qurl_last_page_requests' );
delete_option( 'wp_qurl_login_lock' );
delete_option( 'wp_qurl_login_lock_activity' );

// Remove per-page protection data. Pages become public again; their LayerV
// resources and qURLs are not revoked by uninstalling.
foreach ( array( '_wp_qurl_protected', '_wp_qurl_crid', '_wp_qurl_target_url', '_wp_qurl_origin_secret', '_wp_qurl_origin_previous', '_wp_qurl_origin_synced', '_wp_qurl_admit' ) as $wp_qurl_meta_key ) {
	delete_post_meta_by_key( $wp_qurl_meta_key );
}

$transient_names = array(
	'_transient_wp_qurl_visitor_endpoints',
	'_transient_timeout_wp_qurl_visitor_endpoints',
);
$rate_value      = $wpdb->esc_like( '_transient_wp_qurl_mint_rate_' ) . '%';
$rate_timeout    = $wpdb->esc_like( '_transient_timeout_wp_qurl_mint_rate_' ) . '%';

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s) OR option_name LIKE %s OR option_name LIKE %s",
		$transient_names[0],
		$transient_names[1],
		$rate_value,
		$rate_timeout
	)
);

// Sign-in lock passes, recovery-attempt counter and one-time screen messages.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall removes transients by prefix.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_wp_qurl_lock_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_wp_qurl_lock_' ) . '%'
	)
);

// Remove capabilities from roles.
$roles = array_keys( wp_roles()->roles );
$caps  = array( 'manage_qurls', 'create_qurls', 'mint_qurl_self' );

foreach ( $roles as $role_slug ) {
	$qurl_role = get_role( $role_slug );
	if ( $qurl_role ) {
		foreach ( $caps as $cap ) {
			$qurl_role->remove_cap( $cap );
		}
	}
}
