<?php
/**
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Interactions;
use Nili\Seo\Check_Text;
use Nili\Seo\Jobs;
use Nili\Seo\Language_Detector;
use Nili\Seo\Meta_Reader;
use Nili\Seo\Questions;
use Nili\Seo\Report;
use Nili\Seo\Rules;
use Nili\Seo\Scanner;
use Nili\Seo\Scorer;
use Nili\Seo\Store;
use Nili\Seo\Weekly_Email;
use Nili\Knowledge\Health_Check;

defined( 'ABSPATH' ) || exit;

class Seo_Tab {

	const VIEWS = array( 'summary', 'shoppers', 'pages', 'page' );

	const GAPS_SHOWN = 25;

	const FILTERS = array(
		'product' => 'product',
		'policy'  => 'policy',
		'post'    => 'post',
	);

	/**
	 * @param array $args Query arguments.
	 * @return string
	 */
	public static function view( array $args ) {
		$view = isset( $args['seo'] ) ? sanitize_key( $args['seo'] ) : 'summary';
		$view = in_array( $view, self::VIEWS, true ) ? $view : 'summary';

		ob_start();

		if ( 'page' === $view ) {
			self::page( $args );
		} else {
			self::subnav( $view );

			if ( 'shoppers' === $view ) {
				self::shoppers( $args );
			} elseif ( 'pages' === $view ) {
				self::pages( $args );
			} else {
				self::summary();
			}
		}

		return (string) ob_get_clean();
	}

	/**
	 * @param string $current View.
	 * @return void
	 */
	private static function subnav( $current ) {
		$links = array(
			'summary'  => __( 'Summary', 'nili-ai-shopping-assistant' ),
			'shoppers' => __( 'What shoppers ask', 'nili-ai-shopping-assistant' ),
			'pages'    => __( 'Pages and products', 'nili-ai-shopping-assistant' ),
		);
		?>
		<nav class="np-seo-sub" aria-label="<?php esc_attr_e( 'Store report views', 'nili-ai-shopping-assistant' ); ?>">
			<?php foreach ( $links as $view => $label ) : ?>
				<a class="np-seo-chip <?php echo $view === $current ? 'is-on' : ''; ?>" href="<?php echo esc_url( Report::view_url( 'summary' === $view ? array() : array( 'seo' => $view ) ) ); ?>" data-np-seo-link <?php echo $view === $current ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * @param int    $score Score in the middle.
	 * @param string $label Spoken text.
	 * @param array  $arcs  Parts with share, score and tone.
	 * @param string $class Extra class.
	 * @return string
	 */
	private static function dial( $score, $label, array $arcs, $class = '' ) {
		$count  = count( $arcs );
		$gap    = $count > 1 ? 1 : 0;
		$room   = 100 - ( $gap * $count );
		$shares = array_sum( array_column( $arcs, 'share' ) );
		$offset = 0.0;
		$rings  = '';

		foreach ( $arcs as $arc ) {
			$length = $shares > 0 ? $room * $arc['share'] / $shares : 0;
			$filled = $length * max( 0, min( 100, (int) $arc['score'] ) ) / 100;

			$rings .= sprintf(
				'<circle class="np-seo-dial__track" cx="90" cy="90" r="78" pathLength="100" stroke-dasharray="%1$s %2$s" stroke-dashoffset="%3$s"></circle><circle class="np-seo-dial__arc np-seo-dial__arc--%4$s" cx="90" cy="90" r="78" pathLength="100" stroke-dasharray="%5$s %6$s" stroke-dashoffset="%3$s"></circle>',
				esc_attr( (string) round( $length, 1 ) ),
				esc_attr( (string) round( 100 - $length, 1 ) ),
				esc_attr( (string) round( 0 - $offset, 1 ) ),
				esc_attr( $arc['tone'] ),
				esc_attr( (string) round( $filled, 1 ) ),
				esc_attr( (string) round( 100 - $filled, 1 ) )
			);

			$offset += $length + $gap;
		}

		return sprintf(
			'<div class="np-seo-dial %1$s"><svg viewBox="0 0 180 180" role="img" aria-label="%2$s"><path class="np-seo-dial__star" d="M90 22 L124 148.9 L31.1 56 L158 90 L31.1 124 L124 31.1 L90 158 L56 31.1 L148.9 124 L22 90 L148.9 56 L56 148.9 Z"></path><circle class="np-seo-dial__hole" cx="90" cy="90" r="40"></circle><g class="np-seo-dial__rings" transform="rotate(-90 90 90)">%3$s</g></svg><span class="np-seo-dial__num" aria-hidden="true">%4$s</span></div>',
			esc_attr( $class ),
			esc_attr( $label ),
			$rings,
			esc_html( number_format_i18n( (int) $score ) )
		);
	}

	/**
	 * @param string $tone fault, advice, good or none.
	 * @param string $text Word.
	 * @return string
	 */
	private static function state( $tone, $text ) {
		return sprintf(
			'<span class="np-seo-state np-seo-state--%1$s">%2$s</span>',
			esc_attr( $tone ),
			esc_html( $text )
		);
	}

	/**
	 * @param string $band Score band.
	 * @return string
	 */
	private static function band_state( $band ) {
		$words = array(
			'high' => array( 'good', __( 'Good', 'nili-ai-shopping-assistant' ) ),
			'mid'  => array( 'advice', __( 'Fair', 'nili-ai-shopping-assistant' ) ),
			'low'  => array( 'fault', __( 'Low', 'nili-ai-shopping-assistant' ) ),
		);

		$word = isset( $words[ $band ] ) ? $words[ $band ] : $words['mid'];

		return self::state( $word[0], $word[1] );
	}

	/**
	 * @param string $when    When the store was last read.
	 * @param bool   $primary Whether this is the main action on the view.
	 * @return void
	 */
	private static function scan_button( $when = '', $primary = false ) {
		?>
		<p class="np-seo-scan">
			<button type="button" class="<?php echo $primary ? 'np-button np-button--primary' : 'np-seo-btn np-seo-again'; ?>" data-np-seo-scan data-np-seo-progress="<?php /* translators: 1: number read, 2: total to read. */ echo esc_attr__( 'Checked %1$s of %2$s', 'nili-ai-shopping-assistant' ); ?>" data-np-seo-working="<?php esc_attr_e( 'Reading your store…', 'nili-ai-shopping-assistant' ); ?>"><?php esc_html_e( 'Check again', 'nili-ai-shopping-assistant' ); ?></button>
			<span class="np-status" data-np-seo-scan-status role="status"><?php echo esc_html( $when ); ?></span>
		</p>
		<?php
	}

	/**
	 * @return void
	 */
	private static function summary() {
		$report = Report::build();
		$state  = $report['state'];

		if ( ! $report['scanned'] ) {
			?>
			<section class="np-card">
				<h2 tabindex="-1" data-np-seo-focus><?php esc_html_e( 'See how your store looks to Google and to shoppers', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Nili reads every page and product on your own server, with no keyword to type. It costs nothing and uses none of your answers.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php if ( 'running' === $state['status'] ) : ?>
					<p class="np-field__hint"><?php esc_html_e( 'Nili is already reading your store. This fills up on its own.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php endif; ?>
				<p class="np-seo-scan">
					<button type="button" class="np-button np-button--primary" data-np-seo-scan data-np-seo-progress="<?php /* translators: 1: number read, 2: total to read. */ echo esc_attr__( 'Checked %1$s of %2$s', 'nili-ai-shopping-assistant' ); ?>" data-np-seo-working="<?php esc_attr_e( 'Reading your store…', 'nili-ai-shopping-assistant' ); ?>"><?php esc_html_e( 'Check my store', 'nili-ai-shopping-assistant' ); ?></button>
					<span class="np-status" data-np-seo-scan-status role="status"></span>
				</p>
			</section>
			<?php

			return;
		}

		$asked = $report['asked'];
		$jobs  = Jobs::build( $report['checks'], $asked ? $asked['gaps'] : array(), $report['hidden'], '' !== Meta_Reader::active() );
		$score = (int) $report['score'];
		$parts = self::parts( $report );
		$arcs  = self::arcs( $parts );
		$must  = array_values(
			array_filter(
				$jobs,
				static function ( $job ) {
					return ! empty( $job['must'] );
				}
			)
		);
		$worth = array_values(
			array_filter(
				$jobs,
				static function ( $job ) {
					return empty( $job['must'] );
				}
			)
		);
		?>
		<section class="np-card np-seo-hero">
			<?php
			echo self::dial( $score, self::dial_label( $score, $parts ), $arcs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
			<div class="np-seo-hero__text">
				<h2 tabindex="-1" data-np-seo-focus><?php echo esc_html( $report['grade'] ); ?></h2>
				<p class="np-seo-lede"><?php echo esc_html( Report::headline( $report, count( $jobs ) ) ); ?></p>
				<?php if ( null !== $report['change'] ) : ?>
					<p class="np-seo-change"><?php echo self::state( $report['change'] < 0 ? 'fault' : 'good', Weekly_Email::change_line( (int) $report['change'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
				<?php endif; ?>
				<p class="np-seo-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: checks passed, 2: checks run, 3: pages and products read. */
							_n( '%1$s of %2$s checks passed on %3$s page or product.', '%1$s of %2$s checks passed on %3$s pages and products.', (int) $report['count'], 'nili-ai-shopping-assistant' ),
							number_format_i18n( (int) $report['passed'] ),
							number_format_i18n( (int) $report['total'] ),
							number_format_i18n( (int) $report['count'] )
						)
					);
					?>
					<?php
					if ( $report['open'] ) {
						echo esc_html(
							sprintf(
								/* translators: %s: number of checks. */
								_n( '%s could not be checked.', '%s could not be checked.', (int) $report['open'], 'nili-ai-shopping-assistant' ),
								number_format_i18n( (int) $report['open'] )
							)
						);
					}
					?>
				</p>
				<?php self::scan_button( self::read_when( $state ) ); ?>
			</div>
			<div class="np-seo-parts" role="group" aria-label="<?php esc_attr_e( 'What makes up the score', 'nili-ai-shopping-assistant' ); ?>">
				<?php foreach ( $parts as $part ) : ?>
					<?php self::part( $part ); ?>
				<?php endforeach; ?>
			</div>
		</section>

		<section class="np-card np-seo-todo">
			<h2><?php esc_html_e( 'Do these first', 'nili-ai-shopping-assistant' ); ?></h2>
			<?php if ( ! $jobs ) : ?>
				<p class="np-seo-muted"><?php esc_html_e( 'Nothing to do right now. Nili checks again every day.', 'nili-ai-shopping-assistant' ); ?></p>
			<?php else : ?>
				<?php
				self::job_group( __( 'Must fix', 'nili-ai-shopping-assistant' ), max( (int) $report['must'], count( $must ) ), $must, 1 );
				self::job_group( __( 'Worth doing', 'nili-ai-shopping-assistant' ), max( (int) $report['worth'], count( $worth ) ), $worth, count( $must ) + 1 );
				?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * @param string $label Heading.
	 * @param int    $count Everything of this kind.
	 * @param array  $jobs  Jobs on the list.
	 * @param int    $start First number.
	 * @return void
	 */
	private static function job_group( $label, $count, array $jobs, $start ) {
		if ( ! $jobs ) {
			return;
		}
		?>
		<h3 class="np-seo-group"><?php echo esc_html( $label ); ?> <span><?php echo esc_html( number_format_i18n( $count ) ); ?></span></h3>
		<ol class="np-seo-jobs" start="<?php echo esc_attr( (string) $start ); ?>">
			<?php foreach ( $jobs as $index => $job ) : ?>
				<?php
				$number = $start + $index;
				$top    = 1 === $number;
				?>
				<li class="np-seo-job <?php echo $top ? 'is-first' : ''; ?>">
					<span class="np-seo-star" aria-hidden="true"><?php echo esc_html( number_format_i18n( $number ) ); ?></span>
					<div class="np-seo-job__text">
						<strong><?php echo esc_html( $job['title'] ); ?></strong>
						<?php if ( ! empty( $job['quote'] ) ) : ?>
							<blockquote class="np-seo-quote"><?php echo esc_html( $job['quote'] ); ?></blockquote>
						<?php endif; ?>
						<p class="np-seo-muted"><?php echo esc_html( $job['why'] ); ?></p>
					</div>
					<span class="np-seo-job__actions">
						<?php if ( ! empty( $job['ids'] ) ) : ?>
							<?php self::done_button( $job['ids'], $job['q'] ); ?>
						<?php endif; ?>
						<?php self::action( $job['href'], $job['action'], $top && empty( $job['target'] ) ); ?>
					</span>
					<?php if ( ! empty( $job['target'] ) ) : ?>
						<?php \Nili\Admin\Inbox_Panel::render_fix_controls( $job ); ?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ol>
		<?php
	}

	/**
	 * @param string $href    Address.
	 * @param string $label   Text.
	 * @param bool   $primary Whether this is the main action on the view.
	 * @return void
	 */
	private static function action( $href, $label, $primary = false ) {
		$inside = false !== strpos( $href, 'seo=' );
		?>
		<a class="<?php echo $primary ? 'np-button np-button--primary' : 'np-seo-btn'; ?>" href="<?php echo esc_url( $href ); ?>" <?php echo $inside ? 'data-np-seo-link' : ''; ?>><?php echo esc_html( $label ); ?></a>
		<?php
	}

	/**
	 * @param array  $ids      Rows in the group.
	 * @param string $question The question shown.
	 * @return void
	 */
	private static function done_button( array $ids, $question ) {
		$label = sprintf(
			/* translators: %s: a shopper's question. */
			__( 'Mark "%s" as done', 'nili-ai-shopping-assistant' ),
			$question
		);
		?>
		<button type="button" class="np-seo-btn np-seo-btn--plain" data-np-seo-done="<?php echo esc_attr( implode( ',', array_map( 'intval', $ids ) ) ); ?>" data-np-seo-question="<?php echo esc_attr( $question ); ?>" aria-label="<?php echo esc_attr( $label ); ?>"><?php esc_html_e( 'Mark as done', 'nili-ai-shopping-assistant' ); ?></button>
		<?php
	}

	/**
	 * @param array $state Pass state.
	 * @return string
	 */
	private static function read_when( array $state ) {
		if ( empty( $state['finished'] ) ) {
			return '';
		}

		return sprintf(
			/* translators: %s: how long ago, for example 2 hours. */
			__( 'Read %s ago', 'nili-ai-shopping-assistant' ),
			human_time_diff( (int) $state['finished'] )
		);
	}

	/**
	 * @param array $report Report.
	 * @return string
	 */
	private static function shopper_line( array $report ) {
		if ( ! $report['logging'] ) {
			return __( 'Keeping a record of questions is off, so this part is left out of your score', 'nili-ai-shopping-assistant' );
		}

		if ( null === $report['shoppers'] ) {
			return __( 'No questions yet, so this part is left out of your score', 'nili-ai-shopping-assistant' );
		}

		$missed = (int) $report['asked']['current']['open'];

		return sprintf(
			/* translators: %s: number of questions. */
			_n( '%s question in 30 days had no answer on your site', '%s questions in 30 days had no answer on your site', $missed, 'nili-ai-shopping-assistant' ),
			number_format_i18n( $missed )
		);
	}

	/**
	 * @param array $report Report.
	 * @return array
	 */
	private static function parts( array $report ) {
		$parts = array(
			array(
				'key'   => 'pages',
				'title' => __( 'Pages', 'nili-ai-shopping-assistant' ),
				'score' => $report['pages'],
				'href'  => Report::view_url( array( 'seo' => 'pages' ) ),
				'line'  => __( 'Titles, descriptions, headings, picture text and links', 'nili-ai-shopping-assistant' ),
			),
		);

		if ( null !== $report['products'] || class_exists( 'WooCommerce' ) ) {
			$parts[] = array(
				'key'   => 'products',
				'title' => __( 'Products', 'nili-ai-shopping-assistant' ),
				'score' => $report['products'],
				'href'  => Report::view_url(
					array(
						'seo'  => 'pages',
						'type' => 'product',
					)
				),
				'line'  => __( 'Descriptions, sizes, photos and the details Google wants', 'nili-ai-shopping-assistant' ),
			);
		}

		$parts[] = array(
			'key'   => 'shoppers',
			'title' => __( 'What shoppers ask', 'nili-ai-shopping-assistant' ),
			'score' => $report['shoppers'],
			'href'  => Report::view_url( array( 'seo' => 'shoppers' ) ),
			'line'  => self::shopper_line( $report ),
		);

		return $parts;
	}

	/**
	 * @param array $parts Parts of the score.
	 * @return array
	 */
	private static function arcs( array $parts ) {
		$arcs = array();

		foreach ( $parts as $part ) {
			if ( null === $part['score'] ) {
				continue;
			}

			$arcs[] = array(
				'share' => Scorer::WEIGHTS[ $part['key'] ],
				'score' => (int) $part['score'],
				'tone'  => $part['key'],
			);
		}

		return $arcs;
	}

	/**
	 * @param int   $score Store score.
	 * @param array $parts Parts of the score.
	 * @return string
	 */
	private static function dial_label( $score, array $parts ) {
		$pieces = array();

		foreach ( $parts as $part ) {
			if ( null !== $part['score'] ) {
				$pieces[] = $part['title'] . ' ' . number_format_i18n( (int) $part['score'] );
			}
		}

		return sprintf(
			/* translators: 1: score, 2: the parts of the score and their scores. */
			__( 'Store score %1$s out of 100, made of %2$s', 'nili-ai-shopping-assistant' ),
			number_format_i18n( $score ),
			wp_sprintf_l( '%l', $pieces )
		);
	}

	/**
	 * @param array $part Part of the score.
	 * @return void
	 */
	private static function part( array $part ) {
		$counted = null !== $part['score'];
		?>
		<a class="np-seo-part" href="<?php echo esc_url( $part['href'] ); ?>" data-np-seo-link>
			<span class="np-seo-swatch np-seo-swatch--<?php echo esc_attr( $counted ? $part['key'] : 'none' ); ?>" aria-hidden="true"></span>
			<span class="np-seo-part__name"><?php echo esc_html( $part['title'] ); ?></span>
			<?php if ( $counted ) : ?>
				<span class="np-seo-part__score"><?php echo esc_html( number_format_i18n( (int) $part['score'] ) ); ?></span>
			<?php endif; ?>
			<span class="np-seo-part__line"><?php echo esc_html( $part['line'] ); ?></span>
		</a>
		<?php
	}

	/**
	 * @param float $amount Money.
	 * @return string
	 */
	private static function money( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
		}

		return number_format_i18n( $amount, 2 );
	}

	/**
	 * @param array $args Query arguments.
	 * @return void
	 */
	private static function shoppers( array $args ) {
		$days = isset( $args['days'] ) ? (int) $args['days'] : 30;
		$days = in_array( $days, Questions::DAYS, true ) ? $days : 30;

		if ( ! Interactions::enabled() ) {
			?>
			<section class="np-card">
				<h2 tabindex="-1" data-np-seo-focus><?php esc_html_e( 'What shoppers ask', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Keeping a record of what shoppers asked is switched off, so there is nothing to show here. Turn it on under Settings, then Privacy, and this fills up on its own.', 'nili-ai-shopping-assistant' ); ?></p>
			</section>
			<?php
			self::email_card();

			return;
		}

		$report = Questions::analyse( $days );
		$now    = $report['current'];
		$before = $report['previous'];
		?>
		<nav class="np-seo-period" aria-label="<?php esc_attr_e( 'Period', 'nili-ai-shopping-assistant' ); ?>">
			<?php foreach ( Questions::DAYS as $option ) : ?>
				<a class="np-seo-filter <?php echo $option === $days ? 'is-on' : ''; ?>" href="<?php echo esc_url( Report::view_url( array( 'seo' => 'shoppers', 'days' => $option ) ) ); ?>" data-np-seo-link <?php echo $option === $days ? 'aria-current="true"' : ''; ?>>
					<?php
					/* translators: %s: number of days. */
					echo esc_html( sprintf( _n( 'Last %s day', 'Last %s days', $option, 'nili-ai-shopping-assistant' ), number_format_i18n( $option ) ) );
					?>
				</a>
			<?php endforeach; ?>
		</nav>

		<section class="np-card np-seo-stats" aria-label="<?php esc_attr_e( 'Questions in this period', 'nili-ai-shopping-assistant' ); ?>">
			<div class="np-seo-stat">
				<p class="np-seo-muted" tabindex="-1" data-np-seo-focus><?php esc_html_e( 'Questions asked', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-seo-big"><?php echo esc_html( number_format_i18n( $now['turns'] ) ); ?></div>
				<p class="np-seo-muted"><?php echo esc_html( self::compare_turns( $now['turns'], $before['turns'] ) ); ?></p>
			</div>
			<div class="np-seo-stat">
				<p class="np-seo-muted"><?php esc_html_e( 'Answered', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-seo-big">
					<?php
					if ( null === $now['pct'] ) {
						esc_html_e( 'None yet', 'nili-ai-shopping-assistant' );
					} else {
						/* translators: %s: a percentage. */
						echo esc_html( sprintf( __( '%s%%', 'nili-ai-shopping-assistant' ), number_format_i18n( $now['pct'] ) ) );
					}
					?>
				</div>
				<p class="np-seo-muted"><?php echo esc_html( self::compare_pct( $now['pct'], $before['pct'] ) ); ?></p>
			</div>
			<div class="np-seo-stat">
				<p class="np-seo-muted"><?php esc_html_e( 'No answer found', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-seo-big"><?php echo esc_html( number_format_i18n( $now['missed'] ) ); ?></div>
				<p class="np-seo-muted"><?php echo esc_html( self::compare_count( $now['missed'], $before['missed'] ) ); ?></p>
			</div>
			<div class="np-seo-stat">
				<p class="np-seo-muted"><?php esc_html_e( 'Sales after a chat', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-seo-big"><?php echo esc_html( self::money( $now['revenue'] ) ); ?></div>
				<p class="np-seo-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: number of orders, 2: sales in the period before. */
							_n( 'From %1$s order. %2$s the period before.', 'From %1$s orders. %2$s the period before.', (int) $now['orders'], 'nili-ai-shopping-assistant' ),
							number_format_i18n( (int) $now['orders'] ),
							self::money( $before['revenue'] )
						)
					);
					?>
				</p>
			</div>
		</section>

		<?php self::chart( $report['weeks'] ); ?>

		<section class="np-card">
			<h2><?php esc_html_e( 'Questions your store cannot answer yet', 'nili-ai-shopping-assistant' ); ?></h2>
			<?php if ( ! $report['gaps'] ) : ?>
				<p class="np-seo-muted"><?php esc_html_e( 'Nothing here. Every question so far found something to answer from.', 'nili-ai-shopping-assistant' ); ?></p>
			<?php else : ?>
				<p class="np-seo-muted"><?php esc_html_e( 'Similar questions are grouped, and matched to a page or product where Nili can find one.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php self::capped_note( $report ); ?>
				<?php if ( $report['gap_total'] > self::GAPS_SHOWN ) : ?>
					<p class="np-seo-muted">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: groups shown, 2: groups in all. */
								__( 'Showing the %1$s most asked of %2$s', 'nili-ai-shopping-assistant' ),
								number_format_i18n( self::GAPS_SHOWN ),
								number_format_i18n( (int) $report['gap_total'] )
							)
						);
						?>
					</p>
				<?php endif; ?>
				<div class="np-seo-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Questions your store cannot answer yet', 'nili-ai-shopping-assistant' ); ?>">
					<table class="np-seo-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'What shoppers ask', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Asked', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Add the answer to', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'nili-ai-shopping-assistant' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( array_slice( $report['gaps'], 0, self::GAPS_SHOWN ) as $position => $gap ) : ?>
								<?php
								$target = $gap['target'];
								$href   = $target ? Report::page_url( $target['kind'], $target['id'] ) : admin_url( 'post-new.php?post_type=page' );
								$note   = self::gap_note( $gap );
								$must   = Rules::MUST === Rules::question_level( (int) $gap['count'], (bool) $target );
								?>
								<tr>
									<td>
										<strong><?php echo esc_html( $gap['q'] ); ?></strong>
										<?php if ( '' !== $note ) : ?>
											<p class="np-seo-muted"><?php echo esc_html( $note ); ?></p>
										<?php endif; ?>
									</td>
									<td class="np-seo-num">
										<?php echo esc_html( number_format_i18n( (int) $gap['count'] ) ); ?>
										<?php echo self::state( $must ? 'fault' : 'advice', $must ? __( 'Must fix', 'nili-ai-shopping-assistant' ) : __( 'Worth doing', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									</td>
									<td>
										<?php if ( $target ) : ?>
											<a href="<?php echo esc_url( $href ); ?>" data-np-seo-link><?php echo esc_html( $target['name'] ); ?></a>
										<?php else : ?>
											<a href="<?php echo esc_url( $href ); ?>"><?php esc_html_e( 'Add a new page', 'nili-ai-shopping-assistant' ); ?></a>
											<p class="np-seo-muted"><?php esc_html_e( 'Your site does not cover this. It may be something you do not sell.', 'nili-ai-shopping-assistant' ); ?></p>
										<?php endif; ?>
									</td>
									<td class="np-seo-end">
										<span class="np-seo-job__actions">
											<?php if ( ! empty( $gap['ids'] ) ) : ?>
												<?php self::done_button( $gap['ids'], $gap['q'] ); ?>
											<?php endif; ?>
											<?php self::action( $href, __( 'Fix this', 'nili-ai-shopping-assistant' ), 0 === $position ); ?>
										</span>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>

		<section class="np-seo-two">
			<div class="np-card">
				<h2><?php esc_html_e( 'What people want to know', 'nili-ai-shopping-assistant' ); ?></h2>
				<?php if ( ! $report['topics'] ) : ?>
					<p class="np-seo-muted"><?php esc_html_e( 'Nothing yet. This fills up as people use the assistant.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<p class="np-seo-muted"><?php esc_html_e( 'Share of all questions', 'nili-ai-shopping-assistant' ); ?></p>
					<?php
					$topics = Health_Check::topics();

					foreach ( $report['topics'] as $row ) {
						self::bar_row( $topics[ $row['topic'] ]['label'], (int) $row['pct'], 'accent' );
					}
					?>
				<?php endif; ?>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Products that lead to sales', 'nili-ai-shopping-assistant' ); ?></h2>
				<?php if ( ! $report['products'] ) : ?>
					<p class="np-seo-muted"><?php esc_html_e( 'No product has been asked about yet', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<p class="np-seo-muted"><?php esc_html_e( 'Most asked about, and what followed', 'nili-ai-shopping-assistant' ); ?></p>
					<ul class="np-seo-rows">
						<?php foreach ( $report['products'] as $row ) : ?>
							<li>
								<a href="<?php echo esc_url( Report::page_url( 'post', (int) $row['id'] ) ); ?>" data-np-seo-link><?php echo esc_html( $row['name'] ); ?></a>
								<span class="np-seo-muted">
									<?php
									echo esc_html(
										sprintf(
											/* translators: 1: number of questions, 2: units sold. */
											_n( '%1$s question, %2$s sold', '%1$s questions, %2$s sold', (int) $row['asked'], 'nili-ai-shopping-assistant' ),
											number_format_i18n( (int) $row['asked'] ),
											number_format_i18n( (int) $row['sold'] )
										)
									);
									?>
								</span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<div class="np-card">
				<h2><?php esc_html_e( 'Languages', 'nili-ai-shopping-assistant' ); ?></h2>
				<?php if ( ! $report['languages'] ) : ?>
					<p class="np-seo-muted"><?php esc_html_e( 'Nothing yet. This fills up as people use the assistant.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php else : ?>
					<p class="np-seo-muted"><?php echo esc_html( self::site_language_line() ); ?></p>
					<?php
					foreach ( $report['languages'] as $row ) {
						self::bar_row( Language_Detector::label( $row['code'] ), (int) $row['pct'], 'accent' );
					}
					?>
				<?php endif; ?>
			</div>

			<?php self::email_card(); ?>
		</section>
		<?php
	}

	/**
	 * @return string
	 */
	private static function site_language_line() {
		$code = substr( (string) get_locale(), 0, 2 );

		if ( Language_Detector::OTHER === $code || Language_Detector::label( $code ) === Language_Detector::label( Language_Detector::OTHER ) ) {
			return __( 'These shoppers wrote in their own language.', 'nili-ai-shopping-assistant' );
		}

		return sprintf(
			/* translators: %s: language name. */
			__( 'Your site is in %s. These shoppers wrote in their own language.', 'nili-ai-shopping-assistant' ),
			Language_Detector::label( $code )
		);
	}

	/**
	 * @param array $report Question report.
	 * @return void
	 */
	private static function capped_note( array $report ) {
		if ( empty( $report['capped'] ) ) {
			return;
		}
		?>
		<p class="np-seo-muted">
			<?php
			echo esc_html(
				sprintf(
					/* translators: %s: number of questions. */
					__( 'Based on your most recent %s questions', 'nili-ai-shopping-assistant' ),
					number_format_i18n( Questions::MAX_ROWS )
				)
			);
			?>
		</p>
		<?php
	}

	/**
	 * @param string $name  Label.
	 * @param int    $pct   Percentage.
	 * @param string $tone  Colour.
	 * @return void
	 */
	private static function bar_row( $name, $pct, $tone ) {
		?>
		<div class="np-seo-row">
			<span><?php echo esc_html( $name ); ?></span>
			<span class="np-seo-track"><span class="np-seo-fill np-seo-fill--<?php echo esc_attr( $tone ); ?>" style="width:<?php echo esc_attr( (string) max( 0, min( 100, $pct ) ) ); ?>%"></span></span>
			<?php /* translators: %s: a percentage. */ ?>
			<span class="np-seo-num"><?php echo esc_html( sprintf( __( '%s%%', 'nili-ai-shopping-assistant' ), number_format_i18n( $pct ) ) ); ?></span>
		</div>
		<?php
	}

	/**
	 * @return void
	 */
	private static function email_card() {
		?>
		<div class="np-card">
			<h2><?php esc_html_e( 'Weekly email', 'nili-ai-shopping-assistant' ); ?></h2>
			<p class="np-seo-muted"><?php esc_html_e( 'One short email each Monday: what Nili answered, what it did for shoppers, anything waiting for you and your store score. Off until you turn it on.', 'nili-ai-shopping-assistant' ); ?></p>
			<p class="np-weekly-to">
				<?php
				printf(
					/* translators: 1: email address, 2: link to the WordPress General settings screen. */
					esc_html__( 'It goes to %1$s, the administration email in %2$s. Your own site sends it, the same way it sends your WooCommerce order emails.', 'nili-ai-shopping-assistant' ),
					'<strong>' . esc_html( (string) get_option( 'admin_email' ) ) . '</strong>',
					current_user_can( 'manage_options' )
						? '<a href="' . esc_url( admin_url( 'options-general.php' ) ) . '">' . esc_html__( 'Settings, General', 'nili-ai-shopping-assistant' ) . '</a>'
						: esc_html__( 'Settings, General', 'nili-ai-shopping-assistant' )
				);
				?>
			</p>
			<label class="np-switch np-seo-email">
				<input type="checkbox" data-np-seo-email <?php checked( Weekly_Email::enabled() ); ?> />
				<span class="np-switch__track"><i></i></span>
				<span class="np-switch__label"><?php esc_html_e( 'Send it to me', 'nili-ai-shopping-assistant' ); ?></span>
			</label>
			<span class="np-status" data-np-seo-email-status role="status"></span>
		</div>
		<?php
	}

	/**
	 * @param array $gap Question group.
	 * @return string
	 */
	private static function gap_note( array $gap ) {
		switch ( $gap['note'] ) {
			case 'languages':
				return wp_sprintf_l( '%l', array_map( array( Language_Detector::class, 'label' ), array_slice( $gap['langs'], 0, 3 ) ) );

			case 'product_page':
				return __( 'Asked on the product page', 'nili-ai-shopping-assistant' );

			case 'this_page':
				return __( 'Asked on this page', 'nili-ai-shopping-assistant' );

			case 'again':
				return __( 'Asked again this week', 'nili-ai-shopping-assistant' );
		}

		return '';
	}

	/**
	 * @param array $weeks Weekly counts.
	 * @return void
	 */
	private static function chart( array $weeks ) {
		$peak     = 1;
		$answered = 0;
		$missed   = 0;

		foreach ( $weeks as $week ) {
			$peak      = max( $peak, $week['answered'] + $week['missed'] );
			$answered += $week['answered'];
			$missed   += $week['missed'];
		}

		$label = sprintf(
			/* translators: 1: number of weeks, 2: questions answered, 3: questions with no answer. */
			__( 'Over %1$s weeks, %2$s questions were answered and %3$s had no answer.', 'nili-ai-shopping-assistant' ),
			number_format_i18n( count( $weeks ) ),
			number_format_i18n( $answered ),
			number_format_i18n( $missed )
		);
		?>
		<section class="np-card">
			<div class="np-seo-chart-head">
				<h2><?php esc_html_e( 'Questions each week', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-seo-muted"><span class="np-seo-key np-seo-key--ok" aria-hidden="true"></span><?php esc_html_e( 'Answered', 'nili-ai-shopping-assistant' ); ?><span class="np-seo-key np-seo-key--miss" aria-hidden="true"></span><?php esc_html_e( 'No answer', 'nili-ai-shopping-assistant' ); ?></p>
			</div>
			<?php if ( 0 === $answered + $missed ) : ?>
				<p class="np-seo-muted"><?php esc_html_e( 'Nothing yet. This fills up as people use the assistant.', 'nili-ai-shopping-assistant' ); ?></p>
			<?php else : ?>
				<div class="np-seo-bars" role="img" aria-label="<?php echo esc_attr( $label ); ?>">
					<?php foreach ( $weeks as $week ) : ?>
						<div class="np-seo-col" title="<?php echo esc_attr( number_format_i18n( $week['answered'] ) . ' / ' . number_format_i18n( $week['missed'] ) ); ?>">
							<span class="np-seo-col__stack">
								<span class="np-seo-col__miss" style="height:<?php echo esc_attr( (string) round( $week['missed'] / $peak * 100, 1 ) ); ?>%"></span>
								<span class="np-seo-col__ok" style="height:<?php echo esc_attr( (string) round( $week['answered'] / $peak * 100, 1 ) ); ?>%"></span>
							</span>
							<span class="np-seo-col__label"><?php echo esc_html( wp_date( 'j M', (int) $week['start'] ) ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * @param int $now    This period.
	 * @param int $before Period before.
	 * @return string
	 */
	private static function compare_turns( $now, $before ) {
		if ( ! $before ) {
			return __( 'Nothing to compare with yet', 'nili-ai-shopping-assistant' );
		}

		$change = (int) round( ( ( $now - $before ) / $before ) * 100 );

		if ( 0 === $change ) {
			return __( 'Same as the period before', 'nili-ai-shopping-assistant' );
		}

		return sprintf(
			/* translators: %s: a percentage. */
			$change > 0 ? __( 'Up %s%% on the period before', 'nili-ai-shopping-assistant' ) : __( 'Down %s%% on the period before', 'nili-ai-shopping-assistant' ),
			number_format_i18n( abs( $change ) )
		);
	}

	/**
	 * @param int|null $now    This period.
	 * @param int|null $before Period before.
	 * @return string
	 */
	private static function compare_pct( $now, $before ) {
		if ( null === $now || null === $before ) {
			return __( 'Nothing to compare with yet', 'nili-ai-shopping-assistant' );
		}

		if ( $now === $before ) {
			return __( 'Same as the period before', 'nili-ai-shopping-assistant' );
		}

		return sprintf(
			/* translators: %s: a percentage. */
			$now > $before ? __( 'Up from %s%%', 'nili-ai-shopping-assistant' ) : __( 'Down from %s%%', 'nili-ai-shopping-assistant' ),
			number_format_i18n( $before )
		);
	}

	/**
	 * @param int $now    This period.
	 * @param int $before Period before.
	 * @return string
	 */
	private static function compare_count( $now, $before ) {
		if ( $now === $before ) {
			return __( 'Same as the period before', 'nili-ai-shopping-assistant' );
		}

		return sprintf(
			/* translators: %s: a count. */
			$now > $before ? __( 'Up from %s', 'nili-ai-shopping-assistant' ) : __( 'Down from %s', 'nili-ai-shopping-assistant' ),
			number_format_i18n( $before )
		);
	}

	/**
	 * @param array $args Query arguments.
	 * @return void
	 */
	private static function pages( array $args ) {
		$type   = isset( $args['type'] ) ? sanitize_key( $args['type'] ) : '';
		$type   = isset( self::FILTERS[ $type ] ) ? $type : '';
		$issue  = isset( $args['issue'] ) ? sanitize_key( $args['issue'] ) : '';
		$find   = isset( $args['find'] ) ? sanitize_text_field( wp_unslash( (string) $args['find'] ) ) : '';
		$page   = isset( $args['pg'] ) ? max( 1, (int) $args['pg'] ) : 1;
		$issues = array_merge( Jobs::MUST_CHECKS, array( 'question' ), Jobs::WORTH_CHECKS );
		$issue  = in_array( $issue, $issues, true ) ? $issue : '';

		if ( 'product' === $type || ( '' === $type && ! class_exists( 'WooCommerce' ) ) ) {
			echo '<span data-np-seo-shows-health hidden></span>';
		}

		if ( ! Store::count() ) {
			?>
			<section class="np-card">
				<h2 tabindex="-1" data-np-seo-focus><?php esc_html_e( 'Every page and product', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-seo-muted"><?php esc_html_e( 'Nili has not read your store yet', 'nili-ai-shopping-assistant' ); ?></p>
				<?php self::scan_button( '', true ); ?>
			</section>
			<?php

			return;
		}

		$states  = Store::states();
		$listing = Store::listing(
			array(
				'type'  => $type,
				'issue' => $issue,
				'find'  => $find,
				'page'  => $page,
			)
		);

		$filters = array(
			''        => __( 'All', 'nili-ai-shopping-assistant' ),
			'product' => __( 'Products', 'nili-ai-shopping-assistant' ),
			'policy'  => __( 'Policies', 'nili-ai-shopping-assistant' ),
			'post'    => __( 'Blog', 'nili-ai-shopping-assistant' ),
		);

		if ( ! class_exists( 'WooCommerce' ) ) {
			unset( $filters['product'] );
		}

		$base = array(
			'seo'   => 'pages',
			'type'  => $type,
			'issue' => $issue,
			'find'  => $find,
		);
		?>
		<section class="np-card np-seo-states" aria-label="<?php esc_attr_e( 'Pages by state', 'nili-ai-shopping-assistant' ); ?>">
			<div class="np-seo-stat"><div class="np-seo-big"><?php echo esc_html( number_format_i18n( $states['must'] ) ); ?></div><p class="np-seo-muted"><?php echo self::state( 'fault', __( 'Must fix: Google cannot see them, or something is broken', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p></div>
			<div class="np-seo-stat"><div class="np-seo-big"><?php echo esc_html( number_format_i18n( $states['worth'] ) ); ?></div><p class="np-seo-muted"><?php echo self::state( 'advice', __( 'Worth improving', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p></div>
			<div class="np-seo-stat"><div class="np-seo-big"><?php echo esc_html( number_format_i18n( $states['good'] ) ); ?></div><p class="np-seo-muted"><?php echo self::state( 'good', __( 'In good shape', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p></div>
		</section>

		<section class="np-card">
			<div class="np-seo-listhead">
				<div>
					<h2 tabindex="-1" data-np-seo-focus><?php esc_html_e( 'Every page and product', 'nili-ai-shopping-assistant' ); ?></h2>
					<p class="np-seo-muted"><?php esc_html_e( 'Scored all at once. No keyword to type, and nothing to open first.', 'nili-ai-shopping-assistant' ); ?></p>
				</div>
				<div class="np-seo-filters" role="group" aria-label="<?php esc_attr_e( 'Show', 'nili-ai-shopping-assistant' ); ?>">
					<?php foreach ( $filters as $value => $label ) : ?>
						<a class="np-seo-filter <?php echo $value === $type ? 'is-on' : ''; ?>" href="<?php echo esc_url( Report::view_url( array_merge( $base, array( 'type' => $value, 'issue' => '' ) ) ) ); ?>" data-np-seo-link <?php echo $value === $type ? 'aria-current="true"' : ''; ?>><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</div>
			</div>

			<form class="np-seo-search" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" role="search" data-np-seo-search>
				<input type="hidden" name="page" value="nili" />
				<input type="hidden" name="seo" value="pages" />
				<input type="hidden" name="type" value="<?php echo esc_attr( $type ); ?>" />
				<input type="hidden" name="issue" value="<?php echo esc_attr( $issue ); ?>" />
				<label class="screen-reader-text" for="np-seo-find"><?php esc_html_e( 'Search pages and products', 'nili-ai-shopping-assistant' ); ?></label>
				<input id="np-seo-find" type="search" name="find" value="<?php echo esc_attr( $find ); ?>" placeholder="<?php esc_attr_e( 'Search pages and products', 'nili-ai-shopping-assistant' ); ?>" />
				<button type="submit" class="np-button np-button--primary"><?php esc_html_e( 'Search', 'nili-ai-shopping-assistant' ); ?></button>
			</form>

			<?php if ( '' !== $issue ) : ?>
				<p class="np-seo-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: the problem being shown. */
							__( 'Showing: %s', 'nili-ai-shopping-assistant' ),
							Check_Text::job_label( $issue, 0 )
						)
					);
					?>
					<a href="<?php echo esc_url( Report::view_url( array_merge( $base, array( 'issue' => '' ) ) ) ); ?>" data-np-seo-link><?php esc_html_e( 'Show everything', 'nili-ai-shopping-assistant' ); ?></a>
				</p>
			<?php endif; ?>

			<?php if ( ! $listing['rows'] ) : ?>
				<p class="np-seo-muted"><?php esc_html_e( 'Nothing matches that', 'nili-ai-shopping-assistant' ); ?></p>
			<?php else : ?>
				<div class="np-seo-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Every page and product', 'nili-ai-shopping-assistant' ); ?>">
					<table class="np-seo-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Score', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Page', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Type', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Biggest job', 'nili-ai-shopping-assistant' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Shoppers asked', 'nili-ai-shopping-assistant' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $listing['rows'] as $row ) : ?>
								<?php
								$fails = array_values( array_filter( explode( ',', (string) $row['fails'] ) ) );
								$kind  = 'category' === $row['page_type'] ? 'term' : 'post';
								$name  = '' === trim( (string) $row['title'] ) ? __( '(no title)', 'nili-ai-shopping-assistant' ) : $row['title'];
								?>
								<tr>
									<td class="np-seo-num np-seo-score"><?php echo esc_html( number_format_i18n( (int) $row['score'] ) ); ?> <?php echo self::band_state( Scorer::band( (int) $row['score'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
									<td><a class="np-seo-name" href="<?php echo esc_url( Report::page_url( $kind, (int) $row['post_id'] ) ); ?>" data-np-seo-link><?php echo esc_html( $name ); ?></a></td>
									<td class="np-seo-muted"><?php echo esc_html( Check_Text::type_label( $row['page_type'] ) ); ?></td>
									<td><?php echo esc_html( $fails ? Check_Text::job_label( $fails[0], (int) $row['unanswered'] ) : __( 'Nothing to do', 'nili-ai-shopping-assistant' ) ); ?></td>
									<td class="np-seo-num"><?php echo esc_html( number_format_i18n( (int) $row['asked'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php self::pager( $listing['total'], $page, $base ); ?>
			<?php endif; ?>
			<?php self::scan_button( self::read_when( Scanner::state() ) ); ?>
		</section>
		<?php
	}

	/**
	 * @param int   $total Rows.
	 * @param int   $page  Current page.
	 * @param array $base  View arguments.
	 * @return void
	 */
	private static function pager( $total, $page, array $base ) {
		$last = (int) ceil( $total / Store::PER_PAGE );

		if ( $last < 2 ) {
			return;
		}
		?>
		<nav class="np-seo-pager" aria-label="<?php esc_attr_e( 'More pages', 'nili-ai-shopping-assistant' ); ?>">
			<?php if ( $page > 1 ) : ?>
				<a class="np-seo-filter" href="<?php echo esc_url( Report::view_url( array_merge( $base, array( 'pg' => $page - 1 ) ) ) ); ?>" data-np-seo-link><?php esc_html_e( 'Previous', 'nili-ai-shopping-assistant' ); ?></a>
			<?php endif; ?>
			<span class="np-seo-muted">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: page number, 2: last page number. */
						__( 'Page %1$s of %2$s', 'nili-ai-shopping-assistant' ),
						number_format_i18n( $page ),
						number_format_i18n( $last )
					)
				);
				?>
			</span>
			<?php if ( $page < $last ) : ?>
				<a class="np-seo-filter" href="<?php echo esc_url( Report::view_url( array_merge( $base, array( 'pg' => $page + 1 ) ) ) ); ?>" data-np-seo-link><?php esc_html_e( 'Next', 'nili-ai-shopping-assistant' ); ?></a>
			<?php endif; ?>
		</nav>
		<?php
	}

	/**
	 * @param array $args Query arguments.
	 * @return void
	 */
	private static function page( array $args ) {
		$kind = isset( $args['kind'] ) && 'term' === $args['kind'] ? 'term' : 'post';
		$row  = Store::page( $kind, isset( $args['id'] ) ? (int) $args['id'] : 0 );
		$back = Report::view_url( array( 'seo' => 'pages' ) );
		?>
		<p class="np-seo-back"><a href="<?php echo esc_url( $back ); ?>" data-np-seo-link><?php esc_html_e( 'Back to pages and products', 'nili-ai-shopping-assistant' ); ?></a></p>
		<?php
		if ( ! $row ) {
			?>
			<section class="np-card">
				<p class="np-seo-muted" tabindex="-1" data-np-seo-focus><?php esc_html_e( 'Nili has no record of this page. It may have been removed or unpublished.', 'nili-ai-shopping-assistant' ); ?></p>
			</section>
			<?php

			return;
		}

		$data    = json_decode( (string) $row['data'], true );
		$facts   = is_array( $data ) && isset( $data['f'] ) ? (array) $data['f'] : array();
		$results = is_array( $data ) && isset( $data['r'] ) ? (array) $data['r'] : array();
		$must    = array();
		$worth   = array();
		$passed  = array();
		$open    = array();

		foreach ( $results as $result ) {
			if ( Rules::PASS === $result['state'] ) {
				$passed[] = $result;
			} elseif ( Rules::UNKNOWN === $result['state'] ) {
				$open[] = $result;
			} elseif ( Rules::MUST === $result['level'] ) {
				$must[] = $result;
			} else {
				$worth[] = $result;
			}
		}

		$score = (int) $row['score'];
		$name  = '' === trim( (string) $row['title'] ) ? __( '(no title)', 'nili-ai-shopping-assistant' ) : $row['title'];
		$url   = isset( $facts['url'] ) ? (string) $facts['url'] : '';
		$asks  = '' === $url ? array() : Questions::for_page( $url );
		?>
		<section class="np-card np-seo-hero np-seo-hero--page">
			<?php
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped
			echo self::dial(
				$score,
				sprintf(
					/* translators: %s: score. */
					__( 'Page score %s out of 100', 'nili-ai-shopping-assistant' ),
					number_format_i18n( $score )
				),
				array(
					array(
						'share' => 100,
						'score' => $score,
						'tone'  => 'pages',
					),
				),
				'np-seo-dial--small'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
			?>
			<div class="np-seo-hero__text">
				<h2 tabindex="-1" data-np-seo-focus><?php echo esc_html( $name ); ?></h2>
				<p class="np-seo-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: page type, 2: how long ago it was checked, 3: checks passed, 4: checks run. */
							__( '%1$s. Checked %2$s ago. %3$s of %4$s checks passed.', 'nili-ai-shopping-assistant' ),
							Check_Text::type_sentence( $row['page_type'] ),
							human_time_diff( (int) strtotime( $row['checked_at'] . ' UTC' ) ),
							number_format_i18n( (int) $row['passed'] ),
							number_format_i18n( (int) $row['total'] )
						)
					);
					?>
					<?php
					if ( (int) $row['unchecked'] ) {
						echo esc_html(
							sprintf(
								/* translators: %s: number of checks. */
								_n( '%s could not be checked.', '%s could not be checked.', (int) $row['unchecked'], 'nili-ai-shopping-assistant' ),
								number_format_i18n( (int) $row['unchecked'] )
							)
						);
					}
					?>
				</p>
				<div class="np-seo-pageacts">
					<a class="np-button np-button--primary" href="<?php echo esc_url( self::edit_url( $row, $facts ) ); ?>"><?php echo esc_html( self::edit_label( $row['page_type'] ) ); ?></a>
					<?php if ( '' !== $url ) : ?>
						<a class="np-seo-btn" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View page', 'nili-ai-shopping-assistant' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
		</section>

		<div class="np-seo-split">
			<div class="np-seo-stack">
				<section class="np-card">
					<h3 class="np-seo-group"><?php esc_html_e( 'Must fix', 'nili-ai-shopping-assistant' ); ?> <span><?php echo esc_html( number_format_i18n( count( $must ) ) ); ?></span></h3>
					<?php if ( ! $must ) : ?>
						<p class="np-seo-muted"><?php esc_html_e( 'Nothing here', 'nili-ai-shopping-assistant' ); ?></p>
					<?php endif; ?>
					<?php self::check_list( $must, $facts, 'fault' ); ?>
				</section>
				<section class="np-card">
					<h3 class="np-seo-group"><?php esc_html_e( 'Worth doing', 'nili-ai-shopping-assistant' ); ?> <span><?php echo esc_html( number_format_i18n( count( $worth ) ) ); ?></span></h3>
					<?php if ( ! $worth ) : ?>
						<p class="np-seo-muted"><?php esc_html_e( 'Nothing here', 'nili-ai-shopping-assistant' ); ?></p>
					<?php endif; ?>
					<?php self::check_list( $worth, $facts, 'advice' ); ?>
				</section>
				<section class="np-card">
					<h3 class="np-seo-group"><?php esc_html_e( 'Looks good', 'nili-ai-shopping-assistant' ); ?> <span><?php echo esc_html( number_format_i18n( count( $passed ) ) ); ?></span></h3>
					<?php foreach ( $passed as $result ) : ?>
						<div class="np-seo-check np-seo-check--tight"><span><?php echo esc_html( Check_Text::pass( $result ) ); ?></span><?php echo self::state( 'good', __( 'Passed', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
					<?php endforeach; ?>
				</section>
				<?php if ( $open ) : ?>
					<section class="np-card">
						<h3 class="np-seo-group"><?php esc_html_e( 'Not checked', 'nili-ai-shopping-assistant' ); ?> <span><?php echo esc_html( number_format_i18n( count( $open ) ) ); ?></span></h3>
						<p class="np-seo-muted"><?php echo esc_html( self::open_reason( $facts ) ); ?></p>
						<?php foreach ( $open as $result ) : ?>
							<div class="np-seo-check np-seo-check--tight"><span><?php echo esc_html( Check_Text::unknown( $result ) ); ?></span><?php echo self::state( 'none', __( 'Not checked', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
						<?php endforeach; ?>
					</section>
				<?php endif; ?>
			</div>

			<div class="np-seo-stack">
				<?php self::google_preview( $facts ); ?>
				<section class="np-card">
					<h3><?php esc_html_e( 'What shoppers ask here', 'nili-ai-shopping-assistant' ); ?></h3>
					<?php if ( ! $asks ) : ?>
						<p class="np-seo-muted"><?php esc_html_e( 'Nobody has asked a question on this page yet', 'nili-ai-shopping-assistant' ); ?></p>
					<?php else : ?>
						<?php foreach ( $asks as $ask ) : ?>
							<div class="np-seo-check np-seo-check--tight">
								<span><?php echo esc_html( $ask['q'] ); ?></span>
								<?php echo self::state( $ask['answered'] ? 'good' : 'fault', $ask['answered'] ? __( 'Answered', 'nili-ai-shopping-assistant' ) : __( 'No answer', 'nili-ai-shopping-assistant' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
						<?php endforeach; ?>
						<p class="np-seo-muted">
							<?php
							$good = count( array_filter( array_column( $asks, 'answered' ) ) );

							echo esc_html(
								sprintf(
									/* translators: 1: questions answered, 2: questions shown. */
									_n( 'Answered %1$s of the %2$s most common question from this page.', 'Answered %1$s of the %2$s most common questions from this page.', count( $asks ), 'nili-ai-shopping-assistant' ),
									number_format_i18n( $good ),
									number_format_i18n( count( $asks ) )
								)
							);
							?>
						</p>
					<?php endif; ?>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * @param array  $results Results.
	 * @param array  $facts   Page facts.
	 * @param string $tone    State.
	 * @return void
	 */
	private static function check_list( array $results, array $facts, $tone ) {
		foreach ( $results as $result ) {
			$text = Check_Text::fail( $result, $facts );
			?>
			<div class="np-seo-check">
				<div>
					<strong><?php echo esc_html( $text['title'] ); ?></strong>
					<?php if ( '' !== $text['detail'] ) : ?>
						<p class="np-seo-muted"><?php echo esc_html( $text['detail'] ); ?></p>
					<?php endif; ?>
				</div>
				<?php echo self::state( $tone, $text['tag'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<?php
		}
	}

	/**
	 * @param array $facts Page facts.
	 * @return string
	 */
	private static function open_reason( array $facts ) {
		if ( empty( $facts['shape_read'] ) ) {
			return __( 'This page is built with a page builder, so Nili cannot read all of it. These are left out of the score.', 'nili-ai-shopping-assistant' );
		}

		return __( 'Nili could not read these, so they are left out of the score', 'nili-ai-shopping-assistant' );
	}

	/**
	 * @param array $row   Stored page.
	 * @param array $facts Page facts.
	 * @return string
	 */
	private static function edit_url( array $row, array $facts ) {
		if ( 'category' === $row['page_type'] ) {
			$taxonomy = isset( $facts['taxonomy'] ) ? (string) $facts['taxonomy'] : 'product_cat';

			return add_query_arg(
				array(
					'taxonomy'  => $taxonomy,
					'tag_ID'    => (int) $row['post_id'],
					'post_type' => 'product_cat' === $taxonomy ? 'product' : 'post',
				),
				admin_url( 'term.php' )
			);
		}

		return admin_url( 'post.php?post=' . (int) $row['post_id'] . '&action=edit' );
	}

	/**
	 * @param string $type Page type.
	 * @return string
	 */
	private static function edit_label( $type ) {
		$labels = array(
			'product'  => __( 'Edit this product', 'nili-ai-shopping-assistant' ),
			'post'     => __( 'Edit this post', 'nili-ai-shopping-assistant' ),
			'category' => __( 'Edit this category', 'nili-ai-shopping-assistant' ),
		);

		return isset( $labels[ $type ] ) ? $labels[ $type ] : __( 'Edit this page', 'nili-ai-shopping-assistant' );
	}

	/**
	 * @param array $facts Page facts.
	 * @return void
	 */
	private static function google_preview( array $facts ) {
		$url   = isset( $facts['url'] ) ? (string) $facts['url'] : '';
		$parts = wp_parse_url( $url );
		$crumb = array( isset( $parts['host'] ) ? $parts['host'] : '' );

		foreach ( array_filter( explode( '/', isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '' ) ) as $piece ) {
			$crumb[] = $piece;
		}

		$title = isset( $facts['title'] ) ? (string) $facts['title'] : '';
		$desc  = isset( $facts['description'] ) ? (string) $facts['description'] : '';
		$from  = Meta_Reader::label( isset( $facts['title_from'] ) ? $facts['title_from'] : '' );
		?>
		<section class="np-card">
			<h3><?php esc_html_e( 'How it looks on Google', 'nili-ai-shopping-assistant' ); ?></h3>
			<div class="np-seo-google" dir="auto">
				<p class="np-seo-google__url"><?php echo esc_html( implode( ' > ', $crumb ) ); ?></p>
				<p class="np-seo-google__title"><?php echo esc_html( '' === $title ? __( '(no title)', 'nili-ai-shopping-assistant' ) : $title ); ?></p>
				<p class="np-seo-google__desc">
					<?php if ( '' === $desc ) : ?>
						<?php esc_html_e( 'No description set. Google will pick some text from the page.', 'nili-ai-shopping-assistant' ); ?>
					<?php else : ?>
						<?php echo esc_html( $desc ); ?>
					<?php endif; ?>
				</p>
			</div>
			<p class="np-seo-muted">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: name of the plugin or WordPress. */
						__( 'Title read from %s. Nili never changes what your SEO plugin sets.', 'nili-ai-shopping-assistant' ),
						$from
					)
				);
				?>
			</p>
			<?php if ( '' !== $desc ) : ?>
				<p class="np-seo-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: name of the plugin. */
							__( 'Search description read from %s', 'nili-ai-shopping-assistant' ),
							Meta_Reader::label( isset( $facts['desc_from'] ) ? $facts['desc_from'] : '' )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $facts['hidden_from'] ) && Meta_Reader::WORDPRESS !== $facts['hidden_from'] ) : ?>
				<p class="np-seo-muted">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: name of the plugin. */
							__( 'Whether this page is hidden from Google was read from %s', 'nili-ai-shopping-assistant' ),
							Meta_Reader::label( $facts['hidden_from'] )
						)
					);
					?>
				</p>
			<?php endif; ?>
		</section>
		<?php
	}
}
