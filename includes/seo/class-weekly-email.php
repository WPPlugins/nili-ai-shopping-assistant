<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

defined( 'ABSPATH' ) || exit;

class Weekly_Email {

	const OPTION = 'nili_seo_weekly_email';

	const HOOK = 'nili_seo_weekly';

	/**
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'send' ) );
	}

	/**
	 * @return bool
	 */
	public static function enabled() {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * @param bool $on Whether to send it.
	 * @return bool
	 */
	public static function set( $on ) {
		update_option( self::OPTION, $on ? 1 : 0, false );
		wp_clear_scheduled_hook( self::HOOK );

		if ( $on ) {
			self::schedule();
		}

		return (bool) $on;
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( self::enabled() && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( self::next_monday(), 'weekly', self::HOOK );
		}
	}

	/**
	 * @return int
	 */
	public static function next_monday() {
		return ( new \DateTimeImmutable( 'next monday 08:00', wp_timezone() ) )->getTimestamp();
	}

	/**
	 * @return bool
	 */
	public static function send() {
		if ( ! self::enabled() ) {
			return false;
		}

		return (bool) wp_mail( (string) get_option( 'admin_email' ), self::subject(), self::body() );
	}

	/**
	 * @return string
	 */
	public static function subject() {
		return sprintf(
			/* translators: %s: store name. */
			__( 'Your weekly store report for %s', 'nili-ai-shopping-assistant' ),
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
		);
	}

	/**
	 * @return string
	 */
	public static function body() {
		$report = Report::build();
		$lines  = array();

		if ( null === $report['score'] ) {
			$lines[] = __( 'Nili has not finished reading your store yet.', 'nili-ai-shopping-assistant' );
		} else {
			$lines[] = sprintf(
				/* translators: 1: score out of 100, 2: grade words. */
				__( 'Store score: %1$s out of 100 (%2$s).', 'nili-ai-shopping-assistant' ),
				number_format_i18n( (int) $report['score'] ),
				$report['grade']
			);
		}

		if ( null !== $report['change'] ) {
			$lines[] = self::change_line( (int) $report['change'] );
		}

		$fresh = self::new_groups( $report['asked'] ? $report['asked']['gaps'] : array() );

		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: number of new groups of questions. */
			_n( '%s new question this week had no answer.', '%s new questions this week had no answer.', count( $fresh ), 'nili-ai-shopping-assistant' ),
			number_format_i18n( count( $fresh ) )
		);

		foreach ( array_slice( $fresh, 0, 5 ) as $gap ) {
			$lines[] = '- ' . Jobs::quote( $gap['q'] );
		}

		$jobs = Jobs::build(
			$report['checks'],
			$report['asked'] ? $report['asked']['gaps'] : array(),
			$report['hidden'],
			'' !== Meta_Reader::active()
		);

		if ( $jobs ) {
			$lines[] = '';
			$lines[] = sprintf(
				/* translators: %s: the most useful job to do next. */
				__( 'Next job: %s', 'nili-ai-shopping-assistant' ),
				$jobs[0]['title']
			);
			$lines[] = $jobs[0]['why'];

			if ( ! empty( $jobs[0]['quote'] ) ) {
				$lines[] = $jobs[0]['quote'];
			}
		}

		$lines[] = '';
		$lines[] = sprintf(
			/* translators: %s: link to the report. */
			__( 'See the full report: %s', 'nili-ai-shopping-assistant' ),
			Report::view_url( array() )
		);

		return implode( "\n", $lines );
	}

	/**
	 * @param int $change Points.
	 * @return string
	 */
	public static function change_line( $change ) {
		if ( $change > 0 ) {
			/* translators: %s: points. */
			return sprintf( __( 'Up %s since last week', 'nili-ai-shopping-assistant' ), number_format_i18n( $change ) );
		}

		if ( $change < 0 ) {
			/* translators: %s: points. */
			return sprintf( __( 'Down %s since last week', 'nili-ai-shopping-assistant' ), number_format_i18n( abs( $change ) ) );
		}

		return __( 'No change since last week', 'nili-ai-shopping-assistant' );
	}

	/**
	 * @param array $gaps Question groups.
	 * @return array
	 */
	private static function new_groups( array $gaps ) {
		$since = time() - WEEK_IN_SECONDS;

		return array_values(
			array_filter(
				$gaps,
				static function ( $gap ) use ( $since ) {
					return (int) $gap['first'] >= $since;
				}
			)
		);
	}
}
