<?php
/**
 * The few pieces of WordPress and WooCommerce that the tested classes use, as plain PHP, so that
 * the tests run without either. What needs the real thing is tried in the development shop (dev/).
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'NAYVARA_FLOW_VERSION', 'test' );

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

require_once __DIR__ . '/../includes/class-pkce.php';
require_once __DIR__ . '/../includes/class-parcel.php';
require_once __DIR__ . '/../includes/class-recommendation-view.php';
