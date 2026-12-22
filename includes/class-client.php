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
 * The shop must never suffer for Flow being slow, down or strange:
 *
 * - Every call gives up after a few seconds, and takes no large answer.
 * - No more than a few requests wait for a recommendation at the same time (see Gate). One more
 *   is answered at once with `busy`, and the widget asks again a moment later.
 * - When Flow did not answer, or what answered was not Flow, the calls the plugin makes on its
 *   own (for each order somebody opens, and on its settings page) are not made at all for a
 *   minute: they answer at once that Flow could not be reached.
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

	/** Until when Flow is left alone after it did not answer: a time, kept as a transient. */
	public const PAUSED = 'nayvara_flow_paused';

	private const PAUSE_SECONDS = 60;

	private const UNREACHABLE = array(
		'status' => 0,
		'body'   => array(),
	);

	/** A call the plugin makes on its own, for an order that was opened: waits its turn. */
	private const ASK = 'ask';

	/** A call the plugin makes on its own, on its settings page. */
	private const STATUS = 'status';

	/** Somebody pressed Connect or Disconnect: always tried. */
	private const ACTION = 'action';

	/**
	 * The plugin's settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * How many requests may wait for Flow at once.
	 *
	 * @var Gate
	 */
	private $gate;

	/**
	 * Sets up the client.
	 *
	 * @param Settings  $settings The plugin's settings.
	 * @param Gate|null $gate     How many requests may wait for Flow at once.
	 */
	public function __construct( Settings $settings, ?Gate $gate = null ) {
		$this->settings = $settings;
		$this->gate     = $gate ? $gate : new Gate();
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
			self::ACTION
		);
	}

	/**
	 * Who the key belongs to, and whether Flow can recommend for them yet.
	 *
	 * @return array{status:int,body:array}
	 */
	public function connection(): array {
		return $this->request( 'GET', '/v1/plugin/connection', null, $this->key(), self::STATUS );
	}

	/**
	 * Tells Flow to stop accepting a key the shop did not keep.
	 *
	 * @param string $key The key.
	 * @return array{status:int,body:array}
	 */
	public function revoke( string $key ): array {
		return $this->request( 'DELETE', '/v1/plugin/connection', null, $key, self::ACTION );
	}

	/**
	 * Tells Flow to stop accepting the plugin's key.
	 *
	 * @return array{status:int,body:array}
	 */
	public function disconnect(): array {
		return $this->request( 'DELETE', '/v1/plugin/connection', null, $this->key(), self::ACTION );
	}

	/**
	 * Asks what Flow recommends for a parcel.
	 *
	 * @param array $parcel See Parcel::request().
	 * @return array{status:int,body:array,busy?:bool} `busy` when too many requests are waiting
	 *         for Flow already: ask again in a moment.
	 */
	public function recommend( array $parcel ): array {
		return $this->request( 'POST', '/v1/recommendations', $parcel, $this->key(), self::ASK );
	}

	/**
	 * The plugin's key, or '' when the shop is not connected.
	 */
	private function key(): string {
		$connection = $this->settings->connection();
		return $connection ? $connection['api_key'] : '';
	}

	/**
	 * Sends one request, and never throws.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $path   Path under Flow's API address.
	 * @param array|null  $body   Sent as JSON.
	 * @param string|null $key    The plugin's key, for the calls that need one.
	 * @param string      $kind   ASK, STATUS or ACTION.
	 * @return array{status:int,body:array,busy?:bool}
	 */
	private function request( string $method, string $path, ?array $body, ?string $key, string $kind ): array {
		try {
			return $this->send( $method, $path, $body, $key, $kind );
		} catch ( \Throwable $e ) {
			// WordPress answers with an error instead of throwing, but other plugins hook into
			// its requests, its cache and its log.
			try {
				$this->pause( 'an error in the shop: ' . $e->getMessage() );
			} catch ( \Throwable $again ) {
				return self::UNREACHABLE;
			}
			return self::UNREACHABLE;
		}
	}

	/**
	 * Sends one request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $path   Path under Flow's API address.
	 * @param array|null  $body   Sent as JSON.
	 * @param string|null $key    The plugin's key, for the calls that need one.
	 * @param string      $kind   ASK, STATUS or ACTION.
	 * @return array{status:int,body:array,busy?:bool}
	 */
	private function send( string $method, string $path, ?array $body, ?string $key, string $kind ): array {
		$automatic = self::ACTION !== $kind;
		if ( $automatic && $this->paused() ) {
			return self::UNREACHABLE;
		}

		$timeouts = array(
			self::ASK    => self::ASK_TIMEOUT_SECONDS,
			self::STATUS => self::STATUS_TIMEOUT_SECONDS,
			self::ACTION => self::ACTION_TIMEOUT_SECONDS,
		);
		$headers  = array(
			'Accept'          => 'application/json',
			// Not compressed: a small answer must not unpack into a large one.
			'Accept-Encoding' => 'identity',
			'User-Agent'      => 'nayvara-flow-woocommerce/' . NAYVARA_FLOW_VERSION,
		);
		if ( null !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$args = array(
			'method'              => $method,
			'timeout'             => $timeouts[ $kind ],
			'redirection'         => 0,
			// One more than is taken, to tell an answer that is too large from one that just fits.
			'limit_response_size' => self::MAX_BYTES + 1,
			'headers'             => $headers,
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$slot = '';
		if ( self::ASK === $kind ) {
			$slot = $this->gate->enter();
			if ( null === $slot ) {
				return self::UNREACHABLE + array( 'busy' => true );
			}
		}
		try {
			$response = wp_remote_request( $this->settings->api_url() . $path, $args );
		} finally {
			$this->gate->leave( $slot );
		}
		if ( is_wp_error( $response ) ) {
			$this->pause( $response->get_error_message() );
			return self::UNREACHABLE;
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$raw    = is_string( $raw ) && strlen( $raw ) <= self::MAX_BYTES ? $raw : '';
		// Flow answers with a JSON object, also when it says no. A page some proxy or network put
		// in its place is not one, whatever status it came with.
		$decoded = '{' === substr( ltrim( $raw ), 0, 1 ) ? json_decode( $raw, true ) : null;
		$answer  = array(
			'status' => $status,
			'body'   => is_array( $decoded ) ? $decoded : array(),
		);

		// Flow is in trouble, asks for fewer questions, or is not where it should be.
		if ( $status < 200 || ( $status >= 300 && $status < 400 ) || 429 === $status || $status >= 500 ) {
			$this->pause( 'HTTP ' . $status );
			return $answer;
		}
		if ( ! is_array( $decoded ) ) {
			if ( $automatic ) {
				$this->pause( 'HTTP ' . $status . ' with an answer that is not Flow’s' );
				return self::UNREACHABLE;
			}
			return $answer;
		}
		if ( ! $automatic ) {
			// Flow answered somebody who pressed a button: it is back.
			delete_transient( self::PAUSED );
		}
		return $answer;
	}

	/**
	 * Whether Flow is being left alone just now.
	 */
	private function paused(): bool {
		$until = get_transient( self::PAUSED );
		// A time, and not one further away than a pause lasts: whatever else is kept there, by a
		// cache that lost track of when to forget it, must not turn the widget off for good.
		return is_numeric( $until ) && (int) $until > time() && (int) $until <= time() + self::PAUSE_SECONDS;
	}

	/**
	 * Flow did not answer: leaves it alone for a while, and says so once in WooCommerce's log
	 * (WooCommerce → Status → Logs, source nayvara-flow).
	 *
	 * @param string $why What went wrong, for the log.
	 */
	private function pause( string $why ): void {
		$already = $this->paused();
		set_transient( self::PAUSED, time() + self::PAUSE_SECONDS, self::PAUSE_SECONDS );
		if ( $already || ! function_exists( 'wc_get_logger' ) ) {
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
