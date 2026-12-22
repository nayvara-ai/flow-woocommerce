<?php
/**
 * Connecting the plugin to Flow, and disconnecting it.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * The shop's admin presses Connect, approves the plugin in Flow, and comes back with a one-time
 * code that the plugin exchanges for its key. Nobody copies a key.
 */
final class Connect {

	public const CAPABILITY = 'manage_woocommerce';
	public const PAGE       = 'nayvara-flow';

	/** How long the admin has to come back from Flow. */
	private const PENDING_SECONDS = 1800;

	/**
	 * The plugin's settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Flow's API.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Sets up connecting.
	 *
	 * @param Settings $settings The plugin's settings.
	 * @param Client   $client   Flow's API.
	 */
	public function __construct( Settings $settings, Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
	}

	/**
	 * Hooks connecting into the admin.
	 */
	public function register(): void {
		add_action( 'admin_post_nayvara_flow_connect', array( $this, 'start' ) );
		add_action( 'admin_post_nayvara_flow_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_init', array( $this, 'finish' ) );
	}

	/**
	 * The plugin's page in the shop's admin.
	 *
	 * @param array $args Query arguments to add.
	 */
	public static function page_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * The address this shop's admin lives under: what Flow calls the shop, and where it sends the
	 * browser back to (`<address>/wp-admin/admin.php?page=nayvara-flow`).
	 */
	public static function site(): string {
		return untrailingslashit( site_url() );
	}

	/**
	 * Flow only hands a key to a shop on https, or on the developer's own machine.
	 */
	public static function site_can_connect(): bool {
		$host = (string) wp_parse_url( self::site(), PHP_URL_HOST );
		return 'https' === wp_parse_url( self::site(), PHP_URL_SCHEME ) || in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true );
	}

	/**
	 * Connect was pressed: remembers a state and a secret for this admin, and sends the browser to
	 * Flow with the state and the secret's challenge.
	 */
	public function start(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this shop to Flow.', 'nayvara-flow' ), 403 );
		}
		check_admin_referer( 'nayvara_flow_connect' );

		// Starts with a letter, so nothing on the way reads it as a number.
		$state    = 's' . Pkce::random( 31 );
		$verifier = Pkce::random( 64 );
		set_transient(
			self::pending_key(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			self::PENDING_SECONDS
		);

		$url = add_query_arg(
			array(
				'site'      => rawurlencode( self::site() ),
				'state'     => $state,
				'challenge' => Pkce::challenge( $verifier ),
			),
			$this->settings->flow_url() . '/connect-plugin'
		);
		// To Flow, which is not this site: wp_safe_redirect() would refuse it.
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		wp_redirect( $url );
		exit;
	}

	/**
	 * The browser is back from Flow: checks that the answer belongs to the request this admin
	 * started, and exchanges the code for the key.
	 */
	public function finish(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The state is what ties the answer to the request.
		if ( ! isset( $_GET['page'] ) || self::PAGE !== $_GET['page'] ) {
			return;
		}
		$code  = isset( $_GET['flow_code'] ) ? sanitize_text_field( wp_unslash( $_GET['flow_code'] ) ) : '';
		$error = isset( $_GET['flow_error'] ) ? sanitize_key( wp_unslash( $_GET['flow_error'] ) ) : '';
		$state = isset( $_GET['flow_state'] ) ? sanitize_text_field( wp_unslash( $_GET['flow_state'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $code && '' === $error ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// Somebody else's answer, or none at all, leaves the request in progress alone.
		$pending = get_transient( self::pending_key() );
		if ( ! is_array( $pending ) || empty( $pending['state'] ) || empty( $pending['verifier'] ) || ! hash_equals( (string) $pending['state'], $state ) ) {
			$this->done( 'expired' );
		}
		delete_transient( self::pending_key() );
		if ( '' !== $error || '' === $code ) {
			$this->done( 'cancelled' );
		}

		$answer = $this->client->connect( $code, (string) $pending['verifier'] );
		$body   = $answer['body'];
		if ( 200 !== $answer['status'] || empty( $body['apiKey'] ) || ! is_string( $body['apiKey'] ) ) {
			$this->done( 0 === $answer['status'] ? 'unreachable' : 'refused' );
		}
		// Another admin connected the shop while this one was in Flow: theirs stays, and the key
		// that just arrived is handed back, so that no key works that the shop doesn't hold.
		if ( $this->settings->connection() ) {
			$this->client->revoke( $body['apiKey'] );
			$this->done( 'already' );
		}
		$saved = $this->settings->save_connection(
			$body['apiKey'],
			isset( $body['merchantName'] ) && is_string( $body['merchantName'] ) ? sanitize_text_field( $body['merchantName'] ) : '',
			isset( $body['siteUrl'] ) && is_string( $body['siteUrl'] ) ? esc_url_raw( $body['siteUrl'] ) : ''
		);
		if ( ! $saved ) {
			$this->client->revoke( $body['apiKey'] );
			$this->done( 'refused' );
		}
		// Two admins who connect at the same moment each get a key, and Flow keeps the last. If
		// the one kept here is the other, say so instead of calling the shop connected.
		$check = $this->client->connection();
		if ( 401 === $check['status'] || 404 === $check['status'] ) {
			$this->settings->delete_connection();
			$this->done( 'refused' );
		}
		$this->done( 'connected' );
	}

	/**
	 * Disconnect was pressed: tells Flow to stop accepting the key, and forgets it.
	 */
	public function disconnect(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to disconnect this shop from Flow.', 'nayvara-flow' ), 403 );
		}
		check_admin_referer( 'nayvara_flow_disconnect' );
		// Forgotten here even when Flow can't be reached: an owner can also disconnect it in Flow.
		if ( $this->settings->connection() ) {
			$this->client->disconnect();
		}
		$this->settings->delete_connection();
		$this->done( 'disconnected' );
	}

	/**
	 * Back to the plugin's page without the code in the address, with what happened.
	 *
	 * @param string $notice What to tell the admin.
	 * @return never
	 */
	private function done( string $notice ): void {
		wp_safe_redirect( self::page_url( array( 'flow_notice' => $notice ) ) );
		exit;
	}

	/** The request in progress belongs to the admin who started it. */
	private static function pending_key(): string {
		return 'nayvara_flow_connect_' . get_current_user_id();
	}
}
