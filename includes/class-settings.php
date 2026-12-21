<?php
/**
 * What the plugin keeps: its connection to Flow and what the widget shows.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the plugin's two options.
 */
final class Settings {

	/** The key and who it belongs to. Not autoloaded: only order pages need it. */
	public const CONNECTION = 'nayvara_flow_connection';
	public const DISPLAY    = 'nayvara_flow_display';

	/**
	 * Where Flow is. Set NAYVARA_FLOW_URL in wp-config.php to use another one, e.g. for testing.
	 */
	public function flow_url(): string {
		$url = defined( 'NAYVARA_FLOW_URL' ) ? (string) constant( 'NAYVARA_FLOW_URL' ) : 'https://flow.nayvara.ai';
		return untrailingslashit( $url );
	}

	/**
	 * Where the server calls Flow's API. The same place unless NAYVARA_FLOW_API_URL says otherwise,
	 * which only a development setup needs (a shop in a container reaches Flow at another address
	 * than the browser does).
	 */
	public function api_url(): string {
		$url = defined( 'NAYVARA_FLOW_API_URL' ) ? (string) constant( 'NAYVARA_FLOW_API_URL' ) : $this->flow_url();
		return untrailingslashit( $url );
	}

	/**
	 * The connection, or null when the plugin is not connected.
	 *
	 * A key belongs to the Flow that handed it out. A copy of the shop that is pointed at another
	 * Flow, a staging site for one, is not connected: its key is never sent there.
	 *
	 * @return array{api_key:string,merchant_name:string,site_url:string,connected_at:int,cache:string}|null
	 */
	public function connection(): ?array {
		$stored = get_option( self::CONNECTION );
		if ( ! is_array( $stored ) || empty( $stored['api_key'] ) || ! is_string( $stored['api_key'] ) ) {
			return null;
		}
		if ( ! isset( $stored['api_url'] ) || $stored['api_url'] !== $this->api_url() ) {
			return null;
		}
		return array(
			'api_key'       => $stored['api_key'],
			'merchant_name' => isset( $stored['merchant_name'] ) ? (string) $stored['merchant_name'] : '',
			'site_url'      => isset( $stored['site_url'] ) ? (string) $stored['site_url'] : '',
			'connected_at'  => isset( $stored['connected_at'] ) ? (int) $stored['connected_at'] : 0,
			'cache'         => isset( $stored['cache'] ) ? (string) $stored['cache'] : '',
		);
	}

	/**
	 * Keeps the key Flow handed out. False when the shop's database did not take it.
	 *
	 * @param string $api_key       The plugin's key.
	 * @param string $merchant_name Who Flow says it belongs to.
	 * @param string $site_url      The shop's address as Flow keeps it.
	 */
	public function save_connection( string $api_key, string $merchant_name, string $site_url ): bool {
		$value = array(
			'api_key'       => $api_key,
			'api_url'       => $this->api_url(),
			'merchant_name' => $merchant_name,
			'site_url'      => $site_url,
			'connected_at'  => time(),
			// Answers kept for this connection are never shown for another one.
			'cache'         => wp_generate_password( 12, false ),
		);
		// Not autoloaded: only order pages need the key.
		if ( false === get_option( self::CONNECTION ) ) {
			return add_option( self::CONNECTION, $value, '', false );
		}
		return update_option( self::CONNECTION, $value, false );
	}

	/**
	 * Forgets the key.
	 */
	public function delete_connection(): void {
		delete_option( self::CONNECTION );
	}

	/**
	 * What the widget shows, with the defaults for what was never chosen.
	 *
	 * @return array{alternatives:bool,reasons:bool,statuses:string[]}
	 */
	public function display(): array {
		$stored = get_option( self::DISPLAY );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'alternatives' => isset( $stored['alternatives'] ) ? (bool) $stored['alternatives'] : true,
			'reasons'      => isset( $stored['reasons'] ) ? (bool) $stored['reasons'] : true,
			'statuses'     => isset( $stored['statuses'] ) && is_array( $stored['statuses'] )
				? array_values( array_map( 'strval', $stored['statuses'] ) )
				: self::default_statuses(),
		);
	}

	/**
	 * Orders that are still to be packed.
	 *
	 * @return string[]
	 */
	public static function default_statuses(): array {
		return array( 'pending', 'processing', 'on-hold' );
	}

	/**
	 * Saves what the widget shows.
	 *
	 * @param bool     $alternatives Also the best option of each other carrier.
	 * @param bool     $reasons      Also why.
	 * @param string[] $statuses     Order statuses, without the `wc-` prefix.
	 */
	public function save_display( bool $alternatives, bool $reasons, array $statuses ): void {
		update_option(
			self::DISPLAY,
			array(
				'alternatives' => $alternatives,
				'reasons'      => $reasons,
				'statuses'     => array_values( $statuses ),
			)
		);
	}
}
