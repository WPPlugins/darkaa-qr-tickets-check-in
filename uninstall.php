<?php
/**
 * Uninstall cleanup file.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wpqrt_cf7_api_key' );
delete_option( 'wpqrt_forms' );
delete_option( 'wpqrt_submit_errors' );
delete_option( 'wpqrt_form_stats' );

global $wpdb;
$wpqrt_option_prefix = $wpdb->esc_like( 'wpqrt_last_error_email_' ) . '%';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpqrt_option_prefix
	)
);
