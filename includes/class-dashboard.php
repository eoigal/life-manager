<?php
/**
 * "This week" dashboard: [life_manager_this_week]
 *
 * Overdue, due in the next 7 days, coming up in the next 30, renewals in the
 * next 60 with last year's price, what was logged recently, and spend so far
 * this year by property/vehicle and by category. Generated on every view.
 *
 * Attributes:
 *   days      Window for "this week" (default 7).
 *   upcoming  Window for "coming up" (default 30).
 *
 * @package LifeManager
 */

namespace LifeManager;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

	public static function hooks(): void {
		add_shortcode( 'life_manager_this_week', array( self::class, 'render' ) );
	}

	/**
	 * @param array|string $atts Shortcode attributes.
	 */
	public static function render( $atts = array() ): string {
		if ( ! current_user_can( Manual::view_capability() ) ) {
			return '<p>' . esc_html__( 'Log in to see the dashboard.', 'life-manager' ) . '</p>';
		}
		$atts     = shortcode_atts( array( 'days' => 7, 'upcoming' => 30 ), $atts, 'life_manager_this_week' );
		$today    = current_time( 'Y-m-d' );
		$week_end = self::plus_days( $today, (int) $atts['days'] );
		$soon_end = self::plus_days( $today, (int) $atts['upcoming'] );
		$ren_end  = self::plus_days( $today, 60 );

		$open = Repository::list( array( 'status' => 'open', 'due_before' => $ren_end, 'limit' => 200, 'order' => 'due_asc' ) );
		$open = is_wp_error( $open ) ? array() : $open['items'];

		$overdue   = array_values( array_filter( $open, static fn( $i ) => ! empty( $i['overdue'] ) ) );
		$this_week = array_values( array_filter( $open, static fn( $i ) => empty( $i['overdue'] ) && ( $i['due_date'] ?? '' ) <= $week_end ) );
		$soon      = array_values( array_filter( $open, static fn( $i ) => ( $i['due_date'] ?? '' ) > $week_end && ( $i['due_date'] ?? '' ) <= $soon_end ) );
		$renewals  = array_values( array_filter( $open, static fn( $i ) => 'renewal' === ( $i['kind'] ?? '' ) && ( $i['due_date'] ?? '' ) >= $today ) );

		$year     = substr( $today, 0, 4 );
		$payments = Repository::list( array( 'kind' => 'payment', 'date_after' => $year . '-01-01', 'date_before' => $today, 'limit' => 200 ) );
		$payments = is_wp_error( $payments ) ? array() : $payments['items'];
		$recent   = array_slice(
			array_filter( $payments, static fn( $p ) => ( $p['date'] ?? '' ) >= self::plus_days( $today, -14 ) ),
			0,
			10
		);

		ob_start();
		echo self::styles(); // phpcs:ignore WordPress.Security.EscapeOutput -- static CSS.
		?>
		<div class="lm-dash">
			<p class="lm-dash-date"><?php echo esc_html( wp_date( 'l j F Y' ) ); ?></p>

			<div class="lm-dash-tiles">
				<?php
				echo self::tile( count( $overdue ), 'overdue', $overdue ? 'lm-bad' : 'lm-good' ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo self::tile( count( $this_week ), 'due this week' ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo self::tile( count( $soon ), 'in the next ' . (int) $atts['upcoming'] . ' days' ); // phpcs:ignore WordPress.Security.EscapeOutput
				echo self::tile( self::money( array_sum( array_column( $payments, 'amount' ) ), 0 ), 'spent in ' . $year ); // phpcs:ignore WordPress.Security.EscapeOutput
				?>
			</div>

			<?php if ( $overdue ) : ?>
				<section><h2><?php esc_html_e( 'Overdue', 'life-manager' ); ?></h2><?php echo self::item_list( $overdue, true ); // phpcs:ignore WordPress.Security.EscapeOutput ?></section>
			<?php endif; ?>

			<section>
				<h2><?php esc_html_e( 'This week', 'life-manager' ); ?></h2>
				<?php echo $this_week ? self::item_list( $this_week ) : '<p class="lm-dash-empty">' . esc_html__( 'Nothing due this week.', 'life-manager' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</section>

			<?php if ( $soon ) : ?>
				<section><h2><?php esc_html_e( 'Coming up', 'life-manager' ); ?></h2><?php echo self::item_list( $soon ); // phpcs:ignore WordPress.Security.EscapeOutput ?></section>
			<?php endif; ?>

			<?php if ( $renewals ) : ?>
				<section>
					<h2><?php esc_html_e( 'Renewals in the next 60 days', 'life-manager' ); ?></h2>
					<p class="lm-dash-hint"><?php esc_html_e( 'Last price paid, so you know what to beat when shopping around.', 'life-manager' ); ?></p>
					<?php echo self::renewals_table( $renewals ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</section>
			<?php endif; ?>

			<?php if ( $recent ) : ?>
				<section><h2><?php esc_html_e( 'Logged in the last two weeks', 'life-manager' ); ?></h2><?php echo self::payments_list( $recent ); // phpcs:ignore WordPress.Security.EscapeOutput ?></section>
			<?php endif; ?>

			<section>
				<h2><?php echo esc_html( sprintf( __( 'Spend in %s', 'life-manager' ), $year ) ); ?></h2>
				<div class="lm-dash-cols">
					<div><h3><?php esc_html_e( 'By property or vehicle', 'life-manager' ); ?></h3><?php echo self::breakdown( self::by_top_asset( $payments ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
					<div><h3><?php esc_html_e( 'By category', 'life-manager' ); ?></h3><?php echo self::breakdown( self::by_tag( $payments ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
				</div>
			</section>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	private static function plus_days( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date ) )->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
	}

	private static function money( float $amount, int $decimals = 2 ): string {
		return '€' . number_format( $amount, $decimals );
	}

	private static function nice_date( string $date ): string {
		return $date ? wp_date( 'D j M', strtotime( $date . ' 12:00' ) ) : '';
	}

	private static function tile( $value, string $label, string $class = '' ): string {
		return '<div class="lm-tile ' . esc_attr( $class ) . '"><span class="lm-tile-value">' . esc_html( (string) $value ) . '</span><span class="lm-tile-label">' . esc_html( $label ) . '</span></div>';
	}

	private static function item_list( array $items, bool $overdue = false ): string {
		$out = '<ul class="lm-dash-list">';
		foreach ( $items as $i ) {
			$meta = array_filter(
				array(
					$i['asset']['title'] ?? '',
					isset( $i['amount'] ) ? self::money( (float) $i['amount'] ) : '',
					$i['contact']['title'] ?? '',
				)
			);
			$out .= '<li' . ( $overdue ? ' class="lm-bad-row"' : '' ) . '>'
				. '<span class="lm-dash-when">' . esc_html( self::nice_date( $i['due_date'] ?? '' ) ) . '</span>'
				. '<span class="lm-dash-what"><a href="' . esc_url( $i['edit_url'] ) . '">' . esc_html( $i['title'] ) . '</a>'
				. ( $meta ? '<small>' . esc_html( implode( ' · ', $meta ) ) . '</small>' : '' ) . '</span></li>';
		}
		return $out . '</ul>';
	}

	private static function payments_list( array $payments ): string {
		$out = '<ul class="lm-dash-list">';
		foreach ( $payments as $p ) {
			$out .= '<li><span class="lm-dash-when">' . esc_html( self::nice_date( $p['date'] ?? '' ) ) . '</span>'
				. '<span class="lm-dash-what"><a href="' . esc_url( $p['edit_url'] ) . '">' . esc_html( $p['title'] ) . '</a>'
				. '<small>' . esc_html( implode( ' · ', array_filter( array( $p['payee'] ?? '', $p['asset']['title'] ?? '' ) ) ) ) . '</small></span>'
				. '<span class="lm-dash-amount">' . esc_html( isset( $p['amount'] ) ? self::money( (float) $p['amount'] ) : '' ) . '</span></li>';
		}
		return $out . '</ul>';
	}

	private static function renewals_table( array $renewals ): string {
		$out = '<table class="lm-dash-table"><thead><tr><th>Due</th><th>Renewal</th><th>Last paid</th><th>Change</th></tr></thead><tbody>';
		foreach ( $renewals as $r ) {
			$full    = Repository::get( (int) $r['id'] );
			$history = is_wp_error( $full ) ? array() : array_values( array_filter( $full['history'] ?? array(), static fn( $h ) => isset( $h['amount'] ) ) );
			$last    = $history[0] ?? null;
			$prev    = $history[1] ?? null;
			$change  = '';
			if ( $last && $prev && $prev['amount'] > 0 ) {
				$pct    = ( $last['amount'] - $prev['amount'] ) / $prev['amount'] * 100;
				$change = sprintf( '%+.0f%%', $pct );
			}
			$out .= '<tr><td>' . esc_html( self::nice_date( $r['due_date'] ) ) . '</td>'
				. '<td><a href="' . esc_url( $r['edit_url'] ) . '">' . esc_html( $r['title'] ) . '</a></td>'
				. '<td>' . esc_html( $last ? self::money( (float) $last['amount'] ) . ' (' . ( $last['payee'] ?? '' ) . ')' : '—' ) . '</td>'
				. '<td>' . esc_html( $change ) . '</td></tr>';
		}
		return $out . '</tbody></table>';
	}

	/** Group payments by the top-level asset they sit under (house, rental, each car). */
	private static function by_top_asset( array $payments ): array {
		$totals = array();
		foreach ( $payments as $p ) {
			$label            = isset( $p['asset']['id'] ) ? self::top_asset_title( (int) $p['asset']['id'] ) : 'General';
			$totals[ $label ] = ( $totals[ $label ] ?? 0 ) + (float) ( $p['amount'] ?? 0 );
		}
		arsort( $totals );
		return $totals;
	}

	private static function top_asset_title( int $id ): string {
		static $cache = array();
		if ( isset( $cache[ $id ] ) ) {
			return $cache[ $id ];
		}
		$post = get_post( $id );
		for ( $i = 0; $post && $post->post_parent && $i < 6; $i++ ) {
			$post = get_post( $post->post_parent );
		}
		return $cache[ $id ] = $post ? $post->post_title : 'General';
	}

	private static function by_tag( array $payments ): array {
		$totals = array();
		foreach ( $payments as $p ) {
			$tag            = ucfirst( self::category_for( $p ) );
			$totals[ $tag ] = ( $totals[ $tag ] ?? 0 ) + (float) ( $p['amount'] ?? 0 );
		}
		arsort( $totals );
		return $totals;
	}

	/**
	 * A payment's category: its own first tag, else the first tag of the
	 * renewal/bill/task it settles, else its asset's type.
	 */
	private static function category_for( array $payment ): string {
		if ( ! empty( $payment['tags'] ) ) {
			return $payment['tags'][0];
		}
		if ( ! empty( $payment['parent']['id'] ) ) {
			$tags = wp_get_object_terms( (int) $payment['parent']['id'], Data_Model::TAG, array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $tags ) && $tags ) {
				return $tags[0];
			}
		}
		if ( ! empty( $payment['asset']['id'] ) ) {
			$labels = array(
				'property'  => 'house',
				'vehicle'   => 'car',
				'system'    => 'house systems',
				'appliance' => 'appliance',
				'service'   => 'utilities',
				'garden'    => 'garden',
			);
			$type = get_post_meta( (int) $payment['asset']['id'], 'lm_asset_type', true );
			if ( isset( $labels[ $type ] ) ) {
				return $labels[ $type ];
			}
		}
		return 'other';
	}

	private static function breakdown( array $totals ): string {
		if ( ! $totals ) {
			return '<p class="lm-dash-empty">Nothing logged yet.</p>';
		}
		$max = max( $totals ) ?: 1;
		$out = '<ul class="lm-dash-bars">';
		foreach ( $totals as $label => $amount ) {
			$out .= '<li><span class="lm-bar-label">' . esc_html( $label ) . '</span>'
				. '<span class="lm-bar"><span style="width:' . esc_attr( (string) round( $amount / $max * 100 ) ) . '%"></span></span>'
				. '<span class="lm-bar-value">' . esc_html( self::money( $amount ) ) . '</span></li>';
		}
		return $out . '</ul>';
	}

	private static function styles(): string {
		return '<style>
.lm-dash{line-height:1.5}
.lm-dash-date{opacity:.7;margin-top:0}
.lm-dash-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:.75rem;margin:1rem 0 2rem}
.lm-tile{border:1px solid rgba(127,127,127,.3);border-radius:8px;padding:.9rem 1rem;display:flex;flex-direction:column}
.lm-tile-value{font-size:1.8em;font-weight:700;line-height:1.1;font-variant-numeric:tabular-nums}
.lm-tile-label{font-size:.85em;opacity:.75}
.lm-tile.lm-bad .lm-tile-value{color:#b32d2e}
.lm-tile.lm-good .lm-tile-value{color:#2e7d32}
.lm-dash section{margin:2rem 0}
.lm-dash h2{font-size:1.2em;border-bottom:1px solid rgba(127,127,127,.35);padding-bottom:.25rem}
.lm-dash h3{font-size:1em;margin:.5rem 0}
.lm-dash-hint,.lm-dash-empty{opacity:.7;font-size:.92em}
.lm-dash-list{list-style:none;margin:0;padding:0}
.lm-dash-list li{display:flex;gap:1rem;align-items:baseline;padding:.45rem 0;border-bottom:1px solid rgba(127,127,127,.18)}
.lm-dash-when{flex:0 0 6.5rem;font-variant-numeric:tabular-nums;opacity:.8}
.lm-dash-what{flex:1;display:flex;flex-direction:column}
.lm-dash-what small{opacity:.7}
.lm-dash-amount{font-variant-numeric:tabular-nums;white-space:nowrap}
.lm-bad-row .lm-dash-when{color:#b32d2e;opacity:1;font-weight:600}
.lm-dash-table{width:100%;border-collapse:collapse;font-size:.95em}
.lm-dash-table th,.lm-dash-table td{text-align:left;padding:.4rem .5rem;border-bottom:1px solid rgba(127,127,127,.25)}
.lm-dash-cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:1.5rem}
.lm-dash-bars{list-style:none;margin:0;padding:0}
.lm-dash-bars li{display:grid;grid-template-columns:8.5rem 1fr 6rem;gap:.5rem;align-items:center;padding:.25rem 0;font-size:.92em}
.lm-bar{height:.6rem;background:rgba(127,127,127,.15);border-radius:3px;overflow:hidden}
.lm-bar span{display:block;height:100%;background:currentColor;opacity:.55}
.lm-bar-value{text-align:right;font-variant-numeric:tabular-nums}
@media (max-width:480px){.lm-dash-when{flex-basis:4.8rem}.lm-dash-bars li{grid-template-columns:6.5rem 1fr 5rem}}
</style>';
	}
}
