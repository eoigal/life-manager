<?php
/**
 * Daily "what's due" digest. Run from a server cron job:
 *   wp life-manager remind
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Reminders {

	public const LAST_SENT_OPTION = 'life_manager_last_digest';

	/** Default lead time per kind, in days. */
	public static function default_remind_days( ?string $kind ): int {
		$defaults = array(
			'renewal' => 30,
			'bill'    => 14,
		);
		return (int) apply_filters( 'life_manager_default_remind_days', $defaults[ $kind ] ?? 7, $kind );
	}

	/**
	 * Open items that are overdue or inside their reminder window.
	 *
	 * @return array{overdue: array, upcoming: array}
	 */
	public static function due_items( ?string $today = null ): array {
		$today   = $today ?: current_time( 'Y-m-d' );
		$horizon = ( new \DateTimeImmutable( $today ) )->modify( '+366 days' )->format( 'Y-m-d' );
		$result  = Repository::list(
			array(
				'status'     => 'open',
				'due_before' => $horizon,
				'limit'      => 200,
			)
		);
		$overdue  = array();
		$upcoming = array();
		foreach ( is_wp_error( $result ) ? array() : $result['items'] as $item ) {
			if ( empty( $item['due_date'] ) ) {
				continue;
			}
			if ( $item['due_date'] < $today ) {
				$overdue[] = $item;
				continue;
			}
			$lead   = $item['remind_days'] ?? self::default_remind_days( $item['kind'] ?? null );
			$window = ( new \DateTimeImmutable( $today ) )->modify( '+' . (int) $lead . ' days' )->format( 'Y-m-d' );
			if ( $item['due_date'] <= $window ) {
				$upcoming[] = $item;
			}
		}
		return array(
			'overdue'  => $overdue,
			'upcoming' => $upcoming,
		);
	}

	/**
	 * Plain-text digest body.
	 */
	public static function format( array $due ): string {
		$lines = array();
		$line  = static function ( array $item ): string {
			$parts = array( $item['due_date'], $item['title'] );
			if ( isset( $item['amount'] ) ) {
				$parts[] = sprintf( '%s %.2f', $item['currency'] ?? 'EUR', $item['amount'] );
			}
			if ( ! empty( $item['asset']['title'] ) ) {
				$parts[] = $item['asset']['title'];
			}
			return '- ' . implode( ' | ', $parts ) . "\n  " . $item['edit_url'];
		};

		if ( $due['overdue'] ) {
			$lines[] = 'OVERDUE';
			foreach ( $due['overdue'] as $item ) {
				$lines[] = $line( $item );
			}
			$lines[] = '';
		}
		if ( $due['upcoming'] ) {
			$lines[] = 'COMING UP';
			foreach ( $due['upcoming'] as $item ) {
				$lines[] = $line( $item );
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Send the digest (at most once a day unless forced).
	 *
	 * @return string What happened, for logging.
	 */
	public static function send( ?string $to = null, bool $force = false, bool $dry_run = false ): string {
		$today = current_time( 'Y-m-d' );
		if ( ! $force && ! $dry_run && get_option( self::LAST_SENT_OPTION ) === $today ) {
			return 'Already sent today.';
		}
		$due = self::due_items( $today );
		if ( ! $due['overdue'] && ! $due['upcoming'] ) {
			return 'Nothing due.';
		}
		$body    = self::format( $due );
		$subject = sprintf(
			'[%s] %d overdue, %d coming up',
			get_bloginfo( 'name' ),
			count( $due['overdue'] ),
			count( $due['upcoming'] )
		);
		if ( $dry_run ) {
			return $subject . "\n\n" . $body;
		}
		$to   = $to ?: (string) get_option( 'admin_email' );
		$sent = wp_mail( $to, $subject, $body );
		if ( $sent ) {
			update_option( self::LAST_SENT_OPTION, $today, false );
			return 'Sent to ' . $to . ': ' . $subject;
		}
		return 'wp_mail failed for ' . $to;
	}
}
