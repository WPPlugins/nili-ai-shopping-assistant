<?php
/**
 * @package Nili
 */

namespace Nili\Seo;

use Nili\Admin\Home_Summary;
use Nili\Alerts;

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

		return (bool) wp_mail( (string) get_option( 'admin_email' ), self::subject(), self::body(), array( 'Content-Type: text/html; charset=UTF-8' ) );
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
	 * @param array|null $home   Home summary.
	 * @param array|null $alerts Open alerts.
	 * @param array|null $report Store report.
	 * @return string
	 */
	public static function body( $home = null, $alerts = null, $report = null ) {
		$home    = is_array( $home ) ? $home : Home_Summary::get();
		$alerts  = is_array( $alerts ) ? $alerts : ( class_exists( Alerts::class ) && Alerts::enabled() ? Alerts::open() : array() );
		$report  = is_array( $report ) ? $report : self::report();
		$results = isset( $home['results'] ) && is_array( $home['results'] ) ? $home['results'] : array();
		$todo    = isset( $home['todo'] ) && is_array( $home['todo'] ) ? array_slice( array_filter( $home['todo'], 'is_array' ), 0, 3 ) : array();
		$did     = isset( $home['activity'] ) && is_array( $home['activity'] ) ? $home['activity'] : array();
		$blocks  = array( self::want_block( $home, $results ) );

		if ( ! empty( $results['has_shop'] ) ) {
			$orders   = (int) ( $results['sales_orders'] ?? 0 );
			$blocks[] = self::block(
				__( 'Sales after a chat, this month', 'nili-ai-shopping-assistant' ),
				'<p style="margin:0;font-size:22px;font-weight:bold">' . esc_html( self::plain( (string) ( $results['sales_html'] ?? '' ) ) ) . '</p>'
				. '<p style="margin:4px 0 0;color:#6b6b66">' . esc_html(
					sprintf(
						/* translators: %s: number of orders. */
						_n( '%s order', '%s orders', $orders, 'nili-ai-shopping-assistant' ),
						number_format_i18n( $orders )
					)
				) . '</p>'
			);
		}

		$wins = self::wins( $home );

		if ( $wins ) {
			$items = '';

			foreach ( $wins as $win ) {
				$items .= '<li style="margin:0 0 8px">' . esc_html( (string) $win['text'] ) . '</li>';
			}

			$blocks[] = self::block( __( 'Recent sales after a chat', 'nili-ai-shopping-assistant' ), '<ul style="margin:0;padding-left:20px">' . $items . '</ul>' );
		}

		if ( $todo ) {
			$items = '';

			foreach ( $todo as $item ) {
				$items .= '<li style="margin:0 0 8px">' . esc_html( (string) ( $item['text'] ?? '' ) ) . '</li>';
			}

			$todo_html = '<ol style="margin:0;padding-left:20px">' . $items . '</ol>';
		} else {
			$todo_html = '<p style="margin:0">' . esc_html__( 'Nothing needs you this week.', 'nili-ai-shopping-assistant' ) . '</p>';
		}

		$blocks[] = self::block( __( 'Three things to do this week', 'nili-ai-shopping-assistant' ), $todo_html );

		$blocks[] = self::block(
			__( 'What Nili did this week', 'nili-ai-shopping-assistant' ),
			self::rows(
				array(
					__( 'Added to baskets', 'nili-ai-shopping-assistant' )  => (int) ( $did['basket_add'] ?? 0 ),
					__( 'Orders checked', 'nili-ai-shopping-assistant' )    => (int) ( $did['order_check'] ?? 0 ),
					__( 'Suggestions taken', 'nili-ai-shopping-assistant' ) => (int) ( $did['suggestion'] ?? 0 ),
					__( 'Passed to you', 'nili-ai-shopping-assistant' )     => (int) ( $did['handoff'] ?? 0 ),
				)
			)
		);

		if ( $alerts ) {
			$items = '';

			foreach ( $alerts as $alert ) {
				$detail = (string) ( $alert['detail'] ?? '' );
				$items .= '<li style="margin:0 0 8px">' . esc_html( (string) ( $alert['text'] ?? '' ) ) . ( '' !== $detail ? '<br />' . esc_html( $detail ) : '' ) . '</li>';
			}

			$blocks[] = self::block( __( 'Something unusual', 'nili-ai-shopping-assistant' ), '<ul style="margin:0;padding-left:20px">' . $items . '</ul>' );
		}

		if ( null !== ( $report['score'] ?? null ) ) {
			$score = sprintf(
				/* translators: 1: score out of 100, 2: grade words. */
				__( 'Store score: %1$s out of 100 (%2$s).', 'nili-ai-shopping-assistant' ),
				number_format_i18n( (int) $report['score'] ),
				(string) ( $report['grade'] ?? '' )
			);

			if ( null !== ( $report['change'] ?? null ) ) {
				$score .= ' ' . self::change_line( (int) $report['change'] ) . '.';
			}

			$blocks[] = self::block( __( 'Your store in search', 'nili-ai-shopping-assistant' ), '<p style="margin:0">' . esc_html( $score ) . '</p>' );
		}

		return '<!doctype html><html><body style="margin:0;padding:24px;background:#f6f6f4;font-family:Arial,Helvetica,sans-serif;color:#1d1d1b;font-size:15px;line-height:1.5">'
			. '<div style="max-width:560px;margin:0 auto;background:#ffffff;padding:24px;border:1px solid #e4e4df">'
			. '<h1 style="font-size:20px;margin:0 0 20px">' . esc_html( self::subject() ) . '</h1>'
			. implode( '', $blocks )
			. '<p style="margin:24px 0 0"><a href="' . esc_url( admin_url( 'admin.php?page=nili' ) ) . '" style="color:#1d1d1b;font-weight:bold">' . esc_html__( 'Open Nili', 'nili-ai-shopping-assistant' ) . '</a></p>'
			. '<p style="margin:12px 0 0;color:#6b6b66;font-size:13px">' . esc_html__( 'You get this each Monday because you asked for it in Nili. You can turn it off there.', 'nili-ai-shopping-assistant' ) . '</p>'
			. '</div></body></html>';
	}

	public static function want_block( array $home, array $results ) {
		$wanted = isset( $home['wanted'] ) && is_array( $home['wanted'] ) ? array_slice( array_filter( $home['wanted'], 'is_array' ), 0, 3 ) : array();
		$reach  = isset( $home['reach'] ) && is_array( $home['reach'] ) ? $home['reach'] : array();
		$missed = max( 0, (int) ( $results['unanswered_week'] ?? 0 ) );
		$html   = self::rows(
			array(
				__( 'Answered', 'nili-ai-shopping-assistant' )         => max( 0, (int) ( $results['answered_week'] ?? 0 ) ),
				__( 'Could not answer', 'nili-ai-shopping-assistant' ) => $missed,
			)
		);

		if ( ! empty( $results['has_shop'] ) && $wanted ) {
			$items = '';

			foreach ( $wanted as $row ) {
				$why    = 'not_offered' === ( $row['why'] ?? '' ) ? __( 'you do not sell this', 'nili-ai-shopping-assistant' ) : __( 'sold out', 'nili-ai-shopping-assistant' );
				$count  = (int) ( $row['count'] ?? 0 );
				$times  = sprintf(
					/* translators: %s: number of times. */
					_n( 'asked %s time', 'asked %s times', $count, 'nili-ai-shopping-assistant' ),
					number_format_i18n( $count )
				);
				$items .= '<li style="margin:0 0 6px">' . esc_html( (string) ( $row['store'] ?? '' ) ) . ' <span style="color:#6b6b66">(' . esc_html( $why . ', ' . $times ) . ')</span></li>';
			}

			$html .= self::sub( __( 'Asked for, but not available', 'nili-ai-shopping-assistant' ) ) . '<ul style="margin:0;padding-left:20px">' . $items . '</ul>';
		}

		if ( $missed > 0 ) {
			$html .= '<p style="margin:12px 0 0"><a href="' . esc_url( admin_url( 'admin.php?page=nili#questions' ) ) . '" style="color:#1d1d1b;font-weight:bold">' . esc_html__( 'See the questions Nili could not answer', 'nili-ai-shopping-assistant' ) . '</a></p>';
		}

		if ( (int) ( $reach['views'] ?? 0 ) > 0 ) {
			$html .= '<p style="margin:12px 0 0;color:#6b6b66">' . esc_html(
				sprintf(
					/* translators: 1: number of pages, 2: number of times opened. */
					__( 'Nili appeared on about %1$s pages and shoppers opened it %2$s times.', 'nili-ai-shopping-assistant' ),
					number_format_i18n( (int) $reach['views'] ),
					number_format_i18n( (int) ( $reach['opens'] ?? 0 ) )
				)
			) . '</p>';
		}

		return self::block( __( 'What your shoppers want this week', 'nili-ai-shopping-assistant' ), $html );
	}

	private static function sub( $title ) {
		return '<p style="margin:12px 0 4px;color:#6b6b66;font-size:13px;font-weight:bold">' . esc_html( $title ) . '</p>';
	}

	public static function wins( $home, $now = 0 ) {
		$now  = $now ? (int) $now : time();
		$home = is_array( $home ) ? $home : array();

		if ( empty( $home['results']['has_shop'] ) || empty( $home['wins']['logging'] ) ) {
			return array();
		}

		$wins = array();

		foreach ( (array) ( $home['wins']['items'] ?? array() ) as $win ) {
			if ( is_array( $win ) && '' !== (string) ( $win['text'] ?? '' ) && (int) ( $win['at'] ?? 0 ) >= $now - 7 * DAY_IN_SECONDS ) {
				$wins[] = $win;
			}
		}

		return array_slice( $wins, 0, 3 );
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

	private static function report() {
		try {
			$report = Report::build();
		} catch ( \Throwable $e ) {
			return array();
		}

		return is_array( $report ) ? $report : array();
	}

	private static function block( $title, $html ) {
		return '<div style="margin:0 0 20px;padding:0 0 16px;border-bottom:1px solid #e4e4df">'
			. '<h2 style="font-size:15px;margin:0 0 8px;color:#1d1d1b">' . esc_html( $title ) . '</h2>'
			. $html
			. '</div>';
	}

	private static function rows( array $rows ) {
		$html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse">';

		foreach ( $rows as $label => $count ) {
			$html .= '<tr><td style="padding:4px 0">' . esc_html( (string) $label ) . '</td><td style="padding:4px 0;text-align:right;font-weight:bold">' . esc_html( number_format_i18n( (int) $count ) ) . '</td></tr>';
		}

		return $html . '</table>';
	}

	private static function plain( $html ) {
		return trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );
	}
}
