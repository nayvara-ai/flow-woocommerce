<?php
/**
 * Tells WordPress when there is a newer version of the plugin among its releases on GitHub.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin is not in the WordPress.org directory, so WordPress asks nobody about it. Its header
 * names this repository as its Update URI, which makes WordPress ask the filter registered here
 * instead. The answer comes from a small file published with every release, nayvara-flow.json:
 * the version, what it needs and what changed. WordPress does the rest: the notice, the
 * comparison of versions, the download and the installation.
 *
 * Only the version is taken from that file to build the address of the download, and only when
 * it looks like a version. The download is always a release of this repository.
 */
final class Updater {

	/** The plugin's Update URI, and where its releases are. */
	public const REPOSITORY = 'https://github.com/nayvara-ai/flow-woocommerce';

	/** The folder and file the released zip installs as. Nothing else is updated. */
	public const PLUGIN_FILE = 'nayvara-flow/nayvara-flow.php';

	public const SLUG = 'nayvara-flow';

	/** Where the latest release is remembered, for the whole network. */
	public const TRANSIENT = 'nayvara_flow_latest_release';

	/** How long an answer from GitHub is good for. WordPress itself asks twice a day. */
	private const REMEMBER_SECONDS = 6 * HOUR_IN_SECONDS;

	/** How long to leave GitHub alone after it did not answer. */
	private const RETRY_SECONDS = HOUR_IN_SECONDS;

	/** How long the last release GitHub told of is kept at all. */
	private const KEEP_SECONDS = 30 * DAY_IN_SECONDS;

	private const TIMEOUT_SECONDS = 5;

	/** The file is a few hundred bytes. Anything much larger is not it. */
	private const MAX_BYTES = 65536;

	/**
	 * Hooks into WordPress's own check for updates.
	 */
	public function register(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
	}

	/**
	 * WordPress asks about a plugin whose Update URI is on github.com.
	 *
	 * @param array|false $update      What another filter already answered.
	 * @param array       $plugin_data The plugin's headers.
	 * @param string      $plugin_file The plugin's file, from the plugins folder.
	 * @return array|false The latest release, for WordPress to compare with what is installed.
	 */
	public function check( $update, $plugin_data, $plugin_file ) {
		if ( ! $this->is_this_plugin( $plugin_data, $plugin_file ) ) {
			return $update;
		}
		$release = $this->latest();
		// WordPress holds back an update that needs a newer PHP, but not one that needs a newer
		// WordPress when it updates on its own. Such a release is not offered at all.
		if ( null === $release || ! is_wp_version_compatible( $release['requires'] ) ) {
			return $update;
		}
		return array(
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => self::REPOSITORY,
			'package'      => self::package( $release['version'] ),
			'requires'     => $release['requires'],
			'requires_php' => $release['requires_php'],
			'tested'       => $release['tested'],
		);
	}

	/**
	 * WordPress asks what to show behind "View details" for a plugin.
	 *
	 * @param false|object|array $result What another filter already answered.
	 * @param string             $action What is asked for.
	 * @param object             $args   About which plugin.
	 * @return false|object|array
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = $this->latest();
		if ( null === $release ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Nayvara Flow for WooCommerce',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => '<a href="https://nayvara.ai">Nayvara</a>',
			'homepage'      => self::REPOSITORY,
			'requires'      => $release['requires'],
			'requires_php'  => $release['requires_php'],
			'tested'        => $release['tested'],
			'download_link' => self::package( $release['version'] ),
			'sections'      => array(
				'changelog' => self::notes_html( $release['notes'] ),
			),
		);
	}

	/**
	 * Whether WordPress is asking about this plugin, installed the way its zip installs it.
	 *
	 * A copy in another folder, or a checkout of the repository, is left alone: an update would
	 * replace it with the released files.
	 *
	 * @param mixed $plugin_data The plugin's headers.
	 * @param mixed $plugin_file The plugin's file, from the plugins folder.
	 */
	private function is_this_plugin( $plugin_data, $plugin_file ): bool {
		if ( self::PLUGIN_FILE !== $plugin_file ) {
			return false;
		}
		if ( ! is_array( $plugin_data ) || ! isset( $plugin_data['UpdateURI'] ) || self::REPOSITORY !== $plugin_data['UpdateURI'] ) {
			return false;
		}
		return ! file_exists( NAYVARA_FLOW_DIR . '.git' );
	}

	/**
	 * The latest release, from memory or from GitHub.
	 *
	 * What GitHub answered is good for six hours. After that it is asked again, but only where
	 * a wait does no harm: in WordPress's own background check, on the pages about plugins and
	 * updates, and in WP-CLI. WordPress also looks for updates in the middle of any other admin
	 * page when its background check has not run for half a day, and nobody opening an order
	 * should wait for GitHub then: that check gets what is remembered. So does everybody while
	 * GitHub does not answer, so that a notice about an update does not come and go.
	 *
	 * @return array{version:string,requires:string,requires_php:string,tested:string,notes:string}|null
	 */
	private function latest(): ?array {
		$remembered = get_site_transient( self::TRANSIENT );
		$remembered = is_array( $remembered ) ? $remembered : array();
		$body       = isset( $remembered['body'] ) && is_string( $remembered['body'] ) ? $remembered['body'] : '';
		$release    = self::parse( $body );
		$now        = time();

		$fresh   = null !== $release && self::within( $remembered['checked'] ?? null, self::REMEMBER_SECONDS, $now );
		$resting = self::within( $remembered['failed'] ?? null, self::RETRY_SECONDS, $now );
		if ( $fresh || $resting || ! self::may_ask() ) {
			return $release;
		}

		$fetched = self::parse( $this->fetch() );
		if ( null === $fetched ) {
			// GitHub is left alone for an hour, and the last release it told of stays.
			$remembered['failed'] = $now;
			set_site_transient( self::TRANSIENT, $remembered, self::KEEP_SECONDS );
			return $release;
		}
		return $fetched;
	}

	/**
	 * Asks GitHub for the latest release's nayvara-flow.json and remembers it. '' when there was
	 * no usable answer.
	 */
	private function fetch(): string {
		try {
			$response = wp_safe_remote_get(
				self::REPOSITORY . '/releases/latest/download/nayvara-flow.json',
				array(
					'timeout'             => self::TIMEOUT_SECONDS,
					// GitHub answers with two redirects before the file.
					'redirection'         => 3,
					'limit_response_size' => self::MAX_BYTES,
					// WordPress would otherwise send the shop's address along.
					'user-agent'          => 'nayvara-flow/' . NAYVARA_FLOW_VERSION,
					'headers'             => array( 'Accept' => 'application/json' ),
				)
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return '';
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || null === self::parse( $body ) ) {
				return '';
			}
			// Kept as it came, and read again each time: nothing is trusted for having been stored.
			set_site_transient(
				self::TRANSIENT,
				array(
					'body'    => $body,
					'checked' => time(),
				),
				self::KEEP_SECONDS
			);
			return $body;
		} catch ( \Throwable $e ) {
			// WordPress answers with an error instead of throwing, but other plugins hook into its requests.
			return '';
		}
	}

	/**
	 * Whether this request is one where waiting a few seconds for GitHub does no harm.
	 */
	private static function may_ask(): bool {
		global $pagenow;
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		return in_array( $pagenow, array( 'update-core.php', 'plugins.php', 'update.php', 'plugin-install.php' ), true );
	}

	/**
	 * Whether a remembered time is less than so many seconds ago.
	 *
	 * @param mixed $time    The time, as remembered.
	 * @param int   $seconds How long it counts.
	 * @param int   $now     The time now.
	 */
	private static function within( $time, int $seconds, int $now ): bool {
		// Not a time in the future either: a clock that was wrong must not stop the asking for good.
		return is_int( $time ) && $time <= $now && $now - $time < $seconds;
	}

	/**
	 * Reads a release's nayvara-flow.json.
	 *
	 * @param string $body The file.
	 * @return array{version:string,requires:string,requires_php:string,tested:string,notes:string}|null
	 *         Null when it is not such a file. What a release needs is empty when it does not say.
	 */
	public static function parse( string $body ): ?array {
		if ( '' === $body || strlen( $body ) > self::MAX_BYTES ) {
			return null;
		}
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || ! isset( $data['version'] ) || ! is_string( $data['version'] ) ) {
			return null;
		}
		// Plain versions only, as the releases are tagged: this goes into the download's address.
		if ( 1 !== preg_match( '/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', $data['version'] ) ) {
			return null;
		}
		return array(
			'version'      => $data['version'],
			'requires'     => self::version_or_empty( $data['requires'] ?? null ),
			'requires_php' => self::version_or_empty( $data['requires_php'] ?? null ),
			'tested'       => self::version_or_empty( $data['tested'] ?? null ),
			'notes'        => isset( $data['notes'] ) && is_string( $data['notes'] ) ? $data['notes'] : '',
		);
	}

	/**
	 * Where the zip of a version is.
	 *
	 * @param string $version A version as parse() lets through.
	 */
	public static function package( string $version ): string {
		return self::REPOSITORY . '/releases/download/v' . $version . '/nayvara-flow.zip';
	}

	/**
	 * A release's notes as HTML: lines that start with an asterisk become a list, the rest
	 * paragraphs. Everything in them is text.
	 *
	 * @param string $notes The changelog entry, as written in readme.txt.
	 */
	public static function notes_html( string $notes ): string {
		$html  = '';
		$items = '';
		// Not \R: without Unicode mode it also breaks in the middle of letters such as Å.
		foreach ( preg_split( '/\r\n|\r|\n/', $notes ) as $line ) {
			$line = trim( $line );
			if ( 0 === strpos( $line, '* ' ) ) {
				$items .= '<li>' . esc_html( substr( $line, 2 ) ) . '</li>';
				continue;
			}
			if ( '' !== $items ) {
				$html .= '<ul>' . $items . '</ul>';
				$items = '';
			}
			if ( '' !== $line ) {
				$html .= '<p>' . esc_html( $line ) . '</p>';
			}
		}
		if ( '' !== $items ) {
			$html .= '<ul>' . $items . '</ul>';
		}
		return $html;
	}

	/**
	 * A version of WordPress or PHP, or nothing.
	 *
	 * @param mixed $value What the file says.
	 */
	private static function version_or_empty( $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^\d{1,4}(\.\d{1,4}){0,2}$/D', $value ) ? $value : '';
	}
}
