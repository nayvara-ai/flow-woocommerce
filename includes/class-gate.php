<?php
/**
 * Lets only a few of the shop's requests wait for Flow at the same time.
 *
 * @package Nayvara\Flow
 */

namespace Nayvara\Flow;

defined( 'ABSPATH' ) || exit;

/**
 * Each request that asks Flow for a recommendation takes one of a few slots first, and gives it
 * back when Flow has answered or the wait is over. When all are taken, the next request does not
 * wait: it is told so at once. So however many orders are opened in the same moment, and however
 * slow Flow is, no more than this many of the shop's PHP workers are ever waiting for Flow. The
 * rest stay free for the shop and its checkout.
 *
 * A slot is a row in the options table, put there with INSERT IGNORE: the database lets only one
 * request have it, with or without an object cache. WordPress locks its own updates the same way.
 */
class Gate {

	private const SLOTS = 2;

	/** A request that died holding a slot: the slot is free again after this many seconds. */
	private const STALE_SECONDS = 30;

	public const PREFIX = 'nayvara_flow_slot_';

	/**
	 * Takes a slot.
	 *
	 * @return string|null The slot to give back, '' when the database could not say (then nothing
	 *                     is held and nobody is held up), or null when all slots are taken.
	 */
	public function enter(): ?string {
		$slot = $this->take();
		if ( null !== $slot ) {
			return $slot;
		}
		// All taken. If by requests that never gave theirs back, those are free now.
		return $this->clear_stale() ? $this->take() : null;
	}

	/**
	 * Gives a slot back.
	 *
	 * @param string $slot What enter() answered.
	 */
	public function leave( string $slot ): void {
		global $wpdb;
		if ( '' === $slot ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Never read through the options API, so there is no cache to keep in step.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $slot ) );
	}

	/**
	 * The first free slot, if any.
	 */
	private function take(): ?string {
		global $wpdb;
		for ( $n = 1; $n <= self::SLOTS; $n++ ) {
			$slot = self::PREFIX . $n;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only the database can hand a row to exactly one request.
			$taken = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$slot,
					(string) time()
				)
			);
			if ( false === $taken ) {
				// A database that can't be written to must not turn the widget off for good.
				return '';
			}
			if ( $taken ) {
				return $slot;
			}
		}
		return null;
	}

	/**
	 * Frees the slots of requests that never gave them back. Whether there were any.
	 */
	private function clear_stale(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See leave().
		$cleared = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
				$wpdb->esc_like( self::PREFIX ) . '%',
				time() - self::STALE_SECONDS
			)
		);
		return (bool) $cleared;
	}
}
