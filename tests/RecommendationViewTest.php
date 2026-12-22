<?php

use Nayvara\Flow\Recommendation_View;
use PHPUnit\Framework\TestCase;

final class RecommendationViewTest extends TestCase {

	private const ALL     = array(
		'alternatives' => true,
		'reasons'      => true,
	);
	private const CONTEXT = array(
		'flow_url'     => 'https://flow.example',
		'settings_url' => 'https://shop.example/wp-admin/admin.php?page=nayvara-flow',
	);

	private static function option( string $carrier, int $quality, array $extra = array() ): array {
		return $extra + array(
			'carrier'          => strtolower( $carrier ),
			'carrierName'      => $carrier,
			'service'          => strtolower( $carrier ) . '.service_point',
			'serviceName'      => $carrier . ' service point',
			'point'            => array(
				'id'          => strtolower( $carrier ) . ':1',
				'externalId'  => 'P' . $quality,
				'name'        => $carrier . ' point',
				'type'        => 'LOCKER',
				'street'      => 'Testgatan 1',
				'postalCode'  => '11826',
				'city'        => 'Stockholm',
				'countryCode' => 'SE',
			),
			'distanceMeters'   => 224,
			'quality'          => $quality,
			'openHoursPerWeek' => 168,
			'rated'            => false,
		);
	}

	private static function answer( ?array $alternatives = null, array $extra = array() ): array {
		return array(
			'status' => 200,
			'body'   => $extra + array(
				'id'                   => 'rec_1',
				'status'               => 'RECOMMENDED',
				'destinationPrecision' => 'POSTAL_CODE',
				'weightAssumed'        => false,
				'unavailable'          => array(),
				'recommended'          => self::option( 'Bring', 81 ),
				'alternatives'         => null === $alternatives
					? array(
						self::option(
							'PostNord',
							62,
							array(
								'cost'             => 'LOWER',
								'distanceMeters'   => 1840,
								'openHoursPerWeek' => 65,
							)
						),
					)
					: $alternatives,
			),
		);
	}

	public function test_shows_the_recommended_point_first_then_the_other_carriers(): void {
		$html = Recommendation_View::render( self::answer(), self::ALL, self::CONTEXT );

		// The service is called "Bring service point": the carrier's name is not said twice.
		$this->assertStringContainsString( '<strong>Bring</strong> <span>service point</span>', $html );
		$this->assertStringContainsString( 'Testgatan 1, 11826 Stockholm', $html );
		$this->assertStringContainsString( 'Pickup point ID: P81', $html );
		$this->assertLessThan( strpos( $html, 'PostNord' ), strpos( $html, 'Bring' ) );
		$this->assertSame( 1, substr_count( $html, 'nayvara-flow-option--recommended' ) );

		$this->assertStringContainsString( 'About 220 m from', $html );
		$near = self::answer( array() );
		$near['body']['recommended']['distanceMeters'] = 0;
		$this->assertStringContainsString( 'Less than 100 m from', Recommendation_View::render( $near, self::ALL, self::CONTEXT ) );
		$this->assertStringContainsString( 'About 1.8 km from', $html );
		$this->assertStringContainsString( 'Open around the clock', $html );
		$this->assertStringContainsString( 'Open 65 hours a week', $html );
		$this->assertStringContainsString( 'Not the cheapest to ship, but the pickup point is better.', $html );
		$this->assertStringContainsString( 'Lower shipping cost, but a worse pickup point.', $html );
		$this->assertStringContainsString( 'href="https://flow.example"', $html );
	}

	public function test_shows_what_the_shop_chose_to_show(): void {
		$brief = Recommendation_View::render(
			self::answer(),
			array(
				'alternatives' => false,
				'reasons'      => false,
			),
			self::CONTEXT
		);
		$this->assertStringContainsString( 'Bring', $brief );
		$this->assertStringContainsString( 'Pickup point ID: P81', $brief );
		$this->assertStringNotContainsString( 'PostNord', $brief );
		$this->assertStringNotContainsString( 'shipping cost', $brief );
		$this->assertStringNotContainsString( 'About', $brief );

		$ranking = Recommendation_View::render(
			self::answer(),
			array(
				'alternatives' => true,
				'reasons'      => false,
			),
			self::CONTEXT
		);
		$this->assertStringContainsString( 'PostNord', $ranking );
		$this->assertStringNotContainsString( 'shipping cost', $ranking );
	}

	/**
	 * @dataProvider reasons
	 */
	public function test_says_why_in_words( array $alternatives, string $why ): void {
		$html = Recommendation_View::render( self::answer( $alternatives ), self::ALL, self::CONTEXT );
		$this->assertStringContainsString( $why, $html );
	}

	public static function reasons(): array {
		$other = static function ( int $quality, string $cost ): array {
			return self::option( 'PostNord', $quality, array( 'cost' => $cost ) );
		};
		return array(
			'the only carrier'        => array( array(), 'The only one of your carriers that can take this parcel' ),
			'cheapest and best point' => array( array( $other( 62, 'HIGHER' ) ), 'None of your other carriers ships it for less, and none has a better pickup point.' ),
			'dearer, better point'    => array( array( $other( 62, 'LOWER' ) ), 'Not the cheapest to ship, but the pickup point is better.' ),
			'cheaper, worse point'    => array( array( $other( 90, 'HIGHER' ) ), 'Another carrier has a better pickup point' ),
			'other: dearer and worse' => array( array( $other( 62, 'HIGHER' ) ), 'Higher shipping cost, and a worse pickup point.' ),
			'other: better, dearer'   => array( array( $other( 90, 'HIGHER' ) ), 'A better pickup point, but a higher shipping cost.' ),
			'other: same and same'    => array( array( $other( 81, 'SAME' ) ), 'Same shipping cost and as good a pickup point.' ),
		);
	}

	public function test_never_shows_an_amount_whatever_flow_sends(): void {
		// Flow doesn't send prices. If it ever did, the widget still wouldn't show them.
		$answer                                      = self::answer();
		$answer['body']['recommended']['priceExVat'] = array(
			'amountMinor' => 5300,
			'currency'    => 'SEK',
		);
		$answer['body']['recommended']['landedCost'] = 61.25;
		$html                                        = Recommendation_View::render( $answer, self::ALL, self::CONTEXT );
		$this->assertDoesNotMatchRegularExpression( '/5300|61[.,]25|SEK|kr\b/', $html );
	}

	public function test_escapes_everything_flow_sends(): void {
		$evil   = '<script>alert(1)</script>';
		$answer = self::answer(
			array(
				self::option(
					$evil,
					62,
					array(
						'cost'        => 'LOWER',
						'serviceName' => $evil,
					)
				),
			),
			array(
				'unavailable' => array(
					array(
						'carrierName' => $evil,
						'serviceName' => $evil,
						'reason'      => 'TOO_HEAVY',
					),
				),
			)
		);
		$answer['body']['recommended']['point']['name']       = $evil;
		$answer['body']['recommended']['point']['street']     = $evil;
		$answer['body']['recommended']['point']['externalId'] = $evil;
		$answer['body']['recommended']['distanceMeters']      = $evil;
		$answer['body']['recommended']['quality']             = array( $evil );

		$html = Recommendation_View::render( $answer, self::ALL, array( 'flow_url' => 'javascript:alert(1)' ) + self::CONTEXT );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_says_which_services_cant_take_the_parcel(): void {
		$unavailable = array(
			'unavailable' => array(
				array(
					'carrierName' => 'PostNord',
					'serviceName' => 'PostNord service point',
					'reason'      => 'TOO_HEAVY',
				),
				array(
					'carrierName' => 'DHL',
					'serviceName' => 'Parcel locker',
					'reason'      => 'NO_PICKUP_POINT',
				),
			),
		);
		$html        = Recommendation_View::render( self::answer( array(), $unavailable ), self::ALL, self::CONTEXT );
		$this->assertStringContainsString( 'PostNord service point: the parcel is too heavy', $html );
		$this->assertStringContainsString( 'DHL Parcel locker: no pickup point near this postal code', $html );
	}

	public function test_asks_for_the_weight_when_flow_had_to_assume_one(): void {
		$html = Recommendation_View::render( self::answer( null, array( 'weightAssumed' => true ) ), self::ALL, self::CONTEXT );
		$this->assertStringContainsString( 'No weight is known for this parcel', $html );
		$this->assertStringNotContainsString( 'No weight is known', Recommendation_View::render( self::answer(), self::ALL, self::CONTEXT ) );
	}

	public function test_says_when_the_distances_are_rough(): void {
		$rough = Recommendation_View::render( self::answer( null, array( 'destinationPrecision' => 'POSTAL_AREA' ) ), self::ALL, self::CONTEXT );
		$this->assertStringContainsString( 'the distances are rough', $rough );
		$this->assertStringNotContainsString( 'the distances are rough', Recommendation_View::render( self::answer(), self::ALL, self::CONTEXT ) );
	}

	public function test_says_when_there_is_nothing_to_recommend(): void {
		$none = static function ( string $reason ): array {
			return array(
				'status' => 200,
				'body'   => array(
					'status'      => 'NO_OPTION',
					'reason'      => $reason,
					'unavailable' => array(),
				),
			);
		};
		$this->assertStringContainsString( 'doesn’t know this postal code', Recommendation_View::render( $none( 'UNKNOWN_POSTAL_CODE' ), self::ALL, self::CONTEXT ) );
		$this->assertStringContainsString( 'None of your carriers has a pickup point', Recommendation_View::render( $none( 'NO_PICKUP_POINT' ), self::ALL, self::CONTEXT ) );
	}

	public function test_says_what_went_wrong_and_who_can_fix_it(): void {
		$problem = static function ( int $status, string $reason = '', array $context = self::CONTEXT ): string {
			$body = '' === $reason ? array() : array( 'data' => array( 'reason' => $reason ) );
			return Recommendation_View::render(
				array(
					'status' => $status,
					'body'   => $body,
				),
				self::ALL,
				$context
			);
		};
		$this->assertStringContainsString( 'could not be reached', $problem( 0 ) );
		$this->assertStringContainsString( 'set up in Flow first', $problem( 409, 'NO_CARRIER_SETUP' ) );
		$this->assertStringContainsString( 'href="https://flow.example"', $problem( 409, 'NO_PREFERENCES' ) );
		$this->assertStringContainsString( 'postal code is not one Flow can read', $problem( 400, 'INVALID_DESTINATION' ) );
		$this->assertStringContainsString( 'could not answer just now', $problem( 500 ) );
		$this->assertStringContainsString( 'could not answer just now', $problem( 429 ) );

		// Somebody who packs orders is told to ask; an administrator gets the link.
		$this->assertStringContainsString( 'page=nayvara-flow', $problem( 401 ) );
		$packer = $problem( 401, '', array( 'settings_url' => '' ) + self::CONTEXT );
		$this->assertStringContainsString( 'An administrator has to connect the shop again', $packer );
		$this->assertStringNotContainsString( '<a ', $packer );
	}

	private static function shown( array $body ): string {
		return Recommendation_View::render(
			array(
				'status' => 200,
				'body'   => $body,
			),
			self::ALL,
			self::CONTEXT
		);
	}

	public function test_an_answer_newer_than_the_plugin_asks_for_an_update(): void {
		$this->assertStringContainsString( 'Update the plugin', self::shown( array( 'status' => 'SOMETHING_NEW' ) ) );
	}

	/** @dataProvider not_answers */
	public function test_what_is_not_an_answer_from_flow_is_never_shown_as_one( array $body ): void {
		$html = self::shown( $body );
		$this->assertStringContainsString( 'Flow could not answer just now', $html );
		$this->assertStringNotContainsString( 'Recommended', $html );
		$this->assertStringNotContainsString( 'Update the plugin', $html );
		$this->assertFalse(
			Recommendation_View::understands(
				array(
					'status' => 200,
					'body'   => $body,
				)
			)
		);
	}

	public static function not_answers(): array {
		return array(
			'nothing, as for a page a proxy put in its place' => array( array() ),
			'no recommendation in it'                         => array( array( 'status' => 'RECOMMENDED' ) ),
			'no status'                                       => array( array( 'recommended' => 'x' ) ),
			'a carrier without a pickup point'                => array(
				array(
					'status'      => 'RECOMMENDED',
					'recommended' => array( 'carrierName' => 'Bring' ),
				),
			),
			'a pickup point without a carrier'                => array(
				array(
					'status'      => 'RECOMMENDED',
					'recommended' => array( 'point' => array( 'name' => 'Kiosken' ) ),
				),
			),
			'everything of the wrong kind'                    => array(
				array(
					'status'               => 'RECOMMENDED',
					'recommended'          => array(
						'carrierName'      => array( 'x' ),
						'serviceName'      => array( 'a' => 1 ),
						'point'            => 'nope',
						'quality'          => 'high',
						'distanceMeters'   => array(),
						'openHoursPerWeek' => array(),
					),
					'alternatives'         => 'none',
					'unavailable'          => array( 1, 'a', array( 'carrierName' => null, 'reason' => array() ) ),
					'destinationPrecision' => array(),
					'weightAssumed'        => 'yes',
				),
			),
			'a status that is no text'                        => array( array( 'status' => array( 'RECOMMENDED' ) ) ),
			'a carrier whose name is not a word'              => array(
				array(
					'status'      => 'RECOMMENDED',
					'recommended' => array(
						'carrierName' => true,
						'point'       => array( 'name' => 'Kiosken' ),
					),
				),
			),
			'a pickup point whose name is a number'           => array(
				array(
					'status'      => 'RECOMMENDED',
					'recommended' => array(
						'carrierName' => 'Bring',
						'point'       => array( 'name' => 0 ),
					),
				),
			),
			'names of nothing but spaces'                     => array(
				array(
					'status'      => 'RECOMMENDED',
					'recommended' => array(
						'carrierName' => '  ',
						'point'       => array( 'name' => "\t" ),
					),
				),
			),
		);
	}

	public function test_a_long_list_from_flow_does_not_become_a_long_page(): void {
		$others = array();
		for ( $i = 0; $i < 400; $i++ ) {
			$others[] = self::option( 'Carrier' . $i, 50, array( 'cost' => 'HIGHER' ) );
		}
		$unavailable = array_fill(
			0,
			400,
			array(
				'carrierName' => 'DSV',
				'serviceName' => 'DSV service point',
				'reason'      => 'TOO_HEAVY',
			)
		);
		$html        = Recommendation_View::render( self::answer( $others, array( 'unavailable' => $unavailable ) ), self::ALL, self::CONTEXT );
		$this->assertSame( 1 + 12, substr_count( $html, 'class="nayvara-flow-option' ) - substr_count( $html, 'nayvara-flow-option__' ) );
		$this->assertSame( 12, substr_count( $html, 'the parcel is too heavy' ) );
	}

	public function test_other_carriers_that_name_nothing_are_left_out(): void {
		$html = Recommendation_View::render(
			self::answer( array( array(), array( 'carrierName' => 'Ghost' ), 'x', self::option( 'PostNord', 62, array( 'cost' => 'LOWER' ) ) ) ),
			self::ALL,
			self::CONTEXT
		);
		$this->assertStringContainsString( 'PostNord', $html );
		$this->assertStringNotContainsString( 'Ghost', $html );
		$this->assertSame( 2, substr_count( $html, 'nayvara-flow-option__carrier' ) );
	}

	public function test_odd_parts_of_a_real_answer_are_left_out_without_a_word(): void {
		$answer                                    = self::answer();
		$answer['body']['alternatives']            = 'none';
		$answer['body']['unavailable']             = array( 1, 'a', array( 'carrierName' => null, 'reason' => array() ) );
		$answer['body']['destinationPrecision']    = array();
		$answer['body']['recommended']['quality']  = array();
		$answer['body']['recommended']['point']    = array( 'name' => 'Kiosken', 'street' => array(), 'city' => null );
		$answer['body']['recommended']['cost']     = array();
		$html                                      = Recommendation_View::render( $answer, self::ALL, self::CONTEXT );
		$this->assertStringContainsString( 'Kiosken', $html );
		// A service without a name is not listed as one that can't take the parcel.
		$this->assertStringNotContainsString( 'Can’t take this parcel', $html );
		$this->assertTrue( Recommendation_View::understands( $answer ) );

		$nothing = array(
			'status' => 200,
			'body'   => array(
				'status'      => 'NO_OPTION',
				'reason'      => array( 'x' ),
				'unavailable' => 'x',
			),
		);
		$this->assertStringContainsString( 'None of your carriers', Recommendation_View::render( $nothing, self::ALL, self::CONTEXT ) );
		$this->assertTrue( Recommendation_View::understands( $nothing ) );
	}

	/** @dataProvider failures */
	public function test_a_failure_is_not_worth_keeping( array $answer ): void {
		$this->assertFalse( Recommendation_View::understands( $answer ) );
		// And says something a packer can act on, whatever came with it.
		$this->assertStringContainsString( 'nayvara-flow-message', Recommendation_View::render( $answer, self::ALL, self::CONTEXT ) );
	}

	public static function failures(): array {
		$good = self::answer()['body'];
		return array(
			'not reached'               => array( array( 'status' => 0, 'body' => array() ) ),
			'an error with a good body' => array( array( 'status' => 500, 'body' => $good ) ),
			'no status'                 => array( array( 'body' => $good ) ),
			'a body that is no list'    => array( array( 'status' => 200, 'body' => 'x' ) ),
			'an error of an odd shape'  => array( array( 'status' => 400, 'body' => array( 'data' => 'text' ) ) ),
			'nothing'                   => array( array() ),
		);
	}
}
