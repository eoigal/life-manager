<?php
/**
 * Abilities exposed to agents (WordPress Abilities API, surfaced over MCP).
 *
 * Deliberately generic: one set of abilities covers items, assets and contacts.
 * Add specialised ones only when real use calls for them.
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Abilities {

	public const CATEGORY = 'life-manager';

	public static function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => 'Life Manager',
				'description' => 'The Gallagher household life log: payments, renewals, maintenance, events, tasks, assets (houses, cars, home systems) and contacts.',
			)
		);
	}

	public static function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		self::ability(
			'create-item',
			'Create a life item, asset or contact',
			'Record something in the household life log. Use type "item" (default) for anything dated or due: a payment made, a bill or renewal coming up, a maintenance task, an event, a task or a note. Use type "asset" for a thing items hang off (a house, car, heating system, appliance, utility service) and "contact" for a person or company to call. '
			. 'Payments: kind "payment", date = date paid, amount, payee (who was paid), broker if any, asset it relates to, and parent = the renewal or maintenance item it settles; logging it marks that parent done and schedules the next occurrence. '
			. 'Recurring things (renewals, maintenance, bills): give due_date and recurrence, e.g. {"interval":1,"unit":"year"} or {"interval":1,"unit":"year","month":5} for "every May". '
			. 'Assets and contacts can be referenced by id or exact title. Never include bank account numbers, IBANs, card numbers or online-banking logins: they are rejected. Service-provider logins and PINs are allowed.',
			self::write_schema( false ),
			array( Repository::class, 'create' ),
			array( 'readonly' => false, 'destructive' => false, 'idempotent' => false )
		);

		self::ability(
			'update-item',
			'Update or complete a life item, asset or contact',
			'Change fields on an existing record by id. To mark a task, renewal or bill as done use mark_done: true (optionally completed_date); if it repeats, the next occurrence is created automatically. Only the fields you pass are changed; pass an empty string to clear one. To add a detail to the notes or how-to, use append_content rather than resending content. Bank and card details are rejected.',
			self::write_schema( true ),
			array( Repository::class, 'update' ),
			array( 'readonly' => false, 'destructive' => false, 'idempotent' => true )
		);

		$record_schema                                  = self::write_schema( false );
		$record_schema['properties']['append_content']  = array( 'type' => 'string', 'description' => 'When updating an existing record (on_existing "update"), add this to the end of its notes instead of replacing them.' );
		$record_schema['properties']['ref']             = array( 'type' => 'string', 'description' => 'Optional local name so later records in this batch can refer to this one as "$name".' );
		$record_schema['properties']['parent']['type']  = array( 'integer', 'string' );
		$record_schema['properties']['parent']['description'] .= ' In an import, may also be "$ref" of an earlier record.';
		unset( $record_schema['properties']['type']['default'] );

		self::ability(
			'import-items',
			'Import many items, assets and contacts at once',
			'Create a batch of records in one call (up to 200), in order. Each record takes the same fields as create-item, plus an optional "ref" so later records can point at it with "$ref" in parent, asset, contact, parent_asset or contacts. Typical order: contacts, then assets, then renewals/tasks/bills, then the payments that settle them. A payment whose parent is a recurring renewal settles its current open occurrence and rolls it on, so a few years of payments against one renewal build its price history. Records that already exist are skipped (or updated with on_existing "update"), so a batch can be re-run safely; use dry_run to preview. The whole batch is checked for bank and card details before anything is written.',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'records'       => array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 200, 'items' => $record_schema ),
					'dry_run'       => array( 'type' => 'boolean', 'default' => false, 'description' => 'Preview without writing.' ),
					'skip_existing' => array( 'type' => 'boolean', 'default' => true, 'description' => 'Match records that already exist (false always creates new ones).' ),
					'on_existing'   => array( 'type' => 'string', 'enum' => array( 'skip', 'update' ), 'default' => 'skip', 'description' => 'What to do with a record that already exists: skip it, or update it with the fields given (e.g. re-importing an edited house manual). Items match on title, kind and dates; assets and contacts on title.' ),
				),
				'required'             => array( 'records' ),
				'additionalProperties' => false,
			),
			array( Repository::class, 'import' ),
			array( 'readonly' => false, 'destructive' => false, 'idempotent' => true )
		);

		self::ability(
			'delete-item',
			'Move a life item, asset or contact to the trash',
			'Remove a record by id, e.g. a duplicate or a mistake. It goes to the WordPress trash and can be restored from wp-admin for 30 days. Use update-item instead for anything that has simply finished (mark_done) or changed.',
			array(
				'type'                 => 'object',
				'properties'           => array( 'id' => array( 'type' => 'integer', 'description' => 'Record to trash.' ) ),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			static fn( $input ) => Repository::trash( (int) $input['id'] ),
			array( 'readonly' => false, 'destructive' => true, 'idempotent' => true )
		);

		self::ability(
			'get-item',
			'Get a life item, asset or contact',
			'Fetch one record in full by id. Items include their payment/history log across all occurrences (e.g. every year\'s insurance premium). Assets include their how-to text, contacts, sub-assets and open items.',
			array(
				'type'                 => 'object',
				'properties'           => array( 'id' => array( 'type' => 'integer', 'description' => 'Record id.' ) ),
				'required'             => array( 'id' ),
				'additionalProperties' => false,
			),
			static fn( $input ) => Repository::get( (int) $input['id'] ),
			array( 'readonly' => true, 'destructive' => false, 'idempotent' => true )
		);

		self::ability(
			'list-items',
			'List life items, assets or contacts',
			'List records with filters. Common uses: what is due soon (status "open", due_before = a date; overdue items are included because their due date is earlier), what is overdue (status "overdue"), payment history (kind "payment", date_after/date_before; totals are summed per currency), everything for an asset such as the Cullane house or the Ford Kuga (asset; sub-assets included), and listing assets or contacts (type "asset" / "contact").',
			self::list_schema(),
			array( Repository::class, 'list' ),
			array( 'readonly' => true, 'destructive' => false, 'idempotent' => true )
		);

		self::ability(
			'search-items',
			'Search the life log',
			'Free-text search across titles, notes and fields such as payee, broker, model, location, installer and company. Use it to answer questions like "who services the septic tank", "what filter does the drinking tap take" or "when did we last pay Aviva".',
			array(
				'type'                 => 'object',
				'properties'           => array(
					'query' => array( 'type' => 'string', 'description' => 'Words to search for.' ),
					'type'  => array( 'type' => 'string', 'enum' => array( 'item', 'asset', 'contact' ), 'description' => 'Limit to one record type.' ),
					'kind'  => array( 'type' => 'string', 'description' => 'Limit items to a kind, e.g. payment.' ),
					'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 25 ),
				),
				'required'             => array( 'query' ),
				'additionalProperties' => false,
			),
			array( Repository::class, 'search' ),
			array( 'readonly' => true, 'destructive' => false, 'idempotent' => true )
		);
	}

	/**
	 * @param string   $slug        Ability slug (namespaced automatically).
	 * @param string   $label       Label.
	 * @param string   $description Agent-facing description.
	 * @param array    $input       Input JSON schema.
	 * @param callable $execute     Callback receiving the input array.
	 * @param array    $annotations MCP annotations.
	 */
	private static function ability( string $slug, string $label, string $description, array $input, callable $execute, array $annotations ): void {
		wp_register_ability(
			'life-manager/' . $slug,
			array(
				'label'               => $label,
				'description'         => $description,
				'category'            => self::CATEGORY,
				'input_schema'        => $input,
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static fn( $args = null ) => $execute( is_array( $args ) ? $args : array() ),
				'permission_callback' => static fn() => user_can_manage(),
				'meta'                => array(
					'annotations'  => $annotations,
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}

	private static function write_schema( bool $update ): array {
		$ref = array(
			'type'        => array( 'integer', 'string' ),
			'description' => 'Id, or exact title.',
		);
		$properties = array(
			'title'            => array( 'type' => 'string', 'description' => 'Short name, e.g. "Home insurance - Cullane", "Septic tank service", "Ford Kuga".' ),
			'content'          => array( 'type' => 'string', 'description' => 'Notes or, for assets, the how-to text (HTML or plain text).' ),
			'tags'             => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Free-form tags, e.g. insurance, car, garden. Replaces existing tags.' ),
			'extra'            => array( 'type' => 'object', 'description' => 'Anything else worth keeping, as key/value pairs.' ),
			// Items.
			'kind'             => array( 'type' => 'string', 'description' => 'Items: payment, bill, renewal, maintenance, event, task or note (new kinds are created as needed).' ),
			'date'             => array( 'type' => 'string', 'format' => 'date', 'description' => 'Items: when it happened (YYYY-MM-DD). For payments, the date paid; defaults to today.' ),
			'due_date'         => array( 'type' => 'string', 'format' => 'date', 'description' => 'Items: when it is due (YYYY-MM-DD).' ),
			'status'           => array( 'type' => 'string', 'enum' => Data_Model::STATUSES, 'description' => 'Items: open (to do), done, or none (a record, nothing to do). Defaults sensibly from kind and due_date.' ),
			'amount'           => array( 'type' => 'number', 'description' => 'Items: amount, e.g. 1079.70.' ),
			'currency'         => array( 'type' => 'string', 'description' => 'Items: ISO code; defaults to EUR.' ),
			'payee'            => array( 'type' => 'string', 'description' => 'Items: who was paid or the provider, e.g. Aviva, John Mellody.' ),
			'broker'           => array( 'type' => 'string', 'description' => 'Items: intermediary, e.g. Chill.ie.' ),
			'recurrence'       => array(
				'type'                 => 'object',
				'description'          => 'Items: how it repeats. Omit or pass {} for one-off.',
				'properties'           => array(
					'interval' => array( 'type' => 'integer', 'minimum' => 1 ),
					'unit'     => array( 'type' => 'string', 'enum' => Recurrence::UNITS ),
					'month'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 12, 'description' => 'Yearly items only: pin to a month, e.g. 5 for May.' ),
				),
				'additionalProperties' => false,
			),
			'remind_days'      => array( 'type' => 'integer', 'minimum' => 0, 'description' => 'Items: start reminding this many days before the due date (default 7; renewals 30).' ),
			'asset'            => $ref + array( 'description' => 'Items: the asset it relates to (id or exact title).' ),
			'parent'           => array( 'type' => 'integer', 'description' => 'Items: id of the renewal/maintenance/task item this belongs to or settles.' ),
			'completes_parent' => array( 'type' => 'boolean', 'description' => 'Items: whether logging this marks the parent done. Defaults to true for payments and maintenance.' ),
			'contact'          => $ref + array( 'description' => 'Items: contact involved (id or exact title).' ),
			// Assets.
			'asset_type'       => array( 'type' => 'string', 'enum' => Data_Model::ASSET_TYPES, 'description' => 'Assets: what kind of thing it is.' ),
			'role'             => array( 'type' => 'string', 'description' => 'Assets: e.g. home, rental.' ),
			'model'            => array( 'type' => 'string', 'description' => 'Assets: make/model/type.' ),
			'location'         => array( 'type' => 'string', 'description' => 'Assets: where it is.' ),
			'installer'        => array( 'type' => 'string', 'description' => 'Assets: installer or supplier.' ),
			'account_ref'      => array( 'type' => 'string', 'description' => 'Assets: account number, MPRN, registration etc. Never bank or card numbers.' ),
			'parent_asset'     => $ref + array( 'description' => 'Assets: the asset this sits within, e.g. the house.' ),
			'contacts'         => array( 'type' => 'array', 'items' => $ref, 'description' => 'Assets: who to call about it.' ),
			// Contacts.
			'company'          => array( 'type' => 'string', 'description' => 'Contacts: company.' ),
			'phone'            => array( 'type' => 'string', 'description' => 'Contacts: phone.' ),
			'email'            => array( 'type' => 'string', 'description' => 'Contacts: email.' ),
			'website'          => array( 'type' => 'string', 'description' => 'Contacts: website.' ),
		);

		if ( $update ) {
			$properties = array(
				'id'             => array( 'type' => 'integer', 'description' => 'Record to change.' ),
				'mark_done'      => array( 'type' => 'boolean', 'description' => 'Items: mark done and schedule the next occurrence if it repeats.' ),
				'completed_date' => array( 'type' => 'string', 'format' => 'date', 'description' => 'Items: when it was done (YYYY-MM-DD); defaults to today.' ),
				'append_content' => array( 'type' => 'string', 'description' => 'Add this to the end of the notes/how-to without resending the whole content (e.g. one new detail).' ),
			) + $properties;
			$required = array( 'id' );
		} else {
			$properties = array(
				'type' => array( 'type' => 'string', 'enum' => array( 'item', 'asset', 'contact' ), 'default' => 'item', 'description' => 'What to create.' ),
			) + $properties;
			$required = array( 'title' );
		}

		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}

	private static function list_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'type'               => array( 'type' => 'string', 'enum' => array( 'item', 'asset', 'contact' ), 'default' => 'item' ),
				'kind'               => array( 'type' => array( 'string', 'array' ), 'items' => array( 'type' => 'string' ), 'description' => 'Item kind(s), e.g. payment or ["renewal","bill"].' ),
				'status'             => array( 'type' => 'string', 'enum' => array( 'any', 'open', 'done', 'none', 'overdue' ), 'default' => 'any' ),
				'due_before'         => array( 'type' => 'string', 'format' => 'date', 'description' => 'Due on or before (YYYY-MM-DD).' ),
				'due_after'          => array( 'type' => 'string', 'format' => 'date', 'description' => 'Due on or after.' ),
				'date_before'        => array( 'type' => 'string', 'format' => 'date', 'description' => 'Happened/paid on or before.' ),
				'date_after'         => array( 'type' => 'string', 'format' => 'date', 'description' => 'Happened/paid on or after.' ),
				'asset'              => array( 'type' => array( 'integer', 'string' ), 'description' => 'Asset id or exact title. For type "asset", lists its sub-assets.' ),
				'include_sub_assets' => array( 'type' => 'boolean', 'default' => true ),
				'asset_type'         => array( 'type' => array( 'string', 'array' ), 'items' => array( 'type' => 'string' ), 'description' => 'For type "asset": property, vehicle, system, appliance, service, garden, other.' ),
				'parent'             => array( 'type' => 'integer', 'description' => 'Items logged against this renewal/task (all occurrences).' ),
				'tags'               => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'order'              => array( 'type' => 'string', 'enum' => array( 'due_asc', 'date_desc', 'date_asc', 'title' ), 'description' => 'Defaults to due_asc when filtering by due date or open/overdue status, otherwise date_desc.' ),
				'limit'              => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 50 ),
			),
			'additionalProperties' => false,
		);
	}
}
