<?php

namespace Nili;

use Nili\Knowledge\Health_Check;
use Nili\Seo\Classifier;

defined( 'ABSPATH' ) || exit;

class Alerts {

	const HOOK = 'nili_alerts_check';

	const OPTION = 'nili_alerts';

	const TOPIC_SHOPPERS = 5;

	const COUPON_QUESTIONS = 3;

	const BUSY_DAY = 10;

	const NEARLY = 0.8;

	const KEEP_OPEN_DAYS = 7;

	const KEEP_HISTORY_DAYS = 40;

	const ROW_LIMIT = 2000;

	const COUPON_WORDS = '/\b(?:discounts?|coupons?|promo|promos|vouchers?|codes?|c[oó]digos?|cup[oó]n(?:es)?|cupom|cupons|desconto|descuento|gutschein\w*|rabatt\w*|r[eé]duction|remise|sconto|korting\w*|kod\w*|indirim\w*|kupon\w*)\b|クーポン|割引|优惠|折扣|كود|كوبون|خصم|کد تخفیف/iu';

	const BROKEN_WORDS = '/\b(?:not|doesn\'?t|does not|didn\'?t|did not|isn\'?t|is not|won\'?t|will not|wont|can\'?t|cannot|couldn\'?t|could not)\s+(?:\w+\s+){0,2}?(?:work|works|working|apply|applied|applying|accepted|valid|go through|be used|use)\b|\b(?:invalid|expired|rejected|declined|error|broken)\b|no funciona|no es v[aá]lid|ne (?:fonctionne|marche) pas|funktioniert nicht|ungültig|non funziona|não funciona|inv[aá]lid|çalışmıyor|geçersiz|无效|不能用|使えない|無効|لا يعمل|کار نمی/iu';

	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function enabled() {
		return (bool) Settings::get( 'alerts_enabled' );
	}

	public static function schedule() {
		$next = wp_next_scheduled( self::HOOK );

		if ( self::enabled() && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		} elseif ( ! self::enabled() && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	public static function run( $now = 0 ) {
		if ( ! self::enabled() ) {
			return array();
		}

		$now    = $now ? (int) $now : time();
		$raised = self::raise( self::detect( self::gather( $now ) ), $now );

		self::mail( $now );

		return $raised;
	}

	public static function gather( $now ) {
		global $wpdb;

		$table = Activator::table( 'interactions' );
		$day   = gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS );
		$week  = gmdate( 'Y-m-d H:i:s', $now - 8 * DAY_IN_SECONDS );
		$own   = 'nilicloud' !== Settings::get( 'provider' );

		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT id, question, grounded, session_id, visitor_hash FROM {$table} WHERE created_at >= %s ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$day,
				self::ROW_LIMIT
			),
			ARRAY_A
		);

		$before = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND created_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$week,
				$day
			)
		);

		$missed = array();
		$coupon = 0;

		foreach ( $rows as $row ) {
			$question = (string) ( $row['question'] ?? '' );

			if ( self::coupon_trouble( $question ) ) {
				++$coupon;
			}

			if ( 0 !== (int) ( $row['grounded'] ?? 1 ) ) {
				continue;
			}

			$topic = self::topic_of( $question );

			if ( '' === $topic ) {
				continue;
			}

			$missed[ $topic ][ Interactions::shopper_key( $row ) ] = true;
		}

		$logging = Interactions::enabled();
		$facts   = array(
			'missed'    => array_map( 'count', $missed ),
			'coupon'    => $coupon,
			'recent'    => count( $rows ),
			'week'      => $before,
			'last'      => (int) Interactions::last_at(),
			'logging'   => $logging,
			'off'       => (bool) Settings::get( 'kill_switch' ),
			'allowance' => $own ? 0 : (int) Settings::get( 'cloud_allowance' ),
			'used'      => $own ? 0 : (int) Settings::get( 'cloud_used' ),
			'month'     => gmdate( 'Y-m', $now ),
			'problems'  => self::problems( $now ),
		);

		if ( ! $logging ) {
			$quiet = self::quietly( array( Status_Check::class, 'activity' ), array( $now, false ), array() );

			$facts['recent']    = (int) ( $quiet['recent'] ?? 0 );
			$facts['week']      = (int) ( $quiet['week'] ?? 0 );
			$facts['quiet_key'] = (string) ( $quiet['quiet_key'] ?? '' );
		}

		return $facts;
	}

	public static function problems( $now ) {
		$facts = self::quietly( array( Status_Check::class, 'gather' ), array( $now ), null );

		if ( ! is_array( $facts ) ) {
			return array();
		}

		return (array) self::quietly( array( Status_Check::class, 'detect' ), array( $facts ), array() );
	}

	private static function quietly( $callback, array $args, $fallback ) {
		if ( ! is_callable( $callback ) ) {
			return $fallback;
		}

		try {
			$value = call_user_func_array( $callback, $args );
		} catch ( \Throwable $e ) {
			return $fallback;
		}

		return null === $value ? $fallback : $value;
	}

	public static function detect( array $facts ) {
		$facts = array_merge(
			array(
				'missed'    => array(),
				'coupon'    => 0,
				'recent'    => 0,
				'week'      => 0,
				'last'      => 0,
				'logging'   => true,
				'off'       => false,
				'allowance' => 0,
				'used'      => 0,
				'month'     => '',
				'problems'  => array(),
				'quiet_key' => '',
			),
			$facts
		);

		$found  = array();
		$labels = self::topic_labels();

		foreach ( (array) $facts['problems'] as $problem ) {
			if ( ! is_array( $problem ) || empty( $problem['email'] ) || '' === (string) ( $problem['key'] ?? '' ) ) {
				continue;
			}

			$found[] = array(
				'key'    => (string) $problem['key'],
				'repeat' => 0,
				'rule'   => (string) ( $problem['id'] ?? 'problem' ),
				'text'   => (string) ( $problem['label'] ?? '' ),
				'detail' => (string) ( $problem['detail'] ?? '' ),
				'button' => (string) ( $problem['button'] ?? '' ),
				'tab'    => '' !== (string) ( $problem['tab'] ?? '' ) ? (string) $problem['tab'] : 'overview',
				'notice' => false,
			);
		}

		foreach ( (array) $facts['missed'] as $topic => $shoppers ) {
			$shoppers = (int) $shoppers;

			if ( $shoppers < self::TOPIC_SHOPPERS ) {
				continue;
			}

			$topic   = sanitize_key( (string) $topic );
			$found[] = array(
				'key'    => 'missed-' . $topic,
				'repeat' => DAY_IN_SECONDS,
				'rule'   => 'missed',
				'text'   => sprintf(
					/* translators: 1: number of shoppers, 2: a subject such as Delivery and shipping. */
					__( 'In the last day, %1$s shoppers asked something Nili could not answer on one subject: %2$s.', 'nili-ai-shopping-assistant' ),
					number_format_i18n( $shoppers ),
					isset( $labels[ $topic ] ) ? $labels[ $topic ] : $topic
				),
				'button' => __( 'See the questions', 'nili-ai-shopping-assistant' ),
				'tab'    => 'questions',
			);
		}

		if ( (int) $facts['coupon'] >= self::COUPON_QUESTIONS ) {
			$found[] = array(
				'key'    => 'coupon',
				'repeat' => DAY_IN_SECONDS,
				'rule'   => 'coupon',
				'text'   => sprintf(
					/* translators: %s: number of questions. */
					__( 'In the last day, %s questions said a discount code did not work. It may be worth checking your coupons.', 'nili-ai-shopping-assistant' ),
					number_format_i18n( (int) $facts['coupon'] )
				),
				'button' => __( 'See the questions', 'nili-ai-shopping-assistant' ),
				'tab'    => 'questions',
			);
		}

		$average = (int) floor( (int) $facts['week'] / 7 );

		if ( ! $facts['off'] && 0 === (int) $facts['recent'] && $average >= self::BUSY_DAY ) {
			$found[] = array(
				'key'    => '' !== (string) $facts['quiet_key'] ? (string) $facts['quiet_key'] : 'quiet-' . (int) $facts['last'],
				'repeat' => 0,
				'rule'   => 'quiet',
				'text'   => sprintf(
					/* translators: %s: usual number of answers a day. */
					__( 'Nili has not answered anyone for a day. It usually answers about %s a day.', 'nili-ai-shopping-assistant' ),
					number_format_i18n( $average )
				),
				'button' => __( 'See recent problems', 'nili-ai-shopping-assistant' ),
				'tab'    => 'advanced',
			);
		}

		$allowance = (int) $facts['allowance'];
		$used      = (int) $facts['used'];
		$month     = (string) $facts['month'];

		if ( $allowance > 0 && $used >= $allowance ) {
			$found[] = array(
				'key'    => 'used-100-' . $month,
				'covers' => array( 'used-80-' . $month ),
				'repeat' => 0,
				'rule'   => 'used_all',
				'text'   => __( 'All of this month\'s answers are used. Nili stops answering until next month or a bigger plan.', 'nili-ai-shopping-assistant' ),
				'button' => __( 'See plans', 'nili-ai-shopping-assistant' ),
				'tab'    => 'overview',
			);
		} elseif ( $allowance > 0 && $used >= $allowance * self::NEARLY ) {
			$found[] = array(
				'key'    => 'used-80-' . $month,
				'repeat' => 0,
				'rule'   => 'used_most',
				'text'   => sprintf(
					/* translators: 1: answers used, 2: monthly allowance. */
					__( 'You have used %1$s of this month\'s %2$s answers.', 'nili-ai-shopping-assistant' ),
					number_format_i18n( $used ),
					number_format_i18n( $allowance )
				),
				'button' => __( 'See plans', 'nili-ai-shopping-assistant' ),
				'tab'    => 'overview',
			);
		}

		return $found;
	}

	public static function raise( array $found, $now = 0 ) {
		$now    = $now ? (int) $now : time();
		$state  = self::state();
		$raised = array();

		foreach ( $found as $alert ) {
			$key  = (string) ( $alert['key'] ?? '' );
			$last = (int) ( $state['history'][ $key ] ?? 0 );

			if ( '' === $key || ( $last && ( 0 === (int) $alert['repeat'] || $now - $last < (int) $alert['repeat'] ) ) ) {
				continue;
			}

			$id = sanitize_key( (string) $alert['rule'] ) . '-' . substr( md5( $key . '|' . $now ), 0, 10 );

			$state['history'][ $key ] = $now;

			foreach ( (array) ( $alert['covers'] ?? array() ) as $covered ) {
				$state['history'][ (string) $covered ] = $now;
			}

			$state['open'][ $id ] = array(
				'id'        => $id,
				'rule'      => (string) $alert['rule'],
				'text'      => (string) $alert['text'],
				'detail'    => (string) ( $alert['detail'] ?? '' ),
				'button'    => (string) $alert['button'],
				'tab'       => sanitize_key( (string) $alert['tab'] ),
				'notice'    => ! isset( $alert['notice'] ) || (bool) $alert['notice'],
				'at'        => $now,
				'emailed'   => 0,
				'dismissed' => 0,
			);

			$raised[] = $state['open'][ $id ];
		}

		self::save( self::tidy( $state, $now ) );

		return $raised;
	}

	public static function open( $now = 0 ) {
		$now   = $now ? (int) $now : time();
		$state = self::state();
		$open  = array();

		foreach ( $state['open'] as $alert ) {
			if ( empty( $alert['dismissed'] ) && $now - (int) $alert['at'] < self::KEEP_OPEN_DAYS * DAY_IN_SECONDS ) {
				$open[] = $alert;
			}
		}

		usort(
			$open,
			static function ( $a, $b ) {
				return (int) $b['at'] <=> (int) $a['at'];
			}
		);

		return $open;
	}

	public static function dismiss( $id ) {
		$id    = sanitize_key( (string) $id );
		$state = self::state();

		if ( '' === $id || ! isset( $state['open'][ $id ] ) ) {
			return false;
		}

		$state['open'][ $id ]['dismissed'] = time();

		self::save( $state );

		return true;
	}

	public static function mail( $now = 0 ) {
		$now   = $now ? (int) $now : time();
		$today = gmdate( 'Y-m-d', $now );
		$state = self::state();

		if ( $today === $state['mailed'] || ! self::enabled() ) {
			return false;
		}

		$fresh = array();

		foreach ( self::open( $now ) as $alert ) {
			if ( empty( $alert['emailed'] ) ) {
				$fresh[] = $alert;
			}
		}

		if ( ! $fresh ) {
			return false;
		}

		$sent = (bool) wp_mail(
			(string) get_option( 'admin_email' ),
			self::subject(),
			self::email_html( $fresh ),
			array( 'Content-Type: text/html; charset=UTF-8' )
		);

		if ( ! $sent ) {
			return false;
		}

		$state = self::state();

		foreach ( $fresh as $alert ) {
			if ( isset( $state['open'][ $alert['id'] ] ) ) {
				$state['open'][ $alert['id'] ]['emailed'] = $now;
			}
		}

		$state['mailed'] = $today;

		self::save( $state );

		return true;
	}

	public static function subject() {
		return sprintf(
			/* translators: %s: store name. */
			__( 'Nili noticed something on %s', 'nili-ai-shopping-assistant' ),
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES )
		);
	}

	public static function email_html( array $alerts ) {
		$items = '';

		foreach ( $alerts as $alert ) {
			$detail = (string) ( $alert['detail'] ?? '' );
			$items .= '<li style="margin:0 0 10px">' . ( '' !== $detail ? '<strong>' . esc_html( (string) $alert['text'] ) . '</strong><br />' . esc_html( $detail ) : esc_html( (string) $alert['text'] ) ) . '</li>';
		}

		return '<!doctype html><html><body style="margin:0;padding:24px;background:#f6f6f4;font-family:Arial,Helvetica,sans-serif;color:#1d1d1b;font-size:15px;line-height:1.5">'
			. '<div style="max-width:560px;margin:0 auto;background:#ffffff;padding:24px;border:1px solid #e4e4df">'
			. '<h1 style="font-size:19px;margin:0 0 16px">' . esc_html__( 'Something unusual happened in your store', 'nili-ai-shopping-assistant' ) . '</h1>'
			. '<ul style="padding-left:20px;margin:0 0 20px">' . $items . '</ul>'
			. '<p style="margin:0 0 20px"><a href="' . esc_url( self::screen_url() ) . '" style="color:#1d1d1b;font-weight:bold">' . esc_html__( 'Open Nili', 'nili-ai-shopping-assistant' ) . '</a></p>'
			. '<p style="margin:0;color:#6b6b66;font-size:13px">' . esc_html__( 'You get this because "Tell me when something unusual happens" is on in Nili, under Settings, Advanced.', 'nili-ai-shopping-assistant' ) . '</p>'
			. '</div></body></html>';
	}

	public static function screen_url() {
		return admin_url( 'admin.php?page=nili' );
	}

	public static function render_notice() {
		if ( ! self::enabled() ) {
			return;
		}

		$alerts = array_values(
			array_filter(
				self::open(),
				static function ( $alert ) {
					return ! isset( $alert['notice'] ) || (bool) $alert['notice'];
				}
			)
		);

		if ( ! $alerts ) {
			return;
		}
		?>
		<div class="np-alerts" data-np-alerts>
			<?php foreach ( $alerts as $alert ) : ?>
				<div class="np-notice np-alert" data-np-alert="<?php echo esc_attr( $alert['id'] ); ?>">
					<span class="np-alert__text"><?php echo esc_html( $alert['text'] ); ?></span>
					<?php if ( '' !== $alert['tab'] && '' !== $alert['button'] ) : ?>
						<button type="button" class="np-button np-button--ghost" data-np-goto-tab="<?php echo esc_attr( $alert['tab'] ); ?>"><?php echo esc_html( $alert['button'] ); ?></button>
					<?php endif; ?>
					<button type="button" class="np-alert__close" data-np-alert-dismiss aria-label="<?php esc_attr_e( 'Dismiss', 'nili-ai-shopping-assistant' ); ?>">&times;</button>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	public static function coupon_trouble( $text ) {
		$text = (string) $text;

		return '' !== $text && preg_match( self::COUPON_WORDS, $text ) && preg_match( self::BROKEN_WORDS, $text );
	}

	public static function topic_of( $text ) {
		if ( ! class_exists( Classifier::class ) ) {
			return '';
		}

		return (string) Classifier::topic_of( (string) $text );
	}

	public static function topic_labels() {
		$labels = array();

		if ( class_exists( Health_Check::class ) ) {
			foreach ( Health_Check::topics() as $key => $topic ) {
				$labels[ $key ] = (string) $topic['label'];
			}
		}

		return $labels;
	}

	public static function first_win_seen() {
		return self::state()['first_win'] > 0;
	}

	public static function mark_first_win( $now = 0 ) {
		$state              = self::state();
		$state['first_win'] = $now ? (int) $now : time();

		self::save( $state );
	}

	public static function first_win( $product, $now = 0 ) {
		$now = $now ? (int) $now : time();

		if ( ! self::enabled() || self::first_win_seen() ) {
			return false;
		}

		self::mark_first_win( $now );

		$raised = self::raise(
			array(
				array(
					'key'    => 'first-win',
					'repeat' => 0,
					'rule'   => 'first_win',
					'text'   => sprintf(
						/* translators: %s: what was bought, such as the Linen Shirt. */
						__( 'A shopper who talked to Nili just bought %s. You will see every sale like this on Nili\'s Home screen.', 'nili-ai-shopping-assistant' ),
						(string) $product
					),
					'button' => '',
					'tab'    => 'overview',
					'notice' => false,
				),
			),
			$now
		);

		return (bool) $raised;
	}

	private static function state() {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			'open'      => isset( $state['open'] ) && is_array( $state['open'] ) ? $state['open'] : array(),
			'history'   => isset( $state['history'] ) && is_array( $state['history'] ) ? $state['history'] : array(),
			'mailed'    => isset( $state['mailed'] ) ? (string) $state['mailed'] : '',
			'first_win' => isset( $state['first_win'] ) ? (int) $state['first_win'] : 0,
		);
	}

	private static function tidy( array $state, $now ) {
		foreach ( $state['open'] as $id => $alert ) {
			if ( $now - (int) $alert['at'] >= self::KEEP_OPEN_DAYS * DAY_IN_SECONDS ) {
				unset( $state['open'][ $id ] );
			}
		}

		foreach ( $state['history'] as $key => $at ) {
			if ( $now - (int) $at >= self::KEEP_HISTORY_DAYS * DAY_IN_SECONDS ) {
				unset( $state['history'][ $key ] );
			}
		}

		return $state;
	}

	private static function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}
}
