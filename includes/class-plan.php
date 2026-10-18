<?php
/**
 * What this site's plan allows.
 *
 * One place to ask, so a feature gate is never a scattered comparison against
 * a plan name. Plans get re-cut; the question "may this site do X" does not.
 *
 * The list of features is not computed here. It arrives from the service, is
 * stored by Nili\Providers\NiliCloud_Provider on every successful status call,
 * and is read back below. That split matters: the plugin never decides what a
 * plan includes, so re-pricing is a deploy of the service rather than an update
 * every merchant has to install.
 *
 * @package Nili
 */

namespace Nili;

defined( 'ABSPATH' ) || exit;

/**
 * Plan capability lookup.
 */
class Plan {

	/** Weekly question report and the unanswered-question worklist. */
	const REPORTS = 'reports';

	/** Shop Health worklist. */
	const HEALTH = 'health';

	/** Handing an unanswered question to a person. */
	const HANDOFF = 'handoff';

	/** White label: the widget carries no Nili badge. Kept only so a status
	 *  payload that still names it is understood and ignored; see allows(). */
	const UNBADGED = 'unbadged';

	/**
	 * Features that run on the shop's own server, from the shop's own data, and
	 * are therefore free on every install.
	 *
	 * The report, the worklist and Shop Health read the interaction log and the
	 * knowledge base that already live in this site's own database, and compute
	 * the answer here. Handing an unanswered question to a person is a single
	 * message. None of this runs on our service or costs us anything to provide,
	 * so none of it is gated: a feature that runs locally must be free, which is
	 * both the right thing and what the WordPress.org guidelines require.
	 *
	 * What the service still meters is the one thing that genuinely runs on it
	 * and costs real money: the AI answers themselves. That is enforced on the
	 * server, by the monthly quota, not by a gate in this plugin.
	 *
	 * @var array<string>
	 */
	const LOCAL_FEATURES = array( self::REPORTS, self::HEALTH, self::HANDOFF );

	/**
	 * Is this site running on its own AI account rather than ours?
	 *
	 * @return bool
	 */
	public static function own_account() {
		return 'nilicloud' !== Settings::get( 'provider' );
	}

	/**
	 * May this site use a given feature?
	 *
	 * Every feature the plugin has is local, so every one is allowed. The
	 * method stays because callers read better asking a question than asserting
	 * an answer, and because a genuinely service-side feature could be added
	 * later that this is the right place to gate.
	 *
	 * @param string $feature One of the class constants.
	 * @return bool
	 */
	public static function allows( $feature ) {
		return in_array( $feature, self::LOCAL_FEATURES, true );
	}

	/**
	 * Should the widget carry the Nili badge?
	 *
	 * A free, user-controlled setting, on by default. The shop owner can turn
	 * it off whenever they like from the settings screen; it is our own credit,
	 * not a paid lock and not a third party's link.
	 *
	 * @return bool
	 */
	public static function shows_badge() {
		return (bool) Settings::get( 'show_badge' );
	}

	/**
	 * Human-readable plan name, for the admin header.
	 *
	 * @return string
	 */
	public static function daily_default() {
		if ( self::own_account() ) {
			return 500;
		}

		$monthly = (int) Settings::get( 'cloud_allowance' );

		if ( $monthly <= 0 ) {
			return 500;
		}

		return max( 10, (int) ceil( $monthly / 3 ) );
	}

	public static function label() {
		if ( self::own_account() ) {
			return __( 'Your own account', 'nili-ai-shopping-assistant' );
		}

		$label = (string) Settings::get( 'cloud_plan_label' );

		return '' !== $label ? $label : __( 'Free', 'nili-ai-shopping-assistant' );
	}
}
