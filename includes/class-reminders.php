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
	public const CRON_HOOK        = 'life_manager_daily_digest';

	/**
	 * The digest schedules itself with WP-Cron, so no server cron job is needed.
	 * Scheduling is checked on every load (not just activation) because git
	 * deployments replace files without re-running the activation hook.
	 * Return false from the life_manager_wp_cron_digest filter to turn it off
	 * (e.g. when a server cron job runs `wp life-manager remind` instead).
	 */
	public static function hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run_scheduled' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	public static function enabled(): bool {
		return (bool) apply_filters( 'life_manager_wp_cron_digest', true );
	}

	public static function ensure_scheduled(): void {
		if ( ! self::enabled() ) {
			self::unschedule();
			return;
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( self::next_run_timestamp(), 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/** Next occurrence of the digest time (default 08:00, site timezone). */
	public static function next_run_timestamp(): int {
		$time = (string) apply_filters( 'life_manager_digest_time', '08:00' );
		$tz   = wp_timezone();
		$now  = new \DateTimeImmutable( 'now', $tz );
		$run  = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $now->format( 'Y-m-d' ) . ' ' . $time, $tz ) ?: $now->setTime( 8, 0 );
		if ( $run <= $now ) {
			$run = $run->modify( '+1 day' );
		}
		return $run->getTimestamp();
	}

	public static function run_scheduled(): void {
		$previous = get_current_user_id();
		if ( ! self::act_as_admin() ) {
			return;
		}
		self::send();
		wp_set_current_user( $previous );
	}

	/**
	 * Cron runs without a user, and private records are only visible to users who
	 * can read them. Act as the first administrator if nobody is logged in.
	 */
	public static function act_as_admin(): bool {
		if ( get_current_user_id() ) {
			return true;
		}
		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'fields'  => 'ID',
			)
		);
		if ( ! $admins ) {
			return false;
		}
		wp_set_current_user( (int) $admins[0] );
		return true;
	}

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
