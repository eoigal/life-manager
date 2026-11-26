<?php
/**
 * Post types, taxonomies and meta.
 *
 * - life_item:    anything dated or due — payments, bills, renewals, maintenance, events, tasks, notes.
 * - life_asset:   things items hang off — houses, cars, systems, appliances, services. Body = how-to.
 * - life_contact: people and companies to call.
 *
 * Everything is stored with post_status "private", so only logged-in users with
 * read_private_posts can see it, on top of the site itself being private.
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Data_Model {

	public const ITEM    = 'life_item';
	public const ASSET   = 'life_asset';
	public const CONTACT = 'life_contact';
	public const KIND    = 'life_kind';
	public const TAG     = 'life_tag';

	public const DEFAULT_KINDS = array( 'payment', 'bill', 'renewal', 'maintenance', 'event', 'task', 'note' );
	public const STATUSES      = array( 'open', 'done', 'none' );
	public const ASSET_TYPES   = array( 'property', 'vehicle', 'system', 'appliance', 'service', 'garden', 'other' );

	/**
	 * Meta per post type: key => [ type, description ].
	 */
	public static function meta_fields(): array {
		return array(
			self::ITEM    => array(
				'lm_date'            => array( 'string', 'When it happened (Y-m-d). For payments: date paid.' ),
				'lm_due_date'        => array( 'string', 'When it is due (Y-m-d).' ),
				'lm_status'          => array( 'string', 'open, done or none.' ),
				'lm_completed_date'  => array( 'string', 'When it was marked done (Y-m-d).' ),
				'lm_amount'          => array( 'number', 'Amount, e.g. 1079.70.' ),
				'lm_currency'        => array( 'string', 'ISO currency code, default EUR.' ),
				'lm_payee'           => array( 'string', 'Who was paid / provider, e.g. Aviva.' ),
				'lm_broker'          => array( 'string', 'Intermediary, e.g. Chill.ie.' ),
				'lm_recur_interval'  => array( 'integer', 'Repeat every N units; 0 = does not repeat.' ),
				'lm_recur_unit'      => array( 'string', 'day, week, month or year.' ),
				'lm_recur_month'     => array( 'integer', 'Pin a yearly item to a month (1-12); 0 = not pinned.' ),
				'lm_remind_days'     => array( 'integer', 'Days before the due date to start reminding.' ),
				'lm_asset_id'        => array( 'integer', 'Linked asset post ID.' ),
				'lm_parent_id'       => array( 'integer', 'Renewal/task this item belongs to or completes.' ),
				'lm_contact_id'      => array( 'integer', 'Linked contact post ID.' ),
				'lm_next_id'         => array( 'integer', 'Next occurrence created when this was completed.' ),
				'lm_extra'           => array( 'string', 'JSON object of anything else.' ),
			),
			self::ASSET   => array(
				'lm_asset_type'      => array( 'string', 'property, vehicle, system, appliance, service, garden or other.' ),
				'lm_role'            => array( 'string', 'E.g. home, rental.' ),
				'lm_model'           => array( 'string', 'Make / model / type.' ),
				'lm_location'        => array( 'string', 'Where it is.' ),
				'lm_installer'       => array( 'string', 'Installer or supplier.' ),
				'lm_account_ref'     => array( 'string', 'Account number, MPRN, registration etc. (never bank or card numbers).' ),
				'lm_parent_asset_id' => array( 'integer', 'Parent asset, e.g. the house a heat pump is in.' ),
				'lm_contact_ids'     => array( 'array', 'Contacts to call about this asset (post IDs).' ),
				'lm_extra'           => array( 'string', 'JSON object of anything else.' ),
			),
			self::CONTACT => array(
				'lm_company'         => array( 'string', 'Company.' ),
				'lm_phone'           => array( 'string', 'Phone number.' ),
				'lm_email'           => array( 'string', 'Email.' ),
				'lm_website'         => array( 'string', 'Website.' ),
				'lm_extra'           => array( 'string', 'JSON object of anything else.' ),
			),
		);
	}

	public static function register(): void {
		$common = array(
			'public'              => false,
			'publicly_queryable'  => false,
			'exclude_from_search' => true,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_rest'        => true,
			'has_archive'         => false,
			'rewrite'             => false,
			'map_meta_cap'        => true,
			'capability_type'     => 'post',
		);

		register_post_type(
			self::ITEM,
			$common + array(
				'labels'        => self::labels( 'Life item', 'Life items' ),
				'menu_icon'     => 'dashicons-calendar-alt',
				'menu_position' => 3,
				'supports'      => array( 'title', 'editor', 'revisions', 'custom-fields', 'thumbnail' ),
			)
		);
		register_post_type(
			self::ASSET,
			$common + array(
				'labels'        => self::labels( 'Asset', 'Assets' ),
				'menu_icon'     => 'dashicons-admin-home',
				'menu_position' => 4,
				'hierarchical'  => true,
				'supports'      => array( 'title', 'editor', 'revisions', 'custom-fields', 'thumbnail', 'page-attributes' ),
			)
		);
		register_post_type(
			self::CONTACT,
			$common + array(
				'labels'        => self::labels( 'Contact', 'Contacts' ),
				'menu_icon'     => 'dashicons-phone',
				'menu_position' => 5,
				'supports'      => array( 'title', 'editor', 'revisions', 'custom-fields' ),
			)
		);

		$tax = array(
			'public'            => false,
			'show_ui'           => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'rewrite'           => false,
		);
		register_taxonomy( self::KIND, array( self::ITEM ), $tax + array( 'label' => 'Kinds', 'hierarchical' => true ) );
		register_taxonomy( self::TAG, array( self::ITEM, self::ASSET, self::CONTACT ), $tax + array( 'label' => 'Life tags', 'hierarchical' => false ) );

		foreach ( self::meta_fields() as $post_type => $fields ) {
			foreach ( $fields as $key => $def ) {
				register_post_meta(
					$post_type,
					$key,
					array(
						'type'          => $def[0],
						'description'   => $def[1],
						'single'        => true,
						'show_in_rest'  => 'array' === $def[0]
							? array( 'schema' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ) )
							: true,
						'auth_callback' => static fn() => user_can_manage(),
					)
				);
			}
		}
	}

	public static function post_types(): array {
		return array( self::ITEM, self::ASSET, self::CONTACT );
	}

	/**
	 * Everything is stored private, whichever way it was saved (admin, REST, abilities).
	 * Drafts and trash are left alone.
	 *
	 * @param array $data    Slashed post data.
	 * @param array $postarr Raw post array.
	 */
	public static function force_private( array $data, array $postarr ): array {
		unset( $postarr );
		if ( in_array( $data['post_type'], self::post_types(), true )
			&& in_array( $data['post_status'], array( 'publish', 'future', 'pending' ), true ) ) {
			$data['post_status'] = 'private';
		}
		return $data;
	}

	/**
	 * Block-editor saves go through REST: refuse bank/card details there too.
	 *
	 * @param \stdClass|\WP_Error $prepared Prepared post.
	 * @return \stdClass|\WP_Error
	 */
	public static function guard_rest_insert( $prepared ) {
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		$error = Guard::check( array( $prepared->post_title ?? '', $prepared->post_content ?? '', $prepared->post_excerpt ?? '' ) );
		return $error ?? $prepared;
	}

	public static function hooks(): void {
		add_filter( 'wp_insert_post_data', array( self::class, 'force_private' ), 10, 2 );
		foreach ( self::post_types() as $post_type ) {
			add_filter( 'rest_pre_insert_' . $post_type, array( self::class, 'guard_rest_insert' ) );
		}
	}

	public static function activate(): void {
		self::register();
		foreach ( self::DEFAULT_KINDS as $kind ) {
			if ( ! term_exists( $kind, self::KIND ) ) {
				wp_insert_term( ucfirst( $kind ), self::KIND, array( 'slug' => $kind ) );
			}
		}
	}

	private static function labels( string $singular, string $plural ): array {
		return array(
			'name'          => $plural,
			'singular_name' => $singular,
			'add_new_item'  => 'Add ' . strtolower( $singular ),
			'edit_item'     => 'Edit ' . strtolower( $singular ),
			'all_items'     => 'All ' . strtolower( $plural ),
			'search_items'  => 'Search ' . strtolower( $plural ),
			'not_found'     => 'No ' . strtolower( $plural ) . ' found',
		);
	}

	/** Map a public type name used by abilities to a post type. */
	public static function post_type_for( string $type ): ?string {
		$map = array(
			'item'    => self::ITEM,
			'asset'   => self::ASSET,
			'contact' => self::CONTACT,
		);
		return $map[ $type ] ?? null;
	}

	public static function type_for( string $post_type ): string {
		$map = array(
			self::ITEM    => 'item',
			self::ASSET   => 'asset',
			self::CONTACT => 'contact',
		);
		return $map[ $post_type ] ?? 'item';
	}
}
