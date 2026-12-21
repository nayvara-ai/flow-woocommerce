<?php
/**
 * Calls Flow's API.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * Every call answers with an array: `status` (the HTTP status, 0 when Flow could not be reached)
 * and `body` (the decoded answer, or an empty array).
 */
final class Client {

	/** An order page must not wait long for Flow. */
	private const TIMEOUT_SECONDS = 8;

	/**
	 * The plugin's settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Sets up the client.
	 *
	 * @param Settings $settings The plugin's settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Exchanges the one-time code the browser came back with for the plugin's key.
	 *
	 * @param string $code     The code.
	 * @param string $verifier The secret behind the challenge that was sent when connecting began.
	 * @return array{status:int,body:array}
	 */
	public function connect( string $code, string $verifier ): array {
		return $this->request(
			'POST',
			'/v1/plugin/connect',
			array(
				'code'     => $code,
				'verifier' => $verifier,
			),
			null
		);
	}

	/**
	 * Who the key belongs to, and whether Flow can recommend for them yet.
	 *
	 * @return array{status:int,body:array}
	 */
	public function connection(): array {
		return $this->request( 'GET', '/v1/plugin/connection', null, $this->key() );
	}

	/**
	 * Tells Flow to stop accepting a key the shop did not keep.
	 *
	 * @param string $key The key.
	 * @return array{status:int,body:array}
	 */
	public function revoke( string $key ): array {
		return $this->request( 'DELETE', '/v1/plugin/connection', null, $key );
	}

	/**
	 * Tells Flow to stop accepting the plugin's key.
	 *
	 * @return array{status:int,body:array}
	 */
	public function disconnect(): array {
		return $this->request( 'DELETE', '/v1/plugin/connection', null, $this->key() );
	}

	/**
	 * Asks what Flow recommends for a parcel.
	 *
	 * @param array $parcel See Parcel::request().
	 * @return array{status:int,body:array}
	 */
	public function recommend( array $parcel ): array {
		return $this->request( 'POST', '/v1/recommendations', $parcel, $this->key() );
	}

	/**
	 * The plugin's key, or '' when the shop is not connected.
	 */
	private function key(): string {
		$connection = $this->settings->connection();
		return $connection ? $connection['api_key'] : '';
	}

	/**
	 * Sends one request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $path   Path under Flow's API address.
	 * @param array|null  $body   Sent as JSON.
	 * @param string|null $key    The plugin's key, for the calls that need one.
	 * @return array{status:int,body:array}
	 */
	private function request( string $method, string $path, ?array $body, ?string $key ): array {
		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'nayvara-flow-woocommerce/' . NAYVARA_FLOW_VERSION,
		);
		if ( null !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$args = array(
			'method'      => $method,
			'timeout'     => self::TIMEOUT_SECONDS,
			'redirection' => 0,
			'headers'     => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $this->settings->api_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 0,
				'body'   => array(),
			);
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : array(),
		);
	}
}
