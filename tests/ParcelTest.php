<?php

use Nayvara\Flow\Parcel;
use PHPUnit\Framework\TestCase;

final class ParcelTest extends TestCase {

	private static function item( string $weight, int $quantity = 1, bool $ships = true ): WC_Order_Item_Product {
		return new WC_Order_Item_Product( new WC_Product( $weight, $ships ), $quantity );
	}

	public function test_sends_the_postal_code_weight_and_order_number_and_nothing_else(): void {
		$order = new WC_Order( array( 'items' => array( self::item( '0.2', 2 ), self::item( '0.7' ) ) ) );
		$this->assertSame(
			array(
				'destination' => array(
					'postalCode'  => '118 26',
					'countryCode' => 'SE',
				),
				'reference'   => '1001',
				'parcel'      => array( 'weightGrams' => 1100 ),
			),
			Parcel::request( $order )
		);
	}

	public function test_uses_the_billing_address_of_a_shop_without_shipping_addresses(): void {
		$order   = new WC_Order(
			array(
				'shipping_postcode' => '',
				'shipping_country'  => '',
				'shipping_street'   => '',
				'billing_postcode'  => '411 03',
				'billing_country'   => 'se',
			)
		);
		$request = Parcel::request( $order );
		$this->assertSame(
			array(
				'postalCode'  => '411 03',
				'countryCode' => 'SE',
			),
			$request['destination']
		);
	}

	public function test_does_not_fill_half_a_shipping_address_from_the_billing_address(): void {
		// Ships to Norway, paid from Sweden: a Swedish pickup point would be wrong.
		$billing = array(
			'billing_postcode' => '411 03',
			'billing_country'  => 'SE',
		);
		$this->assertNull( Parcel::request( new WC_Order( array( 'shipping_postcode' => '' ) + array( 'shipping_country' => 'NO' ) + $billing ) ) );
		$this->assertNull( Parcel::request( new WC_Order( array( 'shipping_country' => '' ) + $billing ) ) );
		// A street and nothing else.
		$street = array(
			'shipping_postcode' => '',
			'shipping_country'  => '',
		);
		$this->assertNull( Parcel::request( new WC_Order( $street + $billing ) ) );
	}

	public function test_has_nothing_to_ask_for_an_order_without_a_postal_code(): void {
		$order = new WC_Order(
			array(
				'shipping_postcode' => '',
				'shipping_country'  => '',
				'shipping_street'   => '',
			)
		);
		$this->assertNull( Parcel::request( $order ) );
	}

	/**
	 * @dataProvider not_postal_codes
	 */
	public function test_never_sends_what_is_not_a_postal_code( string $postcode, string $country ): void {
		$order = new WC_Order(
			array(
				'shipping_postcode' => $postcode,
				'shipping_country'  => $country,
			)
		);
		$this->assertNull( Parcel::request( $order ) );
	}

	public static function not_postal_codes(): array {
		return array(
			'a name'                   => array( 'Anna Berg', 'SE' ),
			'an email address'         => array( 'anna@example.com', 'NO' ),
			'a street'                 => array( 'Main St 12', 'GB' ),
			'a street, Swedish'        => array( 'Testgatan 1', 'SE' ),
			'a phone number'           => array( '070-000 00 00', 'DK' ),
			'a town'                   => array( 'Oslo', 'NO' ),
			'four digits in Sweden'    => array( '1182', 'SE' ),
			'a country name'           => array( '118 26', 'Sweden' ),
			'no country'               => array( '118 26', '' ),
			'something far too long'   => array( '12345678901234567', 'DE' ),
		);
	}

	/**
	 * @dataProvider postal_codes
	 */
	public function test_sends_postal_codes_as_countries_write_them( string $postcode, string $country ): void {
		$this->assertTrue( Parcel::is_postal_code( $postcode, $country ), "$postcode, $country" );
	}

	public static function postal_codes(): array {
		return array(
			array( '118 26', 'SE' ),
			array( '11826', 'se' ),
			array( '0150', 'NO' ),
			array( 'SW1A 1AA', 'GB' ),
			array( 'TKCA 1ZZ', 'TC' ),
			array( '1234 AB', 'NL' ),
			array( '00-950', 'PL' ),
			array( '12345-6789', 'US' ),
			array( 'K1A 0B1', 'CA' ),
			array( 'D02 AF30', 'IE' ),
			// Bermuda's post office boxes: the only postal codes without a digit.
			array( 'HM GX', 'BM' ),
		);
	}

	public function test_leaves_the_weight_out_when_a_product_has_none(): void {
		$order = new WC_Order( array( 'items' => array( self::item( '0.2' ), self::item( '' ) ) ) );
		$this->assertNull( Parcel::product_grams( $order ) );
		$this->assertArrayNotHasKey( 'parcel', Parcel::request( $order ) );
	}

	public function test_does_not_weigh_what_is_not_sent(): void {
		$order = new WC_Order( array( 'items' => array( self::item( '0.4' ), self::item( '', 1, false ) ) ) );
		$this->assertSame( 400, Parcel::product_grams( $order ) );

		$nothing = new WC_Order( array( 'items' => array( self::item( '', 1, false ) ) ) );
		$this->assertNull( Parcel::product_grams( $nothing ) );
	}

	public function test_does_not_guess_the_weight_of_a_product_that_was_deleted(): void {
		// A light shirt and something that is no longer in the shop: not a 200 g parcel.
		$gone  = new WC_Order_Item_Product( false, 1 );
		$order = new WC_Order( array( 'items' => array( self::item( '0.2' ), $gone ) ) );
		$this->assertNull( Parcel::product_grams( $order ) );
		$this->assertTrue( Parcel::ships( new WC_Order( array( 'items' => array( $gone ) ) ) ) );
	}

	public function test_a_line_with_none_left_counts_for_nothing(): void {
		// All of it refunded: no weight, and its missing weight is no reason to know none.
		$order = new WC_Order( array( 'items' => array( self::item( '0.4' ), self::item( '', 0 ) ) ) );
		$this->assertSame( 400, Parcel::product_grams( $order ) );
		$this->assertFalse( Parcel::ships( new WC_Order( array( 'items' => array( self::item( '0.4', 0 ) ) ) ) ) );
	}

	public function test_an_order_with_nothing_to_send_has_no_parcel(): void {
		$this->assertFalse( Parcel::ships( new WC_Order() ) );
		$this->assertFalse( Parcel::ships( new WC_Order( array( 'items' => array( self::item( '', 1, false ) ) ) ) ) );
		$this->assertTrue( Parcel::ships( new WC_Order( array( 'items' => array( self::item( '', 1, false ), self::item( '0.2' ) ) ) ) ) );
	}

	public function test_a_weighed_parcel_goes_before_the_products_weights(): void {
		$order   = new WC_Order( array( 'items' => array( self::item( '0.2' ) ) ) );
		$request = Parcel::request( $order, 1500 );
		$this->assertSame( 1500, $request['parcel']['weightGrams'] );
	}

	public function test_reads_a_weight_as_people_type_it(): void {
		$this->assertSame( 1200, Parcel::typed_grams( '1.2' ) );
		$this->assertSame( 1200, Parcel::typed_grams( ' 1,2 ' ) );
		$this->assertSame( 3000, Parcel::typed_grams( '3' ) );
		foreach ( array( '', 'heavy', '0', '-1', '1.2.3', '1001' ) as $typed ) {
			$this->assertNull( Parcel::typed_grams( $typed ), $typed );
		}
	}

	public function test_sends_the_order_id_when_the_order_number_could_be_anything(): void {
		$this->assertSame( '#1001', Parcel::reference( '#1001', '7' ) );
		$this->assertSame( 'SE-2026/0042', Parcel::reference( 'SE-2026/0042', '7' ) );
		// A shop can put anything in an order number. Flow gets one only when it looks like one.
		$this->assertSame( '7', Parcel::reference( 'Anna Berg 1001', '7' ) );
		$this->assertSame( '7', Parcel::reference( 'anna@example.com', '7' ) );
		$this->assertSame( '7', Parcel::reference( '', '7' ) );
		$this->assertSame( '7', Parcel::reference( str_repeat( '1', 65 ), '7' ) );
	}
}
