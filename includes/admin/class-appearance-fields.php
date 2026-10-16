<?php
/**
 * The look-and-feel pickers, shared by setup and settings.
 *
 * These live in one place because they are asked in two: once during setup,
 * where choosing a look is part of making the assistant feel like the shop's
 * own, and again in Settings whenever the owner changes their mind. Two copies
 * of this markup would drift, and the copy people see first is the one that
 * would rot, a skin added to Settings but missing from setup is invisible to
 * every new customer.
 *
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Frontend\Widget_Loader;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the panel-style and button-style choosers.
 */
class Appearance_Fields {

	/**
	 * The owner's own shop, with the assistant forced on.
	 *
	 * A picture of a widget is not the same as the widget. This is the real
	 * front end in a frame, the shop's own theme, fonts and colours, the real
	 * launcher, and an assistant that answers from the catalogue it has already
	 * read. Choosing a look against a mock-up and then discovering how it sits
	 * on the actual page is how people end up disliking what they picked.
	 *
	 * @return string
	 */
	public static function preview_url() {
		return add_query_arg(
			array(
				'nili_preview' => '1',
				'_wpnonce'     => wp_create_nonce( Widget_Loader::PREVIEW_ACTION ),
			),
			home_url( '/' )
		);
	}

	/**
	 * The preview frame.
	 *
	 * @param string $lead   Sentence describing what is being previewed.
	 * @param bool   $cookie Whether this frame previews the cookie notice. The
	 *                       notice force-opens only here, so the widget appearance
	 *                       preview is never covered by it.
	 * @return void
	 */
	public static function preview( $lead = '', $cookie = false ) {
		if ( '' === $lead ) {
			$lead = __( 'Your own shop, with the assistant switched on. It answers from what it has already read, so you can try a real question before anyone else sees it.', 'nili-ai-shopping-assistant' );
		}
		?>
		<div class="np-card np-preview" data-np-preview-card>
			<h2><?php esc_html_e( 'Live preview', 'nili-ai-shopping-assistant' ); ?></h2>
			<p class="np-lead"><?php echo esc_html( $lead ); ?></p>

			<div class="np-preview__frame">
				<?php
				/*
				 * Loaded lazily and pointed at the shop only when the pane is
				 * actually shown. An iframe of the whole storefront is not
				 * something to fetch on every admin page load.
				 */
				?>
				<iframe
					title="<?php esc_attr_e( 'Preview of your shop with the assistant', 'nili-ai-shopping-assistant' ); ?>"
					data-np-preview
					<?php echo $cookie ? 'data-np-preview-cookie' : ''; ?>
					data-src="<?php echo esc_url( self::preview_url() ); ?>"
					loading="lazy"
					referrerpolicy="same-origin"></iframe>
			</div>

			<p class="np-field__hint">
				<?php esc_html_e( 'Only you can see this. Nothing here changes what your shoppers see until you save.', 'nili-ai-shopping-assistant' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * How the chat window itself looks.
	 *
	 * @param bool $card Wrap in a card. Settings uses cards; the wizard is
	 *                   already inside one and only wants the picker.
	 * @return void
	 */
	public static function panel_style( $card = true ) {
		if ( $card ) {
			echo '<div class="np-card">';
			echo '<h2>' . esc_html__( 'Panel style', 'nili-ai-shopping-assistant' ) . '</h2>';
		} else {
			echo '<h3 class="np-subhead">' . esc_html__( 'Panel style', 'nili-ai-shopping-assistant' ) . '</h3>';
		}
		?>
		<p class="np-lead"><?php esc_html_e( 'How the chat window itself looks.', 'nili-ai-shopping-assistant' ); ?></p>

		<div class="np-picker" data-np-picker="widget_skin">
			<?php foreach ( Settings::skins() as $id => $skin ) : ?>
				<button type="button" class="np-swatch np-swatch--<?php echo esc_attr( $id ); ?> <?php echo Settings::get( 'widget_skin' ) === $id ? 'is-active' : ''; ?>" data-value="<?php echo esc_attr( $id ); ?>">
					<?php
					/*
					 * A real miniature of the widget, built from the same
					 * pieces and coloured by the same tokens, not an
					 * abstract swatch. Choosing a look by looking at it
					 * is the whole point.
					 */
					?>
					<span class="np-mini" aria-hidden="true">
						<span class="np-mini__bar">
							<span class="np-mini__dot"></span>
							<span class="np-mini__name"></span>
						</span>
						<span class="np-mini__body">
							<span class="np-mini__them">
								<span></span><span></span><span></span>
							</span>
							<span class="np-mini__me"><span></span><span></span></span>
						</span>
						<span class="np-mini__composer"><span></span><i></i></span>
					</span>
					<strong><?php echo esc_html( $skin['label'] ); ?></strong>
					<em><?php echo esc_html( $skin['note'] ); ?></em>
				</button>
			<?php endforeach; ?>
		</div>
		<input type="hidden" data-np="widget_skin" value="<?php echo esc_attr( Settings::get( 'widget_skin' ) ); ?>" />
		<?php

		if ( $card ) {
			echo '</div>';
		}
	}

	/**
	 * What visitors tap to open the chat.
	 *
	 * @param bool $card Wrap in a card.
	 * @return void
	 */
	public static function button_style( $card = true ) {
		if ( $card ) {
			echo '<div class="np-card">';
			echo '<h2>' . esc_html__( 'Button style', 'nili-ai-shopping-assistant' ) . '</h2>';
		} else {
			echo '<h3 class="np-subhead">' . esc_html__( 'Button style', 'nili-ai-shopping-assistant' ) . '</h3>';
		}
		?>
		<p class="np-lead"><?php esc_html_e( 'What visitors tap to open the chat.', 'nili-ai-shopping-assistant' ); ?></p>

		<div class="np-picker np-picker--tight" data-np-picker="launcher_style">
			<?php foreach ( Settings::launchers() as $id => $launcher ) : ?>
				<button type="button" class="np-swatch np-swatch--launcher <?php echo Settings::get( 'launcher_style' ) === $id ? 'is-active' : ''; ?>" data-value="<?php echo esc_attr( $id ); ?>">
					<span class="np-launcher-preview np-launcher-preview--<?php echo esc_attr( $id ); ?>" aria-hidden="true"></span>
					<strong><?php echo esc_html( $launcher['label'] ); ?></strong>
				</button>
			<?php endforeach; ?>
		</div>
		<input type="hidden" data-np="launcher_style" value="<?php echo esc_attr( Settings::get( 'launcher_style' ) ); ?>" />

		<label class="np-field" data-np-button-questions <?php echo in_array( Settings::get( 'launcher_style' ), array( 'pill', 'bar' ), true ) ? '' : 'hidden'; ?>>
			<span class="np-field__label"><?php esc_html_e( 'Questions the button shows', 'nili-ai-shopping-assistant' ); ?></span>
			<textarea data-np="launcher_questions" rows="4" placeholder="<?php esc_attr_e( "What services do you offer?\nHow can I book an appointment?", 'nili-ai-shopping-assistant' ); ?>"><?php echo esc_textarea( implode( "\n", (array) Settings::get( 'launcher_questions' ) ) ); ?></textarea>
			<span class="np-field__hint"><?php esc_html_e( 'One per line, up to four. The button types these out to show visitors what they can ask. Write ones that fit your site, whether it is a shop, a service or an information site. Leave it empty to use your suggested questions instead. With neither, the button simply says "Ask me anything".', 'nili-ai-shopping-assistant' ); ?></span>
		</label>

		<?php
		/*
		 * Quiet and the search bar were designed together: the bar is the composer
		 * Quiet floats clear of. Said as a nudge rather than enforced, and shown by
		 * admin.js only when exactly one of the two is chosen.
		 */
		?>
		<p class="np-pairing" data-np-pairing hidden>
			<?php esc_html_e( 'The Quiet panel and the search bar were designed as a pair. They look best together.', 'nili-ai-shopping-assistant' ); ?>
		</p>
		<?php

		if ( $card ) {
			echo '</div>';
		}
	}
}
