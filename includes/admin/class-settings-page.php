<?php
/**
 * The tabbed settings screen shown once setup is complete.
 *
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Interactions;
use Nili\Knowledge\Health_Check;
use Nili\Knowledge\Freshness;
use Nili\Knowledge\Source_Files;
use Nili\Knowledge\Vector_Store;
use Nili\Logger;
use Nili\Plan;
use Nili\Providers\Provider_Factory;
use Nili\Security\Rate_Limiter;
use Nili\Settings;
use Nili\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Settings, knowledge management, feedback and diagnostics.
 */
class Settings_Page {

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		$home = $this->home_summary();
		?>
		<div class="np-admin" data-np-admin>

			<header class="np-admin__head">
				<div class="np-admin__brand">
					<img class="np-admin__mark" src="<?php echo esc_url( NILI_URL . 'assets/img/nili-mark.svg' ); ?>" width="28" height="28" alt="" />
					<h1>
						<img class="np-admin__wordmark" src="<?php echo esc_url( NILI_URL . 'assets/img/nili-wordmark.svg' ); ?>" width="39" height="24" alt="<?php esc_attr_e( 'Nili Assistant', 'nili-ai-shopping-assistant' ); ?>" />
					</h1>
					<?php if ( '' !== \Nili\Plan::label() ) : ?>
						<span class="np-admin__plan"><?php echo esc_html( \Nili\Plan::label() ); ?></span>
					<?php endif; ?>
				</div>
				<a class="np-button np-button--ghost np-admin__visit" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See it on my shop', 'nili-ai-shopping-assistant' ); ?></a>
			</header>

			<?php $this->band( $home ); ?>

			<?php \Nili\Alerts::render_notice(); ?>

			<nav class="np-tabs" data-np-tabs aria-label="<?php esc_attr_e( 'Nili sections', 'nili-ai-shopping-assistant' ); ?>">
				<?php
				$tab_badges = array(
					'questions' => isset( $home['counts']['open'] ) ? (int) $home['counts']['open'] : 0,
					'health'    => isset( $home['counts']['findings'] ) ? (int) $home['counts']['findings'] : 0,
				);
				$tab_items  = array(
					array( 'overview', 'home', __( 'Home', 'nili-ai-shopping-assistant' ), '' ),
					array( 'questions', 'question', __( 'Questions', 'nili-ai-shopping-assistant' ), 'questions' ),
					array( 'abilities', 'spark', __( 'Abilities', 'nili-ai-shopping-assistant' ), '' ),
					array( 'knowledge', 'book', __( 'Knowledge base', 'nili-ai-shopping-assistant' ), '' ),
					array( 'health', 'search', __( 'SEO improvements', 'nili-ai-shopping-assistant' ), '' ),
					array( 'appearance', 'brush', __( 'Appearance', 'nili-ai-shopping-assistant' ), '' ),
					array( 'privacy', 'gear', __( 'Settings', 'nili-ai-shopping-assistant' ), 'settings' ),
				);
				foreach ( $tab_items as $tab_item ) :
					list( $tab_key, $tab_icon, $tab_label, $tab_group ) = $tab_item;
					$tab_count = isset( $tab_badges[ $tab_key ] ) ? max( 0, $tab_badges[ $tab_key ] ) : 0;
					?>
					<button type="button"<?php echo 'overview' === $tab_key ? ' class="is-active" aria-current="true"' : ''; ?> data-tab="<?php echo esc_attr( $tab_key ); ?>"<?php echo '' !== $tab_group ? ' data-np-group="' . esc_attr( $tab_group ) . '"' : ''; ?>>
						<?php echo self::icon( $tab_icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<span><?php echo esc_html( $tab_label ); ?></span>
						<?php if ( $tab_count > 0 ) : ?>
							<span class="np-tabs__badge" aria-hidden="true"><?php echo esc_html( $tab_count > 99 ? '99+' : number_format_i18n( $tab_count ) ); ?></span>
							<span class="screen-reader-text">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: number of items. */
										_n( '%s needs you', '%s need you', $tab_count, 'nili-ai-shopping-assistant' ),
										number_format_i18n( $tab_count )
									)
								);
								?>
							</span>
						<?php endif; ?>
					</button>
				<?php endforeach; ?>
			</nav>

			<?php $this->needs( $home ); ?>

			<div class="np-subtabs" data-np-subtabs="questions" role="group" aria-label="<?php esc_attr_e( 'Questions', 'nili-ai-shopping-assistant' ); ?>" hidden>
				<button type="button" class="is-active" data-tab="questions"><?php esc_html_e( 'Questions', 'nili-ai-shopping-assistant' ); ?></button>
				<button type="button" data-tab="feedback"><?php esc_html_e( 'Shopper feedback', 'nili-ai-shopping-assistant' ); ?></button>
			</div>

			<div class="np-subtabs" data-np-subtabs="settings" role="group" aria-label="<?php esc_attr_e( 'Settings', 'nili-ai-shopping-assistant' ); ?>" hidden>
				<button type="button" class="is-active" data-tab="privacy"><?php esc_html_e( 'Privacy', 'nili-ai-shopping-assistant' ); ?></button>
				<button type="button" data-tab="advanced"><?php esc_html_e( 'Advanced', 'nili-ai-shopping-assistant' ); ?></button>
				<button type="button" data-tab="support"><?php esc_html_e( 'Help', 'nili-ai-shopping-assistant' ); ?></button>
			</div>

			<?php
			$this->health();
			$this->questions();
			$this->overview( $home );
			$this->appearance();
			$this->knowledge();
			$this->feedback();
			$this->privacy();
			$this->advanced();
			$this->support();
			$this->abilities();
			?>

			<div class="np-savebar" data-np-savebar hidden>
				<span><?php esc_html_e( 'You have unsaved changes', 'nili-ai-shopping-assistant' ); ?></span>
				<button type="button" class="np-button np-button--primary" data-np-save><?php esc_html_e( 'Save changes', 'nili-ai-shopping-assistant' ); ?></button>
				<span class="np-status" data-np-save-status></span>
			</div>
		</div>
		<?php
	}

	private function band( array $home ) {
		$status  = (array) $home['status'];
		$results = (array) $home['results'];
		$counts  = (array) ( $home['counts'] ?? array() );
		$week    = self::week_series( Rate_Limiter::history( 7 ) );
		$asked   = (int) ( $counts['answered'] ?? 0 ) + (int) ( $counts['missed'] ?? 0 );
		$share   = $asked > 0 ? (int) round( ( (int) ( $counts['answered'] ?? 0 ) / $asked ) * 100 ) : 0;
		$baskets = (int) ( $home['activity']['basket_add'] ?? 0 );
		$mode    = self::live_mode( (string) $status['state'], (bool) Settings::get( 'kill_switch' ), (string) Settings::get( 'page_scope' ) );
		$image   = self::shop_image();
		$last    = (int) ( $counts['last'] ?? 0 );
		$pills   = array(
			'live' => __( 'Live', 'nili-ai-shopping-assistant' ),
			'test' => __( 'Testing', 'nili-ai-shopping-assistant' ),
			'off'  => __( 'Off', 'nili-ai-shopping-assistant' ),
			'warn' => __( 'Needs you', 'nili-ai-shopping-assistant' ),
		);
		$where   = array(
			'all'      => __( 'On every page of your shop.', 'nili-ai-shopping-assistant' ),
			'products' => __( 'On your shop and product pages.', 'nili-ai-shopping-assistant' ),
			'selected' => __( 'Only on the pages you chose. Shoppers do not see it elsewhere.', 'nili-ai-shopping-assistant' ),
		);
		$scope   = (string) Settings::get( 'page_scope' );
		?>
		<section class="np-band<?php echo '' === $image ? ' np-band--plain' : ''; ?>" aria-label="<?php esc_attr_e( 'This week and status', 'nili-ai-shopping-assistant' ); ?>">
			<?php if ( '' !== $image ) : ?>
				<img class="np-band__img" src="<?php echo esc_url( $image ); ?>" alt="" decoding="async" fetchpriority="low" />
			<?php endif; ?>
			<span class="np-band__site"><?php echo esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ); ?></span>
			<div class="np-band__cards">
				<div class="np-glass np-week">
					<div class="np-week__head">
						<span class="np-eyebrow"><?php esc_html_e( 'This week', 'nili-ai-shopping-assistant' ); ?></span>
					</div>
					<div class="np-week__body">
						<div class="np-week__stats">
							<div class="np-week__stat">
								<strong><?php echo esc_html( number_format_i18n( $asked ) ); ?></strong>
								<span><?php esc_html_e( 'questions answered', 'nili-ai-shopping-assistant' ); ?></span>
							</div>
							<div class="np-week__stat">
								<strong><?php echo esc_html( $asked > 0 ? $share . '%' : '0' ); ?></strong>
								<span><?php esc_html_e( 'from your shop', 'nili-ai-shopping-assistant' ); ?></span>
								<?php if ( (int) ( $counts['missed'] ?? 0 ) > 0 ) : ?>
									<em>
										<?php
										printf(
											/* translators: %s: number of questions. */
											esc_html__( '%s it could not answer', 'nili-ai-shopping-assistant' ),
											esc_html( number_format_i18n( (int) $counts['missed'] ) )
										);
										?>
									</em>
								<?php endif; ?>
							</div>
							<?php if ( ! empty( $results['has_shop'] ) ) : ?>
								<div class="np-week__stat">
									<strong><?php echo esc_html( number_format_i18n( $baskets ) ); ?></strong>
									<span><?php esc_html_e( 'added to baskets', 'nili-ai-shopping-assistant' ); ?></span>
								</div>
							<?php endif; ?>
						</div>
						<?php echo self::week_chart( $week ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
				</div>
				<div class="np-glass np-live">
					<div class="np-live__row">
						<span class="np-pill np-pill--<?php echo esc_attr( $mode ); ?>"><i aria-hidden="true"></i><?php echo esc_html( $pills[ $mode ] ); ?></span>
						<label class="np-switch">
							<input type="checkbox" data-np-live <?php checked( ! Settings::get( 'kill_switch' ) ); ?> />
							<span class="np-switch__track"><i></i></span>
							<span class="np-switch__label screen-reader-text"><?php esc_html_e( 'Live on my site', 'nili-ai-shopping-assistant' ); ?></span>
						</label>
					</div>
					<strong class="np-live__title"><?php echo esc_html( (string) $status['label'] ); ?></strong>
					<p class="np-live__text">
						<?php
						if ( $last > 0 && 'live' === $mode ) {
							printf(
								/* translators: %s: how long ago, e.g. "12 minutes". */
								esc_html__( 'Last answer %s ago', 'nili-ai-shopping-assistant' ),
								esc_html( human_time_diff( $last, max( $last, time() ) ) )
							);
						} else {
							echo esc_html( $this->status_line() );
						}
						?>
					</p>
					<p class="np-live__where"><?php echo esc_html( isset( $where[ $scope ] ) ? $where[ $scope ] : $where['all'] ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	public static function live_mode( $state, $off, $scope ) {
		if ( $off ) {
			return 'off';
		}

		if ( in_array( $state, array( 'disconnected', 'failing', 'limit', 'setup', 'unread' ), true ) ) {
			return 'warn';
		}

		return 'selected' === $scope ? 'test' : 'live';
	}

	public static function week_series( array $history, $now = 0 ) {
		$now    = $now > 0 ? (int) $now : time();
		$counts = array();

		foreach ( $history as $row ) {
			if ( isset( $row['day'] ) ) {
				$counts[ (string) $row['day'] ] = max( 0, (int) ( $row['messages'] ?? 0 ) );
			}
		}

		$series = array();

		for ( $i = 6; $i >= 0; $i-- ) {
			$day      = gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS );
			$series[] = array(
				'day'   => $day,
				'count' => isset( $counts[ $day ] ) ? $counts[ $day ] : 0,
			);
		}

		return $series;
	}

	public static function week_chart( array $series ) {
		if ( count( $series ) < 2 ) {
			return '';
		}

		$peak   = 1;
		$best   = 0;
		$total  = 0;
		foreach ( $series as $i => $point ) {
			$total += (int) $point['count'];
			if ( (int) $point['count'] > $peak ) {
				$peak = (int) $point['count'];
				$best = $i;
			}
		}

		$width  = 240;
		$height = 64;
		$step   = $width / ( count( $series ) - 1 );
		$points = array();
		$labels = '';
		$rows   = '';

		foreach ( $series as $i => $point ) {
			$x        = round( $i * $step, 1 );
			$y        = round( $height - 6 - ( (int) $point['count'] / $peak ) * ( $height - 14 ), 1 );
			$points[] = $x . ',' . $y;
			$name     = date_i18n( 'D', strtotime( $point['day'] . ' 12:00:00' ) );
			$labels  .= '<span>' . esc_html( $name ) . '</span>';
			$rows    .= sprintf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $name ), esc_html( number_format_i18n( (int) $point['count'] ) ) );
		}

		list( $bx, $by ) = explode( ',', $points[ $best ] );
		$line            = implode( ' ', $points );
		$caption         = $total > 0
			/* translators: 1: day name, 2: number of questions. */
			? sprintf( __( 'Busiest day: %1$s, %2$s questions', 'nili-ai-shopping-assistant' ), date_i18n( 'l', strtotime( $series[ $best ]['day'] . ' 12:00:00' ) ), number_format_i18n( $peak ) )
			: __( 'No questions yet this week.', 'nili-ai-shopping-assistant' );

		return sprintf(
			'<figure class="np-chart-week"><svg viewBox="-8 0 %1$d %2$d" aria-hidden="true" focusable="false"><polygon class="np-chart__area" points="0,%3$d %4$s %5$d,%3$d"/><polyline class="np-chart__line" points="%4$s"/>%6$s</svg><div class="np-chart__days" aria-hidden="true">%7$s</div><table class="screen-reader-text"><caption>%8$s</caption>%9$s</table><figcaption>%8$s</figcaption></figure>',
			$width + 16,
			$height + 4,
			$height,
			esc_attr( $line ),
			$width,
			$total > 0 ? sprintf( '<circle class="np-chart__dot" cx="%s" cy="%s" r="3.5"/>', esc_attr( $bx ), esc_attr( $by ) ) : '',
			$labels, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			esc_html( $caption ),
			$rows // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	public static function shop_image() {
		$cached = get_transient( 'nili_admin_band_image' );

		if ( is_string( $cached ) ) {
			return $cached;
		}

		$url = function_exists( 'get_header_image' ) ? (string) get_header_image() : '';

		if ( '' === $url && post_type_exists( 'product' ) ) {
			$ids = get_posts(
				array(
					'post_type'              => 'product',
					'post_status'            => 'publish',
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'meta_key'               => '_thumbnail_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'orderby'                => 'date',
				)
			);

			if ( $ids ) {
				$url = (string) wp_get_attachment_image_url( (int) get_post_thumbnail_id( (int) $ids[0] ), 'large' );
			}
		}

		$url = self::same_site( $url ) ? $url : '';

		set_transient( 'nili_admin_band_image', $url, DAY_IN_SECONDS );

		return $url;
	}

	public static function same_site( $url ) {
		$url = (string) $url;

		if ( '' === $url ) {
			return false;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && is_string( $site ) && strtolower( $host ) === strtolower( $site );
	}

	private function needs( array $home ) {
		$counts = (array) ( $home['counts'] ?? array() );
		$state  = (string) ( $home['status']['state'] ?? 'on' );
		$items  = array();

		if ( ! in_array( $state, array( 'on', 'off', 'quiet', 'hidden' ), true ) && '' !== (string) ( $home['status']['label'] ?? '' ) ) {
			$items[] = array( 'overview', 'overview', '', (string) $home['status']['label'] );
		}

		if ( (int) ( $counts['waiting'] ?? 0 ) > 0 ) {
			$items[] = array( 'overview', 'overview', number_format_i18n( (int) $counts['waiting'] ), __( 'waiting for your yes', 'nili-ai-shopping-assistant' ) );
		}

		if ( (int) ( $counts['open'] ?? 0 ) > 0 ) {
			$label   = _n( 'question Nili could not answer', 'questions Nili could not answer', (int) $counts['open'], 'nili-ai-shopping-assistant' );
			$items[] = array( 'overview', 'questions', number_format_i18n( (int) $counts['open'] ), $label );
			$items[] = array( 'questions', 'questions', number_format_i18n( (int) $counts['open'] ), $label );
		}

		if ( (int) ( $counts['findings'] ?? 0 ) > 0 ) {
			$label   = _n( 'gap in your store\'s information', 'gaps in your store\'s information', (int) $counts['findings'], 'nili-ai-shopping-assistant' );
			$items[] = array( 'overview', 'knowledge', number_format_i18n( (int) $counts['findings'] ), $label );
			$items[] = array( 'knowledge', 'knowledge', number_format_i18n( (int) $counts['findings'] ), $label );
		}

		if ( ! $items ) {
			return;
		}
		?>
		<nav class="np-needs" data-np-needs aria-label="<?php esc_attr_e( 'Needs you', 'nili-ai-shopping-assistant' ); ?>">
			<span class="np-needs__label"><?php echo self::icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Needs you', 'nili-ai-shopping-assistant' ); ?></span>
			<?php foreach ( $items as $item ) : ?>
				<button type="button" class="np-needs__item" data-np-needs-for="<?php echo esc_attr( $item[0] ); ?>" data-np-goto-tab="<?php echo esc_attr( $item[1] ); ?>">
					<?php if ( '' !== $item[2] ) : ?>
						<strong><?php echo esc_html( $item[2] ); ?></strong>
					<?php endif; ?>
					<?php echo esc_html( $item[3] ); ?>
				</button>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * One-line summary of the current state.
	 *
	 * @return string
	 */
	private function status_line() {
		$provider = Provider_Factory::current();
		$records  = Vector_Store::count();

		$problem = \Nili\Status_Check::first();

		if ( $problem ) {
			return (string) $problem['label'];
		}

		if ( Settings::get( 'kill_switch' ) ) {
			return __( 'Switched off. Visitors do not see the assistant.', 'nili-ai-shopping-assistant' );
		}

		return sprintf(
			/* translators: 1: number of things known, 2: AI service name. */
			__( 'Answering from %1$s things it learned about your store, using %2$s', 'nili-ai-shopping-assistant' ),
			number_format_i18n( $records ),
			$provider->label()
		);
	}

	/**
	 * Shop health tab.
	 *
	 * The first thing the owner sees, and the reason they come back. Every
	 * finding is phrased as something about their shop, never something about
	 * the assistant.
	 *
	 * @return void
	 */
	private function health() {
		$report = Health_Check::latest();
		?>
		<section class="np-tab" data-panel="health">
			<div class="np-seo" data-np-seo></div>

			<div class="np-seo-health" data-np-seo-health hidden>
			<h2 class="np-seo-health__title"><?php esc_html_e( 'Shop health', 'nili-ai-shopping-assistant' ); ?></h2>
			<?php
			if ( ! $report || null === $report['score'] ) : ?>
				<div class="np-card">
					<p class="np-lead"><?php esc_html_e( 'Nili reads your catalogue and tells you what would stop a shopper finding what they want. Nothing here costs anything to run.', 'nili-ai-shopping-assistant' ); ?></p>
					<div class="np-actions">
						<button type="button" class="np-button np-button--ghost" data-np-health-run><?php esc_html_e( 'Check my shop', 'nili-ai-shopping-assistant' ); ?></button>
						<span class="np-status" data-np-health-status></span>
					</div>
				</div>
			<?php else : ?>
				<?php
				$findings = (array) $report['findings'];
				$outstanding = 0;

				foreach ( $findings as $finding ) {
					$outstanding += (int) $finding['count'];
				}
				?>

				<div class="np-card np-health" data-np-health-panel>
					<div class="np-health__head">
						<?php
						/*
						 * Drawn from the real score rather than from the tone band, so the ring
						 * tracks its own number.
						 */
						?>
						<div class="np-score np-score--<?php echo esc_attr( $this->score_tone( (int) $report['score'] ) ); ?>" style="--np-pct:<?php echo esc_attr( max( 0, min( 100, (int) $report['score'] ) ) ); ?>">
							<strong><?php echo esc_html( (int) $report['score'] ); ?></strong>
							<span><?php esc_html_e( 'out of 100', 'nili-ai-shopping-assistant' ); ?></span>
						</div>
						<div class="np-health__summary">
							<h2><?php echo esc_html( $report['grade'] ); ?></h2>
							<p>
								<?php if ( $findings ) : ?>
									<?php
									printf(
										/* translators: 1: number of jobs, 2: number of products or pages affected. */
										esc_html( _n( '%1$s job, %2$s things to change.', '%1$s jobs, %2$s things to change.', count( $findings ), 'nili-ai-shopping-assistant' ) ),
										esc_html( number_format_i18n( count( $findings ) ) ),
										esc_html( number_format_i18n( $outstanding ) )
									);
									?>
									<?php esc_html_e( 'Worked through in order, the first one buys you the most.', 'nili-ai-shopping-assistant' ); ?>
								<?php else : ?>
									<?php esc_html_e( 'Nothing is holding your assistant back. Good catalogue.', 'nili-ai-shopping-assistant' ); ?>
								<?php endif; ?>
							</p>
							<p class="np-health__read">
								<?php
								printf(
									/* translators: 1: product count, 2: page count. */
									esc_html__( 'Read %1$s products and %2$s pages', 'nili-ai-shopping-assistant' ),
									esc_html( number_format_i18n( (int) $report['products'] ) ),
									esc_html( number_format_i18n( (int) $report['pages'] ) )
								);
								?>
							</p>
							<?php if ( Health_Check::is_stale() ) : ?>
								<?php // Say why the advice may look wrong, rather than leaving it to be discovered. ?>
								<p class="np-health__stale">
									<?php esc_html_e( 'This report was made by an earlier version of Nili. Check again to use the current checks.', 'nili-ai-shopping-assistant' ); ?>
								</p>
							<?php endif; ?>

							<button type="button" class="np-seo-btn np-seo-again" data-np-health-run><?php esc_html_e( 'Check again', 'nili-ai-shopping-assistant' ); ?></button>
							<span class="np-status" data-np-health-status></span>
						</div>
					</div>

					<?php
					/*
					 * One chart, because it answers what the list cannot: how much of the shop
					 * each job covers.
					 */
					?>
					<?php if ( $findings ) : ?>
						<ul class="np-coverage">
							<?php foreach ( $findings as $finding ) : ?>
								<li>
									<span class="np-coverage__label"><?php echo esc_html( $this->finding_label( $finding['id'] ) ); ?></span>
									<span class="np-coverage__track">
										<span class="np-coverage__fill np-coverage__fill--<?php echo esc_attr( $finding['severity'] ); ?>" style="width:<?php echo esc_attr( max( 2, (int) $finding['share'] ) ); ?>%"></span>
									</span>
									<span class="np-coverage__value">
										<?php
										printf(
											/* translators: 1: number affected, 2: total. */
											esc_html__( '%1$s of %2$s', 'nili-ai-shopping-assistant' ),
											esc_html( number_format_i18n( (int) $finding['count'] ) ),
											esc_html( number_format_i18n( (int) $finding['of'] ) )
										);
										?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>

				<?php
				/*
				 * A numbered list of jobs rather than a stack of warnings. The order is the
				 * recommendation, only the first is open, and each offers five things to
				 * start with rather than twenty to survey.
				 */
				?>
				<?php foreach ( $findings as $index => $finding ) : ?>
					<?php
					$items = (array) $finding['items'];
					$first = array_slice( $items, 0, 5 );
					$rest  = array_slice( $items, 5 );
					?>
					<details class="np-job np-job--<?php echo esc_attr( $finding['severity'] ); ?>" <?php echo 0 === $index ? 'open' : ''; ?>>
						<summary class="np-job__head">
							<span class="np-job__rank"><?php echo esc_html( number_format_i18n( (int) $finding['rank'] ) ); ?></span>
							<span class="np-job__titles">
								<strong><?php echo esc_html( $finding['title'] ); ?></strong>
								<em><?php echo esc_html( $finding['action'] ); ?></em>
							</span>
							<span class="np-job__badge np-job__badge--<?php echo esc_attr( $finding['severity'] ); ?>">
								<?php echo esc_html( $this->severity_label( $finding['severity'] ) ); ?>
							</span>
						</summary>

						<div class="np-job__body">
							<p class="np-job__why"><?php echo esc_html( $finding['detail'] ); ?></p>

							<?php if ( $first ) : ?>
								<p class="np-job__start">
									<strong><?php esc_html_e( 'Start with these', 'nili-ai-shopping-assistant' ); ?></strong>
									<?php
									/*
									 * Counted against the whole finding rather than the sample, which is capped
									 * at twenty.
									 */
									$remaining = max( 0, (int) $finding['count'] - count( $first ) );
									?>
									<?php if ( $remaining ) : ?>
										<span>
											<?php
											printf(
												/* translators: %s: number of further items. */
												esc_html( _n( '%s more after that', '%s more after that', $remaining, 'nili-ai-shopping-assistant' ) ),
												esc_html( number_format_i18n( $remaining ) )
											);
											?>
										</span>
									<?php endif; ?>
								</p>

								<ul class="np-job__items">
									<?php foreach ( $first as $item ) : ?>
										<li>
											<?php if ( ! empty( $item['edit'] ) ) : ?>
												<a href="<?php echo esc_url( $item['edit'] ); ?>"><?php echo esc_html( $item['name'] ); ?></a>
											<?php else : ?>
												<span><?php echo esc_html( $item['name'] ); ?></span>
											<?php endif; ?>
											<?php if ( ! empty( $item['note'] ) ) : ?>
												<em><?php echo esc_html( $item['note'] ); ?></em>
											<?php endif; ?>
										</li>
									<?php endforeach; ?>
								</ul>

								<?php if ( $rest ) : ?>
									<details class="np-job__more">
										<summary>
											<?php
											/* Says how many it can show, because the list is only a sample. */
											printf(
												/* translators: 1: number listed, 2: total affected. */
												esc_html__( 'Show %1$s more (of %2$s)', 'nili-ai-shopping-assistant' ),
												esc_html( number_format_i18n( count( $rest ) ) ),
												esc_html( number_format_i18n( (int) $finding['count'] ) )
											);
											?>
										</summary>
										<ul class="np-job__items">
											<?php foreach ( $rest as $item ) : ?>
												<li>
													<?php if ( ! empty( $item['edit'] ) ) : ?>
														<a href="<?php echo esc_url( $item['edit'] ); ?>"><?php echo esc_html( $item['name'] ); ?></a>
													<?php else : ?>
														<span><?php echo esc_html( $item['name'] ); ?></span>
													<?php endif; ?>
													<?php if ( ! empty( $item['note'] ) ) : ?>
														<em><?php echo esc_html( $item['note'] ); ?></em>
													<?php endif; ?>
												</li>
											<?php endforeach; ?>
										</ul>
									</details>
								<?php endif; ?>
							<?php endif; ?>
						</div>
					</details>
				<?php endforeach; ?>
			<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * A short name for a finding, for the coverage chart.
	 *
	 * The finding's own title carries a count and reads as a sentence, which is
	 * right above a job and far too long beside a bar.
	 *
	 * @param string $id Finding id.
	 * @return string
	 */
	private function finding_label( $id ) {
		$labels = array(
			'thin-descriptions'  => __( 'Thin descriptions', 'nili-ai-shopping-assistant' ),
			'missing-attributes' => __( 'Missing details', 'nili-ai-shopping-assistant' ),
			'duplicates'         => __( 'Near-duplicates', 'nili-ai-shopping-assistant' ),
			'missing-images'     => __( 'No image', 'nili-ai-shopping-assistant' ),
			'missing-topics'     => __( 'Unanswered topics', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $id ] ) ? $labels[ $id ] : $id;
	}

	/**
	 * How much a job matters, in the owner's terms.
	 *
	 * @param string $severity Severity key.
	 * @return string
	 */
	private function severity_label( $severity ) {
		$labels = array(
			'high'   => __( 'Costing you sales', 'nili-ai-shopping-assistant' ),
			'medium' => __( 'Worth doing', 'nili-ai-shopping-assistant' ),
			'low'    => __( 'Tidy-up', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $severity ] ) ? $labels[ $severity ] : $severity;
	}

	/**
	 * Inline icons.
	 *
	 * Kept as inline SVG rather than an icon font or sprite: there are only a
	 * handful, they inherit currentColor, and it avoids a second request.
	 *
	 * @param string $name Icon key.
	 * @return string SVG markup.
	 */
	public static function icon( $name ) {
		$paths = array(
			'chat'    => '<path d="M21 11.5a8.4 8.4 0 0 1-8.5 8.4 9 9 0 0 1-3.8-.8L3 21l1.9-5.4A8.2 8.2 0 0 1 4 11.5 8.4 8.4 0 0 1 12.5 3 8.4 8.4 0 0 1 21 11.5z"/>',
			'box'     => '<path d="M21 8.5v7L12 21l-9-5.5v-7L12 3z"/><path d="M3 8.5 12 14l9-5.5M12 14v7"/>',
			'page'    => '<path d="M14 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M14 3v5h5M8.5 13h7M8.5 17h4"/>',
			'gauge'   => '<path d="M12 20a8 8 0 1 1 8-8"/><path d="M12 12l4.5-3.2"/>',
			'spark'   => '<path d="M12 3l1.9 5.4L19.5 10l-5.6 1.6L12 17l-1.9-5.4L4.5 10l5.6-1.6z"/>',
			'warning' => '<path d="M12 4l9 15.5H3z"/><path d="M12 10v4M12 17h.01"/>',
			'search'  => '<circle cx="11" cy="11" r="6.5"/><path d="M16 16l4.5 4.5"/>',
			'image'   => '<rect x="3.5" y="5" width="17" height="14" rx="2"/><circle cx="9" cy="10.5" r="1.6"/><path d="M4.5 17.5l4.8-4.4 3.4 3 2.6-2.2 4.2 3.6"/>',
			'pen'     => '<path d="M4 20h4L19 9a2.1 2.1 0 0 0-3-3L5 17z"/><path d="M15 6l3 3"/>',
			'tag'     => '<path d="M3.5 11.5V4.5h7l9.5 9.5-7 7z"/><circle cx="7.6" cy="7.6" r="1.3"/>',
			'check'   => '<circle cx="12" cy="12" r="8.5"/><path d="M8.2 12.3l2.6 2.6 5-5.4"/>',
			'pause'   => '<circle cx="12" cy="12" r="8.5"/><path d="M10 9v6M14 9v6"/>',
			'info'    => '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5M12 8h.01"/>',
			'basket'  => '<path d="M4 9.5h16l-1.6 9a1.5 1.5 0 0 1-1.5 1.2H7.1a1.5 1.5 0 0 1-1.5-1.2z"/><path d="M8.5 9.5 11 4M15.5 9.5 13 4"/>',
			'order'   => '<path d="M6 3.5h12v17l-3-1.8-3 1.8-3-1.8-3 1.8z"/><path d="M9 8.5h6M9 12.5h6"/>',
			'handoff' => '<rect x="3.5" y="5.5" width="17" height="13" rx="2"/><path d="M4 7l8 6 8-6"/>',
			'gift'    => '<rect x="4" y="10" width="16" height="10" rx="1.5"/><path d="M3 7h18v3H3zM12 7v13M12 7c-1.5-3.5-5-3.5-5-1.2C7 7 9.5 7 12 7zM12 7c1.5-3.5 5-3.5 5-1.2C17 7 14.5 7 12 7z"/>',
			'question' => '<circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.6a2.5 2.5 0 1 1 3.6 2.2c-.8.5-1.2 1-1.2 1.9M12 16.6h.01"/>',
			'ruler'   => '<path d="M3.5 15.5l12-12 5 5-12 12z"/><path d="M7.5 11.5l2 2M10.5 8.5l2 2M13.5 5.5l2 2"/>',
			'home'    => '<path d="M4 10.5 12 4l8 6.5V19a1 1 0 0 1-1 1h-4.5v-6h-5v6H5a1 1 0 0 1-1-1z"/>',
			'book'    => '<path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.5A1.5 1.5 0 0 0 5 19.5z"/><path d="M5 19.5A1.5 1.5 0 0 0 6.5 21H19v-3M9 7.5h6"/>',
			'brush'   => '<path d="M14.5 4.5 19.5 9.5 11 18l-5-5z"/><path d="M6 13c-2 0-2.5 2-2.5 3.5S3 20.5 3 20.5s3 .2 4.5-.8S9 17 9 16"/>',
			'gear'    => '<circle cx="12" cy="12" r="3"/><path d="M12 3v2.5M12 18.5V21M3 12h2.5M18.5 12H21M5.6 5.6l1.8 1.8M16.6 16.6l1.8 1.8M5.6 18.4l1.8-1.8M16.6 7.4l1.8-1.8"/>',
			'cart'    => '<path d="M3 4.5h2.5l2.2 10h9.6l1.9-7H6.6"/><circle cx="9" cy="18.5" r="1.4"/><circle cx="16.5" cy="18.5" r="1.4"/>',
		);

		$path = isset( $paths[ $name ] ) ? $paths[ $name ] : $paths['spark'];

		return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
	}

	/**
	 * One suggested next step, rendered as an icon and a label.
	 *
	 * @param string $icon  Icon key.
	 * @param string $label Visible text.
	 * @param string $href  Destination.
	 * @param string $attrs Extra attributes, already escaped.
	 * @return string
	 */
	private static function action_link( $icon, $label, $href, $attrs = '' ) {
		return sprintf(
			'<a class="np-act" href="%s" %s>%s<span>%s</span></a>',
			esc_url( $href ),
			$attrs, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			self::icon( $icon ),
			esc_html( $label )
		);
	}

	/**
	 * A small bar chart of daily usage.
	 *
	 * Hand-drawn as divs rather than pulling in a charting library: it is a
	 * dozen bars, and the plugin ships no build step.
	 *
	 * @param array $history Rows of day and messages.
	 * @return string
	 */
	public static function bar_chart( array $history ) {
		$peak = 1;
		foreach ( $history as $row ) {
			$peak = max( $peak, (int) $row['messages'] );
		}

		$bars = '';
		foreach ( $history as $row ) {
			$value  = (int) $row['messages'];
			$height = max( 3, (int) round( ( $value / $peak ) * 100 ) );
			$label  = mysql2date( 'j M', $row['day'] . ' 00:00:00' );

			$bars .= sprintf(
				'<div class="np-bar" style="--h:%d%%"><span class="np-bar__fill"></span><span class="np-bar__tip">%s · %s</span></div>',
				$height,
				esc_html( $label ),
				esc_html( number_format_i18n( $value ) )
			);
		}

		return '<div class="np-chart">' . $bars . '</div>'
			. '<p class="np-chart__foot">' . esc_html( sprintf( /* translators: %s: highest daily total. */ __( 'Busiest day: %s questions', 'nili-ai-shopping-assistant' ), number_format_i18n( $peak ) ) ) . '</p>';
	}

	/**
	 * Map a score onto a colour tone.
	 *
	 * @param int $score Score out of 100.
	 * @return string
	 */
	private function score_tone( $score ) {
		if ( $score >= 85 ) {
			return 'good';
		}

		return $score >= 60 ? 'fair' : 'poor';
	}

	private function home_summary() {
		$fallback = $this->home_fallback();

		if ( ! class_exists( '\\Nili\\Admin\\Home_Summary' ) ) {
			return $fallback;
		}

		$summary = Home_Summary::get();

		if ( ! is_array( $summary ) ) {
			return $fallback;
		}

		foreach ( $fallback as $part => $defaults ) {
			if ( ! isset( $summary[ $part ] ) || ! is_array( $summary[ $part ] ) ) {
				$summary[ $part ] = $defaults;
			} elseif ( in_array( $part, array( 'status', 'results', 'activity', 'wins', 'counts' ), true ) ) {
				$summary[ $part ] = array_merge( $defaults, $summary[ $part ] );
			}
		}

		return $summary;
	}

	private function home_fallback() {
		$allowance = (int) Settings::get( 'cloud_allowance' );
		$used      = (int) Settings::get( 'cloud_used' );

		$detail    = '';

		$problem = \Nili\Status_Check::first();

		if ( $problem ) {
			$state  = (string) $problem['id'];
			$label  = (string) $problem['label'];
			$detail = (string) $problem['detail'];
		} elseif ( ! Settings::is_ready() ) {
			$state = 'setup';
			$label = __( 'Nili is not set up yet', 'nili-ai-shopping-assistant' );
		} elseif ( Settings::get( 'kill_switch' ) ) {
			$state  = 'off';
			$label  = __( 'Nili is switched off', 'nili-ai-shopping-assistant' );
			$detail = __( 'Shoppers do not see the assistant.', 'nili-ai-shopping-assistant' );
		} else {
			$state = 'on';
			$label = __( 'Nili is on and answering', 'nili-ai-shopping-assistant' );
		}

		return array(
			'status'   => array(
				'state'       => $state,
				'label'       => $label,
				'detail'      => $detail,
				'last_answer' => 0,
				'button'      => $problem ? (string) $problem['button'] : '',
				'action'      => $problem ? (string) $problem['action'] : '',
				'tab'         => $problem ? (string) ( $problem['tab'] ?? '' ) : '',
				'focus'       => $problem ? (string) ( $problem['focus'] ?? '' ) : '',
				'href'        => $problem ? (string) ( $problem['href'] ?? '' ) : '',
				'keep'        => $problem ? ! empty( $problem['keep'] ) : false,
			),
			'results'  => array(
				'sales_amount'    => 0,
				'sales_orders'    => 0,
				'sales_html'      => function_exists( 'wc_price' ) ? wc_price( 0 ) : number_format_i18n( 0, 2 ),
				'has_shop'        => class_exists( 'WooCommerce' ),
				'answered_week'   => 0,
				'unanswered_week' => 0,
				'allowance'       => $allowance,
				'used'            => $used,
				'left'            => max( 0, $allowance - $used ),
			),
			'todo'     => array(),
			'activity' => array(
				'basket_add'  => 0,
				'order_check' => 0,
				'suggestion'  => 0,
				'handoff'     => 0,
			),
			'top'      => array(),
			'wanted'   => array(),
			'reach'    => array(
				'views' => 0,
				'opens' => 0,
			),
			'wins'     => array(
				'logging' => Interactions::enabled(),
				'items'   => array(),
			),
			'counts'   => array(
				'waiting'  => 0,
				'open'     => 0,
				'findings' => 0,
				'answered' => 0,
				'missed'   => 0,
				'last'     => 0,
				'learned'  => 0,
			),
		);
	}

	private function overview( array $home = array() ) {
		$home     = $home ? $home : $this->home_summary();
		$status   = $home['status'];
		$results  = $home['results'];
		$activity = $home['activity'];
		$today    = Rate_Limiter::messages_today();
		$cap      = Rate_Limiter::daily_cap();

		$states = array(
			'on'           => 'check',
			'limit'        => 'warning',
			'off'          => 'pause',
			'setup'        => 'info',
			'disconnected' => 'warning',
			'failing'      => 'warning',
			'hidden'       => 'info',
			'unread'       => 'info',
			'quiet'        => 'info',
		);
		$state  = isset( $states[ $status['state'] ] ) ? $status['state'] : 'on';

		$allowance = max( 0, (int) $results['allowance'] );
		$used      = max( 0, (int) $results['used'] );
		$tabs      = array( 'overview', 'home', 'questions', 'feedback', 'abilities', 'knowledge', 'health', 'appearance', 'privacy', 'advanced', 'support' );
		$did       = array(
			'basket_add'  => __( 'Added to baskets', 'nili-ai-shopping-assistant' ),
			'order_check' => __( 'Orders checked', 'nili-ai-shopping-assistant' ),
			'suggestion'  => __( 'Suggestions taken', 'nili-ai-shopping-assistant' ),
			'handoff'     => __( 'Passed to you', 'nili-ai-shopping-assistant' ),
		);
		?>
		<section class="np-tab is-active" data-panel="overview">

			<?php if ( 'on' !== $state ) : ?>
			<div class="np-statusline np-statusline--<?php echo esc_attr( $state ); ?>">
				<span class="np-statusline__icon"><?php echo self::icon( $states[ $state ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
				<strong class="np-statusline__label"><?php echo esc_html( $status['label'] ); ?></strong>
				<?php if ( '' !== (string) $status['detail'] ) : ?>
					<span class="np-statusline__detail"><?php echo esc_html( $status['detail'] ); ?></span>
				<?php endif; ?>
				<?php $this->status_fix( $status, $tabs ); ?>
			</div>
			<?php endif; ?>

			<div class="np-home">
			<div class="np-home__main">

			<?php $this->wins_card( $home, $results ); ?>

			<?php Inbox_Panel::render_home(); ?>

			<div class="np-card">
				<h2><?php esc_html_e( 'Three things to do this week', 'nili-ai-shopping-assistant' ); ?></h2>
				<?php $todo = array_slice( array_filter( (array) $home['todo'], 'is_array' ), 0, 3 ); ?>
				<?php if ( ! $todo ) : ?>
					<p class="np-calm"><?php esc_html_e( 'Nothing needs you this week.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<ul class="np-todo">
						<?php foreach ( $todo as $item ) : ?>
							<?php
							$goto  = isset( $item['tab'] ) ? sanitize_key( $item['tab'] ) : '';
							$focus = isset( $item['focus'] ) ? sanitize_key( $item['focus'] ) : '';
							?>
							<li data-np-todo="<?php echo esc_attr( isset( $item['id'] ) ? sanitize_key( $item['id'] ) : '' ); ?>">
								<span class="np-todo__icon"><?php echo self::icon( isset( $item['icon'] ) ? (string) $item['icon'] : 'spark' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
								<span class="np-todo__text"><?php echo esc_html( isset( $item['text'] ) ? $item['text'] : '' ); ?></span>
								<?php if ( in_array( $goto, $tabs, true ) && ! empty( $item['button'] ) ) : ?>
									<button type="button" class="np-button np-button--ghost" data-np-goto-tab="<?php echo esc_attr( $goto ); ?>"<?php echo '' !== $focus ? ' data-np-focus="' . esc_attr( $focus ) . '"' : ''; ?>><?php echo esc_html( $item['button'] ); ?></button>
								<?php endif; ?>
								<?php if ( ! empty( $item['dismissible'] ) && '' !== $focus ) : ?>
									<span class="np-todo__later">
										<button type="button" class="np-linkbutton" data-np-suggest="later" data-np-suggest-ability="<?php echo esc_attr( $focus ); ?>"><?php esc_html_e( 'Not now', 'nili-ai-shopping-assistant' ); ?></button>
										<button type="button" class="np-linkbutton" data-np-suggest="never" data-np-suggest-ability="<?php echo esc_attr( $focus ); ?>"><?php esc_html_e( 'Do not suggest this', 'nili-ai-shopping-assistant' ); ?></button>
										<span class="np-status" data-np-suggest-status role="status"></span>
									</span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( empty( $home['wins']['logging'] ) && isset( $home['wins'] ) ) : ?>
					<p class="np-calm"><?php esc_html_e( 'Suggestions need the record of what shoppers asked to be switched on.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php endif; ?>
			</div>

			<?php Ask_Nili::render_card(); ?>

				<div class="np-card np-want">
					<h2><?php esc_html_e( 'What your shoppers want this week', 'nili-ai-shopping-assistant' ); ?></h2>
					<?php
					$asked  = array_filter( (array) $home['top'], 'is_array' );
					$wanted = array_filter( (array) ( $home['wanted'] ?? array() ), 'is_array' );
					$missed = max( 0, (int) $results['unanswered_week'] );
					?>
					<h3 class="np-want__head"><?php esc_html_e( 'Asked most', 'nili-ai-shopping-assistant' ); ?></h3>
					<?php if ( ! $asked ) : ?>
						<p class="np-calm"><?php esc_html_e( 'No questions yet this week.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<ul class="np-toplist">
							<?php foreach ( $asked as $row ) : ?>
								<li>
									<span class="np-toplist__q"><?php echo esc_html( isset( $row['label'] ) ? $row['label'] : '' ); ?></span>
									<span class="np-toplist__n"><?php echo esc_html( number_format_i18n( isset( $row['count'] ) ? (int) $row['count'] : 0 ) ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>

					<?php if ( ! empty( $results['has_shop'] ) ) : ?>
						<h3 class="np-want__head"><?php esc_html_e( 'Asked for, but not available', 'nili-ai-shopping-assistant' ); ?></h3>
						<?php if ( ! $wanted ) : ?>
							<p class="np-calm"><?php esc_html_e( 'Nobody asked for a size, colour or product you could not offer.', 'nili-ai-shopping-assistant' ); ?></p>
						<?php else : ?>
							<ul class="np-toplist">
								<?php foreach ( $wanted as $row ) : ?>
									<li>
										<span class="np-toplist__q">
											<?php echo esc_html( isset( $row['label'] ) ? $row['label'] : '' ); ?>
											<span class="np-tag np-tag--<?php echo 'not_offered' === ( $row['why'] ?? '' ) ? 'muted' : 'warn'; ?>"><?php echo 'not_offered' === ( $row['why'] ?? '' ) ? esc_html__( 'You do not sell this', 'nili-ai-shopping-assistant' ) : esc_html__( 'Sold out', 'nili-ai-shopping-assistant' ); ?></span>
										</span>
										<span class="np-toplist__n"><?php echo esc_html( number_format_i18n( isset( $row['count'] ) ? (int) $row['count'] : 0 ) ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					<?php endif; ?>

					<h3 class="np-want__head"><?php esc_html_e( 'Nili could not answer', 'nili-ai-shopping-assistant' ); ?></h3>
					<?php if ( $missed <= 0 ) : ?>
						<p class="np-calm"><?php esc_html_e( 'Every question this week had an answer in your store.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<p class="np-want__missed">
							<span>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: number of questions. */
										_n( '%s question had no answer in your store.', '%s questions had no answer in your store.', $missed, 'nili-ai-shopping-assistant' ),
										number_format_i18n( $missed )
									)
								);
								?>
							</span>
							<button type="button" class="np-button np-button--ghost" data-np-goto-tab="questions"><?php esc_html_e( 'See the questions', 'nili-ai-shopping-assistant' ); ?></button>
						</p>
					<?php endif; ?>
				</div>

			</div>

			<aside class="np-home__side">
				<div class="np-card np-meter">
					<h2><?php esc_html_e( 'Answers this month', 'nili-ai-shopping-assistant' ); ?></h2>
					<?php if ( $allowance > 0 ) : ?>
						<p class="np-meter__num">
							<strong><?php echo esc_html( number_format_i18n( max( 0, (int) $results['left'] ) ) ); ?></strong>
							<?php esc_html_e( 'answers left', 'nili-ai-shopping-assistant' ); ?>
						</p>
						<span class="np-result__bar" role="presentation"><span style="width:<?php echo (int) min( 100, round( ( $used / $allowance ) * 100 ) ); ?>%"></span></span>
						<span class="np-result__sub">
							<?php
							printf(
								/* translators: 1: answers used, 2: monthly allowance. */
								esc_html__( '%1$s of %2$s used', 'nili-ai-shopping-assistant' ),
								esc_html( number_format_i18n( $used ) ),
								esc_html( number_format_i18n( $allowance ) )
							);
							?>
						</span>
					<?php else : ?>
						<p class="np-meter__num">
							<strong><?php echo esc_html( number_format_i18n( $today ) ); ?></strong>
							<?php esc_html_e( 'answered today', 'nili-ai-shopping-assistant' ); ?>
						</p>
						<?php if ( $cap > 0 ) : ?>
							<span class="np-result__bar" role="presentation"><span style="width:<?php echo (int) min( 100, round( ( $today / $cap ) * 100 ) ); ?>%"></span></span>
						<?php endif; ?>
						<span class="np-result__sub">
							<?php
							if ( $cap > 0 ) {
								printf(
									/* translators: 1: answers used, 2: daily cap. */
									esc_html__( '%1$s of %2$s daily', 'nili-ai-shopping-assistant' ),
									esc_html( number_format_i18n( $today ) ),
									esc_html( number_format_i18n( $cap ) )
								);
							} else {
								esc_html_e( 'No daily limit', 'nili-ai-shopping-assistant' );
							}
							?>
						</span>
					<?php endif; ?>
					<?php if ( $allowance > 0 ) : ?>
						<p class="np-meter__free"><?php echo self::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><?php esc_html_e( 'Your own test questions are not counted.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php endif; ?>
				</div>
				<?php $reach = isset( $home['reach'] ) && is_array( $home['reach'] ) ? $home['reach'] : array(); ?>
				<div class="np-card">
					<h2><?php esc_html_e( 'Nili on your shop this week', 'nili-ai-shopping-assistant' ); ?></h2>
					<?php if ( (int) ( $reach['views'] ?? 0 ) <= 0 ) : ?>
						<p class="np-calm"><?php esc_html_e( 'Counting starts with your next visitors. The numbers show here after a day or two.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<ul class="np-toplist">
							<li>
								<span class="np-toplist__q"><?php esc_html_e( 'Pages it appeared on, about', 'nili-ai-shopping-assistant' ); ?></span>
								<span class="np-toplist__n"><?php echo esc_html( number_format_i18n( (int) $reach['views'] ) ); ?></span>
							</li>
							<li>
								<span class="np-toplist__q"><?php esc_html_e( 'Times shoppers opened it', 'nili-ai-shopping-assistant' ); ?></span>
								<span class="np-toplist__n"><?php echo esc_html( number_format_i18n( (int) ( $reach['opens'] ?? 0 ) ) ); ?></span>
							</li>
						</ul>
					<?php endif; ?>
				</div>
				<div class="np-card">
					<h2><?php esc_html_e( 'What Nili did this week', 'nili-ai-shopping-assistant' ); ?></h2>
					<ul class="np-toplist">
						<?php foreach ( $did as $kind => $label ) : ?>
							<li>
								<span class="np-toplist__q"><?php echo esc_html( $label ); ?></span>
								<span class="np-toplist__n"><?php echo esc_html( number_format_i18n( isset( $activity[ $kind ] ) ? (int) $activity[ $kind ] : 0 ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			</aside>
			</div>

			<?php
			Plan_Panel::render();

			$fresh = Freshness::summary();

			if ( '' !== $fresh ) :
				$changed   = Freshness::items( 6 );
				$automatic = Freshness::is_automatic();
				?>
				<div class="np-notice np-notice--action">
					<div>
						<strong><?php echo esc_html( $fresh ); ?></strong>

						<?php if ( $automatic ) : ?>
							<?php
							/*
							 * On a schedule this is news rather than a chore: the shop catches up on its
							 * own. The button stays for anyone who does not want to wait.
							 */
							?>
							<span><?php esc_html_e( 'These will be picked up at the next automatic reading. Read them now if you would rather not wait.', 'nili-ai-shopping-assistant' ); ?></span>
						<?php else : ?>
							<span><?php esc_html_e( 'Read them now so it can answer questions about them.', 'nili-ai-shopping-assistant' ); ?></span>
						<?php endif; ?>

						<?php if ( $changed ) : ?>
							<?php // Named, because a count cannot tell an owner whether the change matters. ?>
							<ul class="np-changed">
								<?php foreach ( $changed as $item ) : ?>
									<li>
										<?php if ( $item['edit'] ) : ?>
											<a href="<?php echo esc_url( $item['edit'] ); ?>"><?php echo esc_html( $item['title'] ); ?></a>
										<?php else : ?>
											<span><?php echo esc_html( $item['title'] ); ?></span>
										<?php endif; ?>
										<em><?php echo esc_html( $item['type'] ); ?></em>
									</li>
								<?php endforeach; ?>
							</ul>

							<a class="np-changed__more" href="#" data-np-goto-tab="knowledge">
								<?php esc_html_e( 'See everything it knows', 'nili-ai-shopping-assistant' ); ?>
							</a>
						<?php endif; ?>
					</div>
					<?php // np-btn was never a class in the stylesheet; this rendered as a bare browser button. ?>
					<button type="button" class="np-button np-button--primary" data-np-scan>
						<?php esc_html_e( 'Read them now', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-scan-status" data-np-scan-status></span>
				</div>
				<?php
			endif;
			?>

			<div class="np-card">
				<h2><?php esc_html_e( 'Try a question', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'See what your assistant would look at before answering. If the wrong things come back, the answer will be wrong too. Add a file or rewrite the product description.', 'nili-ai-shopping-assistant' ); ?></p>

				<div class="np-inline-form">
					<input type="text" data-np-preview-input placeholder="<?php esc_attr_e( 'e.g. do you have anything waterproof?', 'nili-ai-shopping-assistant' ); ?>" />
					<button type="button" class="np-button np-button--ghost" data-np-preview><?php esc_html_e( 'Check', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
				<ul class="np-preview-results" data-np-preview-results></ul>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Keeping costs predictable', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Every answer costs a small amount on your AI account. These limits make sure a busy day, or someone abusing the chat, cannot run up a surprise bill.', 'nili-ai-shopping-assistant' ); ?></p>

				<div class="np-grid-2">
					<div class="np-field">
						<label class="np-field__label" for="np-daily-cap-mode"><?php esc_html_e( 'Most questions to answer per day', 'nili-ai-shopping-assistant' ); ?></label>
						<?php $np_cap_mode = Rate_Limiter::daily_cap_mode(); ?>
						<select id="np-daily-cap-mode" data-np="daily_cap_mode" data-np-cap-mode>
							<option value="auto" <?php selected( $np_cap_mode, 'auto' ); ?>>
								<?php
								printf(
									/* translators: %d: automatic daily number of answers. */
									esc_html__( 'Automatic, %d a day (recommended)', 'nili-ai-shopping-assistant' ),
									(int) \Nili\Plan::daily_default()
								);
								?>
							</option>
							<option value="custom" <?php selected( $np_cap_mode, 'custom' ); ?>><?php esc_html_e( 'My own number', 'nili-ai-shopping-assistant' ); ?></option>
						</select>
						<input type="number" min="0" max="100000" data-np="daily_cap" data-np-cap-number value="<?php echo esc_attr( 'custom' === $np_cap_mode ? (int) Settings::get( 'daily_cap' ) : (int) \Nili\Plan::daily_default() ); ?>" <?php echo 'custom' === $np_cap_mode ? '' : 'hidden'; ?> />
						<span class="np-field__hint"><?php esc_html_e( 'Automatic follows your plan, so no single day can use up more than a third of your monthly answers. With your own number, 0 means no daily limit. Either way, the assistant politely pauses once it is reached.', 'nili-ai-shopping-assistant' ); ?></span>
					</div>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Most questions from one visitor', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="number" min="0" max="500" data-np="rate_limit_messages" value="<?php echo esc_attr( Settings::get( 'rate_limit_messages' ) ); ?>" />
						<span class="np-field__hint">
							<?php
							printf(
								/* translators: %d: number of seconds. */
								esc_html__( 'Within %d seconds', 'nili-ai-shopping-assistant' ),
								(int) Settings::get( 'rate_limit_window' )
							);
							?>
						</span>
					</label>
				</div>
			</div>
		</section>
		<?php
	}

	private function status_fix( array $status, array $tabs ) {
		$button = (string) ( $status['button'] ?? '' );
		$action = (string) ( $status['action'] ?? '' );
		$tab    = sanitize_key( (string) ( $status['tab'] ?? '' ) );
		$focus  = sanitize_key( (string) ( $status['focus'] ?? '' ) );
		$href   = (string) ( $status['href'] ?? '' );
		$keep   = ! empty( $status['keep'] );

		if ( '' === $button && ! $keep ) {
			return;
		}
		?>
		<span class="np-statusline__fix">
			<?php if ( '' !== $button ) : ?>
				<?php if ( 'reconnect' === $action ) : ?>
					<button type="button" class="np-button np-button--primary" data-np-reconnect><?php echo esc_html( $button ); ?></button>
					<span class="np-status" data-np-reconnect-status></span>
				<?php elseif ( 'scan' === $action ) : ?>
					<button type="button" class="np-button np-button--primary" data-np-scan data-mode="full"><?php echo esc_html( $button ); ?></button>
					<span class="np-status" data-np-scan-status></span>
				<?php elseif ( 'visibility' === $action ) : ?>
					<button type="button" class="np-button np-button--primary" data-np-visibility-open><?php echo esc_html( $button ); ?></button>
					<span class="np-status" data-np-visibility-status></span>
				<?php elseif ( '' !== $href ) : ?>
					<a class="np-button np-button--primary" href="<?php echo esc_url( $href ); ?>"<?php echo false === strpos( $href, '/wp-admin/' ) ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $button ); ?></a>
				<?php elseif ( in_array( $tab, $tabs, true ) ) : ?>
					<button type="button" class="np-button np-button--primary" data-np-goto-tab="<?php echo esc_attr( $tab ); ?>"<?php echo '' !== $focus ? ' data-np-focus="' . esc_attr( $focus ) . '"' : ''; ?>><?php echo esc_html( $button ); ?></button>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $keep ) : ?>
				<button type="button" class="np-linkbutton" data-np-status-keep><?php esc_html_e( 'Keep it this way', 'nili-ai-shopping-assistant' ); ?></button>
				<span class="np-status" data-np-status-keep-note role="status"></span>
			<?php endif; ?>
		</span>
		<?php
	}

	private function wins_card( array $home, array $results ) {
		if ( empty( $results['has_shop'] ) ) {
			return;
		}

		$wins    = isset( $home['wins'] ) && is_array( $home['wins'] ) ? $home['wins'] : array();
		$logging = ! empty( $wins['logging'] );
		$items   = $logging ? array_filter( (array) ( $wins['items'] ?? array() ), 'is_array' ) : array();
		?>
		<div class="np-card np-wins">
			<h2><?php esc_html_e( 'Recent sales after a chat', 'nili-ai-shopping-assistant' ); ?></h2>
			<?php if ( ! $logging ) : ?>
				<p class="np-calm"><?php esc_html_e( 'Sales after a chat need the record of what shoppers asked to be switched on.', 'nili-ai-shopping-assistant' ); ?></p>
			<?php elseif ( ! $items ) : ?>
				<p class="np-calm"><?php esc_html_e( 'No sales after a chat yet. When a shopper who talked to Nili buys something, it shows here.', 'nili-ai-shopping-assistant' ); ?></p>
			<?php else : ?>
				<ul class="np-toplist np-wins__list">
					<?php foreach ( $items as $win ) : ?>
						<li>
							<span class="np-toplist__q"><?php echo esc_html( (string) ( $win['text'] ?? '' ) ); ?></span>
							<?php if ( ! empty( $win['at'] ) ) : ?>
								<span class="np-wins__when">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: how long ago, e.g. "2 hours". */
											__( '%s ago', 'nili-ai-shopping-assistant' ),
											human_time_diff( (int) $win['at'], max( (int) $win['at'], time() ) )
										)
									);
									?>
								</span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( $logging ) : ?>
				<p class="np-tip"><?php esc_html_e( 'Counted when a shopper talked to Nili in the 24 hours before buying.', 'nili-ai-shopping-assistant' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Appearance tab.
	 *
	 * @return void
	 */
	private function appearance() {
		$provider = Provider_Factory::current();
		$vision   = $provider->supports_vision();
		?>
		<section class="np-tab" data-panel="appearance">
			<div class="np-look">
			<div class="np-look__preview">
				<?php Appearance_Fields::preview(); ?>
			</div>
			<div class="np-look__choices">
			<div class="np-card np-feature-card">
				<div class="np-feature-card__text">
					<h2><?php esc_html_e( 'Photo search', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-lead"><?php esc_html_e( 'Shoppers can tap the camera in the chat and upload a photo of something they like. Nili finds the closest products in your shop.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php if ( ! $vision ) : ?>
						<span class="np-field__hint"><?php esc_html_e( 'Not available with the AI account this shop is connected to.', 'nili-ai-shopping-assistant' ); ?></span>
					<?php endif; ?>
				</div>
				<label class="np-switch">
					<input type="checkbox" data-np="vision_enabled" <?php checked( Settings::get( 'vision_enabled' ) && $vision ); ?> <?php disabled( ! $vision ); ?> />
					<span class="np-switch__track"><i></i></span>
					<span class="np-switch__label"><?php esc_html_e( 'Let shoppers search by uploading a photo', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Personality', 'nili-ai-shopping-assistant' ); ?></h2>

				<?php
				/*
				 * The name is not editable. It is the brand, and renaming belongs with
				 * white-labelling. Shown rather than hidden, so nobody hunts for a setting
				 * that is not there.
				 */
				?>
				<div class="np-grid-2">
					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Assistant name', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="text" value="<?php echo esc_attr( Settings::get( 'assistant_name' ) ); ?>" disabled />
						<span class="np-field__hint"><?php esc_html_e( 'Your shoppers talk to Nili. Renaming it will be part of a future white-label plan.', 'nili-ai-shopping-assistant' ); ?></span>
					</label>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Tone', 'nili-ai-shopping-assistant' ); ?></span>
						<select data-np="tone">
							<?php foreach ( Admin::tone_choices() as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( Settings::get( 'tone' ), $id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				</div>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'First thing it says', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" data-np="welcome_message" value="<?php echo esc_attr( Settings::get( 'welcome_message' ) ); ?>" maxlength="200" placeholder="<?php echo esc_attr( Settings::welcome_message() ); ?>" />
					<span class="np-field__hint"><?php esc_html_e( 'Write this in any language you like. Whatever language a shopper writes in, the assistant answers in that one.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Suggested questions', 'nili-ai-shopping-assistant' ); ?></span>
					<textarea data-np="suggestions" rows="4"><?php echo esc_textarea( implode( "\n", (array) Settings::get( 'suggestions' ) ) ); ?></textarea>
					<span class="np-field__hint"><?php esc_html_e( 'One per line, up to six', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'House rules (optional)', 'nili-ai-shopping-assistant' ); ?></span>
					<textarea data-np="custom_instructions" rows="4" placeholder="<?php esc_attr_e( 'e.g. Always mention that orders over $50 ship free. Never promise a delivery date.', 'nili-ai-shopping-assistant' ); ?>"><?php echo esc_textarea( Settings::get( 'custom_instructions' ) ); ?></textarea>
					<span class="np-field__hint"><?php esc_html_e( 'Extra guidance in plain English. It cannot override the rule that answers come only from your store.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
			</div>

			<?php
			// Shared with the setup wizard so a new skin appears in both. See Appearance_Fields.
			Appearance_Fields::panel_style();
			Appearance_Fields::button_style();
			?>

			<div class="np-card">
				<h2><?php esc_html_e( 'Colour and placement', 'nili-ai-shopping-assistant' ); ?></h2>

				<div class="np-grid-3">
					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Accent colour', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="color" data-np="accent_color" value="<?php echo esc_attr( Settings::get( 'accent_color' ) ); ?>" />
					</label>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Corner', 'nili-ai-shopping-assistant' ); ?></span>
						<select data-np="position">
							<option value="bottom-right" <?php selected( Settings::get( 'position' ), 'bottom-right' ); ?>><?php esc_html_e( 'Bottom right', 'nili-ai-shopping-assistant' ); ?></option>
							<option value="bottom-left" <?php selected( Settings::get( 'position' ), 'bottom-left' ); ?>><?php esc_html_e( 'Bottom left', 'nili-ai-shopping-assistant' ); ?></option>
							<option value="bottom-center" <?php selected( Settings::get( 'position' ), 'bottom-center' ); ?>><?php esc_html_e( 'Bottom centre', 'nili-ai-shopping-assistant' ); ?></option>
						</select>
					</label>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Light or dark', 'nili-ai-shopping-assistant' ); ?></span>
						<select data-np="color_scheme">
							<option value="auto" <?php selected( Settings::get( 'color_scheme' ), 'auto' ); ?>><?php esc_html_e( 'Match the visitor', 'nili-ai-shopping-assistant' ); ?></option>
							<option value="light" <?php selected( Settings::get( 'color_scheme' ), 'light' ); ?>><?php esc_html_e( 'Always light', 'nili-ai-shopping-assistant' ); ?></option>
							<option value="dark" <?php selected( Settings::get( 'color_scheme' ), 'dark' ); ?>><?php esc_html_e( 'Always dark', 'nili-ai-shopping-assistant' ); ?></option>
						</select>
					</label>
				</div>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Button text (optional)', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" data-np="launcher_label" value="<?php echo esc_attr( Settings::get( 'launcher_label' ) ); ?>" maxlength="40" placeholder="<?php esc_attr_e( 'Leave blank for just the orb', 'nili-ai-shopping-assistant' ); ?>" />
				</label>

				<label class="np-check">
					<input type="checkbox" data-np="show_badge" <?php checked( (bool) Settings::get( 'show_badge' ) ); ?> />
					<span><?php esc_html_e( 'Show a small "Powered by Nili" credit in the chat', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<p class="np-field__hint">
					<?php esc_html_e( 'Off by default. Tick this only if you would like to display the credit on your storefront; it is entirely optional and unlocks nothing.', 'nili-ai-shopping-assistant' ); ?>
				</p>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Where it appears', 'nili-ai-shopping-assistant' ); ?></h2>

				<?php
				/*
				 * There is no "only me" setting. It depended on recognising the owner on the
				 * front end, which stops being reliable behind a cache, and failed silently
				 * when it broke. A quiet page does the same job and cannot misfire.
				 */
				?>
				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Show on', 'nili-ai-shopping-assistant' ); ?></span>
					<select data-np="page_scope" data-np-scope>
						<option value="all" <?php selected( Settings::get( 'page_scope' ), 'all' ); ?>><?php esc_html_e( 'Every page', 'nili-ai-shopping-assistant' ); ?></option>
						<option value="products" <?php selected( Settings::get( 'page_scope' ), 'products' ); ?>><?php esc_html_e( 'Shop and product pages only', 'nili-ai-shopping-assistant' ); ?></option>
						<option value="selected" <?php selected( Settings::get( 'page_scope' ), 'selected' ); ?>><?php esc_html_e( 'Only the pages I choose', 'nili-ai-shopping-assistant' ); ?></option>
					</select>
				</label>

				<?php
				/*
				 * A site still set to admins-only keeps working as it did, and says so,
				 * rather than quietly becoming public because a setting was dropped.
				 */
				?>
				<?php if ( 'admins' === Settings::get( 'visibility' ) ) : ?>
					<div class="np-note np-note--warn">
						<p>
							<strong><?php esc_html_e( 'Only you can see the assistant at the moment.', 'nili-ai-shopping-assistant' ); ?></strong>
							<?php esc_html_e( 'That setting is being retired, because it relies on recognising you on your own shopfront and stops working reliably behind a cache, usually by showing you an error instead of the assistant.', 'nili-ai-shopping-assistant' ); ?>
						</p>
						<p>
							<?php esc_html_e( 'Nothing has changed yet. Testing on a single quiet page does the same job without the surprise.', 'nili-ai-shopping-assistant' ); ?>
						</p>
						<div class="np-actions">
							<button type="button" class="np-button np-button--primary" data-np-visibility-open>
								<?php esc_html_e( 'Show it to everyone', 'nili-ai-shopping-assistant' ); ?>
							</button>
							<span class="np-status" data-np-visibility-status></span>
						</div>
					</div>
				<?php endif; ?>

				<div class="np-note">
					<p>
						<strong><?php esc_html_e( 'Trying Nili for the first time?', 'nili-ai-shopping-assistant' ); ?></strong>
						<?php esc_html_e( 'The safest way to start is on a page nobody visits yet.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<p>
						<?php esc_html_e( 'Create a private page called something like "Try Nili". Private pages are visible only to you and other administrators while signed in, never to shoppers, and they stay out of your menus. Choose "Only the pages I choose" above and pick it, then ask the assistant anything you like.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<p>
						<?php esc_html_e( 'When you are happy with the answers, come back and switch to "Every page".', 'nili-ai-shopping-assistant' ); ?>
					</p>
				</div>

				<?php
				$chosen = array_map( 'absint', (array) Settings::get( 'scoped_pages' ) );
				$pages  = get_posts(
					array(
						'post_type'              => array( 'page', 'post' ),
						'post_status'            => array( 'publish', 'private' ),
						'posts_per_page'         => 200,
						'orderby'                => 'title',
						'order'                  => 'ASC',
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					)
				);
				?>
				<label class="np-field" data-np-pagepicker <?php echo 'selected' === Settings::get( 'page_scope' ) ? '' : 'hidden'; ?>>
					<span class="np-field__label"><?php esc_html_e( 'Which pages', 'nili-ai-shopping-assistant' ); ?></span>
					<select data-np="scoped_pages" multiple size="10">
						<?php foreach ( $pages as $page ) : ?>
							<option value="<?php echo esc_attr( $page->ID ); ?>" <?php echo in_array( (int) $page->ID, $chosen, true ) ? 'selected' : ''; ?>>
								<?php echo esc_html( get_the_title( $page ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<span class="np-field__hint"><?php esc_html_e( 'Hold Command or Control to pick more than one. Handy for trying the assistant on a single page first.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
			</div>
			</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Knowledge tab.
	 *
	 * @return void
	 */
	private function knowledge() {
		$counts = Vector_Store::counts_by_type();
		$report = Health_Check::latest();
		$gaps   = is_array( $report ) ? array_slice( array_filter( (array) ( $report['findings'] ?? array() ), 'is_array' ), 0, 5 ) : array();
		$rank   = array(
			'high'   => __( 'Fix first', 'nili-ai-shopping-assistant' ),
			'medium' => __( 'Worth fixing', 'nili-ai-shopping-assistant' ),
			'low'    => __( 'When you have time', 'nili-ai-shopping-assistant' ),
		);
		?>
		<section class="np-tab" data-panel="knowledge">
			<?php if ( $gaps ) : ?>
				<div class="np-card np-gaps">
					<h2><?php esc_html_e( 'What Nili could not find', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-lead"><?php esc_html_e( 'Nili only answers from what your store says. Fix these first and the answers get better.', 'nili-ai-shopping-assistant' ); ?></p>
					<ul class="np-gaps__list">
						<?php foreach ( $gaps as $gap ) : ?>
							<?php $level = isset( $rank[ $gap['severity'] ?? '' ] ) ? (string) $gap['severity'] : 'low'; ?>
							<li class="np-gaps__item">
								<span class="np-rank np-rank--<?php echo esc_attr( $level ); ?>"><?php echo esc_html( $rank[ $level ] ); ?></span>
								<span class="np-gaps__text">
									<strong><?php echo esc_html( (string) ( $gap['title'] ?? '' ) ); ?></strong>
									<em><?php echo esc_html( (string) ( $gap['action'] ?? '' ) ); ?></em>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
					<button type="button" class="np-button np-button--ghost" data-np-goto-tab="health"><?php esc_html_e( 'See the full report', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
			<?php endif; ?>
			<div class="np-card">
				<h2><?php esc_html_e( 'What your assistant has read', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'It answers only from these. Anything it has not read, it will say it does not know.', 'nili-ai-shopping-assistant' ); ?></p>

				<ul class="np-sourcelist">
					<li>
						<strong><?php esc_html_e( 'Products', 'nili-ai-shopping-assistant' ); ?></strong>
						<span><?php echo esc_html( number_format_i18n( isset( $counts['product'] ) ? $counts['product'] : 0 ) ); ?></span>
					</li>
					<li>
						<strong><?php esc_html_e( 'Pages and posts', 'nili-ai-shopping-assistant' ); ?></strong>
						<span><?php echo esc_html( number_format_i18n( isset( $counts['content'] ) ? $counts['content'] : 0 ) ); ?></span>
					</li>
					<li>
						<strong><?php esc_html_e( 'Uploaded files', 'nili-ai-shopping-assistant' ); ?></strong>
						<span><?php echo esc_html( number_format_i18n( isset( $counts['file'] ) ? $counts['file'] : 0 ) ); ?></span>
					</li>
				</ul>

				<div class="np-grid-3">
					<label class="np-check">
						<input type="checkbox" data-np="index_products" <?php checked( Settings::get( 'index_products' ) ); ?> />
						<span><?php esc_html_e( 'Read my products', 'nili-ai-shopping-assistant' ); ?></span>
					</label>
					<label class="np-check">
						<input type="checkbox" data-np="index_pages" <?php checked( Settings::get( 'index_pages' ) ); ?> />
						<span><?php esc_html_e( 'Read my pages', 'nili-ai-shopping-assistant' ); ?></span>
					</label>
					<label class="np-check">
						<input type="checkbox" data-np="index_posts" <?php checked( Settings::get( 'index_posts' ) ); ?> />
						<span><?php esc_html_e( 'Read my blog posts', 'nili-ai-shopping-assistant' ); ?></span>
					</label>
				</div>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Check for changes', 'nili-ai-shopping-assistant' ); ?></span>
					<select data-np="refresh_schedule">
						<option value="hourly" <?php selected( Settings::get( 'refresh_schedule' ), 'hourly' ); ?>><?php esc_html_e( 'Every hour', 'nili-ai-shopping-assistant' ); ?></option>
						<option value="twicedaily" <?php selected( Settings::get( 'refresh_schedule' ), 'twicedaily' ); ?>><?php esc_html_e( 'Twice a day', 'nili-ai-shopping-assistant' ); ?></option>
						<option value="daily" <?php selected( Settings::get( 'refresh_schedule' ), 'daily' ); ?>><?php esc_html_e( 'Once a day', 'nili-ai-shopping-assistant' ); ?></option>
						<option value="weekly" <?php selected( Settings::get( 'refresh_schedule' ), 'weekly' ); ?>><?php esc_html_e( 'Once a week', 'nili-ai-shopping-assistant' ); ?></option>
						<option value="off" <?php selected( Settings::get( 'refresh_schedule' ), 'off' ); ?>><?php esc_html_e( 'Never, I will do it myself', 'nili-ai-shopping-assistant' ); ?></option>
					</select>
					<span class="np-field__hint"><?php esc_html_e( 'Only new and changed items are re-read, so this stays cheap.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<div class="np-progress" data-np-progress hidden>
					<div class="np-progress__bar"><i data-np-progress-bar></i></div>
					<p class="np-progress__label" data-np-progress-label></p>
				</div>

				<div class="np-actions">
					<button type="button" class="np-button np-button--primary" data-np-scan data-mode="incremental"><?php esc_html_e( 'Check for changes now', 'nili-ai-shopping-assistant' ); ?></button>
					<button type="button" class="np-button np-button--ghost" data-np-scan data-mode="full"><?php esc_html_e( 'Read everything again', 'nili-ai-shopping-assistant' ); ?></button>
					<span class="np-status" data-np-scan-status></span>
				</div>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Your files', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php
					printf(
						/* translators: %s: list of accepted file extensions. */
						esc_html__( 'Price lists, spec sheets, FAQs, %s.', 'nili-ai-shopping-assistant' ),
						esc_html( Admin::upload_hint() )
					);
					?>
				</p>

				<input type="file" id="np-file-input-2" class="np-file-input" data-np-file />
				<label for="np-file-input-2" class="np-button np-button--ghost"><?php esc_html_e( 'Add a file', 'nili-ai-shopping-assistant' ); ?></label>

				<ul class="np-filelist" data-np-filelist>
					<?php foreach ( Source_Files::listing() as $file ) : ?>
						<li data-file-id="<?php echo esc_attr( $file['id'] ); ?>">
							<strong><?php echo esc_html( $file['name'] ); ?></strong>
							<span>
								<?php
								printf(
									/* translators: %d: number of pieces read from the file. */
									esc_html( _n( '%d piece read', '%d pieces read', (int) $file['records'], 'nili-ai-shopping-assistant' ) ),
									(int) $file['records']
								);
								?>
							</span>
							<button type="button" class="np-link-danger" data-np-delete-file="<?php echo esc_attr( $file['id'] ); ?>"><?php esc_html_e( 'Remove', 'nili-ai-shopping-assistant' ); ?></button>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>

			<?php Inbox_Panel::render_answers_card(); ?>
		</section>
		<?php
	}

	/**
	 * A card standing in for something this plan does not include.
	 *
	 * Shown rather than hidden, and shown in place, because a feature a
	 * merchant can see the shape of is the only kind that ever sells one. The
	 * caller supplies a line saying what is behind it in terms of this shop's
	 * own numbers, so it reads as a fact about their store rather than an
	 * advertisement for ours.
	 *
	 * @param string $title   Heading, the same one the real card would carry.
	 * @param string $message Why it is worth having, in this shop's terms.
	 * @param string $feature Plan constant, passed on for attribution.
	 * @return void
	 */
	/**
	 * What shoppers asked, and what the shop could not answer.
	 *
	 * Written as a worklist rather than a report, for the same reason Shop
	 * health is: a merchant who opens this wants to know what to do next, not
	 * to admire a chart. The unanswered list is the whole point, each row is a
	 * customer who wanted something and did not get it, and a page the shop
	 * could write.
	 *
	 * @return void
	 */
	private function questions() {
		$logging = Interactions::enabled();
		/*
		 * Reading these runs entirely on the merchant's own server, so it is free.
		 * The worklist shows whenever recording is on; the only switch is the
		 * merchant's own choice to keep a record at all, under Privacy.
		 */
		$detail  = $logging;
		$summary = $logging ? Interactions::summary( 30 ) : array();
		$gaps    = $detail ? Interactions::unanswered( 40 ) : array();
		$top     = $detail ? Interactions::top_questions( 12, 30 ) : array();
		$recent  = $detail ? Interactions::recent( 20 ) : array();
		$history = $logging ? Interactions::daily( 14 ) : Rate_Limiter::history( 14 );
		$history = array_sum( array_map( 'intval', array_column( $history, 'messages' ) ) ) > 0 ? $history : array();
		?>
		<section class="np-tab" data-panel="questions">
			<?php if ( ! $logging ) : ?>
				<div class="np-card">
					<h2><?php esc_html_e( 'Questions', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-lead">
						<?php esc_html_e( 'Keeping a record of what shoppers asked is switched off, so there is nothing to show here. Turn it on under Settings, then Privacy, and this fills up on its own.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<div class="np-actions">
						<button type="button" class="np-button np-button--ghost" data-np-goto-tab="privacy" data-np-focus="feedback_retention_days"><?php esc_html_e( 'Open Privacy', 'nili-ai-shopping-assistant' ); ?></button>
					</div>
				</div>

				<?php if ( $history ) : ?>
					<div class="np-card">
						<h2><?php esc_html_e( 'Questions over the last two weeks', 'nili-ai-shopping-assistant' ); ?></h2>
						<?php echo self::bar_chart( $history ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
				<?php endif; ?>
			<?php else : ?>
				<div class="np-card">
					<h2><?php esc_html_e( 'The last 30 days', 'nili-ai-shopping-assistant' ); ?></h2>

					<div class="np-stats np-stats--small">
						<div class="np-stat">
							<strong><?php echo esc_html( number_format_i18n( $summary['turns'] ) ); ?></strong>
							<span><?php esc_html_e( 'Questions asked', 'nili-ai-shopping-assistant' ); ?></span>
						</div>
						<div class="np-stat">
							<strong><?php echo esc_html( number_format_i18n( $summary['conversations'] ) ); ?></strong>
							<span><?php esc_html_e( 'Conversations', 'nili-ai-shopping-assistant' ); ?></span>
						</div>
						<div class="np-stat">
							<strong><?php echo esc_html( number_format_i18n( $summary['unanswered'] ) ); ?></strong>
							<span><?php esc_html_e( 'Could not answer', 'nili-ai-shopping-assistant' ); ?></span>
						</div>
						<?php if ( ! empty( $summary['orders'] ) ) : ?>
							<div class="np-stat">
								<strong><?php echo wp_kses_post( function_exists( 'wc_price' ) ? wc_price( $summary['revenue'] ) : number_format_i18n( $summary['revenue'], 2 ) ); ?></strong>
								<span><?php esc_html_e( 'Orders after a chat', 'nili-ai-shopping-assistant' ); ?></span>
							</div>
						<?php endif; ?>
					</div>
				</div>

				<?php if ( $history ) : ?>
					<div class="np-card">
						<h2><?php esc_html_e( 'Questions over the last two weeks', 'nili-ai-shopping-assistant' ); ?></h2>
						<?php echo self::bar_chart( $history ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</div>
				<?php endif; ?>

				<div class="np-card">
					<h2><?php esc_html_e( 'Latest questions', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-lead">
						<?php esc_html_e( 'The newest questions asked in the chat, including any you asked yourself.', 'nili-ai-shopping-assistant' ); ?>
					</p>

					<?php if ( ! $recent ) : ?>
						<p class="np-field__hint"><?php esc_html_e( 'Nothing yet. Questions appear here as soon as Nili answers them.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<ul class="np-toplist" data-np-recent>
							<?php foreach ( $recent as $row ) : ?>
								<li>
									<span class="np-toplist__q"><?php echo esc_html( \Nili\Privacy_Tools::mask_details( $row['question'] ) ); ?></span>
									<span class="np-toplist__n">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: how long ago, e.g. "2 hours". */
												__( '%s ago', 'nili-ai-shopping-assistant' ),
												human_time_diff( strtotime( $row['created_at'] . ' UTC' ) )
											)
										);
										?>
										<?php if ( '0' === (string) $row['grounded'] ) : ?>
											<em><?php esc_html_e( 'Could not answer', 'nili-ai-shopping-assistant' ); ?></em>
										<?php endif; ?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>

				<?php // The worklist. Free, and shown whenever recording is on. ?>
				<div class="np-card">
					<h2><?php esc_html_e( 'Questions you could not answer', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-lead">
						<?php esc_html_e( 'Nothing in your shop matched these. Each one is either something to stock, something to explain on a page, or a question worth answering yourself.', 'nili-ai-shopping-assistant' ); ?>
					</p>

					<?php if ( ! $gaps ) : ?>
						<p class="np-field__hint"><?php esc_html_e( 'Nothing here. Every question so far found something to answer from.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<ul class="np-worklist">
							<?php foreach ( $gaps as $gap ) : ?>
								<li class="np-worklist__item <?php echo (int) $gap['handled'] ? 'is-done' : ''; ?>">
									<label>
										<input type="checkbox" data-np-handled="<?php echo esc_attr( $gap['id'] ); ?>" <?php checked( (int) $gap['handled'] ); ?> />
										<span class="np-worklist__q"><?php echo esc_html( \Nili\Privacy_Tools::mask_details( $gap['question'] ) ); ?></span>
									</label>
									<span class="np-worklist__meta">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: how long ago, e.g. "2 hours". */
												__( '%s ago', 'nili-ai-shopping-assistant' ),
												human_time_diff( strtotime( $gap['created_at'] . ' UTC' ) )
											)
										);
										?>
										<?php if ( Interactions::own_url( (string) $gap['page_url'] ) ) : ?>
											&middot; <a href="<?php echo esc_url( $gap['page_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'the page they were on', 'nili-ai-shopping-assistant' ); ?></a>
										<?php endif; ?>
									</span>
									<?php Inbox_Panel::render_answer_controls( $gap ); ?>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>

				<div class="np-card">
					<h2><?php esc_html_e( 'Asked most often', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-lead">
						<?php esc_html_e( 'Real questions in your customers own words. Better than any keyword tool, because these people were already in your shop.', 'nili-ai-shopping-assistant' ); ?>
					</p>

					<?php if ( ! $top ) : ?>
						<p class="np-field__hint"><?php esc_html_e( 'Nothing yet. This fills up as people use the assistant.', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<ul class="np-toplist">
							<?php foreach ( $top as $row ) : ?>
								<li>
									<span class="np-toplist__q"><?php echo esc_html( \Nili\Privacy_Tools::mask_details( $row['q'] ) ); ?></span>
									<span class="np-toplist__n">
										<?php echo esc_html( number_format_i18n( $row['hits'] ) ); ?>&times;
										<?php if ( (int) $row['misses'] ) : ?>
											<em><?php echo esc_html( sprintf( /* translators: %s: a count. */ __( '%s unanswered', 'nili-ai-shopping-assistant' ), number_format_i18n( $row['misses'] ) ) ); ?></em>
										<?php endif; ?>
									</span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</div>
			<?php endif; /* $logging */ ?>
		</section>
		<?php
	}

	private function feedback() {
		$totals = Feedback_Log::totals();
		$rows   = Feedback_Log::recent( 50 );
		?>
		<section class="np-tab" data-panel="feedback">
			<div class="np-card">
				<h2><?php esc_html_e( 'Shopper feedback', 'nili-ai-shopping-assistant' ); ?></h2>

				<div class="np-stats np-stats--small">
					<div class="np-stat">
						<strong><?php echo esc_html( number_format_i18n( $totals['up'] ) ); ?></strong>
						<span><?php esc_html_e( 'Helpful', 'nili-ai-shopping-assistant' ); ?></span>
					</div>
					<div class="np-stat">
						<strong><?php echo esc_html( number_format_i18n( $totals['down'] ) ); ?></strong>
						<span><?php esc_html_e( 'Not helpful', 'nili-ai-shopping-assistant' ); ?></span>
					</div>
				</div>

				<?php
				$unhappy = array_values(
					array_filter(
						$rows,
						static function ( $row ) {
							return (int) $row['rating'] < 0;
						}
					)
				);
				?>

				<?php if ( $unhappy ) : ?>
					<div class="np-opportunities">
						<h3>
							<span class="np-opportunities__icon"><?php echo self::icon( 'spark' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
							<?php esc_html_e( 'Turn these into content', 'nili-ai-shopping-assistant' ); ?>
						</h3>
						<p class="np-lead">
							<?php esc_html_e( 'These are real questions your customers asked in their own words. Better than any keyword tool, because these people were ready to buy. Every one is a page you could publish.', 'nili-ai-shopping-assistant' ); ?>
						</p>

						<?php foreach ( array_slice( $unhappy, 0, 6 ) as $row ) : ?>
							<div class="np-opportunity">
								<p class="np-opportunity__q"><?php echo esc_html( \Nili\Privacy_Tools::mask_details( $row['question'] ) ); ?></p>
								<div class="np-opportunity__acts">
									<?php echo self::action_link( 'pen', __( 'Write a page answering it', 'nili-ai-shopping-assistant' ), admin_url( 'post-new.php?post_type=page&post_title=' . rawurlencode( \Nili\Privacy_Tools::mask_details( $row['question'] ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<?php echo self::action_link( 'tag', __( 'Add it to a product description', 'nili-ai-shopping-assistant' ), admin_url( 'edit.php?post_type=product' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<?php echo self::action_link( 'search', __( 'See what it matched', 'nili-ai-shopping-assistant' ), '#', 'data-np-preview-jump="' . esc_attr( \Nili\Privacy_Tools::mask_details( $row['question'] ) ) . '"' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								</div>
							</div>
						<?php endforeach; ?>

						<p class="np-opportunity__tip">
							<?php esc_html_e( 'Publishing these as a FAQ page also earns search traffic: they are the exact phrases people type into Google.', 'nili-ai-shopping-assistant' ); ?>
						</p>
					</div>
				<?php endif; ?>

				<?php if ( ! $rows ) : ?>
					<p class="np-empty"><?php esc_html_e( 'No feedback yet. Ratings appear here as shoppers use the chat.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<table class="np-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'When', 'nili-ai-shopping-assistant' ); ?></th>
								<th><?php esc_html_e( 'Rating', 'nili-ai-shopping-assistant' ); ?></th>
								<th><?php esc_html_e( 'They asked', 'nili-ai-shopping-assistant' ); ?></th>
								<th><?php esc_html_e( 'It answered', 'nili-ai-shopping-assistant' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $rows as $row ) : ?>
								<tr>
									<td><?php echo esc_html( mysql2date( get_option( 'date_format' ) . ' H:i', $row['created_at'] ) ); ?></td>
									<td><span class="np-seo-state np-seo-state--<?php echo (int) $row['rating'] > 0 ? 'good' : 'fault'; ?>"><?php echo (int) $row['rating'] > 0 ? esc_html__( 'Helpful', 'nili-ai-shopping-assistant' ) : esc_html__( 'Not helpful', 'nili-ai-shopping-assistant' ); ?></span></td>
									<td><?php echo esc_html( \Nili\Privacy_Tools::mask_details( $row['question'] ) ); ?></td>
									<td class="np-table__answer"><?php echo esc_html( wp_trim_words( $row['answer'], 40 ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	private function abilities() {
		$has_shop = class_exists( 'WooCommerce' );
		$switches = array(
			array(
				'key'   => 'ability_basket',
				'label' => __( 'Add products to the basket', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'A shopper can ask Nili to put a product in their basket.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_orders_customers',
				'label' => __( 'Check orders for signed-in customers', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Status, date, items, total and tracking, for their own orders only.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_orders_guests',
				'label' => __( 'Check orders for guests', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'After the shopper gives the order number and the email on the order.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_purchase_help',
				'label' => __( 'Answer questions about a purchase', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'For example whether an order can still be returned, from your own policy pages.', 'nili-ai-shopping-assistant' ),
				'shop'  => false,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_suggest',
				'label' => __( 'Suggest products that go well together', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Only from the upsells and cross-sells you set on each product.', 'nili-ai-shopping-assistant' ),
				'shop'  => false,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_suggest_category',
				'label' => __( 'Also suggest from the same category', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'When a product has no lists set.', 'nili-ai-shopping-assistant' ),
				'shop'  => false,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_compare',
				'label' => __( 'Compare products side by side', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Two or three products, with what actually differs between them.', 'nili-ai-shopping-assistant' ),
				'shop'  => false,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_guided_finder',
				'label' => __( 'Help shoppers choose', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Nili asks two or three short questions, then recommends products that fit.', 'nili-ai-shopping-assistant' ),
				'shop'  => false,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_back_in_stock',
				'label' => __( 'Tell shoppers when something is back in stock', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Nili takes their email with their permission. You approve each message before it is sent.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_returns',
				'label' => __( 'Take return and exchange requests', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Nili collects the details and passes the request to you. You decide.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_search_rescue',
				'label' => __( 'Help your search box', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'When your shop search finds nothing, or a shopper types a whole sentence, Nili shows the products that match what they meant. While you ask shoppers for permission before chatting, it matches with your store\'s own words only and sends nothing to Nili.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
			array(
				'key'   => 'ability_ai_readable',
				'label' => __( 'Help AI assistants recommend your products', 'nili-ai-shopping-assistant' ),
				'note'  => __( 'Adds the brand, barcode, sizes, colours and your answered questions to the product details that Google, ChatGPT and other assistants read. Shoppers see no change.', 'nili-ai-shopping-assistant' ),
				'shop'  => true,
				'soon'  => false,
			),
		);
		$kinds    = array(
			'basket_add'  => __( 'Added to a basket', 'nili-ai-shopping-assistant' ),
			'order_check' => __( 'Checked an order', 'nili-ai-shopping-assistant' ),
			'suggestion'  => __( 'Suggested a product', 'nili-ai-shopping-assistant' ),
			'handoff'     => __( 'Passed a question to you', 'nili-ai-shopping-assistant' ),
			'compare'        => __( 'Compared products', 'nili-ai-shopping-assistant' ),
			'stock_alert'    => __( 'Took a back in stock request', 'nili-ai-shopping-assistant' ),
			'return_request' => __( 'Passed a return request to you', 'nili-ai-shopping-assistant' ),
			'order_change'   => __( 'Passed a request to cancel or change an order to you', 'nili-ai-shopping-assistant' ),
			'draft'          => __( 'Drafted something for you to approve', 'nili-ai-shopping-assistant' ),
			'not_offered'    => __( 'Was asked for an option you do not sell', 'nili-ai-shopping-assistant' ),
			'sold_out'       => __( 'Was asked for a choice that is sold out', 'nili-ai-shopping-assistant' ),
			'search_help'    => __( 'Helped a search in your shop', 'nili-ai-shopping-assistant' ),
		);
		$rows     = array();
		$used     = class_exists( '\\Nili\\Activity' ) ? (array) \Nili\Activity::counts( 7 ) : array();
		$uses     = array(
			'ability_basket'           => 'basket_add',
			'ability_orders_customers' => 'order_check',
			'ability_orders_guests'    => 'order_check',
			'ability_suggest'          => 'suggestion',
			'ability_compare'          => 'compare',
			'ability_back_in_stock'    => 'stock_alert',
			'ability_returns'          => 'return_request',
			'ability_search_rescue'    => 'search_help',
		);

		if ( class_exists( '\\Nili\\Activity' ) ) {
			foreach ( (array) \Nili\Activity::recent( 50 ) as $row ) {
				if ( is_array( $row ) && isset( $row['kind'], $kinds[ $row['kind'] ] ) ) {
					$rows[] = $row;
				}
			}
		}
		?>
		<section class="np-tab" data-panel="abilities">
			<div class="np-card">
				<h2><?php esc_html_e( 'Abilities', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Nili only does what you switch on here. Everything starts off.', 'nili-ai-shopping-assistant' ); ?></p>

				<ul class="np-abilities">
					<?php if ( ! $has_shop ) : ?>
						<li class="np-ability np-ability--note"><?php esc_html_e( 'These need WooCommerce.', 'nili-ai-shopping-assistant' ); ?></li>
					<?php endif; ?>
					<?php foreach ( $switches as $switch ) : ?>
						<?php
						if ( $switch['shop'] && ! $has_shop ) {
							continue;
						}

						$note_id = 'np-' . str_replace( '_', '-', $switch['key'] ) . '-note';
						?>
						<li class="np-ability<?php echo $switch['soon'] ? ' is-soon' : ''; ?>">
							<label class="np-switch">
								<input type="checkbox" data-np="<?php echo esc_attr( $switch['key'] ); ?>" data-np-autosave aria-describedby="<?php echo esc_attr( $note_id ); ?>" <?php checked( (bool) Settings::get( $switch['key'] ) ); ?> <?php disabled( $switch['soon'] ); ?> />
								<span class="np-switch__track"><i></i></span>
								<span class="np-ability__text">
									<strong><?php echo esc_html( $switch['label'] ); ?></strong>
									<?php if ( $switch['soon'] ) : ?>
										<span class="np-tag"><?php esc_html_e( 'Coming soon', 'nili-ai-shopping-assistant' ); ?></span>
									<?php endif; ?>
									<em id="<?php echo esc_attr( $note_id ); ?>"><?php echo esc_html( $switch['note'] ); ?></em>
								</span>
							</label>
							<?php if ( isset( $uses[ $switch['key'] ] ) && Settings::get( $switch['key'] ) ) : ?>
								<?php $times = (int) ( $used[ $uses[ $switch['key'] ] ] ?? 0 ); ?>
								<span class="np-ability__used">
									<?php
									echo esc_html(
										$times > 0
											/* translators: %s: number of times. */
											? sprintf( _n( 'Used %s time this week', 'Used %s times this week', $times, 'nili-ai-shopping-assistant' ), number_format_i18n( $times ) )
											: __( 'Not used this week', 'nili-ai-shopping-assistant' )
									);
									?>
								</span>
							<?php endif; ?>
							<span class="np-status" data-np-autosave-status role="status"></span>
						</li>
					<?php endforeach; ?>
				</ul>

				<?php if ( class_exists( '\\Nili\\Suggestions' ) && \Nili\Suggestions::any_hidden() ) : ?>
					<p class="np-calm np-suggest-again">
						<?php esc_html_e( 'You asked Nili not to suggest some of these.', 'nili-ai-shopping-assistant' ); ?>
						<button type="button" class="np-linkbutton" data-np-suggest-show><?php esc_html_e( 'Show those suggestions again', 'nili-ai-shopping-assistant' ); ?></button>
						<span class="np-status" data-np-suggest-show-status role="status"></span>
					</p>
				<?php endif; ?>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'What Nili did', 'nili-ai-shopping-assistant' ); ?></h2>

				<?php if ( ! $rows ) : ?>
					<p class="np-calm"><?php esc_html_e( 'Nothing yet. Once Nili does something for a shopper it appears here.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<ul class="np-activity">
						<?php foreach ( $rows as $row ) : ?>
							<li>
								<span class="np-activity__when">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: how long ago, e.g. "2 hours". */
											__( '%s ago', 'nili-ai-shopping-assistant' ),
											human_time_diff( isset( $row['at'] ) ? (int) $row['at'] : time() )
										)
									);
									?>
								</span>
								<span class="np-activity__what"><?php echo esc_html( $kinds[ $row['kind'] ] ); ?></span>
								<?php if ( isset( $row['label'] ) && '' !== (string) $row['label'] ) : ?>
									<span class="np-activity__label"><?php echo esc_html( $row['label'] ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<p class="np-tip"><?php esc_html_e( 'Nili never changes or cancels an order. Those requests are passed to you.', 'nili-ai-shopping-assistant' ); ?></p>
			</div>
		</section>
		<?php
	}

	/**
	 * Advanced tab.
	 *
	 * @return void
	 */
	private function advanced() {
		$provider = Provider_Factory::current();
		$errors   = Logger::recent();
		?>
		<section class="np-tab" data-panel="advanced">
			<div class="np-card">
				<h2><?php esc_html_e( 'Privacy', 'nili-ai-shopping-assistant' ); ?></h2>

				<label class="np-check">
					<input type="checkbox" data-np="consent_required" <?php checked( Settings::get( 'consent_required' ) ); ?> />
					<span><?php esc_html_e( 'Ask visitors to agree before their first message', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'When this is on, shoppers see a short "Start chatting" step with your privacy link before their first question. It is on by default because each message is sent to the AI service to be answered. Switch it off only if your privacy policy already explains the chat.', 'nili-ai-shopping-assistant' ); ?></span>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Privacy policy link', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="url" data-np="privacy_url" value="<?php echo esc_attr( Settings::get( 'privacy_url' ) ); ?>" placeholder="<?php echo esc_attr( get_privacy_policy_url() ); ?>" />
				</label>

			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Alerts', 'nili-ai-shopping-assistant' ); ?></h2>

				<label class="np-check">
					<input type="checkbox" data-np="alerts_enabled" <?php checked( Settings::get( 'alerts_enabled' ) ); ?> />
					<span><?php esc_html_e( 'Tell me when something unusual happens', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'For example, many shoppers asking something Nili cannot answer, discount codes that do not work, or a quiet day on a busy store. You see a note here and get at most one email a day.', 'nili-ai-shopping-assistant' ); ?></span>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'When it cannot answer', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php esc_html_e( 'Sometimes nothing in your shop matches what someone asked. Rather than leave them with a dead end, the assistant can offer to pass the question to you.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<label class="np-check">
					<input type="checkbox" data-np="handoff_enabled" <?php checked( Settings::get( 'handoff_enabled' ) ); ?> />
					<span><?php esc_html_e( 'Offer to pass unanswered questions to a person', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Send them to', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="email" data-np="handoff_email" value="<?php echo esc_attr( Settings::get( 'handoff_email' ) ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
					<span class="np-field__hint">
						<?php esc_html_e( 'Leave this empty and they go to your site’s admin address. The address is never shown to shoppers. The message is sent from your own site.', 'nili-ai-shopping-assistant' ); ?>
					</span>
				</label>
			</div>

			<?php
			/*
			 * No service or model chooser here: which model answers is ours to choose and
			 * change without shipping an update. A store with its own AI contract sets
			 * NILI_PROVIDER and NILI_API_KEY in wp-config.php. See Settings::get().
			 */
			?>
			<div class="np-card">
				<h2><?php esc_html_e( 'Answering', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php
					printf(
						/* translators: %s: provider name. */
						esc_html__( 'Powered by %s. There is nothing to configure. We keep it on a current model for you.', 'nili-ai-shopping-assistant' ),
						esc_html( $provider->label() )
					);
					?>
				</p>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'How much it reads before answering', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="number" min="1" max="20" data-np="max_context_chunks" value="<?php echo esc_attr( Settings::get( 'max_context_chunks' ) ); ?>" />
					<span class="np-field__hint"><?php esc_html_e( 'Higher is more thorough but uses more of your monthly allowance per answer.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Diagnostics', 'nili-ai-shopping-assistant' ); ?></h2>

				<?php if ( ! $errors ) : ?>
					<p class="np-empty"><?php esc_html_e( 'No recent problems', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<ul class="np-errors">
						<?php foreach ( $errors as $error ) : ?>
							<li>
								<time><?php echo esc_html( mysql2date( 'M j, H:i', gmdate( 'Y-m-d H:i:s', (int) $error['time'] ) ) ); ?></time>
								<?php echo esc_html( $error['message'] ); ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<div class="np-actions">
					<button type="button" class="np-button np-button--danger" data-np-reset><?php esc_html_e( 'Make it forget everything', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Help tab.
	 *
	 * A store owner whose assistant has stopped working is one click from
	 * switching the plugin off. Making them leave the screen to find us, work
	 * out which product this is, dig up their versions, describe the problem
	 * twice, is how a fixable bug turns into an uninstall we never hear about.
	 * So the form is here, and it already knows what we would have asked.
	 *
	 * @return void
	 */
	private function support() {
		$user = wp_get_current_user();
		$diag = Support::diagnostics();
		?>
		<section class="np-tab" data-panel="support">
			<div class="np-card">
				<h2><?php esc_html_e( 'Get help from us', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php esc_html_e( 'Tell us what is happening and we will pick it up. Anything marked as breaking your shop goes to the front of the queue.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<div class="np-grid-2">
					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'How urgent is it?', 'nili-ai-shopping-assistant' ); ?></span>
						<select data-np-support="urgency">
							<?php foreach ( Support::urgencies() as $id => $label ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Where should we reply?', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="email" data-np-support="email" value="<?php echo esc_attr( $user ? $user->user_email : '' ); ?>" />
					</label>
				</div>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Subject', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" data-np-support="subject" maxlength="200" placeholder="<?php esc_attr_e( 'A few words about it', 'nili-ai-shopping-assistant' ); ?>" />
				</label>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'What is happening?', 'nili-ai-shopping-assistant' ); ?></span>
					<textarea data-np-support="message" rows="6" placeholder="<?php esc_attr_e( 'What you did, what you expected, and what happened instead.', 'nili-ai-shopping-assistant' ); ?>"></textarea>
				</label>

				<?php
				/*
				 * Attached by default because it is nearly always the whole answer, and shown
				 * in full rather than described.
				 */
				?>
				<label class="np-check">
					<input type="checkbox" data-np-support="diagnostics" checked />
					<span><?php esc_html_e( 'Include details about this installation (recommended, it usually saves a round of questions)', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<details class="np-note">
					<summary><?php esc_html_e( 'Exactly what that sends', 'nili-ai-shopping-assistant' ); ?></summary>
					<ul class="np-diag">
						<li><span><?php esc_html_e( 'Nili version', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( $diag['plugin'] ); ?></code></li>
						<li><span><?php esc_html_e( 'WordPress', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( $diag['wordpress'] ); ?></code></li>
						<li><span><?php esc_html_e( 'PHP', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( $diag['php'] ); ?></code></li>
						<li><span><?php esc_html_e( 'WooCommerce', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( $diag['woocommerce'] ? $diag['woocommerce'] : __( 'not active', 'nili-ai-shopping-assistant' ) ); ?></code></li>
						<li><span><?php esc_html_e( 'Theme', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( $diag['theme'] ); ?></code></li>
						<li><span><?php esc_html_e( 'Things it knows', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( number_format_i18n( $diag['known'] ) ); ?></code></li>
						<li><span><?php esc_html_e( 'Recent problems', 'nili-ai-shopping-assistant' ); ?></span><code><?php echo esc_html( number_format_i18n( count( $diag['recent'] ) ) ); ?></code></li>
					</ul>
					<p>
						<?php esc_html_e( 'Nothing about your shoppers, your orders or your conversations is included, and never your API key.', 'nili-ai-shopping-assistant' ); ?>
					</p>
				</details>

				<div class="np-actions">
					<button type="button" class="np-button np-button--primary" data-np-support-send>
						<?php esc_html_e( 'Send to Nili', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-status" data-np-support-status></span>
				</div>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Before you write', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Two things fix most problems on the spot.', 'nili-ai-shopping-assistant' ); ?></p>
				<ul class="np-tips">
					<li>
						<strong><?php esc_html_e( 'The assistant does not know about something new.', 'nili-ai-shopping-assistant' ); ?></strong>
						<?php esc_html_e( 'It answers only from what it has read. Open "Knowledge base" and read your shop again.', 'nili-ai-shopping-assistant' ); ?>
					</li>
					<li>
						<strong><?php esc_html_e( 'You changed something and cannot see it on your site.', 'nili-ai-shopping-assistant' ); ?></strong>
						<?php esc_html_e( 'If you use a caching plugin or Cloudflare, clear the cache once and reload the page.', 'nili-ai-shopping-assistant' ); ?>
					</li>
				</ul>
			</div>
		</section>
		<?php
	}

	/**
	 * Privacy tab.
	 *
	 * A shop that needs a cookie notice should not have to install a second
	 * plugin to get one, and if it does, its visitors are asked the same
	 * question twice by two different designs. The notice lives here so a shop
	 * has one voice about what it collects.
	 *
	 * @return void
	 */
	private function privacy() {
		$categories = (array) Settings::get( 'cookie_categories' );
		$keep_days  = max( 0, (int) Settings::get( 'feedback_retention_days' ) );
		$keep_list  = array(
			0   => __( 'Off, keep nothing', 'nili-ai-shopping-assistant' ),
			30  => __( 'For 30 days', 'nili-ai-shopping-assistant' ),
			90  => __( 'For 90 days (default)', 'nili-ai-shopping-assistant' ),
			365 => __( 'For 1 year', 'nili-ai-shopping-assistant' ),
		);

		if ( ! isset( $keep_list[ $keep_days ] ) ) {
			$keep_list[ $keep_days ] = sprintf(
				/* translators: %s: number of days. */
				_n( 'For %s day', 'For %s days', $keep_days, 'nili-ai-shopping-assistant' ),
				number_format_i18n( $keep_days )
			);
			ksort( $keep_list );
		}
		?>
		<section class="np-tab" data-panel="privacy">
			<div class="np-card">
				<h2><?php esc_html_e( 'What shoppers ask', 'nili-ai-shopping-assistant' ); ?></h2>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Keep a record of what shoppers asked', 'nili-ai-shopping-assistant' ); ?></span>
					<select data-np="feedback_retention_days">
						<?php foreach ( $keep_list as $days => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( $keep_days, $days ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<span class="np-field__hint"><?php esc_html_e( 'The record stays on your own site. It fills the Questions tab, the suggestions on Home and the sales after a chat. Off keeps nothing new, and anything already kept is removed within a day.', 'nili-ai-shopping-assistant' ); ?></span>
					<span class="np-field__hint"><?php esc_html_e( 'This is separate from chat memory. During a chat, Nili remembers the last few messages for 30 minutes so it can follow the conversation.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Cookie notice', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php esc_html_e( 'Ask visitors what they are happy for your shop to store, and remember their answer. You do not need a separate cookie plugin for this.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_banner" <?php checked( Settings::get( 'cookie_banner' ) ); ?> />
					<span><?php esc_html_e( 'Show a cookie notice on my shop', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<div class="np-note">
					<p>
						<strong><?php esc_html_e( 'What this does:', 'nili-ai-shopping-assistant' ); ?></strong>
						<?php esc_html_e( 'it asks the question, records the answer, and remembers it for as long as you choose below. To stop other companies\' trackers running until a visitor agrees, use "Hold trackers until people agree" further down this page.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<details>
						<summary><?php esc_html_e( 'For your developer', 'nili-ai-shopping-assistant' ); ?></summary>
						<p><?php esc_html_e( 'To make a script wait for an answer, listen for this event. It fires on every page, and again the moment someone changes their mind:', 'nili-ai-shopping-assistant' ); ?></p>
						<code>window.addEventListener( 'nili_consent', function ( e ) { /* e.detail */ } );</code>
						<p><?php esc_html_e( 'To check an answer in JavaScript:', 'nili-ai-shopping-assistant' ); ?></p>
						<code>niliConsentApi.allows( 'analytics' )</code>
						<p><?php esc_html_e( 'Only on pages that are never cached, a template can also check the answer. On a cached page the first visitor\'s answer would be served to everyone, and it cannot see who was placed outside Europe.', 'nili-ai-shopping-assistant' ); ?></p>
						<code>Nili\Frontend\Consent::allows( 'analytics' )</code>
					</details>
				</div>
			</div>

			<?php
			// The same frame the Appearance tab uses, showing the notice on the
			// real shop. A shape chosen from four small rectangles is a guess
			// until it is seen over the actual page it will cover.
			Appearance_Fields::preview(
				__( 'Your own shop, with the notice showing. Nothing you do here is recorded. It is only so you can see it.', 'nili-ai-shopping-assistant' ),
				true
			);
			?>

			<div class="np-card">
				<h2><?php esc_html_e( 'How it looks', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'The shape of the notice. All of them open the same preferences panel.', 'nili-ai-shopping-assistant' ); ?></p>

				<div class="np-picker" data-np-picker="cookie_style">
					<?php foreach ( \Nili\Frontend\Consent::styles() as $id => $style ) : ?>
						<button type="button" class="np-swatch np-swatch--cookie <?php echo Settings::get( 'cookie_style' ) === $id ? 'is-active' : ''; ?>" data-value="<?php echo esc_attr( $id ); ?>">
							<?php // A miniature of the real thing, in the same shape it will take on the page. ?>
							<span class="np-cookie-preview np-cookie-preview--<?php echo esc_attr( $id ); ?>" aria-hidden="true">
								<span class="np-cookie-preview__box">
									<span class="np-cookie-preview__text"></span>
									<span class="np-cookie-preview__btn"></span>
								</span>
							</span>
							<strong><?php echo esc_html( $style['label'] ); ?></strong>
							<em><?php echo esc_html( $style['note'] ); ?></em>
						</button>
					<?php endforeach; ?>
				</div>
				<input type="hidden" data-np="cookie_style" value="<?php echo esc_attr( Settings::get( 'cookie_style' ) ); ?>" />
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Colour', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'How the notice is coloured, whichever shape you chose above.', 'nili-ai-shopping-assistant' ); ?></p>

				<div class="np-picker" data-np-picker="cookie_theme">
					<?php foreach ( \Nili\Frontend\Consent::themes() as $id => $theme ) : ?>
						<button type="button" class="np-swatch np-swatch--cookie <?php echo Settings::get( 'cookie_theme' ) === $id ? 'is-active' : ''; ?>" data-value="<?php echo esc_attr( $id ); ?>">
							<?php // A miniature of the real notice, wearing this theme. ?>
							<span class="np-cookie-preview np-cookie-preview--bar np-cookie-theme--<?php echo esc_attr( $id ); ?>" aria-hidden="true">
								<span class="np-cookie-preview__box">
									<span class="np-cookie-preview__text"></span>
									<span class="np-cookie-preview__btn"></span>
								</span>
							</span>
							<strong><?php echo esc_html( $theme['label'] ); ?></strong>
							<em><?php echo esc_html( $theme['note'] ); ?></em>
						</button>
					<?php endforeach; ?>
				</div>
				<input type="hidden" data-np="cookie_theme" value="<?php echo esc_attr( Settings::get( 'cookie_theme' ) ); ?>" />
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Hold trackers until people agree', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php esc_html_e( 'This is the part that does something. Without it a notice asks permission after the tracking has already happened.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_blocking" <?php checked( Settings::get( 'cookie_blocking' ) ); ?> />
					<span><?php esc_html_e( 'Stop known trackers and embeds loading until the visitor agrees', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_consent_mode" <?php checked( Settings::get( 'cookie_consent_mode' ) ); ?> />
					<span><?php esc_html_e( 'Tell Google tags what each visitor chose (Google Consent Mode v2)', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'Google Analytics and Google Ads then wait for consent before storing anything, even when they are not held back. Microsoft Advertising and Microsoft Clarity are told the same answer. If the WP Consent API plugin is installed, Nili also shares each answer with it, so other plugins that support it follow the same choice.', 'nili-ai-shopping-assistant' ); ?></span>
				<span class="np-field__hint"><?php esc_html_e( 'When trackers are held, Google tags are held too until a visitor agrees, so Google receives nothing about people who have not said yes and its reports will not estimate those visits.', 'nili-ai-shopping-assistant' ); ?></span>

				<?php
				/*
				 * Scan before switching it on. Naming the services a shop actually runs is the
				 * difference between turning this on confidently and not turning it on.
				 */
				?>
				<div class="np-actions">
					<button type="button" class="np-button np-button--ghost" data-np-consent-scan>
						<?php esc_html_e( 'Check what my site loads', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-status" data-np-consent-scan-status></span>
				</div>

				<div data-np-consent-found hidden>
					<ul class="np-changed" data-np-consent-found-list></ul>
				</div>

				<?php
				$unoffered = \Nili\Frontend\Consent::unoffered_services();
				?>
				<div class="np-note" data-np-consent-unoffered <?php echo $unoffered ? '' : 'hidden'; ?>>
					<p>
						<strong><?php esc_html_e( 'Some services can never start:', 'nili-ai-shopping-assistant' ); ?></strong>
						<span data-np-consent-unoffered-list><?php echo esc_html( implode( ', ', $unoffered ) ); ?></span>.
						<?php esc_html_e( 'Your shop has these, but "What to ask about" below no longer asks about their kind, so nobody can agree to them. Tick that kind again if you want them to run.', 'nili-ai-shopping-assistant' ); ?>
					</p>
				</div>

				<?php if ( ! \Nili\Frontend\Consent_Scanner::latest() ) : ?>
					<div class="np-note">
						<p><?php esc_html_e( 'Nili has not checked your site yet. The notice only names services a check has found, so press the button above once, and again whenever you add a tracker, a video or a map.', 'nili-ai-shopping-assistant' ); ?></p>
					</div>
				<?php endif; ?>

				<div class="np-note">
					<p>
						<?php esc_html_e( 'Only services Nili recognises are held back, and anything it does not recognise is left completely alone. That is the safer way round: missing a tracker is a gap, but breaking a checkout costs you money.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<p>
						<?php esc_html_e( 'Payment, spam protection, address suggestions, Facebook Login and live chat are never held, because holding them could stop a sale or a conversation. Live chat tools can store an identifier for up to two years before anyone starts a chat, so name yours in your cookie policy, and consider loading it only when someone asks for help.', 'nili-ai-shopping-assistant' ); ?>
					</p>
				</div>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_reload" <?php checked( Settings::get( 'cookie_reload' ) ); ?> />
					<span><?php esc_html_e( 'Reload the page after someone agrees', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'Only needed if something on your shop works only when a page first opens. The basket and checkout pages never reload.', 'nili-ai-shopping-assistant' ); ?></span>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Letting people change their mind', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Saying no later has to be about as easy as saying yes.', 'nili-ai-shopping-assistant' ); ?></p>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_reopen" <?php checked( Settings::get( 'cookie_reopen' ) ); ?> />
					<span><?php esc_html_e( 'Show a small round button in the corner that reopens the choices', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<div class="np-note">
					<p><?php esc_html_e( 'To put a link on a page or in a widget instead, paste this:', 'nili-ai-shopping-assistant' ); ?></p>
					<code>[nili_cookie_settings]</code>
					<p><?php esc_html_e( 'To add one to a menu, add a custom link with this address:', 'nili-ai-shopping-assistant' ); ?></p>
					<code>#nili-cookie-settings</code>
					<p><?php esc_html_e( 'To list what your shop stores on your cookie policy page, paste this on that page:', 'nili-ai-shopping-assistant' ); ?></p>
					<code>[nili_cookie_table]</code>
				</div>

				<div class="np-grid-2">
					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Remember a yes for this many days', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="number" min="1" max="395" data-np="cookie_days" value="<?php echo esc_attr( \Nili\Frontend\Consent::lifetime_days() ); ?>" />
					</label>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Remember a no for this many days', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="number" min="1" max="395" data-np="cookie_reject_days" value="<?php echo esc_attr( \Nili\Frontend\Consent::refusal_days() ); ?>" />
					</label>
				</div>

				<div class="np-actions">
					<button type="button" class="np-button np-button--ghost" data-np-consent-reask>
						<?php esc_html_e( 'Ask everyone again', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-status" data-np-consent-reask-status></span>
				</div>
				<span class="np-field__hint"><?php esc_html_e( 'Use this after you add a new tracker or change what you do with visitors\' data. Everyone sees the notice again, and their earlier answer stops counting.', 'nili-ai-shopping-assistant' ); ?></span>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Proof of consent', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php esc_html_e( 'If anyone ever asks, the question is not whether you had a banner, it is whether you can show that a visitor agreed, and to what.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_log_consent" <?php checked( Settings::get( 'cookie_log_consent' ) ); ?> />
					<span><?php esc_html_e( 'Keep a record of every answer', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<?php
				$log = \Nili\Frontend\Consent_Log::summary();
				?>
				<p class="np-field__hint">
					<?php
					if ( $log['total'] ) {
						printf(
							/* translators: 1: number of records, 2: date of the oldest. */
							esc_html__( '%1$s answers recorded, oldest %2$s. Each record keeps a scrambled form of the visitor\'s internet address, the answer, how it was given, the page and the date. No names. The scrambled address still counts as personal data.', 'nili-ai-shopping-assistant' ),
							esc_html( number_format_i18n( $log['total'] ) ),
							esc_html( $log['oldest'] )
						);
					} else {
						esc_html_e( 'Nothing recorded yet. Each record will keep a scrambled form of the visitor\'s internet address, the answer, how it was given, the page and the date. No names. The scrambled address still counts as personal data.', 'nili-ai-shopping-assistant' );
					}
					?>
				</p>

				<?php if ( $log['total'] ) : ?>
					<div class="np-grid-2">
						<label class="np-field">
							<span class="np-field__label"><?php esc_html_e( 'From', 'nili-ai-shopping-assistant' ); ?></span>
							<input type="date" data-np-consent-from />
						</label>

						<label class="np-field">
							<span class="np-field__label"><?php esc_html_e( 'To', 'nili-ai-shopping-assistant' ); ?></span>
							<input type="date" data-np-consent-to />
						</label>
					</div>
					<span class="np-field__hint"><?php esc_html_e( 'Leave both empty to download every record.', 'nili-ai-shopping-assistant' ); ?></span>

					<div class="np-actions">
						<button type="button" class="np-button np-button--ghost" data-np-consent-export>
							<?php esc_html_e( 'Download the record', 'nili-ai-shopping-assistant' ); ?>
						</button>
						<span class="np-status" data-np-consent-export-status></span>
					</div>
				<?php endif; ?>

				<?php
				$dropped = \Nili\Frontend\Consent_Log::dropped();

				if ( $dropped ) :
					?>
					<div class="np-note">
						<p>
							<?php
							printf(
								/* translators: %s: number of answers that were not saved. */
								esc_html__( '%s answers were not saved, because too many arrived from one address at once. This usually means your site sits behind a service that makes all visitors look alike. Ask your host or developer to add define( \'NILI_TRUST_PROXY\', true ); to wp-config.php.', 'nili-ai-shopping-assistant' ),
								esc_html( number_format_i18n( $dropped ) )
							);
							?>
						</p>
					</div>
				<?php endif; ?>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Who sees the notice', 'nili-ai-shopping-assistant' ); ?></h2>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_eu_only" <?php checked( Settings::get( 'cookie_eu_only' ) ); ?> />
					<span><?php esc_html_e( 'Only show it to visitors in Europe and the UK', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<?php
				/*
				 * Said plainly, because the alternative is a merchant assuming
				 * this is IP geolocation and being surprised by a traveller.
				 */
				?>
				<span class="np-field__hint">
					<?php esc_html_e( 'If your host or a service such as Cloudflare says which country a visitor is in, Nili uses that. Otherwise it works from the visitor\'s time zone, which needs no lookup service and works on cached pages but is not exact. Anyone Nili cannot place is shown the notice, which is the safe way to be wrong. Everyone else counts as having agreed, so your trackers still run for them.', 'nili-ai-shopping-assistant' ); ?>
				</span>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_us_optout" <?php checked( Settings::get( 'cookie_us_optout' ) ); ?> />
					<span><?php esc_html_e( 'For visitors in the United States, run trackers until they say no, and show a "Do Not Sell or Share" link', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'Several US states let shops track visitors until they opt out, instead of asking first. Those visitors see the link in place of the notice.', 'nili-ai-shopping-assistant' ); ?></span>

				<label class="np-check">
					<input type="checkbox" data-np="cookie_gpc" <?php checked( Settings::get( 'cookie_gpc' ) ); ?> />
					<span><?php esc_html_e( 'Respect the "do not sell or share" setting in a visitor\'s browser (Global Privacy Control)', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'Those visitors are treated as having said no, without being asked. Some US states require this.', 'nili-ai-shopping-assistant' ); ?></span>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'What it says', 'nili-ai-shopping-assistant' ); ?></h2>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Wording', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" data-np="cookie_message" maxlength="200" value="<?php echo esc_attr( Settings::get( 'cookie_message' ) ); ?>" placeholder="<?php echo esc_attr( \Nili\Frontend\Consent::message() ); ?>" />
					<span class="np-field__hint"><?php esc_html_e( 'Leave blank for the standard wording. Write {policy} where the link to your policy should go, or the link is shown after your wording.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Link to your cookie or privacy policy', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="url" data-np="cookie_policy_url" value="<?php echo esc_attr( Settings::get( 'cookie_policy_url' ) ); ?>" placeholder="https://" />
					<span class="np-field__hint"><?php esc_html_e( 'Leave blank to use the privacy page set in WordPress.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>

				<span class="np-field__label"><?php esc_html_e( 'What to ask about', 'nili-ai-shopping-assistant' ); ?></span>
				<div class="np-checks">
					<?php foreach ( \Nili\Frontend\Consent::categories() as $name => $meta ) : ?>
						<label class="np-check">
							<input type="checkbox" data-np-cookie-cat value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $categories, true ) ); ?> />
							<span><strong><?php echo esc_html( $meta['label'] ); ?></strong>, <?php echo esc_html( $meta['note'] ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<input type="hidden" data-np="cookie_categories" value="<?php echo esc_attr( implode( ',', $categories ) ); ?>" />
				<span class="np-field__hint">
					<?php esc_html_e( 'Essentials are always on and are stated rather than offered. A box nobody can untick is not a choice.', 'nili-ai-shopping-assistant' ); ?>
				</span>

				<?php
				/*
				 * A shop outside the EU may not need it, but hiding the decline is the single
				 * most litigated thing about these banners.
				 */
				?>
				<label class="np-check">
					<input type="checkbox" data-np="cookie_show_reject" <?php checked( Settings::get( 'cookie_show_reject' ) ); ?> />
					<span><?php esc_html_e( 'Show a "Reject" button beside "Accept" (required in the EU and the UK)', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<span class="np-field__hint"><?php esc_html_e( 'Switching this off leaves visitors no one-click way to say no, which does not meet the rules in the EU and the UK.', 'nili-ai-shopping-assistant' ); ?></span>
			</div>
		</section>
		<?php
	}
}
