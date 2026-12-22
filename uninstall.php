<?php
/**
 * Deleting the plugin: tells Flow to stop accepting the shop's key, and removes what the plugin kept.
 *
 * @package Nayvara\Flow
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Tells Flow to stop accepting a shop's key. Deleting the plugin must not hang on a Flow that
 * is slow or down, least of all once for every shop of a network: after one call that did not
 * go well, and after fifteen seconds in all, Flow is not told any more. A key Flow was not told
 * about stays valid there until an owner disconnects the plugin in Flow.
 *
 * @param mixed $connection What the shop kept about its connection.
 */
function nayvara_flow_uninstall_revoke( $connection ): void {
	static $gave_up = false;
	static $started = null;

	if ( ! is_array( $connection ) || empty( $connection['api_key'] ) || ! is_string( $connection['api_key'] ) || empty( $connection['api_url'] ) || ! is_string( $connection['api_url'] ) ) {
		return;
	}
	$started = null === $started ? time() : $started;
	if ( $gave_up || time() - $started >= 15 ) {
		return;
	}
	try {
		// At the Flow that handed the key out, wherever the shop is pointed now.
		$response = wp_remote_request(
			untrailingslashit( $connection['api_url'] ) . '/v1/plugin/connection',
			array(
				'method'              => 'DELETE',
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 65536,
				'headers'             => array( 'Authorization' => 'Bearer ' . $connection['api_key'] ),
			)
		);
		$status   = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		// Done, or a key Flow no longer knew. Anything else is a Flow in trouble.
		$gave_up = ! ( ( $status >= 200 && $status < 300 ) || 401 === $status || 404 === $status );
	} catch ( \Throwable $e ) {
		$gave_up = true;
	}
}

/**
 * Cleans up after the plugin in the current site.
 */
function nayvara_flow_uninstall_site(): void {
	global $wpdb;

	nayvara_flow_uninstall_revoke( get_option( 'nayvara_flow_connection' ) );

	delete_option( 'nayvara_flow_connection' );
	delete_option( 'nayvara_flow_display' );

	// Answers kept for a few minutes, a connect that was never finished, and the places in the
	// queue for Flow.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- There is no API for deleting transients by prefix.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_nayvara_flow_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_nayvara_flow_' ) . '%',
			$wpdb->esc_like( 'nayvara_flow_slot_' ) . '%'
		)
	);
}

// What the plugin remembered about its latest release. One for the whole network.
delete_site_transient( 'nayvara_flow_latest_release' );

if ( is_multisite() ) {
	// Each shop in a network connects on its own, and has its own key.
	$nayvara_flow_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $nayvara_flow_sites as $nayvara_flow_site ) {
		switch_to_blog( (int) $nayvara_flow_site );
		nayvara_flow_uninstall_site();
		restore_current_blog();
	}
} else {
	nayvara_flow_uninstall_site();
}
