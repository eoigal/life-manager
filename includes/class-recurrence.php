<?php
/**
 * Recurrence rules: "every N day|week|month|year", optionally pinned to a month
 * ("every year in May", "every January").
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Recurrence {

	public const UNITS = array( 'day', 'week', 'month', 'year' );

	/**
	 * Normalise a recurrence array. Returns null when the item doesn't repeat.
	 *
	 * @param mixed $rule Array with interval, unit, month (all optional).
	 * @return array{interval:int,unit:string,month:int}|null
	 */
	public static function normalise( $rule ): ?array {
		if ( ! is_array( $rule ) ) {
			return null;
		}
		$interval = isset( $rule['interval'] ) ? (int) $rule['interval'] : 0;
		$unit     = isset( $rule['unit'] ) ? strtolower( (string) $rule['unit'] ) : '';
		$month    = isset( $rule['month'] ) ? (int) $rule['month'] : 0;

		if ( $interval < 1 || ! in_array( $unit, self::UNITS, true ) ) {
			return null;
		}
		if ( $month < 1 || $month > 12 || 'year' !== $unit ) {
			$month = 0;
		}
		return array(
			'interval' => $interval,
			'unit'     => $unit,
			'month'    => $month,
		);
	}

	/**
	 * Next due date after $from (Y-m-d).
	 *
	 * @param string $from Base date: the previous due date, or the completion date when there was none.
	 * @param array  $rule Normalised rule.
	 */
	public static function next( string $from, array $rule ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $from ) ?: new \DateTimeImmutable( 'today' );
		$day  = (int) $date->format( 'j' );

		switch ( $rule['unit'] ) {
			case 'day':
				return $date->modify( '+' . $rule['interval'] . ' days' )->format( 'Y-m-d' );
			case 'week':
				return $date->modify( '+' . ( 7 * $rule['interval'] ) . ' days' )->format( 'Y-m-d' );
			case 'month':
				return self::add_months( $date, $rule['interval'], $day )->format( 'Y-m-d' );
			case 'year':
			default:
				$next = self::add_months( $date, 12 * $rule['interval'], $day );
				if ( $rule['month'] ) {
					$year = (int) $next->format( 'Y' );
					$next = self::clamp( $year, $rule['month'], $day );
				}
				return $next->format( 'Y-m-d' );
		}
	}

	/**
	 * Human description, e.g. "every 2 years", "every year in May".
	 */
	public static function describe( ?array $rule ): string {
		if ( ! $rule ) {
			return 'does not repeat';
		}
		$text = 1 === $rule['interval']
			? 'every ' . $rule['unit']
			: sprintf( 'every %d %ss', $rule['interval'], $rule['unit'] );
		if ( $rule['month'] ) {
			$text .= ' in ' . gmdate( 'F', gmmktime( 0, 0, 0, $rule['month'], 1, 2000 ) );
		}
		return $text;
	}

	/** Add months without PHP's overflow (31 Jan + 1 month = 28/29 Feb, not 3 Mar). */
	private static function add_months( \DateTimeImmutable $date, int $months, int $day ): \DateTimeImmutable {
		$total = (int) $date->format( 'Y' ) * 12 + ( (int) $date->format( 'n' ) - 1 ) + $months;
		return self::clamp( intdiv( $total, 12 ), $total % 12 + 1, $day );
	}

	private static function clamp( int $year, int $month, int $day ): \DateTimeImmutable {
		$last = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ) ) )->format( 't' );
		return new \DateTimeImmutable( sprintf( '%04d-%02d-%02d', $year, $month, min( $day, $last ) ) );
	}
}
