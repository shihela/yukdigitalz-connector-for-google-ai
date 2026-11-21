<?php
/**
 * Fired when the plugin is uninstalled.
 * Cleans up all plugin options, circuit breaker transients, and telemetry tables.
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete plugin options (including legacy keys).
delete_option( 'yukdiconfo_settings' );
delete_option( 'yukdiconfo_connectors_settings' );
delete_option( 'yukdigitalz_ai_connectors_settings' );
delete_option( 'yukdigitalz_ai_google_settings' );
delete_option( 'yukdiconfo_db_version' );
delete_transient( 'yukdiconfo_cooldown_registry' );

// Clean up circuit breaker cooldown transients and drop telemetry table.
global $wpdb;

$yukdiconfo_transient_like         = $wpdb->esc_like( '_transient_yukdiconfo_cd_' ) . '%';
$yukdiconfo_transient_timeout_like = $wpdb->esc_like( '_transient_timeout_yukdiconfo_cd_' ) . '%';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$yukdiconfo_transient_like,
		$yukdiconfo_transient_timeout_like
	)
);

$yukdiconfo_table_main = $wpdb->prefix . 'yukdiconfo_logs';

// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$yukdiconfo_table_main}" );
