<?php
/**
 * Reads and writes items, assets and contacts. Abilities, WP-CLI and admin
 * saves all go through here so the rules (privacy, bank/card guard,
 * recurrence) apply however data arrives.
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Repository {

	private const READ_STATUSES = array( 'private', 'publish', 'draft', 'pending', 'future' );
	private const MAX_RESULTS   = 200;

	/**
	 * Friendly field name => [ meta key, kind ] per type.
	 * kind: string | date | number | int | ref:<type> | refs:<type> | json
	 */
	private static function field_map( string $type ): array {
		$common = array( 'extra' => array( 'lm_extra', 'json' ) );
		$maps   = array(
			'item'    => array(
				'date'        => array( 'lm_date', 'date' ),
				'due_date'    => array( 'lm_due_date', 'date' ),
				'status'      => array( 'lm_status', 'status' ),
				'amount'      => array( 'lm_amount', 'number' ),
				'currency'    => array( 'lm_currency', 'currency' ),
				'payee'       => array( 'lm_payee', 'string' ),
				'broker'      => array( 'lm_broker', 'string' ),
				'remind_days' => array( 'lm_remind_days', 'int' ),
				'asset'       => array( 'lm_asset_id', 'ref:asset' ),
				'parent'      => array( 'lm_parent_id', 'ref:item' ),
				'contact'     => array( 'lm_contact_id', 'ref:contact' ),
			),
			'asset'   => array(
				'asset_type'   => array( 'lm_asset_type', 'asset_type' ),
				'role'         => array( 'lm_role', 'string' ),
				'model'        => array( 'lm_model', 'string' ),
				'location'     => array( 'lm_location', 'string' ),
				'installer'    => array( 'lm_installer', 'string' ),
				'account_ref'  => array( 'lm_account_ref', 'string' ),
				'parent_asset' => array( 'lm_parent_asset_id', 'ref:asset' ),
				'contacts'     => array( 'lm_contact_ids', 'refs:contact' ),
			),
			'contact' => array(
				'company' => array( 'lm_company', 'string' ),
				'phone'   => array( 'lm_phone', 'string' ),
				'email'   => array( 'lm_email', 'string' ),
				'website' => array( 'lm_website', 'string' ),
			),
		);
		return ( $maps[ $type ] ?? array() ) + $common;
	}

	// ---------------------------------------------------------------- writes

	/**
	 * @param array $input Ability input.
	 * @return array|\WP_Error Serialized record.
	 */
	public static function create( array $input ) {
		$type      = $input['type'] ?? 'item';
		$post_type = Data_Model::post_type_for( $type );
		if ( ! $post_type ) {
			return new \WP_Error( 'life_manager_bad_type', 'type must be item, asset or contact.' );
		}
		if ( empty( $input['title'] ) ) {
			return new \WP_Error( 'life_manager_missing_title', 'A title is required.' );
		}
		$guard = Guard::check( $input );
		if ( $guard ) {
			return $guard;
		}

		$meta = self::prepare_meta( $type, $input );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}
		// Paying "the renewal" means paying its current occurrence, even if an older one was referenced.
		if ( 'item' === $type && ! empty( $meta['lm_parent_id'] ) ) {
			$meta['lm_parent_id'] = self::current_occurrence( (int) $meta['lm_parent_id'] );
		}
		if ( 'item' === $type ) {
			$meta += array(
				'lm_status'   => self::default_status( $input ),
				'lm_currency' => isset( $input['amount'] ) ? 'EUR' : '',
			);
			if ( 'payment' === ( $input['kind'] ?? '' ) && empty( $meta['lm_date'] ) ) {
				$meta['lm_date'] = current_time( 'Y-m-d' );
			}
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => $post_type,
				'post_status'  => 'private',
				'post_title'   => sanitize_text_field( $input['title'] ),
				'post_content' => wp_kses_post( $input['content'] ?? '' ),
				'post_parent'  => 'asset' === $type ? (int) ( $meta['lm_parent_asset_id'] ?? 0 ) : 0,
				'meta_input'   => array_filter( $meta, static fn( $v ) => '' !== $v && null !== $v ),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::apply_terms( $post_id, $type, $input );

		// A payment (or anything flagged) completes the renewal/task it belongs to.
		if ( 'item' === $type && ! empty( $meta['lm_parent_id'] ) && self::should_complete_parent( $input ) ) {
			$parent_done = self::complete( (int) $meta['lm_parent_id'], $meta['lm_date'] ?? current_time( 'Y-m-d' ) );
			if ( is_wp_error( $parent_done ) ) {
				return $parent_done;
			}
		}

		// Created already done (e.g. "I serviced the boiler today") and recurring: schedule the next one.
		if ( 'item' === $type && 'done' === ( $meta['lm_status'] ?? '' ) ) {
			self::complete( $post_id, $meta['lm_date'] ?? current_time( 'Y-m-d' ) );
		}

		return self::serialize( get_post( $post_id ), true );
	}

	/**
	 * @param array $input Ability input; must include id.
	 * @return array|\WP_Error
	 */
	public static function update( array $input ) {
		$post = self::get_post( (int) ( $input['id'] ?? 0 ) );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$guard = Guard::check( $input );
		if ( $guard ) {
			return $guard;
		}
		$type = Data_Model::type_for( $post->post_type );
		$meta = self::prepare_meta( $type, $input );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}

		$postarr = array( 'ID' => $post->ID );
		if ( isset( $input['title'] ) ) {
			$postarr['post_title'] = sanitize_text_field( $input['title'] );
		}
		if ( isset( $input['content'] ) ) {
			$postarr['post_content'] = wp_kses_post( $input['content'] );
		}
		if ( ! empty( $input['append_content'] ) ) {
			$base                    = $postarr['post_content'] ?? $post->post_content;
			$postarr['post_content'] = trim( $base . "\n" . wp_kses_post( $input['append_content'] ) );
		}
		if ( 'asset' === $type && array_key_exists( 'lm_parent_asset_id', $meta ) ) {
			$postarr['post_parent'] = (int) $meta['lm_parent_asset_id'];
		}

		$marking_done = ! empty( $input['mark_done'] ) || ( 'done' === ( $meta['lm_status'] ?? '' ) && 'done' !== get_post_meta( $post->ID, 'lm_status', true ) );
		unset( $meta['lm_status'] ); // Completion goes through complete() so recurrence fires.
		if ( isset( $input['status'] ) && ! $marking_done ) {
			$meta['lm_status'] = $input['status'];
		}

		$result = wp_update_post( $postarr, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $meta as $key => $value ) {
			if ( '' === $value || null === $value ) {
				delete_post_meta( $post->ID, $key );
			} else {
				update_post_meta( $post->ID, $key, $value );
			}
		}
		self::apply_terms( $post->ID, $type, $input );

		if ( 'item' === $type && $marking_done ) {
			$done = self::complete( $post->ID, $input['completed_date'] ?? current_time( 'Y-m-d' ) );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}

		return self::serialize( get_post( $post->ID ), true );
	}

	/**
	 * Create many records in one call. Records can refer to earlier ones in the
	 * same batch with "$<ref>" (e.g. parent: "$cullane-insurance"); assets and
	 * contacts can also be referred to by title. Records that already exist are
	 * skipped, so a batch can safely be re-run.
	 *
	 * @param array $input { records: array, dry_run?: bool, skip_existing?: bool }
	 * @return array|\WP_Error
	 */
	public static function import( array $input ) {
		$records = $input['records'] ?? array();
		if ( ! is_array( $records ) || ! $records ) {
			return new \WP_Error( 'life_manager_empty_import', 'records must be a non-empty list.' );
		}
		if ( count( $records ) > 200 ) {
			return new \WP_Error( 'life_manager_import_too_big', 'At most 200 records per import.' );
		}

		// Check the whole batch before writing anything.
		$guard = Guard::check( $records );
		if ( $guard ) {
			return $guard;
		}
		$seen_refs = array();
		foreach ( $records as $i => $record ) {
			if ( empty( $record['title'] ) ) {
				return new \WP_Error( 'life_manager_missing_title', sprintf( 'Record %d has no title.', $i ) );
			}
			foreach ( array( 'parent', 'asset', 'contact', 'parent_asset' ) as $field ) {
				$value = $record[ $field ] ?? null;
				if ( is_string( $value ) && str_starts_with( $value, '$' ) && ! isset( $seen_refs[ substr( $value, 1 ) ] ) ) {
					return new \WP_Error( 'life_manager_bad_ref', sprintf( 'Record %d refers to %s before it is defined; put that record earlier in the list.', $i, $value ) );
				}
			}
			if ( ! empty( $record['ref'] ) ) {
				$seen_refs[ $record['ref'] ] = true;
			}
		}

		$dry_run     = ! empty( $input['dry_run'] );
		$skip        = $input['skip_existing'] ?? true;
		$on_existing = $input['on_existing'] ?? 'skip';
		$refs    = array();
		$results = array();

		foreach ( $records as $i => $record ) {
			$ref = $record['ref'] ?? null;
			unset( $record['ref'] );
			foreach ( array( 'parent', 'asset', 'contact', 'parent_asset' ) as $field ) {
				if ( isset( $record[ $field ] ) && is_string( $record[ $field ] ) && str_starts_with( $record[ $field ], '$' ) ) {
					$record[ $field ] = $refs[ substr( $record[ $field ], 1 ) ] ?? 0;
				}
			}
			if ( ! empty( $record['contacts'] ) ) {
				$record['contacts'] = array_map(
					static fn( $c ) => is_string( $c ) && str_starts_with( $c, '$' ) ? ( $refs[ substr( $c, 1 ) ] ?? 0 ) : $c,
					(array) $record['contacts']
				);
			}

			$existing = $skip ? self::find_existing( $record ) : 0;
			if ( $existing && 'update' === $on_existing ) {
				$refs[ $ref ?? "#$i" ] = $existing;
				if ( $dry_run ) {
					$results[] = array( 'index' => $i, 'status' => 'would_update', 'id' => $existing, 'title' => $record['title'] );
					continue;
				}
				$changes = $record;
				unset( $changes['type'] );
				$updated = self::update( array( 'id' => $existing ) + $changes );
				if ( is_wp_error( $updated ) ) {
					return array(
						'completed' => false,
						'error'     => sprintf( 'Stopped at record %d (%s): %s', $i, $record['title'], $updated->get_error_message() ),
						'results'   => $results,
					);
				}
				$results[] = array( 'index' => $i, 'status' => 'updated', 'id' => $existing, 'title' => $record['title'] );
				continue;
			}
			if ( $existing ) {
				$refs[ $ref ?? "#$i" ] = $existing;
				$results[]             = array( 'index' => $i, 'status' => 'skipped_existing', 'id' => $existing, 'title' => $record['title'] );
				continue;
			}
			if ( $dry_run ) {
				$refs[ $ref ?? "#$i" ] = -1 - $i; // Placeholder so later refs resolve.
				$results[]             = array( 'index' => $i, 'status' => 'would_create', 'title' => $record['title'] );
				continue;
			}

			if ( ! empty( $record['append_content'] ) ) {
				$record['content'] = trim( ( $record['content'] ?? '' ) . "\n" . $record['append_content'] );
				unset( $record['append_content'] );
			}
			$created = self::create( $record );
			if ( is_wp_error( $created ) ) {
				return array(
					'completed' => false,
					'error'     => sprintf( 'Stopped at record %d (%s): %s', $i, $record['title'], $created->get_error_message() ),
					'results'   => $results,
					'created'   => count( array_filter( $results, static fn( $r ) => 'created' === $r['status'] ) ),
				);
			}
			$refs[ $ref ?? "#$i" ] = $created['id'];
			$results[]             = array( 'index' => $i, 'status' => 'created', 'id' => $created['id'], 'title' => $created['title'] );
		}

		$count = static fn( string $status ) => count( array_filter( $results, static fn( $r ) => $status === $r['status'] ) );
		return array(
			'completed' => true,
			'dry_run'   => $dry_run,
			'created'   => $count( 'created' ),
			'updated'   => $count( 'updated' ),
			'skipped'   => $count( 'skipped_existing' ),
			'results'   => $results,
		);
	}

	/** An identical record already stored? Items match on title + kind + dates + amount; assets/contacts on title. */
	private static function find_existing( array $record ): int {
		$type      = $record['type'] ?? 'item';
		$post_type = Data_Model::post_type_for( $type );
		if ( ! $post_type ) {
			return 0;
		}
		$candidates = array_filter(
			self::query( array( 'post_type' => $post_type, 's' => $record['title'] ) ),
			static fn( $p ) => 0 === strcasecmp( $p->post_title, (string) $record['title'] )
		);
		foreach ( $candidates as $post ) {
			if ( 'item' !== $type ) {
				return $post->ID;
			}
			$stored = self::serialize( $post );
			if ( ( $stored['kind'] ?? null ) !== ( $record['kind'] ?? null ) ) {
				continue;
			}
			if ( ( $stored['date'] ?? null ) !== ( $record['date'] ?? null ) ) {
				continue;
			}
			// Amount identifies a dated record (a payment); for undated ones (bills, renewals, tasks) it is just a field that may be updated.
			if ( ! empty( $record['date'] ) && isset( $record['amount'] ) && abs( ( $stored['amount'] ?? -1 ) - (float) $record['amount'] ) > 0.001 ) {
				continue;
			}
			// For undated items (renewals, tasks), the due date must match any occurrence in its chain.
			if ( empty( $record['date'] ) && ! empty( $record['due_date'] ) ) {
				$dues = array_map( static fn( $id ) => get_post_meta( $id, 'lm_due_date', true ), self::occurrence_ids( $post->ID ) );
				if ( ! in_array( $record['due_date'], $dues, true ) ) {
					continue;
				}
			}
			return $post->ID;
		}
		return 0;
	}

	/** Follow a recurrence chain forward to the occurrence that is still open (or the last one). */
	private static function current_occurrence( int $item_id ): int {
		$current = $item_id;
		for ( $i = 0; $i < 100; $i++ ) {
			if ( 'done' !== get_post_meta( $current, 'lm_status', true ) ) {
				return $current;
			}
			$next = (int) get_post_meta( $current, 'lm_next_id', true );
			if ( ! $next || ! get_post( $next ) ) {
				return $current;
			}
			$current = $next;
		}
		return $current;
	}

	/**
	 * Move a record to the trash (recoverable from wp-admin for 30 days).
	 *
	 * @return array|\WP_Error
	 */
	public static function trash( int $id ) {
		$post = self::get_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$summary = self::serialize( $post );
		if ( ! wp_trash_post( $post->ID ) ) {
			return new \WP_Error( 'life_manager_trash_failed', sprintf( 'Could not move record %d to the trash.', $id ) );
		}
		return array(
			'trashed' => true,
			'record'  => $summary,
			'note'    => 'Moved to the trash; restore it from the trash in wp-admin within 30 days if needed.',
		);
	}

	/**
	 * Mark an item done and, if it repeats, create the next occurrence (once).
	 *
	 * @return int|\WP_Error|null ID of the next occurrence, null if it doesn't repeat.
	 */
	public static function complete( int $item_id, string $date ) {
		$post = self::get_post( $item_id, Data_Model::ITEM );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		update_post_meta( $item_id, 'lm_status', 'done' );
		update_post_meta( $item_id, 'lm_completed_date', self::date_or_today( $date ) );

		$existing_next = (int) get_post_meta( $item_id, 'lm_next_id', true );
		if ( $existing_next && get_post( $existing_next ) ) {
			return $existing_next;
		}
		$rule = self::rule_for( $item_id );
		if ( ! $rule ) {
			return null;
		}

		$base = get_post_meta( $item_id, 'lm_due_date', true ) ?: self::date_or_today( $date );
		$next_due = Recurrence::next( $base, $rule );

		$copy = array( 'lm_recur_interval', 'lm_recur_unit', 'lm_recur_month', 'lm_remind_days', 'lm_asset_id', 'lm_contact_id', 'lm_payee', 'lm_broker', 'lm_amount', 'lm_currency', 'lm_extra' );
		$meta = array(
			'lm_due_date' => $next_due,
			'lm_status'   => 'open',
		);
		foreach ( $copy as $key ) {
			$value = get_post_meta( $item_id, $key, true );
			if ( '' !== $value && null !== $value ) {
				$meta[ $key ] = $value;
			}
		}

		$next_id = wp_insert_post(
			array(
				'post_type'   => Data_Model::ITEM,
				'post_status' => 'private',
				'post_title'  => $post->post_title,
				'meta_input'  => $meta,
			),
			true
		);
		if ( is_wp_error( $next_id ) ) {
			return $next_id;
		}
		foreach ( array( Data_Model::KIND, Data_Model::TAG ) as $taxonomy ) {
			$terms = wp_get_object_terms( $item_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) && $terms ) {
				wp_set_object_terms( $next_id, $terms, $taxonomy );
			}
		}
		update_post_meta( $item_id, 'lm_next_id', $next_id );
		return $next_id;
	}

	/**
	 * Admin/REST saves: if someone set status to done by hand, schedule the next occurrence.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public static function on_admin_save( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( 'done' === get_post_meta( $post_id, 'lm_status', true ) && ! get_post_meta( $post_id, 'lm_next_id', true ) && self::rule_for( $post_id ) ) {
			self::complete( $post_id, get_post_meta( $post_id, 'lm_completed_date', true ) ?: current_time( 'Y-m-d' ) );
		}
	}

	// ----------------------------------------------------------------- reads

	/**
	 * @return array|\WP_Error Full record, with linked asset, contacts, parent and history.
	 */
	public static function get( int $id ) {
		$post = self::get_post( $id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$record = self::serialize( $post, true );
		$type   = Data_Model::type_for( $post->post_type );

		if ( 'item' === $type ) {
			// History: payments etc. logged against this item, plus earlier occurrences of it.
			$record['history'] = array_map(
				static fn( $p ) => self::serialize( $p ),
				self::query(
					array(
						'post_type'  => Data_Model::ITEM,
						'meta_query' => array( array( 'key' => 'lm_parent_id', 'value' => self::occurrence_ids( $post->ID ), 'compare' => 'IN' ) ),
					)
				)
			);
			usort( $record['history'], static fn( $a, $b ) => strcmp( (string) ( $b['date'] ?? '' ), (string) ( $a['date'] ?? '' ) ) );
		}
		if ( 'asset' === $type ) {
			$record['sub_assets'] = array_map(
				static fn( $p ) => self::link( $p->ID ),
				self::query( array( 'post_type' => Data_Model::ASSET, 'post_parent' => $post->ID ) )
			);
			$record['open_items'] = array_map(
				static fn( $p ) => self::serialize( $p ),
				self::query(
					array(
						'post_type'  => Data_Model::ITEM,
						'meta_query' => array(
							array( 'key' => 'lm_asset_id', 'value' => $post->ID ),
							array( 'key' => 'lm_status', 'value' => 'open' ),
						),
					)
				)
			);
		}
		return $record;
	}

	/**
	 * Filtered list. See Abilities::list_schema() for the filters.
	 *
	 * @return array|\WP_Error { items, count, totals }
	 */
	public static function list( array $filters ) {
		$type      = $filters['type'] ?? 'item';
		$post_type = Data_Model::post_type_for( $type );
		if ( ! $post_type ) {
			return new \WP_Error( 'life_manager_bad_type', 'type must be item, asset or contact.' );
		}
		$args       = array( 'post_type' => $post_type );
		$meta_query = array();
		$today      = current_time( 'Y-m-d' );

		if ( ! empty( $filters['kind'] ) && 'item' === $type ) {
			$args['tax_query'][] = array( 'taxonomy' => Data_Model::KIND, 'field' => 'slug', 'terms' => (array) $filters['kind'] );
		}
		if ( ! empty( $filters['tags'] ) ) {
			$args['tax_query'][] = array( 'taxonomy' => Data_Model::TAG, 'field' => 'slug', 'terms' => array_map( 'sanitize_title', (array) $filters['tags'] ) );
		}
		if ( 'item' === $type ) {
			$status = $filters['status'] ?? 'any';
			if ( 'overdue' === $status ) {
				$meta_query[] = array( 'key' => 'lm_status', 'value' => 'open' );
				$meta_query[] = array( 'key' => 'lm_due_date', 'value' => $today, 'compare' => '<', 'type' => 'DATE' );
			} elseif ( in_array( $status, Data_Model::STATUSES, true ) ) {
				$meta_query[] = array( 'key' => 'lm_status', 'value' => $status );
			}
			if ( ! empty( $filters['due_before'] ) ) {
				$meta_query[] = array( 'key' => 'lm_due_date', 'value' => $filters['due_before'], 'compare' => '<=', 'type' => 'DATE' );
			}
			if ( ! empty( $filters['due_after'] ) ) {
				$meta_query[] = array( 'key' => 'lm_due_date', 'value' => $filters['due_after'], 'compare' => '>=', 'type' => 'DATE' );
			}
			if ( ! empty( $filters['date_before'] ) ) {
				$meta_query[] = array( 'key' => 'lm_date', 'value' => $filters['date_before'], 'compare' => '<=', 'type' => 'DATE' );
			}
			if ( ! empty( $filters['date_after'] ) ) {
				$meta_query[] = array( 'key' => 'lm_date', 'value' => $filters['date_after'], 'compare' => '>=', 'type' => 'DATE' );
			}
			if ( ! empty( $filters['parent'] ) ) {
				$meta_query[] = array( 'key' => 'lm_parent_id', 'value' => self::occurrence_ids( (int) $filters['parent'] ), 'compare' => 'IN' );
			}
		}
		if ( ! empty( $filters['asset'] ) ) {
			$asset_id = self::resolve_ref( $filters['asset'], 'asset' );
			if ( is_wp_error( $asset_id ) ) {
				return $asset_id;
			}
			if ( 'asset' === $type ) {
				$args['post_parent'] = $asset_id;
			} else {
				$ids          = ( $filters['include_sub_assets'] ?? true ) ? self::asset_tree( $asset_id ) : array( $asset_id );
				$meta_query[] = array( 'key' => 'lm_asset_id', 'value' => $ids, 'compare' => 'IN' );
			}
		}
		if ( ! empty( $filters['asset_type'] ) && 'asset' === $type ) {
			$meta_query[] = array( 'key' => 'lm_asset_type', 'value' => (array) $filters['asset_type'], 'compare' => 'IN' );
		}
		if ( $meta_query ) {
			$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $meta_query );
		}

		$records = array_map( static fn( $p ) => self::serialize( $p ), self::query( $args ) );
		$records = self::sort( $records, $filters['order'] ?? null, $filters );
		$limit   = min( self::MAX_RESULTS, max( 1, (int) ( $filters['limit'] ?? 50 ) ) );
		$total   = count( $records );
		$records = array_slice( $records, 0, $limit );

		return array(
			'items'     => $records,
			'count'     => count( $records ),
			'total'     => $total,
			'truncated' => $total > $limit,
			'totals'    => self::totals( $records ),
		);
	}

	/**
	 * Free-text search across titles, content and the main text fields.
	 */
	public static function search( array $input ) {
		$query = trim( (string) ( $input['query'] ?? '' ) );
		if ( '' === $query ) {
			return new \WP_Error( 'life_manager_empty_query', 'query is required.' );
		}
		$types = ! empty( $input['type'] )
			? array( Data_Model::post_type_for( $input['type'] ) )
			: Data_Model::post_types();
		$types = array_filter( $types );

		$by_text = self::query( array( 'post_type' => $types, 's' => $query ) );

		$meta_or = array( 'relation' => 'OR' );
		foreach ( array( 'lm_payee', 'lm_broker', 'lm_model', 'lm_location', 'lm_installer', 'lm_company', 'lm_account_ref', 'lm_role' ) as $key ) {
			$meta_or[] = array( 'key' => $key, 'value' => $query, 'compare' => 'LIKE' );
		}
		$by_meta = self::query( array( 'post_type' => $types, 'meta_query' => $meta_or ) );

		$posts = array();
		foreach ( array_merge( $by_text, $by_meta ) as $p ) {
			$posts[ $p->ID ] = $p;
		}
		if ( ! empty( $input['kind'] ) ) {
			$posts = array_filter( $posts, static fn( $p ) => has_term( $input['kind'], Data_Model::KIND, $p ) );
		}

		$records = self::sort( array_map( static fn( $p ) => self::serialize( $p ), array_values( $posts ) ), 'date_desc', array() );
		$limit   = min( self::MAX_RESULTS, max( 1, (int) ( $input['limit'] ?? 25 ) ) );
		return array(
			'items' => array_slice( $records, 0, $limit ),
			'count' => min( $limit, count( $records ) ),
			'total' => count( $records ),
		);
	}

	// --------------------------------------------------------------- helpers

	private static function query( array $args ): array {
		$args += array(
			'post_status'      => self::READ_STATUSES,
			'posts_per_page'   => 500,
			'no_found_rows'    => true,
			'suppress_filters' => false,
			'orderby'          => 'date',
			'order'            => 'DESC',
		);
		return get_posts( $args );
	}

	/**
	 * @return \WP_Post|\WP_Error
	 */
	private static function get_post( int $id, ?string $post_type = null ) {
		$post = $id ? get_post( $id ) : null;
		$ok   = $post && in_array( $post->post_type, $post_type ? array( $post_type ) : Data_Model::post_types(), true ) && 'trash' !== $post->post_status;
		return $ok ? $post : new \WP_Error( 'life_manager_not_found', sprintf( 'No life manager record with id %d.', $id ), array( 'status' => 404 ) );
	}

	/**
	 * Turn friendly input fields into meta. Only keys present in $input are returned.
	 *
	 * @return array|\WP_Error
	 */
	private static function prepare_meta( string $type, array $input ) {
		$meta = array();
		foreach ( self::field_map( $type ) as $field => [ $key, $kind ] ) {
			if ( ! array_key_exists( $field, $input ) ) {
				continue;
			}
			$value = $input[ $field ];
			if ( null === $value || '' === $value ) {
				$meta[ $key ] = '';
				continue;
			}
			switch ( true ) {
				case 'date' === $kind:
					$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $value );
					if ( ! $date || $date->format( 'Y-m-d' ) !== $value ) {
						return new \WP_Error( 'life_manager_bad_date', sprintf( '%s must be a date in YYYY-MM-DD format.', $field ) );
					}
					$meta[ $key ] = $value;
					break;
				case 'number' === $kind:
					$meta[ $key ] = round( (float) $value, 2 );
					break;
				case 'int' === $kind:
					$meta[ $key ] = max( 0, (int) $value );
					break;
				case 'currency' === $kind:
					$meta[ $key ] = strtoupper( substr( sanitize_key( $value ), 0, 3 ) );
					break;
				case 'status' === $kind:
					if ( ! in_array( $value, Data_Model::STATUSES, true ) ) {
						return new \WP_Error( 'life_manager_bad_status', 'status must be open, done or none.' );
					}
					$meta[ $key ] = $value;
					break;
				case 'asset_type' === $kind:
					$meta[ $key ] = in_array( $value, Data_Model::ASSET_TYPES, true ) ? $value : 'other';
					break;
				case 'json' === $kind:
					$meta[ $key ] = wp_json_encode( is_array( $value ) ? $value : array( 'note' => (string) $value ) );
					break;
				case str_starts_with( $kind, 'ref:' ):
					$ref = self::resolve_ref( $value, substr( $kind, 4 ) );
					if ( is_wp_error( $ref ) ) {
						return $ref;
					}
					$meta[ $key ] = $ref;
					break;
				case str_starts_with( $kind, 'refs:' ):
					$ids = array();
					foreach ( (array) $value as $one ) {
						$ref = self::resolve_ref( $one, substr( $kind, 5 ) );
						if ( is_wp_error( $ref ) ) {
							return $ref;
						}
						$ids[] = $ref;
					}
					$meta[ $key ] = array_values( array_unique( $ids ) );
					break;
				default:
					$meta[ $key ] = sanitize_text_field( (string) $value );
			}
		}

		if ( 'item' === $type && array_key_exists( 'recurrence', $input ) ) {
			$rule                         = Recurrence::normalise( $input['recurrence'] );
			$meta['lm_recur_interval']    = $rule ? $rule['interval'] : '';
			$meta['lm_recur_unit']        = $rule ? $rule['unit'] : '';
			$meta['lm_recur_month']       = $rule && $rule['month'] ? $rule['month'] : '';
		}
		return $meta;
	}

	/**
	 * Accept an ID, or a title (case-insensitive exact match) for convenience.
	 *
	 * @param int|string $value Reference.
	 * @return int|\WP_Error
	 */
	private static function resolve_ref( $value, string $type ) {
		$post_type = Data_Model::post_type_for( $type );
		if ( is_numeric( $value ) ) {
			$post = self::get_post( (int) $value, $post_type );
			return is_wp_error( $post ) ? new \WP_Error( 'life_manager_bad_ref', sprintf( 'No %s with id %d.', $type, (int) $value ) ) : $post->ID;
		}
		$title   = trim( (string) $value );
		$matches = array_filter(
			self::query( array( 'post_type' => $post_type, 's' => $title ) ),
			static fn( $p ) => 0 === strcasecmp( $p->post_title, $title )
		);
		if ( 1 === count( $matches ) ) {
			return reset( $matches )->ID;
		}
		if ( count( $matches ) > 1 ) {
			return new \WP_Error( 'life_manager_ambiguous_ref', sprintf( 'More than one %s is called "%s"; pass its id instead.', $type, $title ) );
		}
		return new \WP_Error( 'life_manager_bad_ref', sprintf( 'No %1$s called "%2$s". List %1$ss to find the right one, or create it first.', $type, $title ) );
	}

	private static function apply_terms( int $post_id, string $type, array $input ): void {
		if ( 'item' === $type && ! empty( $input['kind'] ) ) {
			$slug = sanitize_title( $input['kind'] );
			if ( ! term_exists( $slug, Data_Model::KIND ) ) {
				wp_insert_term( ucfirst( $input['kind'] ), Data_Model::KIND, array( 'slug' => $slug ) );
			}
			wp_set_object_terms( $post_id, array( $slug ), Data_Model::KIND );
		}
		if ( array_key_exists( 'tags', $input ) ) {
			wp_set_object_terms( $post_id, array_map( 'sanitize_text_field', (array) $input['tags'] ), Data_Model::TAG );
		}
	}

	private static function default_status( array $input ): string {
		if ( ! empty( $input['status'] ) ) {
			return $input['status'];
		}
		$kind = $input['kind'] ?? '';
		if ( in_array( $kind, array( 'payment', 'event', 'note' ), true ) ) {
			return 'none';
		}
		return ! empty( $input['due_date'] ) || ! empty( $input['recurrence'] ) ? 'open' : 'none';
	}

	private static function should_complete_parent( array $input ): bool {
		if ( isset( $input['completes_parent'] ) ) {
			return (bool) $input['completes_parent'];
		}
		return in_array( $input['kind'] ?? '', array( 'payment', 'maintenance' ), true ) || 'done' === ( $input['status'] ?? '' );
	}

	private static function rule_for( int $item_id ): ?array {
		return Recurrence::normalise(
			array(
				'interval' => get_post_meta( $item_id, 'lm_recur_interval', true ),
				'unit'     => get_post_meta( $item_id, 'lm_recur_unit', true ),
				'month'    => get_post_meta( $item_id, 'lm_recur_month', true ),
			)
		);
	}

	/** This item plus all earlier/later occurrences in its recurrence chain. */
	private static function occurrence_ids( int $item_id ): array {
		$ids = array( $item_id );
		// Walk backwards.
		$current = $item_id;
		for ( $i = 0; $i < 100; $i++ ) {
			$prev = get_posts(
				array(
					'post_type'      => Data_Model::ITEM,
					'post_status'    => self::READ_STATUSES,
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'meta_query'     => array( array( 'key' => 'lm_next_id', 'value' => $current ) ),
				)
			);
			if ( ! $prev || in_array( (int) $prev[0], $ids, true ) ) {
				break;
			}
			$current = (int) $prev[0];
			$ids[]   = $current;
		}
		// Walk forwards.
		$current = $item_id;
		for ( $i = 0; $i < 100; $i++ ) {
			$next = (int) get_post_meta( $current, 'lm_next_id', true );
			if ( ! $next || in_array( $next, $ids, true ) ) {
				break;
			}
			$current = $next;
			$ids[]   = $current;
		}
		return $ids;
	}

	private static function asset_tree( int $asset_id, int $depth = 0 ): array {
		$ids = array( $asset_id );
		if ( $depth > 4 ) {
			return $ids;
		}
		foreach ( self::query( array( 'post_type' => Data_Model::ASSET, 'post_parent' => $asset_id, 'fields' => 'ids' ) ) as $child ) {
			$ids = array_merge( $ids, self::asset_tree( (int) $child, $depth + 1 ) );
		}
		return array_values( array_unique( $ids ) );
	}

	private static function sort( array $records, ?string $order, array $filters ): array {
		$has_due_filter = ! empty( $filters['due_before'] ) || ! empty( $filters['due_after'] ) || in_array( $filters['status'] ?? '', array( 'open', 'overdue' ), true );
		$order          = $order ?: ( $has_due_filter ? 'due_asc' : 'date_desc' );
		$key            = static function ( array $r, string $field ): string {
			return (string) ( $r[ $field ] ?? '' );
		};
		usort(
			$records,
			static function ( $a, $b ) use ( $order, $key ) {
				switch ( $order ) {
					case 'title':
						return strcasecmp( $a['title'], $b['title'] );
					case 'due_asc':
						// Undated items last.
						return strcmp( $key( $a, 'due_date' ) ?: '9999', $key( $b, 'due_date' ) ?: '9999' );
					case 'date_asc':
						return strcmp( $key( $a, 'date' ) ?: $key( $a, 'due_date' ), $key( $b, 'date' ) ?: $key( $b, 'due_date' ) );
					case 'date_desc':
					default:
						return strcmp( $key( $b, 'date' ) ?: $key( $b, 'due_date' ) ?: $key( $b, 'created' ), $key( $a, 'date' ) ?: $key( $a, 'due_date' ) ?: $key( $a, 'created' ) );
				}
			}
		);
		return $records;
	}

	private static function totals( array $records ): array {
		$totals = array();
		foreach ( $records as $r ) {
			if ( isset( $r['amount'] ) ) {
				$currency            = $r['currency'] ?? 'EUR';
				$totals[ $currency ] = round( ( $totals[ $currency ] ?? 0 ) + $r['amount'], 2 );
			}
		}
		return $totals;
	}

	private static function link( int $id ): ?array {
		$post = $id ? get_post( $id ) : null;
		return $post ? array(
			'id'    => $post->ID,
			'title' => $post->post_title,
		) : null;
	}

	private static function date_or_today( string $date ): string {
		$d = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		return $d ? $d->format( 'Y-m-d' ) : current_time( 'Y-m-d' );
	}

	/**
	 * Public, agent-friendly shape of a record.
	 */
	public static function serialize( \WP_Post $post, bool $full = false ): array {
		$type   = Data_Model::type_for( $post->post_type );
		$record = array(
			'id'      => $post->ID,
			'type'    => $type,
			'title'   => $post->post_title,
			'created' => get_the_date( 'Y-m-d', $post ),
		);

		foreach ( self::field_map( $type ) as $field => [ $key, $kind ] ) {
			$value = get_post_meta( $post->ID, $key, true );
			if ( '' === $value || null === $value || array() === $value ) {
				continue;
			}
			if ( str_starts_with( $kind, 'ref:' ) ) {
				$value = self::link( (int) $value );
			} elseif ( str_starts_with( $kind, 'refs:' ) ) {
				$value = array_values( array_filter( array_map( static fn( $id ) => self::link( (int) $id ), (array) $value ) ) );
			} elseif ( 'number' === $kind ) {
				$value = (float) $value;
			} elseif ( 'int' === $kind ) {
				$value = (int) $value;
			} elseif ( 'json' === $kind ) {
				$value = json_decode( $value, true );
			}
			if ( null !== $value ) {
				$record[ $field ] = $value;
			}
		}

		if ( 'item' === $type ) {
			$kinds = wp_get_object_terms( $post->ID, Data_Model::KIND, array( 'fields' => 'slugs' ) );
			$record['kind'] = ! is_wp_error( $kinds ) && $kinds ? $kinds[0] : null;
			$rule           = self::rule_for( $post->ID );
			if ( $rule ) {
				$record['recurrence']             = $rule;
				$record['recurrence_description'] = Recurrence::describe( $rule );
			}
			$completed = get_post_meta( $post->ID, 'lm_completed_date', true );
			if ( $completed ) {
				$record['completed_date'] = $completed;
			}
			$next = (int) get_post_meta( $post->ID, 'lm_next_id', true );
			if ( $next ) {
				$record['next_occurrence'] = self::link( $next );
			}
			$record['overdue'] = 'open' === ( $record['status'] ?? '' ) && ! empty( $record['due_date'] ) && $record['due_date'] < current_time( 'Y-m-d' );
		}

		$tags = wp_get_object_terms( $post->ID, Data_Model::TAG, array( 'fields' => 'names' ) );
		if ( ! is_wp_error( $tags ) && $tags ) {
			$record['tags'] = $tags;
		}

		if ( $full ) {
			$record['content'] = $post->post_content;
		} elseif ( '' !== trim( $post->post_content ) ) {
			$record['summary'] = wp_trim_words( wp_strip_all_tags( $post->post_content ), 30 );
		}
		$record['edit_url'] = admin_url( 'post.php?post=' . $post->ID . '&action=edit' );
		return $record;
	}
}
