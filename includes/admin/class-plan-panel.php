<?php
/**
 * The plan card: what this shop is on, and how to change it.
 *
 * Kept out of class-settings-page.php because that file is already long, and
 * because this is the one screen in the plugin that touches money. It deserves
 * to be findable.
 *
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Plan;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the plan card on the Overview tab.
 */
class Plan_Panel {

	/**
	 * Freemius product, so a checkout link can be built.
	 *
	 * Public by design. It identifies which product a checkout is for, appears
	 * in the URL a shopper is sent to, and is not a credential.
	 */
	const FREEMIUS_PRODUCT = '37955';

	/**
	 * Freemius plan ids, in the order they are offered.
	 *
	 * Hard-coded rather than fetched, because the alternative is a network call
	 * on every admin page load to learn four numbers that change roughly never.
	 * If a plan id changes, this file changes with it, and the checkout link is
	 * the only thing that breaks: the cloud maps ids independently.
	 */
	private static function plans() {
		return array(
			'starter' => array(
				'id'      => '63140',
				'label'   => __( 'Starter', 'nili-ai-shopping-assistant' ),
				'price'   => __( '$15 a month', 'nili-ai-shopping-assistant' ),
				'note'    => __( '500 answers a month, for a shop starting to get real traffic', 'nili-ai-shopping-assistant' ),
				'popular' => false,
			),
			'growth'  => array(
				'id'      => '63142',
				'label'   => __( 'Growth', 'nili-ai-shopping-assistant' ),
				'price'   => __( '$25 a month', 'nili-ai-shopping-assistant' ),
				'note'    => __( '2,500 answers a month, with faster and more careful replies', 'nili-ai-shopping-assistant' ),
				'popular' => true,
			),
			'pro'     => array(
				'id'      => '63143',
				'label'   => __( 'Pro', 'nili-ai-shopping-assistant' ),
				'price'   => __( '$45 a month', 'nili-ai-shopping-assistant' ),
				'note'    => __( '6,000 answers a month, our fastest replies, and priority support', 'nili-ai-shopping-assistant' ),
				'popular' => false,
			),
		);
	}

	/**
	 * Where a shop owner goes to buy a plan.
	 *
	 * Their email is prefilled so they do not retype it, and the return address
	 * brings them back to this screen rather than leaving them on a receipt
	 * page wondering what to do next.
	 *
	 * @param string $freemius_plan_id Plan to open.
	 * @return string
	 */
	public static function checkout_url( $freemius_plan_id ) {
		$return = add_query_arg(
			array(
				'page'          => 'nili',
				'nili_licensed' => '1',
			),
			admin_url( 'admin.php' )
		);

		return add_query_arg(
			array(
				'user_email' => rawurlencode( (string) get_option( 'admin_email' ) ),
				'cancel_url' => rawurlencode( $return ),
			),
			sprintf(
				'https://checkout.freemius.com/product/%s/plan/%s/',
				rawurlencode( self::FREEMIUS_PRODUCT ),
				rawurlencode( $freemius_plan_id )
			)
		);
	}

	/**
	 * The card.
	 *
	 * @return void
	 */
	public static function render() {
		$label     = Plan::label();
		$allowance = (int) Settings::get( 'cloud_allowance' );
		$used      = (int) Settings::get( 'cloud_used' );
		$key       = (string) Settings::get( 'license_key' );
		$current   = self::current_slug();
		$paid      = '' !== $key || '' !== $current;
		$higher    = self::higher_than( $current );

		/*
		 * A site on its own AI account is not billed by us at all, so offering
		 * it a plan would be asking it to pay for something it is not using.
		 */
		if ( Plan::own_account() ) {
			return;
		}

		$percent = $allowance > 0 ? min( 100, (int) round( ( $used / $allowance ) * 100 ) ) : 0;
		?>
		<div class="np-card np-plan-card">
			<h2><?php esc_html_e( 'Your plan', 'nili-ai-shopping-assistant' ); ?></h2>

			<div class="np-plan-card__now">
				<span class="np-plan-card__name"><?php echo esc_html( $label ); ?></span>
				<?php if ( $allowance > 0 ) : ?>
					<span class="np-plan-card__used">
						<?php
						printf(
							/* translators: 1: answers used, 2: monthly allowance. */
							esc_html__( '%1$s of %2$s answers used this month', 'nili-ai-shopping-assistant' ),
							esc_html( number_format_i18n( $used ) ),
							esc_html( number_format_i18n( $allowance ) )
						);
						?>
					</span>
					<span class="np-plan-card__bar" role="presentation">
						<span style="width:<?php echo (int) $percent; ?>%"></span>
					</span>
				<?php endif; ?>
			</div>

			<?php if ( ! $paid ) : ?>
				<p class="np-lead">
					<?php esc_html_e( 'Every feature is on every plan. Paid plans give you more answers a month.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<div class="np-plan-card__offers">
					<?php foreach ( self::plans() as $slug => $plan ) : ?>
						<a class="np-plan-card__offer np-plan-card__offer--<?php echo esc_attr( $slug ); ?><?php echo $plan['popular'] ? ' is-popular' : ''; ?>"
							href="<?php echo esc_url( self::checkout_url( $plan['id'] ) ); ?>"
							target="_blank" rel="noopener">
							<?php if ( $plan['popular'] ) : ?>
								<span class="np-plan-card__flag"><?php esc_html_e( 'Most shops pick this', 'nili-ai-shopping-assistant' ); ?></span>
							<?php endif; ?>
							<strong><?php echo esc_html( $plan['label'] ); ?></strong>
							<span class="np-plan-card__price"><?php echo esc_html( $plan['price'] ); ?></span>
							<span class="np-plan-card__note"><?php echo esc_html( $plan['note'] ); ?></span>
						</a>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( $paid ) : ?>
				<div class="np-field np-plan-card__key">
					<p class="np-plan-card__licensed">
						<?php
						if ( '' !== $key ) {
							printf(
								/* translators: 1: plan name, 2: masked licence key. */
								esc_html__( 'This shop is on the %1$s plan. Licence %2$s.', 'nili-ai-shopping-assistant' ),
								'<strong>' . esc_html( $label ) . '</strong>',
								'<span class="np-plan-card__masked">' . esc_html( self::mask_key( $key ) ) . '</span>'
							);
						} else {
							printf(
								/* translators: %s: plan name. */
								esc_html__( 'This shop is on the %s plan.', 'nili-ai-shopping-assistant' ),
								'<strong>' . esc_html( $label ) . '</strong>'
							);
						}
						?>
					</p>
					<?php // Collapsed by default: a licensed shop rarely needs to touch the key. ?>
					<details class="np-plan-card__change">
						<summary><?php esc_html_e( 'Change licence key', 'nili-ai-shopping-assistant' ); ?></summary>
						<div class="np-plan-card__row">
							<input type="text" id="np-license" data-np-license value=""
								placeholder="<?php esc_attr_e( 'Paste a different key', 'nili-ai-shopping-assistant' ); ?>"
								spellcheck="false" autocomplete="off" />
							<button type="button" class="np-button np-button--ghost" data-np-license-apply>
								<?php esc_html_e( 'Apply', 'nili-ai-shopping-assistant' ); ?>
							</button>
						</div>
						<span class="np-field__hint" data-np-license-status>
							<?php esc_html_e( 'Your plan changes on its own when your subscription does. Paste a key here only to move this shop onto a different licence.', 'nili-ai-shopping-assistant' ); ?>
						</span>
					</details>
				</div>

				<?php if ( $higher ) : ?>
					<details class="np-plan-card__upgrade">
						<summary><?php esc_html_e( 'Upgrade plan', 'nili-ai-shopping-assistant' ); ?></summary>
						<div class="np-plan-card__offers">
							<?php foreach ( $higher as $slug => $plan ) : ?>
								<a class="np-plan-card__offer np-plan-card__offer--<?php echo esc_attr( $slug ); ?>"
									href="<?php echo esc_url( self::checkout_url( $plan['id'] ) ); ?>"
									target="_blank" rel="noopener">
									<strong><?php echo esc_html( $plan['label'] ); ?></strong>
									<span class="np-plan-card__price"><?php echo esc_html( $plan['price'] ); ?></span>
									<span class="np-plan-card__note"><?php echo esc_html( $plan['note'] ); ?></span>
								</a>
							<?php endforeach; ?>
						</div>
					</details>
				<?php else : ?>
					<p class="np-plan-card__top"><?php esc_html_e( 'You are on our largest plan.', 'nili-ai-shopping-assistant' ); ?></p>
				<?php endif; ?>
			<?php else : ?>
				<div class="np-field np-plan-card__key">
					<label for="np-license"><?php esc_html_e( 'Licence key', 'nili-ai-shopping-assistant' ); ?></label>
					<div class="np-plan-card__row">
						<input type="text" id="np-license" data-np-license value=""
							placeholder="<?php esc_attr_e( 'Paste the key from your receipt', 'nili-ai-shopping-assistant' ); ?>"
							spellcheck="false" autocomplete="off" />
						<button type="button" class="np-button np-button--ghost" data-np-license-apply>
							<?php esc_html_e( 'Apply', 'nili-ai-shopping-assistant' ); ?>
						</button>
					</div>
					<span class="np-field__hint" data-np-license-status>
						<?php esc_html_e( 'After you pay, paste the key here to switch this shop onto the plan.', 'nili-ai-shopping-assistant' ); ?>
					</span>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * A licence key with its middle hidden, for showing a licensed shop which
	 * key is in force without printing the whole secret on the screen.
	 *
	 * Keeps the last four characters so an owner can recognise their own key,
	 * and never reveals more than that.
	 *
	 * @param string $key The full licence key.
	 * @return string
	 */
	private static function current_slug() {
		$slug = sanitize_key( (string) Settings::get( 'cloud_plan' ) );

		return array_key_exists( $slug, self::plans() ) ? $slug : '';
	}

	private static function higher_than( $slug ) {
		$plans = self::plans();

		if ( '' === $slug ) {
			return $plans;
		}

		$order = array_keys( $plans );
		$at    = array_search( $slug, $order, true );

		return array_slice( $plans, (int) $at + 1, null, true );
	}

	private static function mask_key( $key ) {
		$key = (string) $key;
		$len = strlen( $key );

		if ( $len <= 4 ) {
			return str_repeat( "\xE2\x80\xA2", max( 1, $len ) );
		}

		return str_repeat( "\xE2\x80\xA2", min( 8, $len - 4 ) ) . substr( $key, -4 );
	}
}
