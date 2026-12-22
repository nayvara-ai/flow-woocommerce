<?php
/**
 * The widget on an order's page.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * A box in the side column of the order page, for whoever packs the order: which carrier and
 * pickup point Flow recommends. The page loads first and the box asks Flow afterwards, so a slow
 * answer never holds up the order.
 */
final class Order_Widget {

	private const ACTION = 'nayvara_flow_recommendation';

	/**
	 * Opening the same order again within this time doesn't ask Flow again. So for this long an
	 * order that was just looked at keeps its answer after the shop is disconnected in Flow.
	 */
	private const CACHE_SECONDS = 600;

	/** Changed when what is kept changes, so that nothing an earlier version kept is read. */
	private const CACHE_PREFIX = 'nayvara_flow_rec2_';

	private const CACHE_MAX_BYTES = 16384;

	/**
	 * Whether the answer being worked out found too many requests waiting for Flow already.
	 *
	 * @var bool
	 */
	private $busy = false;

	/**
	 * The plugin's settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Flow's API.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Sets up the widget.
	 *
	 * @param Settings $settings The plugin's settings.
	 * @param Client   $client   Flow's API.
	 */
	public function __construct( Settings $settings, Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
	}

	/**
	 * Hooks the widget into the order page.
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_box' ), 10, 2 );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'answer' ) );
	}

	/**
	 * The order page's screen: its own with orders in their own tables (HPOS), a post's otherwise.
	 *
	 * @return string[]
	 */
	private static function screens(): array {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		return $screens;
	}

	/**
	 * Adds the box to an order that is still to be packed.
	 *
	 * @param string $screen  The screen, or the post type.
	 * @param mixed  $subject The order, or its post.
	 */
	public function add_box( $screen, $subject = null ): void {
		// The order page is where the shop's work is done. Whatever goes wrong in here, with an
		// order this plugin did not foresee or another plugin's order items, the page must still
		// come up: then without the box.
		try {
			$this->add_box_for( $screen, $subject );
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Adds the box, if this is an order page and the order gets one.
	 *
	 * @param mixed $screen  The screen, or the post type.
	 * @param mixed $subject The order, or its post.
	 */
	private function add_box_for( $screen, $subject ): void {
		if ( ! in_array( $screen, self::screens(), true ) ) {
			return;
		}
		$order = $subject instanceof \WC_Order ? $subject : ( $subject instanceof \WP_Post ? wc_get_order( $subject->ID ) : null );
		if ( ! $this->shows_for( $order ) ) {
			return;
		}
		// Somebody who packs orders can't connect the shop: nothing to show them until it is.
		if ( ! $this->settings->connection() && ! current_user_can( Connect::CAPABILITY ) ) {
			return;
		}
		add_meta_box(
			'nayvara-flow',
			__( 'Flow recommends', 'nayvara-flow' ),
			function () use ( $order ) {
				// Collected first: half a box must not be left open in the middle of the page.
				$depth = ob_get_level();
				ob_start();
				try {
					$this->render( $order );
					echo ob_get_clean(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped where render() builds it.
				} catch ( \Throwable $e ) {
					// Also what something else began to collect and never finished.
					while ( ob_get_level() > $depth ) {
						ob_end_clean();
					}
					self::log( $e );
					echo Recommendation_View::message( __( 'Flow’s box could not be shown for this order.', 'nayvara-flow' ), 'error' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in message().
				}
			},
			$screen,
			'side',
			'high'
		);
		// The boxes are set up before the page's scripts are, in both kinds of order page.
		if ( did_action( 'admin_enqueue_scripts' ) ) {
			$this->enqueue();
		} else {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		}
	}

	/**
	 * Something went wrong in the plugin's own code. Said in WooCommerce's log (WooCommerce →
	 * Status → Logs, source nayvara-flow), never on the page.
	 *
	 * @param \Throwable $e What was thrown.
	 */
	private static function log( \Throwable $e ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		try {
			wc_get_logger()->error(
				sprintf( '%s in %s on line %d', $e->getMessage(), basename( $e->getFile() ), $e->getLine() ),
				array( 'source' => 'nayvara-flow' )
			);
		} catch ( \Throwable $ignored ) {
			return;
		}
	}

	/**
	 * Whether the current user gets Flow's recommendation for an order: an order of the shop's
	 * own kind (not a refund, not a subscription), that they may edit, that is still to be packed
	 * and has something to send. The same answer for the box and for what the box asks.
	 *
	 * @param mixed $order The order, or whatever was found in its place.
	 */
	private function shows_for( $order ): bool {
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || ! $order->get_id() ) {
			return false;
		}
		if ( ! self::can_edit( $order ) ) {
			return false;
		}
		if ( ! in_array( $order->get_status(), $this->settings->display()['statuses'], true ) ) {
			return false;
		}
		return Parcel::ships( $order );
	}

	/**
	 * Whether the current user may edit this order, as WooCommerce asks before it shows the order.
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function can_edit( \WC_Order $order ): bool {
		$type = get_post_type_object( 'shop_order' );
		return current_user_can( $type ? $type->cap->edit_post : 'edit_shop_order', $order->get_id() );
	}

	/**
	 * The name of the check that an answer was asked for from this order's own page.
	 *
	 * @param int $order_id The order.
	 */
	private static function nonce_action( int $order_id ): string {
		return self::ACTION . '_' . $order_id;
	}

	/**
	 * The widget's script and style, only on a page that has the box.
	 */
	public function enqueue(): void {
		try {
			$url = plugin_dir_url( NAYVARA_FLOW_FILE ) . 'assets/';
			wp_enqueue_style( 'nayvara-flow-order-widget', $url . 'order-widget.css', array(), NAYVARA_FLOW_VERSION );
			wp_enqueue_script( 'nayvara-flow-order-widget', $url . 'order-widget.js', array(), NAYVARA_FLOW_VERSION, true );
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * The box: empty until the script has asked for the answer.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function render( \WC_Order $order ): void {
		if ( ! $this->settings->connection() ) {
			printf(
				'<p>%s</p><p><a class="button" href="%s">%s</a></p>',
				esc_html__( 'Connect this shop to Flow to see which carrier and pickup point it recommends for each order.', 'nayvara-flow' ),
				esc_url( Connect::page_url() ),
				esc_html__( 'Connect to Flow', 'nayvara-flow' )
			);
			return;
		}
		$unit  = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		$grams = Parcel::product_grams( $order );
		// What the products weigh, in the shop's unit, for whoever weighs the parcel to correct.
		$known = null === $grams ? '' : (string) round( (float) wc_get_weight( $grams, $unit, 'g' ), 3 );
		?>
		<div
			id="nayvara-flow-widget"
			data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
			data-action="<?php echo esc_attr( self::ACTION ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::nonce_action( $order->get_id() ) ) ); ?>"
			data-order="<?php echo esc_attr( (string) $order->get_id() ); ?>"
			data-failed="<?php esc_attr_e( 'The shop did not answer. Reload the page to try again.', 'nayvara-flow' ); ?>"
			data-slow="<?php esc_attr_e( 'This is taking too long. Press Check to try again.', 'nayvara-flow' ); ?>"
		>
			<div class="nayvara-flow-result" aria-live="polite">
				<p class="nayvara-flow-message nayvara-flow-message--info"><?php esc_html_e( 'Asking Flow…', 'nayvara-flow' ); ?></p>
			</div>
			<div class="nayvara-flow-weight">
				<label for="nayvara-flow-weight">
					<?php
					/* translators: %s: the shop's weight unit, e.g. kg. */
					echo esc_html( sprintf( __( 'Parcel weight (%s)', 'nayvara-flow' ), $unit ) );
					?>
				</label>
				<span class="nayvara-flow-weight__row">
					<?php // No name: it is not part of the order, and must not be saved with it. ?>
					<input type="text" id="nayvara-flow-weight" class="nayvara-flow-weight__input" inputmode="decimal" autocomplete="off" value="<?php echo esc_attr( $known ); ?>">
					<button type="button" class="button nayvara-flow-weight__button"><?php esc_html_e( 'Check', 'nayvara-flow' ); ?></button>
				</span>
			</div>
		</div>
		<?php
	}

	/**
	 * The script asks: what does Flow recommend for this order? Answers with the widget's content.
	 */
	public function answer(): void {
		$order_id = isset( $_POST['order'] ) ? absint( wp_unslash( $_POST['order'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked on the next line, for this order.
		check_ajax_referer( self::nonce_action( $order_id ), 'nonce' );
		// One answer for an order that isn't there and one the user may not see.
		$this->busy = false;
		try {
			$html = $this->answer_html( $order_id );
		} catch ( \Throwable $e ) {
			self::log( $e );
			$html = Recommendation_View::message( __( 'Flow’s recommendation could not be worked out for this order.', 'nayvara-flow' ), 'error' );
		}
		if ( null === $html ) {
			wp_send_json_error( array( 'html' => Recommendation_View::message( __( 'Flow has no recommendation to show for this order.', 'nayvara-flow' ), 'error' ) ), 403 );
		}
		wp_send_json_success(
			array(
				'html'  => $html,
				// Other orders are waiting for Flow: the script asks again in a moment.
				'retry' => $this->busy,
			)
		);
	}

	/**
	 * The widget's content for an order, or null for an order the user gets no recommendation for.
	 *
	 * @param int $order_id The order.
	 */
	private function answer_html( int $order_id ): ?string {
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $this->shows_for( $order ) ) {
			return null;
		}
		$context = array(
			'flow_url'     => $this->settings->flow_url(),
			'settings_url' => current_user_can( Connect::CAPABILITY ) ? Connect::page_url() : '',
		);
		if ( ! $this->settings->connection() ) {
			return Recommendation_View::render( array( 'status' => 401 ), $this->settings->display(), $context );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in answer(), for this order.
		$typed = isset( $_POST['weight'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['weight'] ) ) ) : '';
		$grams = '' === $typed ? null : Parcel::typed_grams( $typed );
		if ( '' !== $typed && null === $grams ) {
			return Recommendation_View::message( __( 'That is not a weight Flow can use.', 'nayvara-flow' ) );
		}
		$request = Parcel::request( $order, $grams );
		if ( null === $request ) {
			return Recommendation_View::message( __( 'This order has no postal code and country to send a parcel to, or they are not written as a postal code. Check the shipping address.', 'nayvara-flow' ) );
		}
		$answer = $this->ask( $request );
		if ( ! empty( $answer['busy'] ) ) {
			$this->busy = true;
			return Recommendation_View::message( __( 'Flow is busy with other orders. Press Check to try again.', 'nayvara-flow' ) );
		}
		return Recommendation_View::render( $answer, $this->settings->display(), $context );
	}

	/**
	 * Flow's answer for a parcel. An answer is kept for a few minutes, so that reloading an order
	 * doesn't ask again: Flow keeps a record of every question.
	 *
	 * @param array $request See Parcel::request().
	 * @return array{status:int,body:array,busy?:bool}
	 */
	private function ask( array $request ): array {
		$connection = $this->settings->connection();
		// Not the answer of an earlier connection, which may have been another merchant's.
		$key    = self::CACHE_PREFIX . md5( wp_json_encode( $request ) . '|' . ( $connection ? $connection['cache'] : '' ) );
		$cached = get_transient( $key );
		// Read as carefully as a new answer: an earlier version of the plugin may have kept it.
		if ( is_array( $cached ) && Recommendation_View::understands( $cached ) ) {
			return $cached;
		}
		$answer = $this->client->recommend( $request );
		// Only an answer the widget can show: not a page some proxy answered with in Flow's place.
		if ( Recommendation_View::understands( $answer ) ) {
			$keep = array(
				'status' => 200,
				'body'   => $answer['body'],
			);
			// An answer is a few thousand bytes. A larger one is shown, but not kept in the shop's database.
			if ( strlen( (string) wp_json_encode( $keep ) ) <= self::CACHE_MAX_BYTES ) {
				set_transient( $key, $keep, self::CACHE_SECONDS );
			}
		}
		return $answer;
	}
}
