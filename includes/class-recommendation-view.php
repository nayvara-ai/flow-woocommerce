<?php
/**
 * Flow's answer for an order, as the widget shows it.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an answer from Flow into HTML. Everything from Flow is escaped here.
 *
 * Flow never sends prices, and nothing here shows any: an option only says whether its carrier
 * costs less or more than the recommended one.
 */
final class Recommendation_View {

	/** How many other carriers, and how many services that can't take the parcel, are listed at most. */
	private const MAX_LISTED = 12;

	/**
	 * The widget's content for an answer from Flow.
	 *
	 * @param array $answer  `status` and `body`, see Client.
	 * @param array $display See Settings::display().
	 * @param array $context `flow_url`: where Flow is. `settings_url`: the plugin's page, or '' for
	 *                       somebody who can't change the connection.
	 */
	public static function render( array $answer, array $display, array $context ): string {
		$status = isset( $answer['status'] ) ? (int) $answer['status'] : 0;
		$body   = isset( $answer['body'] ) && is_array( $answer['body'] ) ? $answer['body'] : array();

		if ( 200 !== $status ) {
			return self::problem( $status, $body, $context );
		}
		if ( self::is_recommendation( $body ) ) {
			return self::recommended( $body, $display, $context );
		}
		if ( self::is_no_option( $body ) ) {
			$text = 'UNKNOWN_POSTAL_CODE' === self::text( $body, 'reason' )
				? __( 'Flow doesn’t know this postal code, so it has nothing to recommend.', 'nayvara-flow' )
				: __( 'None of your carriers has a pickup point near this postal code that can take the parcel.', 'nayvara-flow' );
			return self::message( $text ) . ( ! empty( $display['reasons'] ) ? self::unavailable( $body ) : '' );
		}
		// A kind of answer that came after this version of the plugin.
		if ( '' !== self::text( $body, 'status' ) && 'RECOMMENDED' !== $body['status'] ) {
			return self::message( __( 'Flow answered something this version of the plugin doesn’t understand. Update the plugin.', 'nayvara-flow' ), 'error' );
		}
		// Not an answer from Flow at all: a page some proxy or network put in its place, or half an answer.
		return self::message( __( 'Flow could not answer just now. Try again in a minute.', 'nayvara-flow' ), 'error' );
	}

	/**
	 * Whether an answer is one the widget can show as it is, and so one worth keeping for the
	 * next time the order is opened.
	 *
	 * @param array $answer `status` and `body`, see Client.
	 */
	public static function understands( array $answer ): bool {
		$body = isset( $answer['body'] ) && is_array( $answer['body'] ) ? $answer['body'] : array();
		return isset( $answer['status'] ) && 200 === $answer['status'] && ( self::is_recommendation( $body ) || self::is_no_option( $body ) );
	}

	/**
	 * A recommendation names at least a carrier and a pickup point.
	 *
	 * @param array $body Flow's answer.
	 */
	private static function is_recommendation( array $body ): bool {
		if ( 'RECOMMENDED' !== self::text( $body, 'status' ) || ! isset( $body['recommended'] ) || ! is_array( $body['recommended'] ) ) {
			return false;
		}
		return self::is_option( $body['recommended'] );
	}

	/**
	 * Whether something is an option the widget can show: it names a carrier and a pickup point,
	 * in words.
	 *
	 * @param mixed $option A part of Flow's answer.
	 */
	private static function is_option( $option ): bool {
		if ( ! is_array( $option ) || ! isset( $option['point'] ) || ! is_array( $option['point'] ) ) {
			return false;
		}
		foreach ( array( $option['carrierName'] ?? null, $option['point']['name'] ?? null ) as $name ) {
			if ( ! is_string( $name ) || '' === trim( $name ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Flow answered that it has nothing to recommend.
	 *
	 * @param array $body Flow's answer.
	 */
	private static function is_no_option( array $body ): bool {
		return 'NO_OPTION' === self::text( $body, 'status' );
	}

	/**
	 * One line of text in the widget.
	 *
	 * @param string $text What to say.
	 * @param string $kind `info` or `error`.
	 */
	public static function message( string $text, string $kind = 'info' ): string {
		return sprintf( '<p class="nayvara-flow-message nayvara-flow-message--%s">%s</p>', esc_attr( $kind ), esc_html( $text ) );
	}

	/**
	 * The recommended option, and the best of each other carrier.
	 *
	 * @param array $body    Flow's answer.
	 * @param array $display See Settings::display().
	 * @param array $context See render().
	 */
	private static function recommended( array $body, array $display, array $context ): string {
		$recommended  = $body['recommended'];
		$alternatives = isset( $body['alternatives'] ) && is_array( $body['alternatives'] ) ? array_filter( $body['alternatives'], array( self::class, 'is_option' ) ) : array();
		// A merchant has a handful of carriers. More than this is not a list of them.
		$alternatives = array_slice( array_values( $alternatives ), 0, self::MAX_LISTED );
		$reasons      = ! empty( $display['reasons'] );

		$html  = '<p class="nayvara-flow-heading">' . esc_html__( 'Recommended', 'nayvara-flow' ) . '</p>';
		$html .= self::option( $recommended, $reasons, $reasons ? self::why_recommended( $recommended, $alternatives ) : '', true );

		if ( ! empty( $display['alternatives'] ) && $alternatives ) {
			$html .= '<p class="nayvara-flow-heading">' . esc_html__( 'Your other carriers', 'nayvara-flow' ) . '</p>';
			foreach ( $alternatives as $alternative ) {
				$html .= self::option( $alternative, $reasons, $reasons ? self::why_not( $recommended, $alternative ) : '', false );
			}
		}
		if ( $reasons ) {
			$html .= self::unavailable( $body );
		}
		if ( $reasons && isset( $body['destinationPrecision'] ) && 'POSTAL_AREA' === $body['destinationPrecision'] ) {
			$html .= '<p class="nayvara-flow-note">' . esc_html__( 'Flow doesn’t know exactly where this postal code is and has placed it by the postal codes around it, so the distances are rough.', 'nayvara-flow' ) . '</p>';
		}
		if ( ! empty( $body['weightAssumed'] ) ) {
			$html .= '<p class="nayvara-flow-note">' . esc_html__( 'No weight is known for this parcel, so the carriers are compared for their lightest parcel. Enter the weight below to check.', 'nayvara-flow' ) . '</p>';
		}
		if ( $reasons && ! empty( $context['flow_url'] ) ) {
			$html .= sprintf(
				'<p class="nayvara-flow-note">%s <a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
				esc_html__( 'For the costs behind this, sync your orders with Flow and get a full report.', 'nayvara-flow' ),
				esc_url( $context['flow_url'] ),
				esc_html__( 'Open Flow', 'nayvara-flow' )
			);
		}
		return $html;
	}

	/**
	 * One carrier and pickup point.
	 *
	 * @param array  $option      An option from Flow.
	 * @param bool   $facts       Also distance, opening hours and rating.
	 * @param string $why         A sentence on how it compares, or ''.
	 * @param bool   $recommended Whether it is the recommended one.
	 */
	private static function option( array $option, bool $facts, string $why, bool $recommended ): string {
		$point = isset( $option['point'] ) && is_array( $option['point'] ) ? $option['point'] : array();
		$html  = sprintf( '<div class="nayvara-flow-option%s">', $recommended ? ' nayvara-flow-option--recommended' : '' );
		$html .= sprintf(
			'<p class="nayvara-flow-option__carrier"><strong>%s</strong> <span>%s</span></p>',
			esc_html( self::text( $option, 'carrierName' ) ),
			esc_html( self::service( $option ) )
		);

		$html .= '<p class="nayvara-flow-option__point">';
		$html .= '<span class="nayvara-flow-option__name">' . esc_html( self::text( $point, 'name' ) ) . '</span>';
		$where = trim( self::text( $point, 'street' ) . ', ' . trim( self::text( $point, 'postalCode' ) . ' ' . self::text( $point, 'city' ) ), ', ' );
		if ( '' !== $where ) {
			$html .= '<br>' . esc_html( $where );
		}
		if ( '' !== self::text( $point, 'externalId' ) ) {
			$html .= '<br><span class="nayvara-flow-option__id">' . esc_html(
				sprintf(
					/* translators: %s: the carrier's own id for a pickup point. */
					__( 'Pickup point ID: %s', 'nayvara-flow' ),
					self::text( $point, 'externalId' )
				)
			) . '</span>';
		}
		$html .= '</p>';

		if ( $facts ) {
			$list = '';
			foreach ( self::facts( $option, $point ) as $fact ) {
				$list .= '<li>' . esc_html( $fact ) . '</li>';
			}
			if ( '' !== $list ) {
				$html .= '<ul class="nayvara-flow-option__facts">' . $list . '</ul>';
			}
		}
		if ( '' !== $why ) {
			$html .= '<p class="nayvara-flow-option__why">' . esc_html( $why ) . '</p>';
		}
		return $html . '</div>';
	}

	/**
	 * What is known about a pickup point, as short texts.
	 *
	 * @param array $option An option from Flow.
	 * @param array $point  Its pickup point.
	 * @return string[]
	 */
	private static function facts( array $option, array $point ): array {
		$facts = array();
		$type  = self::text( $point, 'type' );
		if ( 'LOCKER' === $type ) {
			$facts[] = __( 'Parcel locker', 'nayvara-flow' );
		} elseif ( 'STAFFED' === $type ) {
			$facts[] = __( 'Staffed pickup point', 'nayvara-flow' );
		}

		if ( isset( $option['distanceMeters'] ) && is_numeric( $option['distanceMeters'] ) ) {
			$meters = (int) $option['distanceMeters'];
			// From the middle of the postal code, which is not where the customer lives.
			if ( $meters < 100 ) {
				$facts[] = __( 'Less than 100 m from the customer’s postal code', 'nayvara-flow' );
			} elseif ( $meters < 1000 ) {
				/* translators: %s: a distance in metres. */
				$facts[] = sprintf( __( 'About %s m from the customer’s postal code', 'nayvara-flow' ), number_format_i18n( (int) ( round( $meters / 10 ) * 10 ) ) );
			} else {
				/* translators: %s: a distance in kilometres. */
				$facts[] = sprintf( __( 'About %s km from the customer’s postal code', 'nayvara-flow' ), number_format_i18n( $meters / 1000, 1 ) );
			}
		}

		if ( isset( $option['openHoursPerWeek'] ) && is_numeric( $option['openHoursPerWeek'] ) ) {
			$hours   = (float) $option['openHoursPerWeek'];
			$facts[] = $hours >= 167
				? __( 'Open around the clock', 'nayvara-flow' )
				/* translators: %s: a number of hours. */
				: sprintf( __( 'Open %s hours a week', 'nayvara-flow' ), number_format_i18n( (int) round( $hours ) ) );
		}

		if ( isset( $option['quality'] ) && is_numeric( $option['quality'] ) ) {
			/* translators: %s: a rating from 0 to 100. */
			$facts[] = sprintf( __( 'Flow’s rating of the pickup point: %s of 100', 'nayvara-flow' ), number_format_i18n( (int) $option['quality'] ) );
		}
		return $facts;
	}

	/**
	 * Why the recommended option won, next to the others.
	 *
	 * @param array   $recommended  The recommended option.
	 * @param array[] $alternatives The best of each other carrier.
	 */
	private static function why_recommended( array $recommended, array $alternatives ): string {
		if ( ! $alternatives ) {
			return __( 'The only one of your carriers that can take this parcel to this postal code.', 'nayvara-flow' );
		}
		$cheaper = false;
		$better  = false;
		foreach ( $alternatives as $alternative ) {
			$cheaper = $cheaper || 'LOWER' === self::text( $alternative, 'cost' );
			$better  = $better || self::quality( $alternative ) > self::quality( $recommended );
		}
		if ( ! $cheaper && ! $better ) {
			return __( 'None of your other carriers ships it for less, and none has a better pickup point.', 'nayvara-flow' );
		}
		if ( $cheaper && ! $better ) {
			return __( 'Not the cheapest to ship, but the pickup point is better. By your preferences in Flow, that is worth more.', 'nayvara-flow' );
		}
		if ( ! $cheaper && $better ) {
			return __( 'Another carrier has a better pickup point, but by your preferences in Flow that is not worth its higher shipping cost.', 'nayvara-flow' );
		}
		return __( 'The best balance of shipping cost and pickup point, by your preferences in Flow.', 'nayvara-flow' );
	}

	/**
	 * How another carrier's best option compares with the recommended one. Whole sentences, so
	 * that each can be translated as one.
	 *
	 * @param array $recommended The recommended option.
	 * @param array $alternative The other carrier's best option.
	 */
	private static function why_not( array $recommended, array $alternative ): string {
		$difference = self::quality( $alternative ) - self::quality( $recommended );
		$point      = $difference < 0 ? 'worse' : ( $difference > 0 ? 'better' : 'same' );
		$texts      = array(
			'LOWER'  => array(
				'worse'  => __( 'Lower shipping cost, but a worse pickup point.', 'nayvara-flow' ),
				'same'   => __( 'Lower shipping cost and as good a pickup point, but further down by your preferences in Flow.', 'nayvara-flow' ),
				'better' => __( 'Lower shipping cost and a better pickup point, but further down by your preferences in Flow.', 'nayvara-flow' ),
			),
			'SAME'   => array(
				'worse'  => __( 'Same shipping cost, and a worse pickup point.', 'nayvara-flow' ),
				'same'   => __( 'Same shipping cost and as good a pickup point.', 'nayvara-flow' ),
				'better' => __( 'Same shipping cost and a better pickup point, but further down by your preferences in Flow.', 'nayvara-flow' ),
			),
			'HIGHER' => array(
				'worse'  => __( 'Higher shipping cost, and a worse pickup point.', 'nayvara-flow' ),
				'same'   => __( 'Higher shipping cost, and the pickup point is no better.', 'nayvara-flow' ),
				'better' => __( 'A better pickup point, but a higher shipping cost.', 'nayvara-flow' ),
			),
		);
		$cost       = self::text( $alternative, 'cost' );
		return isset( $texts[ $cost ] ) ? $texts[ $cost ][ $point ] : '';
	}

	/**
	 * The merchant's services that can't take this parcel, and why.
	 *
	 * @param array $body Flow's answer.
	 */
	private static function unavailable( array $body ): string {
		if ( empty( $body['unavailable'] ) || ! is_array( $body['unavailable'] ) ) {
			return '';
		}
		$list = '';
		foreach ( array_slice( $body['unavailable'], 0, self::MAX_LISTED ) as $service ) {
			if ( ! is_array( $service ) ) {
				continue;
			}
			$name = trim( self::text( $service, 'carrierName' ) . ' ' . self::service( $service ) );
			if ( '' === $name ) {
				continue;
			}
			$text = 'TOO_HEAVY' === self::text( $service, 'reason' )
				/* translators: %s: a carrier and its service, e.g. "PostNord Service point". */
				? sprintf( __( '%s: the parcel is too heavy', 'nayvara-flow' ), $name )
				/* translators: %s: a carrier and its service, e.g. "PostNord Service point". */
				: sprintf( __( '%s: no pickup point near this postal code', 'nayvara-flow' ), $name );
			$list .= '<li>' . esc_html( $text ) . '</li>';
		}
		if ( '' === $list ) {
			return '';
		}
		return '<p class="nayvara-flow-heading">' . esc_html__( 'Can’t take this parcel', 'nayvara-flow' ) . '</p><ul class="nayvara-flow-unavailable">' . $list . '</ul>';
	}

	/**
	 * What to say when Flow gave no recommendation.
	 *
	 * @param int   $status  The HTTP status, 0 when Flow could not be reached.
	 * @param array $body    Flow's answer.
	 * @param array $context See render().
	 */
	private static function problem( int $status, array $body, array $context ): string {
		$reason = isset( $body['data'] ) && is_array( $body['data'] ) ? self::text( $body['data'], 'reason' ) : '';
		if ( 0 === $status ) {
			return self::message( __( 'Flow could not be reached. Try again in a minute.', 'nayvara-flow' ), 'error' );
		}
		if ( 409 === $status ) {
			return self::message( __( 'Flow can’t recommend anything yet: the carriers, prices and preferences have to be set up in Flow first.', 'nayvara-flow' ) )
				. self::link( (string) ( $context['flow_url'] ?? '' ), __( 'Open Flow', 'nayvara-flow' ), true );
		}
		if ( 401 === $status || 403 === $status || 404 === $status ) {
			return self::message( __( 'Flow no longer accepts this shop’s connection. An administrator has to connect the shop again.', 'nayvara-flow' ), 'error' )
				. self::link( (string) ( $context['settings_url'] ?? '' ), __( 'Flow settings', 'nayvara-flow' ), false );
		}
		if ( 400 === $status && 'INVALID_DESTINATION' === $reason ) {
			return self::message( __( 'The order’s postal code is not one Flow can read.', 'nayvara-flow' ) );
		}
		if ( 400 === $status && 'INVALID_WEIGHT' === $reason ) {
			return self::message( __( 'That is not a weight Flow can use.', 'nayvara-flow' ) );
		}
		return self::message( __( 'Flow could not answer just now. Try again in a minute.', 'nayvara-flow' ), 'error' );
	}

	/**
	 * A link on its own line, or nothing when there is nowhere to link to.
	 *
	 * @param string $url     Where to.
	 * @param string $text    The link's text.
	 * @param bool   $new_tab Whether it leaves the shop's admin.
	 */
	private static function link( string $url, string $text, bool $new_tab ): string {
		if ( '' === $url ) {
			return '';
		}
		return sprintf(
			'<p class="nayvara-flow-note"><a href="%s"%s>%s</a></p>',
			esc_url( $url ),
			$new_tab ? ' target="_blank" rel="noopener noreferrer"' : '',
			esc_html( $text )
		);
	}

	/**
	 * A service's name without its carrier's in front, which is shown next to it: "service point"
	 * for PostNord's "PostNord service point".
	 *
	 * @param array $named Something with a `carrierName` and a `serviceName`.
	 */
	private static function service( array $named ): string {
		$carrier = self::text( $named, 'carrierName' );
		$service = self::text( $named, 'serviceName' );
		if ( '' !== $carrier && 0 === stripos( $service, $carrier . ' ' ) ) {
			return ltrim( substr( $service, strlen( $carrier ) ) );
		}
		return $service;
	}

	/**
	 * A text field of an answer, or '' when it is missing or not text.
	 *
	 * @param array  $from The part of the answer.
	 * @param string $key  The field.
	 */
	private static function text( array $from, string $key ): string {
		return isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) ? (string) $from[ $key ] : '';
	}

	/**
	 * Flow's rating of an option's pickup point.
	 *
	 * @param array $option An option from Flow.
	 */
	private static function quality( array $option ): int {
		return isset( $option['quality'] ) && is_numeric( $option['quality'] ) ? (int) $option['quality'] : 0;
	}
}
