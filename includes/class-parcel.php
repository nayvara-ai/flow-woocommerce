<?php
/**
 * What the plugin tells Flow about an order.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * Only where the parcel goes, what it weighs and the order's number. Never a name, a street
 * address or contact details.
 */
final class Parcel {

	/** What Flow accepts as an order number. */
	private const REFERENCE = '/^[A-Za-z0-9#:._\/-]{1,64}$/';

	/** The heaviest parcel Flow answers for, in grams. */
	public const MAX_GRAMS = 1000000;

	/**
	 * The request for an order, or null when the order has nowhere to ship to.
	 *
	 * @param \WC_Order $order The order.
	 * @param int|null  $grams The parcel's weight as somebody weighed it; null to use the products' weights.
	 * @return array|null
	 */
	public static function request( \WC_Order $order, ?int $grams = null ): ?array {
		$postcode = $order->get_shipping_postcode();
		$country  = $order->get_shipping_country();
		if ( '' === $postcode || '' === $country ) {
			// Shops that don't ask for a separate shipping address.
			$postcode = $order->get_billing_postcode();
			$country  = $order->get_billing_country();
		}
		if ( '' === $postcode || '' === $country ) {
			return null;
		}

		$request = array(
			'destination' => array(
				'postalCode'  => $postcode,
				'countryCode' => $country,
			),
			'reference'   => self::reference( (string) $order->get_order_number(), (string) $order->get_id() ),
		);
		$grams   = null === $grams ? self::product_grams( $order ) : $grams;
		if ( null !== $grams && $grams > 0 && $grams <= self::MAX_GRAMS ) {
			$request['parcel'] = array( 'weightGrams' => $grams );
		}
		return $request;
	}

	/**
	 * The order's number if Flow accepts it as one, else the order's id. A shop can format its
	 * order numbers freely; the id is always digits.
	 *
	 * @param string $number The order number.
	 * @param string $id     The order id.
	 */
	public static function reference( string $number, string $id ): string {
		return 1 === preg_match( self::REFERENCE, $number ) ? $number : $id;
	}

	/**
	 * What the order's products weigh together, in grams. Null when a product that ships has no
	 * weight: half a weight would be worse than none.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function product_grams( \WC_Order $order ): ?int {
		$grams = 0.0;
		$found = false;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) {
				continue;
			}
			$weight = $product->get_weight();
			if ( '' === $weight || ! is_numeric( $weight ) || (float) $weight <= 0 ) {
				return null;
			}
			$found  = true;
			$grams += (float) wc_get_weight( (float) $weight, 'g' ) * max( 0, (int) $item->get_quantity() );
		}
		return $found ? (int) round( $grams ) : null;
	}

	/**
	 * A weight somebody typed, in the shop's weight unit, as whole grams. Null when it is not a
	 * weight Flow answers for.
	 *
	 * @param string $typed What was typed: "1.2" or "1,2".
	 */
	public static function typed_grams( string $typed ): ?int {
		$typed = str_replace( ',', '.', trim( $typed ) );
		if ( '' === $typed || ! is_numeric( $typed ) ) {
			return null;
		}
		$grams = (int) round( (float) wc_get_weight( (float) $typed, 'g' ) );
		return $grams > 0 && $grams <= self::MAX_GRAMS ? $grams : null;
	}
}
