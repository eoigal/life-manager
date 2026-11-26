<?php
/**
 * The House Manual page: [life_manager_manual]
 *
 * Generated on every view from the records under a property asset, so it is
 * never out of date: edit an asset, add a contact or log maintenance and the
 * manual shows it. Prints cleanly (Print → Save as PDF) for a paper copy.
 *
 * Attributes:
 *   asset  Property asset id or exact title. Default: the first asset whose role is "home".
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Manual {

	/** Section order and headings by asset type. */
	private const GROUPS = array(
		'service'   => 'Utilities and services',
		'system'    => 'Systems',
		'appliance' => 'Appliances',
		'garden'    => 'Garden and outside',
		'vehicle'   => 'Vehicles',
		'property'  => 'Buildings',
		'other'     => 'Other',
	);

	/**
	 * Who may view the manual. Defaults to anyone who can read private posts
	 * (editors and administrators), so family members can be given access
	 * without being able to change the data model or call the abilities.
	 */
	public static function view_capability(): string {
		return (string) apply_filters( 'life_manager_view_capability', 'read_private_posts' );
	}

	public static function hooks(): void {
		add_shortcode( 'life_manager_manual', array( self::class, 'render' ) );
	}

	/**
	 * @param array|string $atts Shortcode attributes.
	 */
	public static function render( $atts = array() ): string {
		if ( ! current_user_can( self::view_capability() ) ) {
			return '<p class="lm-manual-locked">' . esc_html__( 'Log in to see the house manual.', 'life-manager' ) . '</p>';
		}
		$atts  = shortcode_atts( array( 'asset' => '' ), $atts, 'life_manager_manual' );
		$house = self::find_house( (string) $atts['asset'] );
		if ( ! $house ) {
			return '<p>' . esc_html__( 'No home asset found. Create an asset with role "home", or pass asset="…".', 'life-manager' ) . '</p>';
		}

		$assets = self::descendants( $house->ID );
		$all    = array_merge( array( $house ), $assets );
		$ids    = wp_list_pluck( $all, 'ID' );

		$open_items = Repository::list(
			array(
				'asset'  => $house->ID,
				'status' => 'open',
				'limit'  => 200,
				'order'  => 'due_asc',
			)
		);
		$open_items = is_wp_error( $open_items ) ? array() : $open_items['items'];
		$by_asset   = array();
		foreach ( $open_items as $item ) {
			$by_asset[ $item['asset']['id'] ?? 0 ][] = $item;
		}

		$groups = array();
		foreach ( $assets as $asset ) {
			$type              = get_post_meta( $asset->ID, 'lm_asset_type', true ) ?: 'other';
			$type              = isset( self::GROUPS[ $type ] ) ? $type : 'other';
			$groups[ $type ][] = $asset;
		}
		foreach ( $groups as &$list ) {
			usort( $list, static fn( $a, $b ) => strcasecmp( $a->post_title, $b->post_title ) );
		}
		unset( $list );

		$updated = max( array_map( static fn( $p ) => strtotime( $p->post_modified_gmt . ' UTC' ), $all ) );

		ob_start();
		echo self::styles(); // phpcs:ignore WordPress.Security.EscapeOutput -- static CSS.
		?>
		<div class="lm-manual">
			<header class="lm-manual-header">
				<p class="lm-manual-meta">
					<?php echo esc_html( $house->post_title ); ?> ·
					<?php
					/* translators: %s: date */
					echo esc_html( sprintf( __( 'Live manual, last changed %s', 'life-manager' ), wp_date( 'j F Y', $updated ) ) );
					?>
				</p>
				<button type="button" class="lm-manual-noprint lm-manual-print" onclick="window.print()"><?php esc_html_e( 'Print or save as PDF', 'life-manager' ); ?></button>
			</header>

			<nav class="lm-manual-toc lm-manual-noprint">
				<strong><?php esc_html_e( 'Contents', 'life-manager' ); ?></strong>
				<ul>
					<?php foreach ( self::GROUPS as $type => $label ) : ?>
						<?php if ( ! empty( $groups[ $type ] ) ) : ?>
							<li><a href="#lm-<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $label ); ?></a>
								<ul>
									<?php foreach ( $groups[ $type ] as $asset ) : ?>
										<li><a href="#lm-asset-<?php echo (int) $asset->ID; ?>"><?php echo esc_html( $asset->post_title ); ?></a></li>
									<?php endforeach; ?>
								</ul>
							</li>
						<?php endif; ?>
					<?php endforeach; ?>
					<li><a href="#lm-schedule"><?php esc_html_e( 'Schedule: maintenance, bills and renewals', 'life-manager' ); ?></a></li>
					<li><a href="#lm-contacts"><?php esc_html_e( 'Contacts', 'life-manager' ); ?></a></li>
				</ul>
			</nav>

			<section class="lm-manual-intro">
				<?php echo self::content( $house ); // phpcs:ignore WordPress.Security.EscapeOutput -- kses'd. ?>
				<?php echo self::photos( $house ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped. ?>
			</section>

			<?php foreach ( self::GROUPS as $type => $label ) : ?>
				<?php if ( empty( $groups[ $type ] ) ) { continue; } ?>
				<section class="lm-manual-group" id="lm-<?php echo esc_attr( $type ); ?>">
					<h2><?php echo esc_html( $label ); ?></h2>
					<?php foreach ( $groups[ $type ] as $asset ) : ?>
						<?php echo self::asset_block( $asset, $by_asset[ $asset->ID ] ?? array() ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped. ?>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>

			<section class="lm-manual-group" id="lm-schedule">
				<h2><?php esc_html_e( 'Schedule: maintenance, bills and renewals', 'life-manager' ); ?></h2>
				<?php echo self::schedule_table( $open_items ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped. ?>
			</section>

			<section class="lm-manual-group" id="lm-contacts">
				<h2><?php esc_html_e( 'Contacts', 'life-manager' ); ?></h2>
				<?php echo self::contacts_table( $ids ); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped. ?>
			</section>

			<p class="lm-manual-footer">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: date and time */
						__( 'Generated from the Life Manager records on %s. To change anything, edit the asset, contact or task it comes from.', 'life-manager' ),
						wp_date( 'j F Y, H:i' )
					)
				);
				?>
			</p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function find_house( string $ref ): ?\WP_Post {
		if ( '' !== $ref ) {
			if ( is_numeric( $ref ) ) {
				$post = get_post( (int) $ref );
				return $post && Data_Model::ASSET === $post->post_type ? $post : null;
			}
			foreach ( self::assets( array( 's' => $ref ) ) as $post ) {
				if ( 0 === strcasecmp( $post->post_title, $ref ) ) {
					return $post;
				}
			}
			return null;
		}
		$homes = self::assets(
			array(
				'meta_query' => array( array( 'key' => 'lm_role', 'value' => 'home' ) ),
				'orderby'    => 'ID',
				'order'      => 'ASC',
			)
		);
		return $homes[0] ?? null;
	}

	/** @return \WP_Post[] */
	private static function assets( array $args ): array {
		return get_posts(
			$args + array(
				'post_type'      => Data_Model::ASSET,
				'post_status'    => array( 'private', 'publish' ),
				'posts_per_page' => 500,
			)
		);
	}

	/** All assets below $parent_id (any depth). */
	private static function descendants( int $parent_id, int $depth = 0 ): array {
		if ( $depth > 4 ) {
			return array();
		}
		$out = array();
		foreach ( self::assets( array( 'post_parent' => $parent_id ) ) as $child ) {
			$out[] = $child;
			$out   = array_merge( $out, self::descendants( $child->ID, $depth + 1 ) );
		}
		return $out;
	}

	private static function content( \WP_Post $post ): string {
		$html = has_blocks( $post->post_content ) ? do_blocks( $post->post_content ) : wpautop( $post->post_content );
		return make_clickable( wp_kses_post( $html ) );
	}

	/** Featured image plus every image attached to the record. */
	private static function photos( \WP_Post $post ): string {
		$ids = array();
		if ( has_post_thumbnail( $post ) ) {
			$ids[] = (int) get_post_thumbnail_id( $post );
		}
		foreach ( get_attached_media( 'image', $post->ID ) as $attachment ) {
			$ids[] = (int) $attachment->ID;
		}
		$ids = array_unique( $ids );
		if ( ! $ids ) {
			return '';
		}
		$out = '<div class="lm-manual-photos">';
		foreach ( $ids as $id ) {
			$full    = wp_get_attachment_image_url( $id, 'full' );
			$caption = wp_get_attachment_caption( $id );
			$out    .= '<figure><a href="' . esc_url( (string) $full ) . '">' . wp_get_attachment_image( $id, 'medium_large' ) . '</a>';
			if ( $caption ) {
				$out .= '<figcaption>' . esc_html( $caption ) . '</figcaption>';
			}
			$out .= '</figure>';
		}
		return $out . '</div>';
	}

	private static function asset_block( \WP_Post $asset, array $items ): string {
		$facts = array();
		foreach (
			array(
				'lm_model'       => 'Model',
				'lm_location'    => 'Location',
				'lm_installer'   => 'Installer / supplier',
				'lm_account_ref' => 'Account',
			) as $key => $label
		) {
			$value = get_post_meta( $asset->ID, $key, true );
			if ( 'lm_account_ref' === $key ) {
				$value = preg_replace( '/^account\s*(no\.?|number)?\s*:?\s*/i', '', (string) $value );
			}
			if ( '' !== $value ) {
				$facts[] = '<span><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value ) . '</span>';
			}
		}

		$out  = '<article class="lm-manual-asset" id="lm-asset-' . (int) $asset->ID . '">';
		$out .= '<h3>' . esc_html( $asset->post_title ) . '</h3>';
		if ( $facts ) {
			$out .= '<p class="lm-manual-facts">' . implode( ' · ', $facts ) . '</p>';
		}
		$out .= self::content( $asset );
		$out .= self::photos( $asset );

		$contacts = array_filter( array_map( 'intval', (array) get_post_meta( $asset->ID, 'lm_contact_ids', true ) ) );
		if ( $contacts ) {
			$out .= '<h4>' . esc_html__( 'Who to call', 'life-manager' ) . '</h4><ul class="lm-manual-contacts">';
			foreach ( $contacts as $contact_id ) {
				$contact = get_post( $contact_id );
				if ( $contact ) {
					$out .= '<li>' . self::contact_line( $contact ) . '</li>';
				}
			}
			$out .= '</ul>';
		}

		if ( $items ) {
			$out .= '<h4>' . esc_html__( 'Maintenance', 'life-manager' ) . '</h4><ul class="lm-manual-items">';
			foreach ( $items as $item ) {
				$out .= '<li>' . self::item_line( $item ) . '</li>';
			}
			$out .= '</ul>';
		}
		return $out . '</article>';
	}

	private static function item_line( array $item ): string {
		$parts = array( '<strong>' . esc_html( $item['title'] ) . '</strong>' );
		if ( ! empty( $item['recurrence_description'] ) ) {
			$parts[] = esc_html( $item['recurrence_description'] );
		}
		if ( ! empty( $item['due_date'] ) ) {
			$due     = wp_date( 'j M Y', strtotime( $item['due_date'] . ' 12:00' ) );
			$parts[] = ! empty( $item['overdue'] )
				? '<span class="lm-overdue">' . esc_html( sprintf( 'overdue since %s', $due ) ) . '</span>'
				: esc_html( sprintf( 'next %s', $due ) );
		}
		return implode( ' · ', $parts );
	}

	private static function contact_line( \WP_Post $contact ): string {
		$phone   = get_post_meta( $contact->ID, 'lm_phone', true );
		$company = get_post_meta( $contact->ID, 'lm_company', true );
		$out     = '<strong>' . esc_html( $contact->post_title ) . '</strong>';
		if ( $company && 0 !== strcasecmp( $company, $contact->post_title ) ) {
			$out .= ' (' . esc_html( $company ) . ')';
		}
		if ( $phone ) {
			$out .= ' · <a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>';
		}
		return $out;
	}

	private static function schedule_table( array $items ): string {
		if ( ! $items ) {
			return '<p>' . esc_html__( 'Nothing scheduled.', 'life-manager' ) . '</p>';
		}
		$out = '<table class="lm-manual-table"><thead><tr><th>Next due</th><th>Task</th><th>For</th><th>How often</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$due  = ! empty( $item['due_date'] ) ? wp_date( 'j M Y', strtotime( $item['due_date'] . ' 12:00' ) ) : '';
			$out .= '<tr' . ( ! empty( $item['overdue'] ) ? ' class="lm-overdue"' : '' ) . '>'
				. '<td>' . esc_html( $due ) . '</td>'
				. '<td>' . esc_html( $item['title'] ) . '</td>'
				. '<td>' . esc_html( $item['asset']['title'] ?? '' ) . '</td>'
				. '<td>' . esc_html( $item['recurrence_description'] ?? 'once' ) . '</td></tr>';
		}
		return $out . '</tbody></table>';
	}

	/** Contacts linked to any asset in the manual, or to items on those assets. */
	private static function contacts_table( array $asset_ids ): string {
		$ids = array();
		foreach ( $asset_ids as $asset_id ) {
			$ids = array_merge( $ids, array_map( 'intval', (array) get_post_meta( $asset_id, 'lm_contact_ids', true ) ) );
		}
		$item_contacts = get_posts(
			array(
				'post_type'      => Data_Model::ITEM,
				'post_status'    => array( 'private', 'publish' ),
				'posts_per_page' => 500,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => 'lm_asset_id', 'value' => $asset_ids, 'compare' => 'IN' ) ),
			)
		);
		foreach ( $item_contacts as $item_id ) {
			$ids[] = (int) get_post_meta( $item_id, 'lm_contact_id', true );
		}
		$contacts = array_filter( array_map( 'get_post', array_unique( array_filter( $ids ) ) ) );
		if ( ! $contacts ) {
			return '<p>' . esc_html__( 'No contacts yet.', 'life-manager' ) . '</p>';
		}
		usort( $contacts, static fn( $a, $b ) => strcasecmp( $a->post_title, $b->post_title ) );

		$out = '<table class="lm-manual-table"><thead><tr><th>Name</th><th>Company</th><th>Phone</th><th>Email</th></tr></thead><tbody>';
		foreach ( $contacts as $c ) {
			$phone = get_post_meta( $c->ID, 'lm_phone', true );
			$email = get_post_meta( $c->ID, 'lm_email', true );
			$out  .= '<tr><td>' . esc_html( $c->post_title ) . '</td>'
				. '<td>' . esc_html( get_post_meta( $c->ID, 'lm_company', true ) ) . '</td>'
				. '<td>' . ( $phone ? '<a href="tel:' . esc_attr( preg_replace( '/[^\d+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>' : '' ) . '</td>'
				. '<td>' . ( $email ? '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>' : '' ) . '</td></tr>';
		}
		return $out . '</tbody></table>';
	}

	private static function styles(): string {
		static $printed = false;
		if ( $printed ) {
			return '';
		}
		$printed = true;
		return '<style>
.lm-manual{line-height:1.55}
.lm-manual-header{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1rem}
.lm-manual-meta{margin:0;opacity:.75;font-size:.9em}
.lm-manual-print{cursor:pointer;padding:.4em .9em;border:1px solid currentColor;background:transparent;border-radius:4px;font:inherit}
.lm-manual-toc{border:1px solid rgba(127,127,127,.35);border-radius:6px;padding:.75rem 1rem;margin:1rem 0 2rem;font-size:.95em}
.lm-manual-toc ul{margin:.25rem 0 .25rem 1.1rem;padding:0}
.lm-manual-toc>ul{columns:2 16rem}
.lm-manual-group{margin-top:2.5rem}
.lm-manual-group>h2{border-bottom:2px solid currentColor;padding-bottom:.25rem}
.lm-manual-asset{margin:1.75rem 0;padding-bottom:1.25rem;border-bottom:1px solid rgba(127,127,127,.25)}
.lm-manual-asset h3{margin-bottom:.25rem}
.lm-manual-asset h3+.lm-manual-facts{margin-top:0}
.lm-manual-asset h3 ~ h3{font-size:1em;margin:1rem 0 .25rem}
.lm-manual-facts{font-size:.9em;opacity:.85}
.lm-manual-photos{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:.5rem;margin:.75rem 0}
.lm-manual-photos figure{margin:0}
.lm-manual-photos img{width:100%;height:auto;border-radius:4px;display:block}
.lm-manual-photos figcaption{font-size:.8em;opacity:.8}
.lm-manual-table{width:100%;border-collapse:collapse;font-size:.92em}
.lm-manual-table td:first-child{white-space:nowrap}
.lm-manual-table th,.lm-manual-table td{text-align:left;padding:.35rem .5rem;border-bottom:1px solid rgba(127,127,127,.3);vertical-align:top}
.lm-overdue{color:#b32d2e;font-weight:600}
.lm-manual-footer{margin-top:2.5rem;font-size:.85em;opacity:.7}
@media print{
 .lm-manual-noprint,header.wp-block-template-part,footer.wp-block-template-part,#wpadminbar,.site-header,.site-footer{display:none!important}
 .lm-manual{font-size:11pt}
 .lm-manual-asset{break-inside:avoid-page}
 .lm-manual-group{break-before:page}
 .lm-manual-photos{grid-template-columns:repeat(3,1fr)}
 .lm-manual a[href^="tel:"]{text-decoration:none;color:inherit}
}
</style>';
	}
}
