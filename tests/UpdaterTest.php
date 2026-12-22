<?php

use Nayvara\Flow\Updater;
use PHPUnit\Framework\TestCase;

final class UpdaterTest extends TestCase {

	private const HEADERS = array( 'UpdateURI' => 'https://github.com/nayvara-ai/flow-woocommerce' );

	private const RELEASE = '{"version":"1.4.0","requires":"6.5","requires_php":"7.4","tested":"7.1","notes":"* One thing.\n* Another."}';

	protected function setUp(): void {
		Fake_WordPress::reset();
		// WordPress's background check, where waiting for GitHub does no harm.
		Fake_WordPress::$cron = true;
	}

	private static function remembered(): array {
		return Fake_WordPress::$transients[ Updater::TRANSIENT ]['value'];
	}

	private function check( $headers = self::HEADERS, string $file = Updater::PLUGIN_FILE ) {
		return ( new Updater() )->check( false, $headers, $file );
	}

	private static function answer( string $body, int $code = 200 ): void {
		Fake_WordPress::$http = array(
			'code' => $code,
			'body' => $body,
		);
	}

	public function test_it_answers_wordpress_and_the_plugins_details(): void {
		( new Updater() )->register();
		$this->assertSame( array( 'update_plugins_github.com', 'plugins_api' ), Fake_WordPress::$filters );
	}

	public function test_the_latest_release_is_what_wordpress_gets_to_compare(): void {
		self::answer( self::RELEASE );
		$this->assertSame(
			array(
				'slug'         => 'nayvara-flow',
				'version'      => '1.4.0',
				'url'          => 'https://github.com/nayvara-ai/flow-woocommerce',
				'package'      => 'https://github.com/nayvara-ai/flow-woocommerce/releases/download/v1.4.0/nayvara-flow.zip',
				'requires'     => '6.5',
				'requires_php' => '7.4',
				'tested'       => '7.1',
			),
			$this->check()
		);
	}

	public function test_it_asks_github_for_the_latest_release_and_says_nothing_about_the_shop(): void {
		self::answer( self::RELEASE );
		$this->check();
		$this->assertCount( 1, Fake_WordPress::$requests );
		$request = Fake_WordPress::$requests[0];
		$this->assertSame( 'https://github.com/nayvara-ai/flow-woocommerce/releases/latest/download/nayvara-flow.json', $request['url'] );
		// WordPress's own user agent carries the site's address.
		$this->assertSame( 'nayvara-flow/test', $request['args']['user-agent'] );
		$this->assertArrayNotHasKey( 'body', $request['args'] );
	}

	public function test_github_is_asked_once_while_the_answer_is_remembered(): void {
		self::answer( self::RELEASE );
		$this->check();
		self::answer( '{"version":"2.0.0"}' );
		$this->assertSame( '1.4.0', $this->check()['version'] );
		$this->assertCount( 1, Fake_WordPress::$requests );

		// Six hours later it is asked again.
		Fake_WordPress::$transients[ Updater::TRANSIENT ]['value']['checked'] = time() - 6 * 3600 - 1;
		$this->assertSame( '2.0.0', $this->check()['version'] );
		$this->assertCount( 2, Fake_WordPress::$requests );
	}

	/** @dataProvider pages */
	public function test_github_is_only_asked_where_a_wait_does_no_harm( string $page, bool $asks ): void {
		// WordPress also looks for updates in the middle of any admin page, when its background
		// check has not run for half a day. Nobody opening an order should wait for GitHub then.
		Fake_WordPress::$cron = false;
		$GLOBALS['pagenow']   = $page;
		self::answer( self::RELEASE );
		$this->assertSame( $asks, false !== $this->check() );
		$this->assertCount( $asks ? 1 : 0, Fake_WordPress::$requests );
	}

	public static function pages(): array {
		return array(
			'an order'            => array( 'admin.php', false ),
			'the dashboard'       => array( 'index.php', false ),
			'the box asking'      => array( 'admin-ajax.php', false ),
			'the list of plugins' => array( 'plugins.php', true ),
			'the updates'         => array( 'update-core.php', true ),
			'an update running'   => array( 'update.php', true ),
			'a plugin\'s details' => array( 'plugin-install.php', true ),
		);
	}

	public function test_a_page_that_may_not_ask_still_gets_what_is_remembered_however_old(): void {
		self::answer( self::RELEASE );
		$this->check();
		Fake_WordPress::$transients[ Updater::TRANSIENT ]['value']['checked'] = time() - 5 * 86400;
		Fake_WordPress::$cron = false;
		$GLOBALS['pagenow']   = 'admin.php';
		$this->assertSame( '1.4.0', $this->check()['version'] );
		$this->assertCount( 1, Fake_WordPress::$requests );
	}

	public function test_the_last_release_stays_while_github_does_not_answer(): void {
		self::answer( self::RELEASE );
		$this->check();
		Fake_WordPress::$transients[ Updater::TRANSIENT ]['value']['checked'] = time() - 7 * 3600;

		// The notice about an update must not come and go with GitHub.
		Fake_WordPress::$http = null;
		$this->assertSame( '1.4.0', $this->check()['version'] );
		$this->assertSame( '1.4.0', $this->check()['version'] );
		$this->assertCount( 2, Fake_WordPress::$requests, 'asked once more, then left alone' );

		// An hour later it is asked again, and answers.
		Fake_WordPress::$transients[ Updater::TRANSIENT ]['value']['failed'] = time() - 3601;
		self::answer( '{"version":"2.0.0"}' );
		$this->assertSame( '2.0.0', $this->check()['version'] );
		$this->assertArrayNotHasKey( 'failed', self::remembered() );
	}

	public function test_something_thrown_while_asking_github_is_github_not_answering(): void {
		Fake_WordPress::$http_throws = new \RuntimeException( 'another plugin broke the request' );
		$this->assertFalse( $this->check() );
		$this->assertArrayHasKey( 'failed', self::remembered() );
	}

	/** @dataProvider no_answers */
	public function test_without_an_answer_wordpress_gets_nothing_and_github_a_rest( ?array $http ): void {
		Fake_WordPress::$http = $http;
		$this->assertFalse( $this->check() );
		$this->assertEqualsWithDelta( time(), self::remembered()['failed'], 2 );

		// Not asked again while that is remembered, even if it would answer now.
		self::answer( self::RELEASE );
		$this->assertFalse( $this->check() );
		$this->assertCount( 1, Fake_WordPress::$requests );
	}

	public static function no_answers(): array {
		return array(
			'no answer'           => array( null ),
			'not found'           => array(
				array(
					'code' => 404,
					'body' => self::RELEASE,
				),
			),
			'a page, not the file' => array(
				array(
					'code' => 200,
					'body' => '<html>Sign in</html>',
				),
			),
		);
	}

	public function test_what_is_remembered_is_read_as_carefully_as_what_github_answers(): void {
		Fake_WordPress::$cron = false;
		$now                  = time();
		foreach (
			array(
				array( 'body' => '{"version":"1.0.0/../../evil"}', 'checked' => $now ),
				array( 'version' => '9.9.9', 'checked' => $now ),
				array( 'body' => array( 'version' => '9.9.9' ), 'checked' => $now ),
				'9.9.9',
			) as $kept
		) {
			set_site_transient( Updater::TRANSIENT, $kept );
			$this->assertFalse( $this->check() );
		}
		$this->assertCount( 0, Fake_WordPress::$requests );

		// A time that can't be right does not stop the asking for good.
		Fake_WordPress::$cron = true;
		self::answer( self::RELEASE );
		foreach ( array( $now + 86400, 'yesterday', null ) as $when ) {
			set_site_transient( Updater::TRANSIENT, array( 'body' => self::RELEASE, 'checked' => $when, 'failed' => $when ) );
			Fake_WordPress::$requests = array();
			$this->check();
			$this->assertCount( 1, Fake_WordPress::$requests );
		}
	}

	public function test_a_release_that_needs_a_newer_wordpress_is_not_offered(): void {
		// WordPress would install it on its own where automatic updates are on.
		self::answer( '{"version":"2.0.0","requires":"7.2"}' );
		$this->assertFalse( $this->check() );
		Fake_WordPress::$wp_version = '7.2';
		$this->assertSame( '2.0.0', $this->check()['version'] );
		// A release that says nothing about WordPress is for every WordPress.
		Fake_WordPress::reset();
		Fake_WordPress::$cron = true;
		self::answer( '{"version":"2.0.0"}' );
		$this->assertSame( '2.0.0', $this->check()['version'] );
	}

	/** @dataProvider other_plugins */
	public function test_other_plugins_on_github_are_none_of_its_business( $headers, string $file ): void {
		self::answer( self::RELEASE );
		$already = array( 'version' => '3.0.0' );
		$this->assertSame( $already, ( new Updater() )->check( $already, $headers, $file ) );
		$this->assertCount( 0, Fake_WordPress::$requests );
	}

	public static function other_plugins(): array {
		return array(
			'another plugin'               => array( array( 'UpdateURI' => 'https://github.com/someone/else' ), 'else/else.php' ),
			'another plugin, same address' => array( self::HEADERS, 'else/else.php' ),
			'this one in another folder'   => array( self::HEADERS, 'flow-woocommerce/nayvara-flow.php' ),
			'this one, pointed elsewhere'  => array( array( 'UpdateURI' => 'https://github.com/someone/else' ), Updater::PLUGIN_FILE ),
			'no headers'                   => array( null, Updater::PLUGIN_FILE ),
		);
	}

	/** @dataProvider not_releases */
	public function test_only_a_plain_version_is_a_release( string $body ): void {
		$this->assertNull( Updater::parse( $body ) );
	}

	public static function not_releases(): array {
		return array(
			'nothing'                    => array( '' ),
			'not JSON'                   => array( 'version: 1.4.0' ),
			'a list'                     => array( '["1.4.0"]' ),
			'no version'                 => array( '{"notes":"hello"}' ),
			'a number'                   => array( '{"version":1.4}' ),
			'a tag'                      => array( '{"version":"v1.4.0"}' ),
			'two parts'                  => array( '{"version":"1.4"}' ),
			'a pre-release'              => array( '{"version":"1.4.0-beta"}' ),
			'a path'                     => array( '{"version":"1.4.0/../../../other/repo"}' ),
			'an address'                 => array( '{"version":"https://example.com/evil.zip"}' ),
			'a version and a line break' => array( '{"version":"1.4.0\n"}' ),
			'far too long'               => array( '{"version":"1.4.0","notes":"' . str_repeat( 'a', 70000 ) . '"}' ),
		);
	}

	public function test_what_a_release_needs_is_a_version_or_nothing(): void {
		$release = Updater::parse( '{"version":"1.4.0","requires":"<b>6.5</b>","requires_php":8,"tested":"7.1.3","notes":["a"]}' );
		$this->assertSame(
			array(
				'version'      => '1.4.0',
				'requires'     => '',
				'requires_php' => '',
				'tested'       => '7.1.3',
				'notes'        => '',
			),
			$release
		);
	}

	public function test_the_details_show_the_release_and_its_notes_as_text(): void {
		self::answer( '{"version":"1.4.0","tested":"7.1","notes":"* One <script>thing</script>.\n* Another.\n\nAnd a line."}' );
		$details = ( new Updater() )->details( false, 'plugin_information', (object) array( 'slug' => 'nayvara-flow' ) );
		$this->assertSame( '1.4.0', $details->version );
		$this->assertSame( 'nayvara-flow', $details->slug );
		$this->assertSame( 'https://github.com/nayvara-ai/flow-woocommerce/releases/download/v1.4.0/nayvara-flow.zip', $details->download_link );
		$this->assertSame(
			'<ul><li>One &lt;script&gt;thing&lt;/script&gt;.</li><li>Another.</li></ul><p>And a line.</p>',
			$details->sections['changelog']
		);
	}

	public function test_notes_keep_their_letters(): void {
		// The second byte of Å is a line break to a pattern that does not know about UTF-8.
		$this->assertSame(
			'<ul><li>Parcels to Åland … and Öland.</li><li>Second.</li></ul><p>Tack!</p>',
			Updater::notes_html( "* Parcels to Åland … and Öland.\r\n* Second.\n\nTack!" )
		);
	}

	public function test_the_details_of_other_plugins_are_left_alone(): void {
		self::answer( self::RELEASE );
		$updater = new Updater();
		$this->assertFalse( $updater->details( false, 'plugin_information', (object) array( 'slug' => 'woocommerce' ) ) );
		$this->assertFalse( $updater->details( false, 'query_plugins', (object) array( 'slug' => 'nayvara-flow' ) ) );
		$this->assertFalse( $updater->details( false, 'plugin_information', (object) array() ) );
		$this->assertCount( 0, Fake_WordPress::$requests );
	}

	public function test_without_a_release_the_details_are_left_to_wordpress(): void {
		$this->assertFalse( ( new Updater() )->details( false, 'plugin_information', (object) array( 'slug' => 'nayvara-flow' ) ) );
	}
}
