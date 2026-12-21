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
 * address or contact details: what is in the postal code field is sent only if it looks like a
 * postal code.
 */
final class Parcel {

	/** What Flow accepts as an order number. */
	private const REFERENCE = '/^[A-Za-z0-9#:._\/-]{1,64}$/';

	/** The heaviest parcel Flow answers for, in grams. */
	public const MAX_GRAMS = 1000000;

	/**
	 * The request for an order, or null when the order has no destination Flow can be told.
	 *
	 * @param \WC_Order $order The order.
	 * @param int|null  $grams The parcel's weight as somebody weighed it; null to use the products' weights.
	 * @return array|null
	 */
	public static function request( \WC_Order $order, ?int $grams = null ): ?array {
		$destination = self::destination( $order );
		if ( null === $destination ) {
			return null;
		}
		$request = array(
			'destination' => $destination,
			'reference'   => self::reference( (string) $order->get_order_number(), (string) $order->get_id() ),
		);
		$grams   = null === $grams ? self::product_grams( $order ) : $grams;
		if ( null !== $grams && $grams > 0 && $grams <= self::MAX_GRAMS ) {
			$request['parcel'] = array( 'weightGrams' => $grams );
		}
		return $request;
	}

	/**
	 * Where the order ships to: its postal code and country, or null when it has none that can be
	 * sent to Flow.
	 *
	 * The billing address counts only for an order with no shipping address at all, as in shops
	 * that don't ask for one. Half a shipping address is not filled in from the billing address:
	 * that could be another town, or another country.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{postalCode:string,countryCode:string}|null
	 */
	public static function destination( \WC_Order $order ): ?array {
		$postcode = trim( (string) $order->get_shipping_postcode() );
		$country  = trim( (string) $order->get_shipping_country() );
		if ( '' === $postcode && '' === $country && ! $order->has_shipping_address() ) {
			$postcode = trim( (string) $order->get_billing_postcode() );
			$country  = trim( (string) $order->get_billing_country() );
		}
		if ( ! self::is_postal_code( $postcode, $country ) ) {
			return null;
		}
		return array(
			'postalCode'  => $postcode,
			'countryCode' => strtoupper( $country ),
		);
	}

	/**
	 * Whether a value looks like a postal code of a country, by the rule Flow has. A name, an
	 * email address or a street typed into the wrong field must not leave the shop, so what
	 * doesn't look like a postal code is never sent.
	 *
	 * @param string $postcode The postal code as the order has it.
	 * @param string $country  The country code as the order has it.
	 */
	public static function is_postal_code( string $postcode, string $country ): bool {
		$country = strtoupper( $country );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return false;
		}
		// As people write them: "118 26", "SW1A 1AA", "00-950". Not several words.
		if ( strlen( $postcode ) > 16 || preg_match_all( '/[\s-]+/', $postcode ) > 1 ) {
			return false;
		}
		$compact = strtoupper( (string) preg_replace( '/[\s-]/', '', $postcode ) );
		if ( 'SE' === $country ) {
			return 1 === preg_match( '/^[0-9]{5}$/', $compact );
		}
		// Bermuda's are the only ones without a digit.
		if ( 'BM' === $country && 1 === preg_match( '/^[A-Z]{4}$/', $compact ) ) {
			return true;
		}
		return 1 === preg_match( '/^(?=.*[0-9])[A-Z0-9]{2,10}$/', $compact );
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
	 * What the order's products weigh together, in grams. Null when something that ships has no
	 * known weight: half a weight would be worse than none.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function product_grams( \WC_Order $order ): ?int {
		$grams = 0.0;
		$found = false;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || (int) $item->get_quantity() <= 0 ) {
				continue;
			}
			$product = $item->get_product();
			// A product that has since been deleted from the shop: nobody knows what it weighs.
			if ( ! $product instanceof \WC_Product ) {
				return null;
			}
			if ( ! $product->needs_shipping() ) {
				continue;
			}
			$weight = $product->get_weight();
			if ( '' === $weight || ! is_numeric( $weight ) || (float) $weight <= 0 ) {
				return null;
			}
			$found  = true;
			$grams += (float) wc_get_weight( (float) $weight, 'g' ) * (int) $item->get_quantity();
		}
		return $found ? (int) round( $grams ) : null;
	}

	/**
	 * Whether anything in the order is sent in a parcel.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function ships( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product || (int) $item->get_quantity() <= 0 ) {
				continue;
			}
			$product = $item->get_product();
			// A product that has since been deleted: assume it was something to send.
			if ( ! $product instanceof \WC_Product || $product->needs_shipping() ) {
				return true;
			}
		}
		return false;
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
