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

	private const NO_OPTION = '{"status":"NO_OPTION"}';

	/** @var Client */
	private $client;

	/** @var Fake_Gate */
	private $gate;

	protected function setUp(): void {
		Fake_WordPress::reset();
		Fake_WordPress::$options[ Settings::CONNECTION ] = array(
			'api_key' => 'flow_plg_test_key',
			'api_url' => 'https://flow.nayvara.ai',
		);
		$this->gate   = new Fake_Gate();
		$this->client = new Client( new Settings(), $this->gate );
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

	private static function paused(): bool {
		return isset( Fake_WordPress::$transients[ Client::PAUSED ] );
	}

	public function test_an_answer_comes_back_as_its_status_and_what_it_said(): void {
		self::answer( 200, self::NO_OPTION );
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
			$this->assertSame( 65537, $request['args']['limit_response_size'] );
			$this->assertSame( 0, $request['args']['redirection'] );
			// An answer that is not compressed can't unpack into a larger one.
			$this->assertSame( 'identity', $request['args']['headers']['Accept-Encoding'] );
		}
		// What runs without anybody pressing a button waits least.
		$this->assertSame( 5, Fake_WordPress::$requests[0]['args']['timeout'] );
		$this->assertSame( 3, Fake_WordPress::$requests[1]['args']['timeout'] );
	}

	public function test_an_answer_over_the_limit_is_no_answer(): void {
		self::answer( 200, '{"status":"NO_OPTION","pad":"' . str_repeat( 'a', 65536 ) . '"}' );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertTrue( self::paused() );
	}

	public function test_only_two_requests_wait_for_flow_at_once(): void {
		self::answer( 200, self::NO_OPTION );
		$others = array();
		// While the first question is on its way to Flow, three more orders are opened.
		Fake_WordPress::$during_request = function () use ( &$others ) {
			Fake_WordPress::$during_request = function () use ( &$others ) {
				$others[] = $this->ask();
				$others[] = $this->ask();
			};
			$others[] = $this->ask();
		};
		$this->assertSame( 200, $this->ask()['status'] );

		$this->assertSame( 200, $others[2]['status'] );
		$busy = self::UNREACHABLE + array( 'busy' => true );
		$this->assertSame( array( $busy, $busy ), array( $others[0], $others[1] ) );
		$this->assertSame( 2, $this->gate->most );
		$this->assertCount( 2, Fake_WordPress::$requests );
		// Being told to come back is not Flow failing.
		$this->assertFalse( self::paused() );
		// Every place is given back.
		$this->assertSame( 0, $this->gate->taken );
	}

	public function test_a_place_is_given_back_whatever_happens_to_the_request(): void {
		Fake_WordPress::$http = null;
		$this->ask();
		$this->assertSame( 0, $this->gate->taken );

		delete_transient( Client::PAUSED );
		Fake_WordPress::$http_throws = new \RuntimeException( 'boom' );
		$this->ask();
		$this->assertSame( 0, $this->gate->taken );
	}

	public function test_the_settings_page_and_the_buttons_take_no_place(): void {
		self::answer( 200 );
		$this->gate->taken = 2;
		$this->assertSame( 200, $this->client->connection()['status'] );
		$this->assertSame( 200, $this->client->connect( 'code', 'verifier' )['status'] );
		$this->assertSame( 200, $this->client->disconnect()['status'] );
		$this->assertSame( 2, $this->gate->taken );
	}

	public function test_when_flow_does_not_answer_it_is_left_alone_for_a_minute(): void {
		Fake_WordPress::$http = null;
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( 60, Fake_WordPress::$transients[ Client::PAUSED ]['seconds'] );
		$this->assertEqualsWithDelta( time() + 60, Fake_WordPress::$transients[ Client::PAUSED ]['value'], 2 );

		// The next orders that are opened, and the settings page, don't wait for it.
		self::answer( 200, self::NO_OPTION );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( self::UNREACHABLE, $this->client->connection() );
		$this->assertCount( 1, Fake_WordPress::$requests );
		$this->assertSame( 1, $this->gate->most, 'only the first took a place' );
		// Said once in WooCommerce's log, not for every order.
		$this->assertCount( 1, Fake_WordPress::$log );
		$this->assertStringStartsWith( 'nayvara-flow: Flow did not answer (cURL error 28', Fake_WordPress::$log[0] );

		// When the minute is over it is asked again.
		Fake_WordPress::$transients[ Client::PAUSED ]['value'] = time() - 1;
		$this->assertSame( 200, $this->ask()['status'] );
	}

	public function test_two_requests_that_fail_together_are_one_line_in_the_log(): void {
		Fake_WordPress::$http           = null;
		Fake_WordPress::$during_request = function () {
			$this->ask();
		};
		$this->ask();
		$this->assertCount( 2, Fake_WordPress::$requests );
		$this->assertCount( 1, Fake_WordPress::$log );
	}

	/** @dataProvider not_pauses */
	public function test_what_is_kept_as_a_pause_but_is_none_does_not_turn_the_widget_off( $kept ): void {
		// As from a cache that forgot when to forget it, or a clock that was wrong.
		set_transient( Client::PAUSED, $kept );
		self::answer( 200, self::NO_OPTION );
		$this->assertSame( 200, $this->ask()['status'] );
	}

	public static function not_pauses(): array {
		return array(
			'a flag'             => array( 1 ),
			'a time long past'   => array( time() - 3600 ),
			'a time far away'    => array( time() + 3600 ),
			'a text'             => array( 'yes' ),
			'a list'             => array( array( 1 ) ),
		);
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
		return array(
			'broken'            => array( 500 ),
			'bad gateway'       => array( 502 ),
			'unavailable'       => array( 503 ),
			'gateway timeout'   => array( 504 ),
			'too many requests' => array( 429 ),
			'moved'             => array( 301 ),
			'elsewhere'         => array( 302 ),
			'no status at all'  => array( 0 ),
		);
	}

	/** @dataProvider answers_that_are_not_flows */
	public function test_what_answers_in_flows_place_is_flow_not_answering( int $code, string $body ): void {
		// Slow or fast, it would be asked again for every order, for nothing.
		self::answer( $code, $body );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertCount( 1, Fake_WordPress::$requests );
		$this->assertTrue( self::paused() );

		// Nor does the settings page take it for a working connection.
		delete_transient( Client::PAUSED );
		$this->assertSame( self::UNREACHABLE, $this->client->connection() );
	}

	public static function answers_that_are_not_flows(): array {
		return array(
			'nothing'                  => array( 200, '' ),
			'a page'                   => array( 200, '<html>Sign in to the wifi</html>' ),
			'half an answer'           => array( 200, '{"status":"RECOMMENDED","recommended":{"carrierName":"Inst' ),
			'a text'                   => array( 200, '"RECOMMENDED"' ),
			'a list'                   => array( 200, '[{"status":"RECOMMENDED"}]' ),
			'a number'                 => array( 200, '42' ),
			'nothing in JSON'          => array( 200, 'null' ),
			'not UTF-8'                => array( 200, "{\"status\":\"\xff\xfe\"}" ),
			'a proxy that says no'     => array( 403, '<html>Forbidden</html>' ),
			'a proxy that asks who'    => array( 401, 'Proxy authentication required' ),
			'a page that is not there' => array( 404, '<html>Not found</html>' ),
		);
	}

	/** @dataProvider answers_that_are_no_trouble */
	public function test_an_answer_flow_meant_does_not_stop_the_next_question( int $code ): void {
		self::answer( $code, '{"code":"SOMETHING"}' );
		$this->assertSame( $code, $this->ask()['status'] );
		$this->assertSame( $code, $this->ask()['status'] );
		$this->assertCount( 2, Fake_WordPress::$requests );
		$this->assertFalse( self::paused() );
	}

	public static function answers_that_are_no_trouble(): array {
		return array( array( 200 ), array( 400 ), array( 401 ), array( 403 ), array( 404 ), array( 409 ) );
	}

	public function test_a_button_somebody_pressed_is_tried_even_then_and_ends_the_wait_when_flow_answers(): void {
		Fake_WordPress::$http = null;
		$this->ask();
		$this->assertSame( self::UNREACHABLE, $this->client->connect( 'code', 'verifier' ) );
		$this->assertSame( self::UNREACHABLE, $this->client->disconnect() );
		$this->assertCount( 3, Fake_WordPress::$requests );

		// A page in Flow's place is not Flow being back.
		self::answer( 200, '<html>Sign in</html>' );
		$this->client->connect( 'code', 'verifier' );
		$this->assertTrue( self::paused() );

		self::answer( 200, '{"apiKey":"k"}' );
		$this->assertSame( 200, $this->client->connect( 'code', 'verifier' )['status'] );
		$this->assertFalse( self::paused() );
		$this->assertSame( 200, $this->ask()['status'] );
	}

	public function test_something_thrown_inside_a_request_is_flow_not_answering(): void {
		Fake_WordPress::$http_throws = new \TypeError( 'another plugin broke the request' );
		$this->assertSame( self::UNREACHABLE, $this->ask() );
		$this->assertTrue( self::paused() );
	}

	public function test_an_answer_of_the_wrong_kind_from_another_plugin_is_flow_not_answering(): void {
		// A plugin that answers requests itself, and not the way WordPress does.
		Fake_WordPress::$http = array(
			'code' => array( 200 ),
			'body' => array( 'status' => 'RECOMMENDED' ),
		);
		$this->assertSame( array(), $this->ask()['body'] );
		$this->assertTrue( self::paused() );
	}
}
