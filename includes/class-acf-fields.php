<?php
/**
 * Editing screens via Advanced Custom Fields, defined in code.
 *
 * ACF is only the form layer: field names are the plugin's own meta keys, so the
 * data model and the abilities work with or without ACF. Don't also create these
 * fields in ACF's admin UI.
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class ACF_Fields {

	private const DATE_FIELDS = array( 'lm_date', 'lm_due_date', 'lm_completed_date' );

	private const GUARDED_FIELDS = array( 'lm_payee', 'lm_broker', 'lm_model', 'lm_location', 'lm_installer', 'lm_account_ref', 'lm_role', 'lm_company', 'lm_phone', 'lm_email', 'lm_website', 'lm_currency' );

	public static function hooks(): void {
		// ACF's date picker stores Ymd; the plugin stores Y-m-d so dates sort and compare as text.
		foreach ( self::DATE_FIELDS as $name ) {
			add_filter( 'acf/update_value/name=' . $name, array( self::class, 'date_to_storage' ) );
			add_filter( 'acf/load_value/name=' . $name, array( self::class, 'date_from_storage' ) );
		}
		foreach ( self::GUARDED_FIELDS as $name ) {
			add_filter( 'acf/validate_value/name=' . $name, array( self::class, 'validate_no_bank_data' ), 10, 2 );
		}
	}

	public static function date_to_storage( $value ) {
		if ( is_string( $value ) && preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $value, $m ) ) {
			return "{$m[1]}-{$m[2]}-{$m[3]}";
		}
		return $value;
	}

	public static function date_from_storage( $value ) {
		if ( is_string( $value ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return $m[1] . $m[2] . $m[3];
		}
		return $value;
	}

	/**
	 * @param bool|string $valid Current validity.
	 * @param mixed       $value Submitted value.
	 * @return bool|string
	 */
	public static function validate_no_bank_data( $valid, $value ) {
		if ( true !== $valid ) {
			return $valid;
		}
		$reason = Guard::find_sensitive( $value );
		return $reason ? 'Not saved: ' . $reason . '. Bank and card details are never stored here.' : $valid;
	}

	public static function register(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		$date = static fn( string $name, string $label, string $instructions = '' ) => array(
			'key'            => 'field_' . $name,
			'name'           => $name,
			'label'          => $label,
			'type'           => 'date_picker',
			'display_format' => 'j F Y',
			'return_format'  => 'Y-m-d',
			'first_day'      => 1,
			'instructions'   => $instructions,
			'wrapper'        => array( 'width' => '33' ),
		);
		$text = static fn( string $name, string $label, string $width = '50', string $instructions = '' ) => array(
			'key'          => 'field_' . $name,
			'name'         => $name,
			'label'        => $label,
			'type'         => 'text',
			'instructions' => $instructions,
			'wrapper'      => array( 'width' => $width ),
		);
		$link = static fn( string $name, string $label, string $post_type, string $width = '50' ) => array(
			'key'           => 'field_' . $name,
			'name'          => $name,
			'label'         => $label,
			'type'          => 'post_object',
			'post_type'     => array( $post_type ),
			'post_status'   => array( 'private', 'publish', 'draft' ),
			'return_format' => 'id',
			'allow_null'    => 1,
			'ui'            => 1,
			'wrapper'       => array( 'width' => $width ),
		);

		$months = array( '' => 'Any month' );
		for ( $m = 1; $m <= 12; $m++ ) {
			$months[ $m ] = gmdate( 'F', gmmktime( 0, 0, 0, $m, 1, 2000 ) );
		}

		acf_add_local_field_group(
			array(
				'key'      => 'group_life_item',
				'title'    => 'Details',
				'position' => 'acf_after_title',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => Data_Model::ITEM ) ) ),
				'fields'   => array(
					array(
						'key'           => 'field_lm_status',
						'name'          => 'lm_status',
						'label'         => 'Status',
						'type'          => 'select',
						'choices'       => array( 'open' => 'Open (to do)', 'done' => 'Done', 'none' => 'Record only' ),
						'default_value' => 'none',
						'wrapper'       => array( 'width' => '25' ),
					),
					$date( 'lm_due_date', 'Due date' ),
					$date( 'lm_date', 'Date', 'When it happened or was paid.' ),
					array(
						'key'     => 'field_lm_amount',
						'name'    => 'lm_amount',
						'label'   => 'Amount',
						'type'    => 'number',
						'step'    => '0.01',
						'prepend' => '€',
						'wrapper' => array( 'width' => '25' ),
					),
					$text( 'lm_currency', 'Currency', '15', 'Blank = EUR' ),
					$text( 'lm_payee', 'Payee / provider', '30' ),
					$text( 'lm_broker', 'Broker', '30' ),
					$link( 'lm_asset_id', 'Asset', Data_Model::ASSET, '34' ),
					$link( 'lm_parent_id', 'Belongs to', Data_Model::ITEM, '33' ),
					$link( 'lm_contact_id', 'Contact', Data_Model::CONTACT, '33' ),
					array(
						'key'     => 'field_lm_recur_interval',
						'name'    => 'lm_recur_interval',
						'label'   => 'Repeat every',
						'type'    => 'number',
						'min'     => 0,
						'wrapper' => array( 'width' => '20' ),
					),
					array(
						'key'        => 'field_lm_recur_unit',
						'name'       => 'lm_recur_unit',
						'label'      => 'Unit',
						'type'       => 'select',
						'choices'    => array( '' => 'Does not repeat', 'day' => 'Days', 'week' => 'Weeks', 'month' => 'Months', 'year' => 'Years' ),
						'allow_null' => 1,
						'wrapper'    => array( 'width' => '25' ),
					),
					array(
						'key'        => 'field_lm_recur_month',
						'name'       => 'lm_recur_month',
						'label'      => 'In month (yearly)',
						'type'       => 'select',
						'choices'    => $months,
						'allow_null' => 1,
						'wrapper'    => array( 'width' => '25' ),
					),
					array(
						'key'          => 'field_lm_remind_days',
						'name'         => 'lm_remind_days',
						'label'        => 'Remind days before',
						'type'         => 'number',
						'min'          => 0,
						'instructions' => 'Blank = 7 (renewals 30)',
						'wrapper'      => array( 'width' => '30' ),
					),
					$date( 'lm_completed_date', 'Completed on' ),
				),
			)
		);

		acf_add_local_field_group(
			array(
				'key'      => 'group_life_asset',
				'title'    => 'Asset details',
				'position' => 'acf_after_title',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => Data_Model::ASSET ) ) ),
				'fields'   => array(
					array(
						'key'     => 'field_lm_asset_type',
						'name'    => 'lm_asset_type',
						'label'   => 'Type',
						'type'    => 'select',
						'choices' => array_combine( Data_Model::ASSET_TYPES, array_map( 'ucfirst', Data_Model::ASSET_TYPES ) ),
						'wrapper' => array( 'width' => '25' ),
					),
					$text( 'lm_role', 'Role', '25', 'e.g. home, rental' ),
					$text( 'lm_model', 'Make / model', '50' ),
					$text( 'lm_location', 'Location', '50' ),
					$text( 'lm_installer', 'Installer / supplier', '50' ),
					$text( 'lm_account_ref', 'Account ref / MPRN / reg', '50', 'Never bank or card numbers.' ),
					$link( 'lm_parent_asset_id', 'Part of', Data_Model::ASSET ),
					array(
						'key'           => 'field_lm_contact_ids',
						'name'          => 'lm_contact_ids',
						'label'         => 'Who to call',
						'type'          => 'relationship',
						'post_type'     => array( Data_Model::CONTACT ),
						'post_status'   => array( 'private', 'publish', 'draft' ),
						'return_format' => 'id',
						'filters'       => array( 'search' ),
					),
				),
			)
		);

		acf_add_local_field_group(
			array(
				'key'      => 'group_life_contact',
				'title'    => 'Contact details',
				'position' => 'acf_after_title',
				'location' => array( array( array( 'param' => 'post_type', 'operator' => '==', 'value' => Data_Model::CONTACT ) ) ),
				'fields'   => array(
					$text( 'lm_company', 'Company' ),
					$text( 'lm_phone', 'Phone' ),
					$text( 'lm_email', 'Email' ),
					$text( 'lm_website', 'Website' ),
				),
			)
		);
	}
}
