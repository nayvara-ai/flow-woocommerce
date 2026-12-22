<?php
/**
 * The plugin's page under WooCommerce: its connection to Flow and what the widget shows.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Flow.
 */
final class Admin_Page {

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
	 * Sets up the page.
	 *
	 * @param Settings $settings The plugin's settings.
	 * @param Client   $client   Flow's API.
	 */
	public function __construct( Settings $settings, Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
	}

	/**
	 * Hooks the page into the admin.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 60 );
		add_action( 'admin_post_nayvara_flow_display', array( $this, 'save_display' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( NAYVARA_FLOW_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Adds the page under WooCommerce.
	 */
	public function add_page(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Flow', 'nayvara-flow' ),
			__( 'Flow', 'nayvara-flow' ),
			Connect::CAPABILITY,
			Connect::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * A Settings link next to the plugin in the plugin list.
	 *
	 * @param string[] $links The plugin's links.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( Connect::page_url() ), esc_html__( 'Settings', 'nayvara-flow' ) )
		);
		return $links;
	}

	/**
	 * Saves what the widget shows.
	 */
	public function save_display(): void {
		if ( ! current_user_can( Connect::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'nayvara-flow' ), 403 );
		}
		check_admin_referer( 'nayvara_flow_display' );
		$known    = array_keys( self::statuses() );
		$statuses = isset( $_POST['statuses'] ) && is_array( $_POST['statuses'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['statuses'] ) )
			: array();
		$this->settings->save_display(
			! empty( $_POST['alternatives'] ),
			! empty( $_POST['reasons'] ),
			array_values( array_intersect( $known, $statuses ) )
		);
		wp_safe_redirect( Connect::page_url( array( 'flow_notice' => 'saved' ) ) );
		exit;
	}

	/**
	 * The shop's order statuses by name, without the `wc-` prefix.
	 *
	 * @return array<string,string>
	 */
	public static function statuses(): array {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $key => $label ) {
			$statuses[ preg_replace( '/^wc-/', '', (string) $key ) ] = $label;
		}
		return $statuses;
	}

	/**
	 * The page.
	 */
	public function render(): void {
		if ( ! current_user_can( Connect::CAPABILITY ) ) {
			return;
		}
		$connection = $this->settings->connection();
		$display    = $this->settings->display();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Flow', 'nayvara-flow' ); ?></h1>
			<?php $this->notice(); ?>
			<p>
				<?php esc_html_e( 'Flow shows which carrier and pickup point it recommends for each order, on the order’s page, for the people who pack your orders.', 'nayvara-flow' ); ?>
			</p>

			<h2><?php esc_html_e( 'Connection', 'nayvara-flow' ); ?></h2>
			<?php
			if ( $connection ) {
				$this->render_connected( $connection );
			} else {
				$this->render_not_connected();
			}
			?>

			<h2><?php esc_html_e( 'On the order page', 'nayvara-flow' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="nayvara_flow_display">
				<?php wp_nonce_field( 'nayvara_flow_display' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Show', 'nayvara-flow' ); ?></th>
						<td>
							<fieldset>
								<label>
									<input type="checkbox" name="alternatives" value="1" <?php checked( $display['alternatives'] ); ?>>
									<?php esc_html_e( 'The best option of each other carrier, next to the recommended one', 'nayvara-flow' ); ?>
								</label>
								<br>
								<label>
									<input type="checkbox" name="reasons" value="1" <?php checked( $display['reasons'] ); ?>>
									<?php esc_html_e( 'Why: distance, opening hours and how the options compare', 'nayvara-flow' ); ?>
								</label>
								<p class="description">
									<?php esc_html_e( 'Prices are never shown. An option only says whether its carrier costs less or more than the recommended one.', 'nayvara-flow' ); ?>
								</p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'On orders that are', 'nayvara-flow' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( self::statuses() as $status => $label ) : ?>
									<label>
										<input type="checkbox" name="statuses[]" value="<?php echo esc_attr( $status ); ?>" <?php checked( in_array( $status, $display['statuses'], true ) ); ?>>
										<?php echo esc_html( $label ); ?>
									</label>
									<br>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * The connection as Flow sees it now.
	 *
	 * @param array $connection See Settings::connection().
	 */
	private function render_connected( array $connection ): void {
		// Gives up after a few seconds, and at once while Flow is known not to answer.
		$answer = $this->client->connection();
		$setup  = isset( $answer['body']['setup'] ) && is_array( $answer['body']['setup'] ) ? $answer['body']['setup'] : null;
		$name   = isset( $answer['body']['merchantName'] ) && is_string( $answer['body']['merchantName'] ) && '' !== $answer['body']['merchantName']
			? $answer['body']['merchantName']
			: $connection['merchant_name'];
		if ( 200 === $answer['status'] && null !== $setup ) {
			echo '<p>';
			echo esc_html(
				sprintf(
					/* translators: %s: the merchant's name in Flow. */
					__( 'Connected to %s in Flow.', 'nayvara-flow' ),
					$name
				)
			);
			echo '</p>';
			if ( empty( $setup['carriers'] ) || empty( $setup['preferences'] ) ) {
				printf(
					'<div class="notice notice-warning inline"><p>%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p></div>',
					esc_html__( 'Flow can’t recommend anything yet: set up your carriers, prices and preferences in Flow first.', 'nayvara-flow' ),
					esc_url( $this->settings->flow_url() ),
					esc_html__( 'Open Flow', 'nayvara-flow' )
				);
			}
		} elseif ( 401 === $answer['status'] || 404 === $answer['status'] ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'Flow no longer accepts this shop’s connection. It may have been disconnected in Flow. Disconnect here and connect again.', 'nayvara-flow' )
			);
		} else {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: the merchant's name in Flow. */
						__( 'Connected to %s, but Flow could not be reached just now.', 'nayvara-flow' ),
						$connection['merchant_name']
					)
				)
			);
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="nayvara_flow_disconnect">
			<?php wp_nonce_field( 'nayvara_flow_disconnect' ); ?>
			<?php submit_button( __( 'Disconnect', 'nayvara-flow' ), 'secondary', 'nayvara-flow-disconnect', false ); ?>
		</form>
		<?php
	}

	/**
	 * What a shop that is not connected sees: the Connect button.
	 */
	private function render_not_connected(): void {
		if ( ! Connect::site_can_connect() ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'Flow only connects to shops on https. This shop’s address starts with http://.', 'nayvara-flow' )
			);
			return;
		}
		?>
		<p>
			<?php esc_html_e( 'Not connected. Connect takes you to Flow, where you sign in and approve this shop. You need an account in Flow.', 'nayvara-flow' ); ?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Once connected, the plugin sends Flow the postal code, weight and order number of the orders you open. No names, addresses or contact details.', 'nayvara-flow' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="nayvara_flow_connect">
			<?php wp_nonce_field( 'nayvara_flow_connect' ); ?>
			<?php submit_button( __( 'Connect to Flow', 'nayvara-flow' ), 'primary', 'nayvara-flow-connect', false ); ?>
		</form>
		<?php
	}

	/** What the last action did, from the address. */
	private function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks one of the texts below.
		$notice = isset( $_GET['flow_notice'] ) ? sanitize_key( wp_unslash( $_GET['flow_notice'] ) ) : '';
		$texts  = array(
			'connected'    => array( 'success', __( 'This shop is now connected to Flow.', 'nayvara-flow' ) ),
			'disconnected' => array( 'success', __( 'This shop is disconnected from Flow.', 'nayvara-flow' ) ),
			'saved'        => array( 'success', __( 'Settings saved.', 'nayvara-flow' ) ),
			'cancelled'    => array( 'warning', __( 'Nothing was connected: the request was cancelled in Flow.', 'nayvara-flow' ) ),
			'already'      => array( 'warning', __( 'Somebody else connected this shop to Flow while you were away. That connection is the one in use.', 'nayvara-flow' ) ),
			'expired'      => array( 'error', __( 'Flow’s answer did not match a request from this shop, or it took too long. Press Connect again.', 'nayvara-flow' ) ),
			'refused'      => array( 'error', __( 'Flow did not accept the code. Press Connect again.', 'nayvara-flow' ) ),
			'unreachable'  => array( 'error', __( 'This shop could not reach Flow to finish connecting. Press Connect again in a minute.', 'nayvara-flow' ) ),
		);
		if ( isset( $texts[ $notice ] ) ) {
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $texts[ $notice ][0] ),
				esc_html( $texts[ $notice ][1] )
			);
		}
	}
}
