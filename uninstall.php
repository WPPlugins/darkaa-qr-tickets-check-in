<?php
/**
 * Uninstall cleanup file.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wpqrt_cf7_api_key' );
delete_option( 'wpqrt_api_key_status' );
delete_option( 'wpqrt_forms' );
delete_option( 'wpqrt_submit_errors' );
delete_option( 'wpqrt_form_stats' );

global $wpdb;
$wpqrt_option_prefixes = [
	'wpqrt_last_error_email_',
	'wpqrt_last_skipped_',
	'wpqrt_activity_log_',
];
foreach ( $wpqrt_option_prefixes as $wpqrt_option_prefix_name ) {
	$wpqrt_option_prefix = $wpdb->esc_like( $wpqrt_option_prefix_name ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpqrt_option_prefix
		)
	);
}

// Transients created by the plugin (admin notices, resync cooldowns, PRG flashes).
$wpqrt_transient_prefixes = [
	'_transient_wpqrt_admin_notice_',
	'_transient_timeout_wpqrt_admin_notice_',
	'_transient_wpqrt_resync_retry_',
	'_transient_timeout_wpqrt_resync_retry_',
	'_transient_wpqrt_flash_',
	'_transient_timeout_wpqrt_flash_',
];
foreach ( $wpqrt_transient_prefixes as $wpqrt_transient_prefix_name ) {
	$wpqrt_transient_prefix = $wpdb->esc_like( $wpqrt_transient_prefix_name ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpqrt_transient_prefix
		)
	);
}
