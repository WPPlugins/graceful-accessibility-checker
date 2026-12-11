<?php
/**
 * Overview screen with the first-run welcome steps.
 *
 * @package GracefulAC
 */

namespace GracefulAC\Admin\Screens;

use GracefulAC\Admin\OverviewData;
use GracefulAC\Capabilities;
use GracefulAC\Issues\IssueRepository;
use GracefulAC\Rules\FallbackDocs;
use GracefulAC\Rules\RuleCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * Graceful Accessibility Checker → Overview.
 */
final class OverviewScreen {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'graceful-accessibility-checker' ) );
		}
		$data  = OverviewData::build();
		$first = null === $data['score'];
		?>
		<div class="wrap graceac-admin">
			<h1><?php esc_html_e( 'Accessibility Checker', 'graceful-accessibility-checker' ); ?></h1>

			<?php if ( $first ) : ?>
				<section class="graceac-card" id="graceac-start" aria-labelledby="graceac-start-title">
					<h2 id="graceac-start-title"><?php esc_html_e( 'Get started', 'graceful-accessibility-checker' ); ?></h2>
					<ol class="graceac-steps">
						<li><strong><?php esc_html_e( 'Scan your homepage.', 'graceful-accessibility-checker' ); ?></strong> <?php esc_html_e( 'The scan runs in this browser tab and takes a few seconds.', 'graceful-accessibility-checker' ); ?></li>
						<li><?php esc_html_e( 'See a summary of the results, with the top issues you can fix yourself.', 'graceful-accessibility-checker' ); ?></li>
						<li><?php esc_html_e( 'Fix your first issue: open the page in the editor and follow the steps in the Accessibility panel.', 'graceful-accessibility-checker' ); ?></li>
					</ol>
					<?php self::scan_button( __( 'Scan your homepage now', 'graceful-accessibility-checker' ), true ); ?>
				</section>
			<?php else : ?>
				<div class="graceac-toolbar">
					<?php self::scan_button( __( 'Scan homepage again', 'graceful-accessibility-checker' ), false ); ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=graceac-content-scan' ) ); ?>"><?php esc_html_e( 'Scan all content', 'graceful-accessibility-checker' ); ?></a>
				</div>

				<div class="graceac-grid">
					<section class="graceac-card" aria-labelledby="graceac-score-title">
						<h2 id="graceac-score-title"><?php esc_html_e( 'Accessibility score (automated checks)', 'graceful-accessibility-checker' ); ?></h2>
						<p class="graceac-score"><span class="graceac-score__value"><?php echo esc_html( number_format_i18n( (int) $data['score'] ) ); ?></span><span class="graceac-score__max"> / 100</span></p>
						<p>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: number of pages and posts. */
									_n( 'Average of %s scanned item in the last 90 days.', 'Average of %s scanned items in the last 90 days.', (int) $data['objects'], 'graceful-accessibility-checker' ),
									number_format_i18n( (int) $data['objects'] )
								)
							);
							?>
							<?php if ( '' !== $data['last_scan'] ) : ?>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: time since the last scan, e.g. "5 mins". */
										__( 'Last scan: %s ago.', 'graceful-accessibility-checker' ),
										human_time_diff( (int) strtotime( (string) $data['last_scan'] ) )
									)
								);
								?>
							<?php endif; ?>
						</p>
						<?php if ( ! empty( $data['partial'] ) ) : ?>
							<p class="graceac-partial-note">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: number of pages. */
										_n(
											'%s item was only partly checked last time (some checks didn’t finish in time), so it may have more issues than shown. Scan it again for a full check.',
											'%s items were only partly checked last time (some checks didn’t finish in time), so they may have more issues than shown. Scan them again for a full check.',
											(int) $data['partial'],
											'graceful-accessibility-checker'
										),
										number_format_i18n( (int) $data['partial'] )
									)
								);
								?>
							</p>
						<?php endif; ?>
						<p><a href="#graceac-about"><?php esc_html_e( 'What this score means', 'graceful-accessibility-checker' ); ?></a></p>
					</section>

					<section class="graceac-card" aria-labelledby="graceac-fixed-title">
						<h2 id="graceac-fixed-title"><?php esc_html_e( 'Issues fixed', 'graceful-accessibility-checker' ); ?></h2>
						<p class="graceac-score"><span class="graceac-score__value"><?php echo esc_html( number_format_i18n( (int) $data['resolved_total'] ) ); ?></span></p>
						<p><?php esc_html_e( 'Issues that a later scan no longer found, since you installed the plugin.', 'graceful-accessibility-checker' ); ?></p>
					</section>
				</div>

				<?php self::counts_tables( $data['counts'] ); ?>
				<?php self::fix_yourself(); ?>
				<?php self::top_rules( $data['top_rules'] ); ?>
				<?php self::most_affected( $data['most_affected'] ); ?>
				<?php self::trend( $data['trend'] ); ?>
			<?php endif; ?>

			<section class="graceac-card" id="graceac-about" aria-labelledby="graceac-about-title">
				<h2 id="graceac-about-title"><?php esc_html_e( 'What this tool can and can’t do', 'graceful-accessibility-checker' ); ?></h2>
				<p><?php esc_html_e( 'The checker runs automated tests from the open-source axe-core engine, plus extra checks for common WordPress content problems. Automated tools can test only part of the Web Content Accessibility Guidelines (WCAG). Manual and assistive-technology testing, such as keyboard-only and screen reader testing, is still needed.', 'graceful-accessibility-checker' ); ?></p>
				<p><?php esc_html_e( 'The accessibility score counts only automated checks. Issues marked “Needs review” and issues you ignore don’t lower it. A high score does not mean a page is free of barriers.', 'graceful-accessibility-checker' ); ?></p>
				<p><?php esc_html_e( 'Scans run in your browser. Results are stored in your own database and nothing is sent to an external service.', 'graceful-accessibility-checker' ); ?></p>
			</section>
		</div>
		<?php
	}

	/**
	 * The homepage scan button with its status region.
	 *
	 * @param string $label   Button label.
	 * @param bool   $primary Primary styling.
	 * @return void
	 */
	private static function scan_button( string $label, bool $primary ): void {
		?>
		<p class="graceac-scan-home">
			<button type="button" class="button <?php echo $primary ? 'button-primary button-hero' : ''; ?>" data-graceac-scan-home><?php echo esc_html( $label ); ?></button>
			<span class="graceac-status" role="status" aria-live="polite"></span>
		</p>
		<?php
	}

	/**
	 * Counts by impact and owner.
	 *
	 * @param array<string, mixed> $counts Counts.
	 * @return void
	 */
	private static function counts_tables( array $counts ): void {
		$impacts = self::impact_labels();
		?>
		<div class="graceac-grid">
			<section class="graceac-card" aria-labelledby="graceac-impact-title">
				<h2 id="graceac-impact-title"><?php esc_html_e( 'Open issues by severity', 'graceful-accessibility-checker' ); ?></h2>
				<table class="widefat striped graceac-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Severity', 'graceful-accessibility-checker' ); ?></th><th scope="col" class="num"><?php esc_html_e( 'Issues', 'graceful-accessibility-checker' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $impacts as $key => $label ) : ?>
						<tr><th scope="row"><span class="graceac-impact graceac-impact--<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></span></th><td class="num"><?php echo esc_html( number_format_i18n( (int) ( $counts['impact'][ $key ] ?? 0 ) ) ); ?></td></tr>
					<?php endforeach; ?>
						<tr><th scope="row"><?php esc_html_e( 'Needs review', 'graceful-accessibility-checker' ); ?></th><td class="num"><?php echo esc_html( number_format_i18n( (int) $counts['review'] ) ); ?></td></tr>
					</tbody>
				</table>
			</section>
			<section class="graceac-card" aria-labelledby="graceac-owner-title">
				<h2 id="graceac-owner-title"><?php esc_html_e( 'Open issues by where they come from', 'graceful-accessibility-checker' ); ?></h2>
				<table class="widefat striped graceac-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Source', 'graceful-accessibility-checker' ); ?></th><th scope="col" class="num"><?php esc_html_e( 'Issues', 'graceful-accessibility-checker' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( array( 'content', 'builder', 'theme', 'plugin', 'unknown' ) as $owner ) : ?>
						<tr><th scope="row"><?php echo esc_html( FallbackDocs::owner_label( $owner ) ); ?></th><td class="num"><?php echo esc_html( number_format_i18n( (int) ( $counts['owner'][ $owner ] ?? 0 ) ) ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</section>
		</div>
		<?php
	}

	/**
	 * Top 3 content issues the user can fix in the editor.
	 *
	 * @return void
	 */
	private static function fix_yourself(): void {
		$rows = IssueRepository::query(
			array(
				'status'   => 'open',
				'owner'    => 'content',
				'per_page' => 50,
			)
		);
		$seen = array();
		foreach ( $rows as $row ) {
			if ( 'violation' !== $row['result_type'] || isset( $seen[ $row['rule_id'] ] ) ) {
				continue;
			}
			$obj = OverviewData::describe_object( (string) $row['object_type'], (int) $row['object_id'] );
			if ( null === $obj || '' === $obj['edit_url'] ) {
				continue;
			}
			$seen[ $row['rule_id'] ] = $obj;
			if ( count( $seen ) >= 3 ) {
				break;
			}
		}
		if ( empty( $seen ) ) {
			return;
		}
		?>
		<section class="graceac-card" aria-labelledby="graceac-yours-title">
			<h2 id="graceac-yours-title"><?php esc_html_e( 'Issues you can fix yourself', 'graceful-accessibility-checker' ); ?></h2>
			<ul class="graceac-list">
			<?php foreach ( $seen as $rule_id => $obj ) : ?>
				<?php $doc = RuleCatalogue::get( (string) $rule_id ); ?>
				<li>
					<strong><?php echo esc_html( (string) $doc['title'] ); ?></strong> —
					<a href="<?php echo esc_url( (string) $obj['edit_url'] ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: post title. */
								__( 'Fix it in “%s”', 'graceful-accessibility-checker' ),
								(string) $obj['title']
							)
						);
						?>
					</a>
				</li>
			<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Top rules table.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return void
	 */
	private static function top_rules( array $rows ): void {
		$impacts = self::impact_labels();
		?>
		<section class="graceac-card" aria-labelledby="graceac-top-title">
			<h2 id="graceac-top-title"><?php esc_html_e( 'Most common issues', 'graceful-accessibility-checker' ); ?></h2>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php esc_html_e( 'No automatically detectable issues found in scanned content.', 'graceful-accessibility-checker' ); ?></p>
			<?php else : ?>
				<table class="widefat striped graceac-table">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Issue', 'graceful-accessibility-checker' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Severity', 'graceful-accessibility-checker' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Pages', 'graceful-accessibility-checker' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $row['title'] ); ?></td>
							<td><span class="graceac-impact graceac-impact--<?php echo esc_attr( (string) $row['impact'] ); ?>"><?php echo esc_html( $impacts[ $row['impact'] ] ?? '' ); ?></span></td>
							<td class="num"><?php echo esc_html( number_format_i18n( (int) $row['objects'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Most affected content.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return void
	 */
	private static function most_affected( array $rows ): void {
		if ( empty( $rows ) ) {
			return;
		}
		?>
		<section class="graceac-card" aria-labelledby="graceac-affected-title">
			<h2 id="graceac-affected-title"><?php esc_html_e( 'Content with the most issues', 'graceful-accessibility-checker' ); ?></h2>
			<table class="widefat striped graceac-table">
				<thead><tr><th scope="col"><?php esc_html_e( 'Content', 'graceful-accessibility-checker' ); ?></th><th scope="col" class="num"><?php esc_html_e( 'Open issues', 'graceful-accessibility-checker' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td>
							<?php if ( '' !== $row['edit_url'] ) : ?>
								<a href="<?php echo esc_url( (string) $row['edit_url'] ); ?>"><?php echo esc_html( (string) $row['title'] ); ?></a>
							<?php else : ?>
								<?php echo esc_html( (string) $row['title'] ); ?>
							<?php endif; ?>
						</td>
						<td class="num"><?php echo esc_html( number_format_i18n( (int) $row['count'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</section>
		<?php
	}

	/**
	 * 90-day trend: an SVG chart with a data table alternative.
	 *
	 * @param array<int, array<string, mixed>> $trend Points.
	 * @return void
	 */
	private static function trend( array $trend ): void {
		$points = array_values(
			array_filter(
				$trend,
				static function ( $p ) {
					return null !== $p['score'];
				}
			)
		);
		?>
		<section class="graceac-card" aria-labelledby="graceac-trend-title">
			<h2 id="graceac-trend-title"><?php esc_html_e( 'Score over the last 90 days', 'graceful-accessibility-checker' ); ?></h2>
			<?php if ( count( $points ) < 2 ) : ?>
				<p><?php esc_html_e( 'The trend appears after scans on at least two different days.', 'graceful-accessibility-checker' ); ?></p>
			<?php else : ?>
				<?php
				$w     = 600;
				$h     = 160;
				$n     = count( $points );
				$coord = array();
				foreach ( $points as $i => $p ) {
					$x       = (int) round( 10 + ( $w - 20 ) * $i / max( 1, $n - 1 ) );
					$y       = (int) round( 10 + ( $h - 20 ) * ( 1 - (int) $p['score'] / 100 ) );
					$coord[] = $x . ',' . $y;
				}
				$first = $points[0];
				$last  = $points[ $n - 1 ];
				?>
				<svg class="graceac-trend" viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) $h; ?>" role="img" aria-labelledby="graceac-trend-svg-title graceac-trend-svg-desc" focusable="false">
					<title id="graceac-trend-svg-title"><?php esc_html_e( 'Accessibility score trend', 'graceful-accessibility-checker' ); ?></title>
					<desc id="graceac-trend-svg-desc">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: first date, 2: first score, 3: last date, 4: last score. */
								__( 'From %1$s (score %2$d) to %3$s (score %4$d). The table below lists every day.', 'graceful-accessibility-checker' ),
								date_i18n( get_option( 'date_format' ), (int) strtotime( (string) $first['date'] ) ),
								(int) $first['score'],
								date_i18n( get_option( 'date_format' ), (int) strtotime( (string) $last['date'] ) ),
								(int) $last['score']
							)
						);
						?>
					</desc>
					<line x1="10" y1="<?php echo (int) ( $h - 10 ); ?>" x2="<?php echo (int) ( $w - 10 ); ?>" y2="<?php echo (int) ( $h - 10 ); ?>" class="graceac-trend__axis" />
					<polyline points="<?php echo esc_attr( implode( ' ', $coord ) ); ?>" class="graceac-trend__line" fill="none" />
				</svg>
				<details class="graceac-details">
					<summary><?php esc_html_e( 'Show the data as a table', 'graceful-accessibility-checker' ); ?></summary>
					<table class="widefat striped graceac-table">
						<thead><tr><th scope="col"><?php esc_html_e( 'Date', 'graceful-accessibility-checker' ); ?></th><th scope="col" class="num"><?php esc_html_e( 'Score', 'graceful-accessibility-checker' ); ?></th><th scope="col" class="num"><?php esc_html_e( 'Open issues', 'graceful-accessibility-checker' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( $points as $p ) : ?>
							<tr><td><?php echo esc_html( date_i18n( get_option( 'date_format' ), (int) strtotime( (string) $p['date'] ) ) ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( (int) $p['score'] ) ); ?></td><td class="num"><?php echo esc_html( number_format_i18n( (int) $p['open'] ) ); ?></td></tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</details>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Impact labels.
	 *
	 * @return array<string, string>
	 */
	public static function impact_labels(): array {
		return array(
			'critical' => __( 'Critical', 'graceful-accessibility-checker' ),
			'serious'  => __( 'Serious', 'graceful-accessibility-checker' ),
			'moderate' => __( 'Moderate', 'graceful-accessibility-checker' ),
			'minor'    => __( 'Minor', 'graceful-accessibility-checker' ),
		);
	}
}
