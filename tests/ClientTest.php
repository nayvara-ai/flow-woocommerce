<?php

use Nayvara\Flow\Client;
use Nayvara\Flow\Settings;
use PHPUnit\Framework\TestCase;

/**
 * The shop must not suffer for Flow being slow, down or strange.
 */
final class ClientTest extends TestCase {

	private const UNREACHABLE = array(
		'status' => 0,
		'body'   => array(),
	);

	/** @var Client */
	private $client;

	protected function setUp(): void {
		Fake_WordPress::reset();
		Fake_WordPress::$options[ Settings::CONNECTION ] = array(
			'api_key' => 'flow_plg_test_key',
			'api_url' => 'https://flow.nayvara.ai',
		);
		$this->client = new Client( new Settings() );
	}

	private static function answer( int $code, string $body = '{}' ): void {
		Fake_WordPress::$http = array(
			'code' => $code,
			'body' => $body,
		);
	}

	private function ask(): array {
		return $this->client->recommend( array( 'destination' => array( 'postalCode' => '11826' ) ) );
	}

	public function test_an_answer_comes_back_as_its_status_and_what_it_said(): void {
		self::answer( 200, '{"status":"NO_OPTION"}' );
		$this->assertSame(
			array(
				'status' => 200,
				'body'   => array( 'status' => 'NO_OPTION' ),
			),
			$this->ask()
		);
		$request = Fake_WordPress::$requests[0];
		$this->assertSame( 'https://flow.nayvara.ai/v1/recommendations', $request['url'] );
		$this->assertSame( 'Bearer flow_plg_test_key', $request['args']['headers']['Authorization'] );
		$this->assertSame( array(), Fake_WordPress::$transients );
		$this->assertSame( array(), Fake_WordPress::$log );
	}

	public function test_every_call_gives_up_within_seconds_and_takes_no_large_answer(): void {
		self::answer( 200 );
		$this->ask();
		$this->client->connection();
		$this->client->connect( 'code', 'verifier' );
		$this->client->disconnect();
		$this->client->revoke( 'key' );
		$this->assertCount( 5, Fake_WordPress::$requests );
		foreach ( Fake_WordPress::$requests as $request ) {
			$this->assertLessThanOrEqual( 8, $request['args']['timeout'] );
			$this->assertGreaterThan( 0, $request['args']['timeout'] );
			$this->assertSame( 65536, $request['args']['limit_response_size'] );
			$this->assertSame( 0, $request['args']['redirection'] );
		}
		// What runs without anybody pressing a button waits least.
		$this->assertSame( 5, Fake_WordPress::$requests[0]['args']['timeout'] );
		$this->assertSame( 3, Fake_WordPress::$requests[1]['args']['timeout'] );
	}

	public function test_when_flow_does_not_answer_it_is_left_alone_for_a_minute(): void {
		Fake_WordPress::$http = null;
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( 60, Fake_WordPress::$transients[ Client::PAUSED ]['seconds'] );

		// The next orders that are opened, and the settings page, don't wait for it.
		self::answer( 200, '{"status":"NO_OPTION"}' );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( self::UNREACHABLE, $this->client->connection() );
		$this->assertCount( 1, Fake_WordPress::$requests );
		// Said once in WooCommerce's log, not for every order.
		$this->assertCount( 1, Fake_WordPress::$log );
		$this->assertStringStartsWith( 'nayvara-flow: Flow did not answer (cURL error 28', Fake_WordPress::$log[0] );

		// A minute later it is asked again.
		delete_transient( Client::PAUSED );
		$this->assertSame( 200, $this->ask()['status'] );
	}

	/** @dataProvider troubles */
	public function test_a_flow_in_trouble_is_left_alone_too( int $code ): void {
		self::answer( $code, '<html>Bad gateway</html>' );
		$this->assertSame(
			array(
				'status' => $code,
				'body'   => array(),
			),
			$this->ask()
		);
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertCount( 1, Fake_WordPress::$requests );
	}

	public static function troubles(): array {
		return array( array( 500 ), array( 502 ), array( 503 ), array( 504 ), array( 429 ) );
	}

	/** @dataProvider answers_that_are_no_trouble */
	public function test_an_answer_flow_meant_does_not_stop_the_next_question( int $code ): void {
		self::answer( $code );
		$this->ask();
		$this->ask();
		$this->assertCount( 2, Fake_WordPress::$requests );
		$this->assertArrayNotHasKey( Client::PAUSED, Fake_WordPress::$transients );
	}

	public static function answers_that_are_no_trouble(): array {
		return array( array( 200 ), array( 400 ), array( 401 ), array( 404 ), array( 409 ) );
	}

	public function test_a_button_somebody_pressed_is_tried_even_then_and_ends_the_wait_when_flow_answers(): void {
		Fake_WordPress::$http = null;
		$this->ask();
		$this->assertSame( self::UNREACHABLE, $this->client->connect( 'code', 'verifier' ) );
		$this->assertSame( self::UNREACHABLE, $this->client->disconnect() );
		$this->assertCount( 3, Fake_WordPress::$requests );

		self::answer( 200, '{"apiKey":"k"}' );
		$this->assertSame( 200, $this->client->connect( 'code', 'verifier' )['status'] );
		$this->assertArrayNotHasKey( Client::PAUSED, Fake_WordPress::$transients );
		$this->assertSame( 200, $this->ask()['status'] );
	}

	public function test_something_thrown_inside_a_request_is_flow_not_answering(): void {
		Fake_WordPress::$http_throws = new \TypeError( 'another plugin broke the request' );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertArrayHasKey( Client::PAUSED, Fake_WordPress::$transients );
	}

	/** @dataProvider strange_bodies */
	public function test_what_is_not_an_object_is_an_empty_answer( string $body ): void {
		self::answer( 200, $body );
		$this->assertSame(
			array(
				'status' => 200,
				'body'   => array(),
			),
			$this->ask()
		);
	}

	public static function strange_bodies(): array {
		return array(
			'nothing'            => array( '' ),
			'a page'             => array( '<html>Sign in to the wifi</html>' ),
			'half an answer'     => array( '{"status":"RECOMMENDED","recommended":{"carrierName":"Inst' ),
			'a text'             => array( '"RECOMMENDED"' ),
			'a number'           => array( '42' ),
			'nothing in JSON'    => array( 'null' ),
		);
	}
}
