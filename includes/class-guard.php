<?php
/**
 * Data rule: no bank or card details on this site.
 *
 * Rejects text that looks like a payment card number (13–19 digits passing Luhn)
 * or an IBAN (valid mod-97 checksum). Service logins, PINs, account numbers and
 * MPRNs are allowed by design.
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Guard {

	/**
	 * Scan any value (string or nested array) for bank/card data.
	 *
	 * @param mixed $value Value to scan.
	 * @return string|null Human-readable reason if something sensitive was found, otherwise null.
	 */
	public static function find_sensitive( $value ): ?string {
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $child ) {
				$reason = self::find_sensitive( $child );
				if ( null !== $reason ) {
					return $reason;
				}
			}
			return null;
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}

		$text = wp_strip_all_tags_safe( $value );

		if ( self::contains_card_number( $text ) ) {
			return 'it looks like a payment card number';
		}
		if ( self::contains_iban( $text ) ) {
			return 'it looks like an IBAN / bank account number';
		}
		return null;
	}

	/**
	 * WP_Error if sensitive data is present, null otherwise.
	 *
	 * @param mixed $value Value to check.
	 */
	public static function check( $value ): ?\WP_Error {
		$reason = self::find_sensitive( $value );
		if ( null === $reason ) {
			return null;
		}
		return new \WP_Error(
			'life_manager_sensitive_data',
			sprintf(
				'Not saved: %s. Bank and card details are never stored on this site. Leave them out, or note where they are kept (e.g. "card details: in the password manager").',
				$reason
			),
			array( 'status' => 400 )
		);
	}

	public static function contains_card_number( string $text ): bool {
		// Runs of digits, optionally separated by single spaces or dashes.
		if ( ! preg_match_all( '/\d(?:[ -]?\d){12,18}/', $text, $matches ) ) {
			return false;
		}
		foreach ( $matches[0] as $candidate ) {
			$digits = preg_replace( '/\D/', '', $candidate );
			$len    = strlen( $digits );
			// Check every 13–19 digit window so a card inside a longer run is still caught.
			for ( $size = 13; $size <= min( 19, $len ); $size++ ) {
				for ( $start = 0; $start + $size <= $len; $start++ ) {
					$window = substr( $digits, $start, $size );
					if ( self::luhn( $window ) && self::plausible_card_prefix( $window ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	public static function contains_iban( string $text ): bool {
		$upper = strtoupper( $text );
		if ( ! preg_match_all( '/\b[A-Z]{2}\d{2}(?:\s?[A-Z0-9]){11,30}\b/', $upper, $matches ) ) {
			return false;
		}
		foreach ( $matches[0] as $candidate ) {
			$iban = preg_replace( '/\s+/', '', $candidate );
			// The match is greedy and may swallow following words; try each length.
			for ( $len = min( 34, strlen( $iban ) ); $len >= 15; $len-- ) {
				if ( self::iban_checksum_ok( substr( $iban, 0, $len ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function luhn( string $digits ): bool {
		$sum    = 0;
		$double = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$d = (int) $digits[ $i ];
			if ( $double ) {
				$d *= 2;
				if ( $d > 9 ) {
					$d -= 9;
				}
			}
			$sum   += $d;
			$double = ! $double;
		}
		return 0 === $sum % 10;
	}

	/**
	 * Major card networks start with 2–6 (Mastercard 2/5, Visa 4, Amex 3, Discover/UnionPay 6).
	 * Cuts false positives from random long numbers.
	 */
	private static function plausible_card_prefix( string $digits ): bool {
		return (bool) preg_match( '/^[2-6]/', $digits );
	}

	public static function iban_checksum_ok( string $iban ): bool {
		if ( strlen( $iban ) < 15 || strlen( $iban ) > 34 ) {
			return false;
		}
		$rearranged = substr( $iban, 4 ) . substr( $iban, 0, 4 );
		$numeric    = '';
		foreach ( str_split( $rearranged ) as $char ) {
			$numeric .= ctype_alpha( $char ) ? (string) ( ord( $char ) - 55 ) : $char;
		}
		$remainder = 0;
		foreach ( str_split( $numeric, 7 ) as $chunk ) {
			$remainder = (int) ( $remainder . $chunk ) % 97;
		}
		return 1 === $remainder;
	}
}

/**
 * Strip tags without depending on WordPress being loaded (keeps Guard unit-testable).
 */
function wp_strip_all_tags_safe( string $text ): string {
	return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text );
}
