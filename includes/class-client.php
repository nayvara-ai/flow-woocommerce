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
 * and `body` (the decoded answer, or an empty array). No call throws, whatever Flow does.
 *
 * The shop must never suffer for Flow being slow or down. So every call gives up after a few
 * seconds, and when Flow did not answer, the calls the plugin makes on its own (for each order
 * somebody opens, and on its settings page) are not made at all for a minute: they answer at
 * once that Flow could not be reached. Otherwise every opened order would keep one of the
 * shop's PHP workers waiting, and a busy packing station could use them all up.
 */
final class Client {

	/** The widget asks for every order that is opened. Flow normally answers well within a second. */
	private const ASK_TIMEOUT_SECONDS = 5;

	/** The settings page waits for this before it shows. */
	private const STATUS_TIMEOUT_SECONDS = 3;

	/** Connecting and disconnecting: somebody pressed a button, once, and waits for it. */
	private const ACTION_TIMEOUT_SECONDS = 8;

	/** An answer from Flow is a few thousand bytes. Anything much larger is not one. */
	private const MAX_BYTES = 65536;

	/** Set while Flow is left alone after it did not answer. */
	public const PAUSED = 'nayvara_flow_paused';

	private const PAUSE_SECONDS = 60;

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
			null,
			self::ACTION_TIMEOUT_SECONDS,
			false
		);
	}

	/**
	 * Who the key belongs to, and whether Flow can recommend for them yet.
	 *
	 * @return array{status:int,body:array}
	 */
	public function connection(): array {
		return $this->request( 'GET', '/v1/plugin/connection', null, $this->key(), self::STATUS_TIMEOUT_SECONDS, true );
	}

	/**
	 * Tells Flow to stop accepting a key the shop did not keep.
	 *
	 * @param string $key The key.
	 * @return array{status:int,body:array}
	 */
	public function revoke( string $key ): array {
		return $this->request( 'DELETE', '/v1/plugin/connection', null, $key, self::ACTION_TIMEOUT_SECONDS, false );
	}

	/**
	 * Tells Flow to stop accepting the plugin's key.
	 *
	 * @return array{status:int,body:array}
	 */
	public function disconnect(): array {
		return $this->request( 'DELETE', '/v1/plugin/connection', null, $this->key(), self::ACTION_TIMEOUT_SECONDS, false );
	}

	/**
	 * Asks what Flow recommends for a parcel.
	 *
	 * @param array $parcel See Parcel::request().
	 * @return array{status:int,body:array}
	 */
	public function recommend( array $parcel ): array {
		return $this->request( 'POST', '/v1/recommendations', $parcel, $this->key(), self::ASK_TIMEOUT_SECONDS, true );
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
	 * @param string      $method    HTTP method.
	 * @param string      $path      Path under Flow's API address.
	 * @param array|null  $body      Sent as JSON.
	 * @param string|null $key       The plugin's key, for the calls that need one.
	 * @param int         $timeout   How many seconds to wait for Flow.
	 * @param bool        $automatic Whether the plugin asks on its own, not because somebody pressed
	 *                               Connect or Disconnect. Such a call is skipped while Flow is left alone.
	 * @return array{status:int,body:array}
	 */
	private function request( string $method, string $path, ?array $body, ?string $key, int $timeout, bool $automatic ): array {
		$unreachable = array(
			'status' => 0,
			'body'   => array(),
		);
		if ( $automatic && false !== get_transient( self::PAUSED ) ) {
			return $unreachable;
		}

		$headers = array(
			'Accept'     => 'application/json',
			'User-Agent' => 'nayvara-flow-woocommerce/' . NAYVARA_FLOW_VERSION,
		);
		if ( null !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'limit_response_size' => self::MAX_BYTES,
			'headers'             => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		try {
			$response = wp_remote_request( $this->settings->api_url() . $path, $args );
		} catch ( \Throwable $e ) {
			// WordPress answers with an error instead of throwing, but other plugins hook into its requests.
			$this->pause( 'an error in the shop: ' . $e->getMessage() );
			return $unreachable;
		}
		if ( is_wp_error( $response ) ) {
			$this->pause( $response->get_error_message() );
			return $unreachable;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		// Flow is in trouble, or asks for fewer questions.
		if ( $status >= 500 || 429 === $status ) {
			$this->pause( 'HTTP ' . $status );
		} elseif ( ! $automatic ) {
			// Flow answered somebody who pressed a button: it is back.
			delete_transient( self::PAUSED );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'status' => $status,
			'body'   => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * Flow did not answer: leaves it alone for a while, and says so once in WooCommerce's log
	 * (WooCommerce → Status → Logs, source nayvara-flow).
	 *
	 * @param string $why What went wrong, for the log.
	 */
	private function pause( string $why ): void {
		set_transient( self::PAUSED, 1, self::PAUSE_SECONDS );
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		try {
			wc_get_logger()->warning(
				sprintf( 'Flow did not answer (%s). Not asking again for %d seconds.', $why, self::PAUSE_SECONDS ),
				array( 'source' => 'nayvara-flow' )
			);
		} catch ( \Throwable $e ) {
			// A log that can't be written is no reason to trouble the page.
			return;
		}
	}
}
