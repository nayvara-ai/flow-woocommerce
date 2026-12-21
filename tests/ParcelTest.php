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
				'billing_postcode'  => '411 03',
				'billing_country'   => 'SE',
			)
		);
		$request = Parcel::request( $order );
		$this->assertSame( '411 03', $request['destination']['postalCode'] );
	}

	public function test_has_nothing_to_ask_for_an_order_without_a_postal_code(): void {
		$order = new WC_Order(
			array(
				'shipping_postcode' => '',
				'shipping_country'  => '',
			)
		);
		$this->assertNull( Parcel::request( $order ) );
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
