<?php
/**
 * WP-CLI commands.
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

/**
 * Life Manager commands.
 */
final class CLI {

	/**
	 * Email the daily digest of overdue and upcoming items.
	 *
	 * ## OPTIONS
	 *
	 * [--to=<email>]
	 * : Recipient. Defaults to the site admin email.
	 *
	 * [--force]
	 * : Send even if a digest already went out today.
	 *
	 * [--dry-run]
	 * : Print the digest instead of sending it.
	 *
	 * ## EXAMPLES
	 *
	 *     wp life-manager remind
	 *     wp life-manager remind --dry-run
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function remind( $args, $assoc_args ): void {
		self::ensure_user();
		$result = Reminders::send(
			$assoc_args['to'] ?? null,
			isset( $assoc_args['force'] ),
			isset( $assoc_args['dry-run'] )
		);
		\WP_CLI::log( $result );
	}

	/**
	 * Export everything as JSON or CSV (portability).
	 *
	 * ## OPTIONS
	 *
	 * [--type=<type>]
	 * : item, asset, contact or all.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--format=<format>]
	 * : json or csv (csv flattens one type).
	 * ---
	 * default: json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp life-manager export > life-manager.json
	 *     wp life-manager export --type=item --format=csv > items.csv
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function export( $args, $assoc_args ): void {
		self::ensure_user();
		$types = 'all' === $assoc_args['type'] ? array( 'item', 'asset', 'contact' ) : array( $assoc_args['type'] );
		$data  = array();
		foreach ( $types as $type ) {
			$posts = get_posts(
				array(
					'post_type'      => Data_Model::post_type_for( $type ),
					'post_status'    => array( 'private', 'publish', 'draft', 'pending', 'future' ),
					'posts_per_page' => -1,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			$data[ $type ] = array_map( static fn( $p ) => Repository::serialize( $p, true ), $posts );
		}

		if ( 'csv' === $assoc_args['format'] ) {
			$rows    = array_merge( ...array_values( $data ) );
			$columns = array();
			foreach ( $rows as $row ) {
				$columns = array_unique( array_merge( $columns, array_keys( $row ) ) );
			}
			$flat = array_map(
				static function ( $row ) use ( $columns ) {
					$out = array();
					foreach ( $columns as $col ) {
						$value       = $row[ $col ] ?? '';
						$out[ $col ] = is_array( $value ) ? wp_json_encode( $value ) : $value;
					}
					return $out;
				},
				$rows
			);
			\WP_CLI\Utils\format_items( 'csv', $flat, $columns );
			return;
		}
		\WP_CLI::line( wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Show what's due, as an agent would see it.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Look-ahead window.
	 * ---
	 * default: 30
	 * ---
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Flags.
	 */
	public function due( $args, $assoc_args ): void {
		self::ensure_user();
		$until  = ( new \DateTimeImmutable( current_time( 'Y-m-d' ) ) )->modify( '+' . (int) $assoc_args['days'] . ' days' )->format( 'Y-m-d' );
		$result = Repository::list( array( 'status' => 'open', 'due_before' => $until ) );
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result );
		}
		$rows = array_map(
			static fn( $i ) => array(
				'id'      => $i['id'],
				'due'     => $i['due_date'] ?? '',
				'title'   => $i['title'],
				'kind'    => $i['kind'] ?? '',
				'asset'   => $i['asset']['title'] ?? '',
				'overdue' => $i['overdue'] ? 'yes' : '',
			),
			$result['items']
		);
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'due', 'title', 'kind', 'asset', 'overdue' ) );
	}

	/**
	 * Cron runs without a user, and private posts are only visible to users who
	 * can read them. Act as the first administrator unless --user was given.
	 */
	private static function ensure_user(): void {
		if ( get_current_user_id() ) {
			return;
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
			\WP_CLI::error( 'No administrator found; pass --user=<login>.' );
		}
		wp_set_current_user( (int) $admins[0] );
	}
}
