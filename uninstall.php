<?php
/**
 * Deleting the plugin: tells Flow to stop accepting the shop's key, and removes what the plugin kept.
 *
 * @package Nayvara\Flow
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$nayvara_flow_connection = get_option( 'nayvara_flow_connection' );
if ( is_array( $nayvara_flow_connection ) && ! empty( $nayvara_flow_connection['api_key'] ) && is_string( $nayvara_flow_connection['api_key'] ) ) {
	$nayvara_flow_url = defined( 'NAYVARA_FLOW_API_URL' )
		? (string) constant( 'NAYVARA_FLOW_API_URL' )
		: ( defined( 'NAYVARA_FLOW_URL' ) ? (string) constant( 'NAYVARA_FLOW_URL' ) : 'https://flow.nayvara.ai' );
	// If Flow can't be reached the key stays valid there until an owner disconnects the plugin in Flow.
	wp_remote_request(
		untrailingslashit( $nayvara_flow_url ) . '/v1/plugin/connection',
		array(
			'method'      => 'DELETE',
			'timeout'     => 5,
			'redirection' => 0,
			'headers'     => array( 'Authorization' => 'Bearer ' . $nayvara_flow_connection['api_key'] ),
		)
	);
}

delete_option( 'nayvara_flow_connection' );
delete_option( 'nayvara_flow_display' );

// Answers kept for a few minutes, and a connect that was never finished.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- There is no API for deleting transients by prefix.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_nayvara_flow_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_nayvara_flow_' ) . '%'
	)
);
