<?php
/**
 * The few pieces of WordPress and WooCommerce that the tested classes use, as plain PHP, so that
 * the tests run without either. What needs the real thing is tried in the development shop (dev/).
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'NAYVARA_FLOW_VERSION', 'test' );
// A folder that is no checkout of the repository.
define( 'NAYVARA_FLOW_DIR', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function esc_html__( string $text, string $domain = 'default' ): string {
	return esc_html( $text );
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

/** Like WordPress: a link that is not http(s) is no link. */
function esc_url( string $url ): string {
	return 1 === preg_match( '#^https?://#i', $url ) ? htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) : '';
}

function number_format_i18n( float $number, int $decimals = 0 ): string {
	return number_format( $number, $decimals, '.', ' ' );
}

/** The shop weighs in kilograms. */
function wc_get_weight( float $weight, string $to_unit, string $from_unit = 'kg' ): float {
	$grams = array( 'g' => 1, 'kg' => 1000 );
	return $weight * $grams[ $from_unit ] / $grams[ $to_unit ];
}

class WC_Product {
	/** @var string */
	private $weight;
	/** @var bool */
	private $ships;

	public function __construct( string $weight, bool $ships = true ) {
		$this->weight = $weight;
		$this->ships  = $ships;
	}

	public function get_weight(): string {
		return $this->weight;
	}

	public function needs_shipping(): bool {
		return $this->ships;
	}
}

class WC_Order_Item_Product {
	/** @var WC_Product|false */
	private $product;
	/** @var int */
	private $quantity;

	public function __construct( $product, int $quantity = 1 ) {
		$this->product  = $product;
		$this->quantity = $quantity;
	}

	public function get_product() {
		return $this->product;
	}

	public function get_quantity(): int {
		return $this->quantity;
	}
}

class WC_Order {
	/** @var array */
	private $data;

	public function __construct( array $data = array() ) {
		$this->data = $data + array(
			'id'                => 1001,
			'number'            => '1001',
			'shipping_postcode' => '118 26',
			'shipping_country'  => 'SE',
			'shipping_street'   => 'Testgatan 1',
			'billing_postcode'  => '',
			'billing_country'   => '',
			'items'             => array(),
		);
	}

	public function has_shipping_address(): bool {
		return '' !== $this->data['shipping_street'];
	}

	public function get_id(): int {
		return $this->data['id'];
	}

	public function get_order_number(): string {
		return $this->data['number'];
	}

	public function get_shipping_postcode(): string {
		return $this->data['shipping_postcode'];
	}

	public function get_shipping_country(): string {
		return $this->data['shipping_country'];
	}

	public function get_billing_postcode(): string {
		return $this->data['billing_postcode'];
	}

	public function get_billing_country(): string {
		return $this->data['billing_country'];
	}

	public function get_items(): array {
		return $this->data['items'];
	}
}

/**
 * What the stand-ins below remember and answer with. Tests reset it.
 *
 * `http` is what the next request gets: an array with `code` and `body`, or null for no answer.
 */
final class Fake_WordPress {
	/** @var array<string,array{value:mixed,seconds:int}> */
	public static $transients = array();
	/** @var array{code:int,body:string}|null */
	public static $http = null;
	/** @var array<int,array{url:string,args:array}> */
	public static $requests = array();
	/** @var array<int,string> */
	public static $filters = array();
	/** @var string */
	public static $wp_version = '7.1';
	/** @var array<string,mixed> */
	public static $options = array();
	/** @var array<int,string> What was written to WooCommerce's log. */
	public static $log = array();
	/** @var \Throwable|null Thrown by the next request, as a plugin hooked into WordPress's requests might. */
	public static $http_throws = null;
	/** @var bool Whether this is WordPress's background run. */
	public static $cron = false;
	/** @var callable|null Called while a request is on its way, to see what happens meanwhile. */
	public static $during_request = null;

	public static function reset(): void {
		self::$transients = array();
		self::$http       = null;
		self::$requests   = array();
		self::$filters    = array();
		self::$wp_version = '7.1';
		self::$options     = array();
		self::$log         = array();
		self::$http_throws    = null;
		self::$cron           = false;
		self::$during_request = null;
		$GLOBALS['pagenow']   = 'index.php';
	}
}

class WP_Error {
	public function get_error_message(): string {
		return 'cURL error 28: Operation timed out';
	}
}

function get_option( string $name, $default_value = false ) {
	return array_key_exists( $name, Fake_WordPress::$options ) ? Fake_WordPress::$options[ $name ] : $default_value;
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, '/' );
}

function wp_json_encode( $value ) {
	return json_encode( $value );
}

function get_transient( string $name ) {
	return get_site_transient( $name );
}

function set_transient( string $name, $value, int $seconds = 0 ): bool {
	return set_site_transient( $name, $value, $seconds );
}

function delete_transient( string $name ): bool {
	unset( Fake_WordPress::$transients[ $name ] );
	return true;
}

function wp_remote_request( string $url, array $args = array() ) {
	if ( Fake_WordPress::$during_request ) {
		$during                         = Fake_WordPress::$during_request;
		Fake_WordPress::$during_request = null;
		$during();
	}
	return wp_safe_remote_get( $url, $args );
}

function wp_doing_cron(): bool {
	return Fake_WordPress::$cron;
}


final class Fake_Logger {
	public function warning( string $message, array $context = array() ): void {
		Fake_WordPress::$log[] = $context['source'] . ': ' . $message;
	}
}

function wc_get_logger(): Fake_Logger {
	return new Fake_Logger();
}

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	Fake_WordPress::$filters[] = $hook;
	return true;
}

function get_site_transient( string $name ) {
	return isset( Fake_WordPress::$transients[ $name ] ) ? Fake_WordPress::$transients[ $name ]['value'] : false;
}

function set_site_transient( string $name, $value, int $seconds = 0 ): bool {
	Fake_WordPress::$transients[ $name ] = array(
		'value'   => $value,
		'seconds' => $seconds,
	);
	return true;
}

function wp_safe_remote_get( string $url, array $args = array() ) {
	Fake_WordPress::$requests[] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( Fake_WordPress::$http_throws ) {
		throw Fake_WordPress::$http_throws;
	}
	return null === Fake_WordPress::$http ? new WP_Error() : Fake_WordPress::$http;
}

/** Like WordPress: nothing required is compatible. */
function is_wp_version_compatible( $required ): bool {
	return empty( $required ) || version_compare( Fake_WordPress::$wp_version, $required, '>=' );
}

function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}

function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) ? $response['code'] : '';
}

function wp_remote_retrieve_body( $response ): string {
	return is_array( $response ) ? $response['body'] : '';
}

require_once __DIR__ . '/../includes/class-gate.php';
require_once __DIR__ . '/../includes/class-settings.php';
require_once __DIR__ . '/../includes/class-client.php';
require_once __DIR__ . '/../includes/class-pkce.php';
require_once __DIR__ . '/../includes/class-parcel.php';
require_once __DIR__ . '/../includes/class-recommendation-view.php';
require_once __DIR__ . '/../includes/class-updater.php';

/** A gate with two slots that lives in memory, in place of the one in the shop's database. */
final class Fake_Gate extends \Nayvara\Flow\Gate {
	/** @var int */
	public $taken = 0;
	/** @var int */
	public $most = 0;

	public function enter(): ?string {
		if ( $this->taken >= 2 ) {
			return null;
		}
		++$this->taken;
		$this->most = max( $this->most, $this->taken );
		return 'slot';
	}

	public function leave( string $slot ): void {
		if ( '' !== $slot ) {
			--$this->taken;
		}
	}
}
