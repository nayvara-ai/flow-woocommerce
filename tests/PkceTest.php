<?php

use Nayvara\Flow\Pkce;
use PHPUnit\Framework\TestCase;

final class PkceTest extends TestCase {

	public function test_challenge_is_the_one_flow_computes(): void {
		// The example in RFC 7636, appendix B.
		$this->assertSame(
			'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
			Pkce::challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' )
		);
	}

	public function test_a_challenge_is_what_flow_accepts_as_one(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', Pkce::challenge( Pkce::random( 64 ) ) );
		}
	}

	public function test_random_is_letters_and_digits_and_new_each_time(): void {
		$one = Pkce::random( 64 );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9]{64}$/', $one );
		$this->assertNotSame( $one, Pkce::random( 64 ) );
	}
}
