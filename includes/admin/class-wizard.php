<?php
/**
 * The four-step setup flow.
 *
 * @package Nili
 */

namespace Nili\Admin;

use Nili\Knowledge\Source_Content;
use Nili\Knowledge\Source_Products;
use Nili\Providers\Nilicloud_Provider;
use Nili\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Setup wizard.
 *
 * Deliberately free of retrieval vocabulary. The store owner chooses a service
 * and pastes a key; everything after that is described in terms of what it does
 * for them, "reading your products", not how it works.
 */
class Wizard {

	/**
	 * Render the wizard.
	 *
	 * @return void
	 */
	public function render() {
		$providers = Admin::provider_choices();
		$locked    = Settings::key_is_locked();
		$has_key   = '' !== Settings::api_key();
		?>
		<div class="np-wizard" data-np-wizard>

			<div class="np-wizard__head">
				<img class="np-wizard__mark" src="<?php echo esc_url( NILI_URL . 'assets/img/nili-mark.svg' ); ?>" width="54" height="54" alt="" />
				<h1><?php esc_html_e( 'Set up your store assistant', 'nili-ai-shopping-assistant' ); ?></h1>
				<p><?php esc_html_e( 'Four short steps. About a minute.', 'nili-ai-shopping-assistant' ); ?></p>
			</div>

			<ol class="np-steps" data-np-steps>
				<li class="np-steps__item is-active" data-step="1"><span>1</span><?php esc_html_e( 'Switch it on', 'nili-ai-shopping-assistant' ); ?></li>
				<li class="np-steps__item" data-step="2"><span>2</span><?php esc_html_e( 'Read my store', 'nili-ai-shopping-assistant' ); ?></li>
				<li class="np-steps__item" data-step="3"><span>3</span><?php esc_html_e( 'Try it', 'nili-ai-shopping-assistant' ); ?></li>
				<li class="np-steps__item" data-step="4"><span>4</span><?php esc_html_e( 'Go live', 'nili-ai-shopping-assistant' ); ?></li>
			</ol>

			<?php // Step 1, connect. ?>
			<section class="np-card np-panel-step is-active" data-panel="1">
				<h2><?php esc_html_e( 'Switch on the assistant', 'nili-ai-shopping-assistant' ); ?></h2>

				<div data-np-hosted>
					<p class="np-lead">
						<?php esc_html_e( 'There is nothing to sign up for and no key to find. Press the button and your assistant is connected.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<div class="np-note np-note--ok">
						<?php esc_html_e( 'Your free plan includes 50 answers a month for your shoppers. Questions you ask it yourself while testing do not count.', 'nili-ai-shopping-assistant' ); ?>
					</div>
				</div>

				<?php // Only present when wp-config.php has selected another provider. ?>
				<?php if ( 'nilicloud' !== Settings::get( 'provider' ) ) : ?>
				<div data-np-byok>
					<p class="np-lead">
						<?php esc_html_e( 'Using your own AI account instead. You control the spend directly with your provider, and nothing runs through us.', 'nili-ai-shopping-assistant' ); ?>
					</p>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Your key', 'nili-ai-shopping-assistant' ); ?></span>
						<input
							type="password"
							autocomplete="off"
							spellcheck="false"
							data-np="api_key"
							<?php disabled( $locked ); ?>
							placeholder="<?php echo esc_attr( $has_key ? __( 'Saved, leave blank to keep it', 'nili-ai-shopping-assistant' ) : __( 'Paste your key here', 'nili-ai-shopping-assistant' ) ); ?>"
						/>
						<span class="np-field__hint">
							<?php esc_html_e( 'Create a key in your AI provider\'s dashboard, then paste it here.', 'nili-ai-shopping-assistant' ); ?>
						</span>
					</label>

					<?php if ( $locked ) : ?>
						<div class="np-note np-note--ok">
							<?php esc_html_e( 'Your key is set in wp-config.php, which is the most secure option. To change it, edit that file.', 'nili-ai-shopping-assistant' ); ?>
						</div>
					<?php else : ?>
						<details class="np-note">
							<summary><?php esc_html_e( 'Who can see this key?', 'nili-ai-shopping-assistant' ); ?></summary>
							<p>
								<?php esc_html_e( 'Anyone who can administer this WordPress site can retrieve a key saved here, even though the field shows it masked. That is true of every plugin that stores a key in settings. If that matters to you, define it in wp-config.php instead:', 'nili-ai-shopping-assistant' ); ?>
							</p>
							<code>define( 'NILI_API_KEY', 'your-key-here' );</code>
							<p>
								<?php esc_html_e( 'Either way, set a spending limit in your AI account and rotate the key if you ever suspect it has leaked.', 'nili-ai-shopping-assistant' ); ?>
							</p>
						</details>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<?php
				/*
				 * No provider chooser here: a shop owner's first screen should not be a
				 * decision about infrastructure. Other providers are reached by defining
				 * NILI_API_KEY and NILI_PROVIDER in wp-config.php, which keeps the
				 * credential out of the database. See Settings.
				 */
				?>

				<div class="np-actions">
					<button type="button" class="np-button np-button--primary" data-np-connect>
						<?php esc_html_e( 'Switch it on', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-status" data-np-connect-status></span>
				</div>

				<?php if ( 'nilicloud' === Settings::get( 'provider' ) ) : ?>
					<p class="np-field__hint np-terms-line">
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: address of the Terms, 2: address of the Privacy Policy. */
								__( 'By switching on, you agree to the <a href="%1$s" target="_blank" rel="noopener">Terms</a> and <a href="%2$s" target="_blank" rel="noopener">Privacy Policy</a>.', 'nili-ai-shopping-assistant' ),
								esc_url( Nilicloud_Provider::TERMS_URL ),
								esc_url( Nilicloud_Provider::PRIVACY_URL )
							),
							array(
								'a' => array(
									'href'   => array(),
									'target' => array(),
									'rel'    => array(),
								),
							)
						);
						?>
					</p>
				<?php endif; ?>
			</section>

			<?php // Step 2, learn the store. ?>
			<section class="np-card np-panel-step" data-panel="2">
				<h2><?php esc_html_e( 'Let Nili read your store', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead">
					<?php esc_html_e( 'Nili will go through your products and pages so it can answer from them and nothing else. You can add price lists or FAQs as files too.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<div class="np-sources">
					<label class="np-toggle">
						<input type="checkbox" data-np="index_products" <?php checked( Settings::get( 'index_products' ) ); ?> <?php disabled( ! Source_Products::is_available() ); ?> />
						<span>
							<strong><?php esc_html_e( 'My products', 'nili-ai-shopping-assistant' ); ?></strong>
							<em data-np-count-products>
								<?php
								if ( Source_Products::is_available() ) {
									printf(
										/* translators: %d: number of products found. */
										esc_html( _n( '%d product found', '%d products found', Source_Products::total(), 'nili-ai-shopping-assistant' ) ),
										(int) Source_Products::total()
									);
								} else {
									esc_html_e( 'WooCommerce is not active, so there is no catalogue to read.', 'nili-ai-shopping-assistant' );
								}
								?>
							</em>
						</span>
					</label>

					<label class="np-toggle">
						<input type="checkbox" data-np="index_pages" <?php checked( Settings::get( 'index_pages' ) ); ?> />
						<span>
							<strong><?php esc_html_e( 'My pages', 'nili-ai-shopping-assistant' ); ?></strong>
							<em>
								<?php
								printf(
									/* translators: %d: number of pages found. */
									esc_html( _n( '%d page found, shipping, returns, sizing and so on', '%d pages found, shipping, returns, sizing and so on', Source_Content::total(), 'nili-ai-shopping-assistant' ) ),
									(int) Source_Content::total()
								);
								?>
							</em>
						</span>
					</label>

					<label class="np-toggle">
						<input type="checkbox" data-np="index_posts" <?php checked( Settings::get( 'index_posts' ) ); ?> />
						<span>
							<strong><?php esc_html_e( 'My blog posts', 'nili-ai-shopping-assistant' ); ?></strong>
							<em><?php esc_html_e( 'Useful for buying guides. Leave off if your blog is mostly news.', 'nili-ai-shopping-assistant' ); ?></em>
						</span>
					</label>
				</div>

				<div class="np-upload" data-np-dropzone>
					<p>
						<strong><?php esc_html_e( 'Add a file (optional)', 'nili-ai-shopping-assistant' ); ?></strong><br />
						<?php
						printf(
							/* translators: %s: list of accepted file extensions. */
							esc_html__( 'Price list, spec sheet, FAQ, %s', 'nili-ai-shopping-assistant' ),
							esc_html( Admin::upload_hint() )
						);
						?>
					</p>
					<input type="file" id="np-file-input" class="np-file-input" data-np-file />
					<label for="np-file-input" class="np-button np-button--ghost"><?php esc_html_e( 'Choose a file', 'nili-ai-shopping-assistant' ); ?></label>
					<ul class="np-filelist" data-np-filelist></ul>
				</div>

				<div class="np-progress" data-np-progress hidden>
					<div class="np-progress__bar"><i data-np-progress-bar></i></div>
					<p class="np-progress__label" data-np-progress-label></p>
				</div>

				<div class="np-actions">
					<button type="button" class="np-button np-button--primary" data-np-scan>
						<?php esc_html_e( 'Read my store', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-status" data-np-scan-status></span>
				</div>
			</section>

			<section class="np-card np-panel-step" data-panel="3">
				<h2><?php esc_html_e( 'Try it before your shoppers do', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Ask the questions your customers ask. These come from your own products. Your test questions do not use up your answers.', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-firstlook" data-np-firstlook hidden>
					<h3><?php esc_html_e( 'What Nili could not find in your store', 'nili-ai-shopping-assistant' ); ?></h3>
					<p class="np-field__hint"><?php esc_html_e( 'Nili only answers from what your store says. Fix these and the answers below get better.', 'nili-ai-shopping-assistant' ); ?></p>
					<div class="np-firstlook__body" data-np-firstlook-body></div>
					<a class="np-button np-button--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SLUG ) ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'See the full report', 'nili-ai-shopping-assistant' ); ?>
					</a>
				</div>
				<ul class="np-tests" data-np-tests></ul>
				<form class="np-tests__own" data-np-test-own>
					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Or ask your own question', 'nili-ai-shopping-assistant' ); ?></span>
						<input type="text" maxlength="300" data-np-test-input />
					</label>
					<button type="submit" class="np-button np-button--ghost"><?php esc_html_e( 'Ask', 'nili-ai-shopping-assistant' ); ?></button>
				</form>
				<div class="np-actions">
					<button type="button" class="np-button np-button--primary" data-np-tried>
						<?php esc_html_e( 'Looks good, continue', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<a class="np-button np-button--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SLUG . '#appearance' ) ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'Change how it looks', 'nili-ai-shopping-assistant' ); ?>
					</a>
				</div>
			</section>

			<section class="np-card np-panel-step" data-panel="4">
				<h2><?php esc_html_e( 'Where should Nili appear?', 'nili-ai-shopping-assistant' ); ?></h2>
				<p class="np-lead"><?php esc_html_e( 'Nili starts answering real shoppers on every page you choose here. Pick a small start if you would like to try it yourself first.', 'nili-ai-shopping-assistant' ); ?></p>

				<?php $np_scope = Settings::get( 'page_scope' ); ?>
				<input type="hidden" data-np="page_scope" data-np-scope value="<?php echo esc_attr( $np_scope ); ?>" />
				<div class="np-scope" role="radiogroup" aria-label="<?php esc_attr_e( 'Where Nili appears', 'nili-ai-shopping-assistant' ); ?>">
					<?php
					$np_choices = array(
						'selected' => array( __( 'Only the pages I choose', 'nili-ai-shopping-assistant' ), __( 'For a quiet first try. Test Nili on a private page that only you can see.', 'nili-ai-shopping-assistant' ), false ),
						'products' => array( __( 'Shop and product pages only', 'nili-ai-shopping-assistant' ), __( 'Shoppers meet Nili where they are choosing what to buy.', 'nili-ai-shopping-assistant' ), false ),
						'all'      => array( __( 'Every page', 'nili-ai-shopping-assistant' ), __( 'Nili is on your whole site, ready for any question.', 'nili-ai-shopping-assistant' ), true ),
					);
					foreach ( $np_choices as $np_value => $np_choice ) :
						?>
						<label class="np-scope__option">
							<input type="radio" name="np_page_scope" value="<?php echo esc_attr( $np_value ); ?>" <?php checked( $np_scope, $np_value ); ?> data-np-scope-choice />
							<span class="np-scope__body">
								<strong><?php echo esc_html( $np_choice[0] ); ?></strong>
								<?php if ( $np_choice[2] ) : ?>
									<em class="np-scope__badge"><?php esc_html_e( 'Recommended', 'nili-ai-shopping-assistant' ); ?></em>
								<?php endif; ?>
								<span><?php echo esc_html( $np_choice[1] ); ?></span>
							</span>
						</label>
					<?php endforeach; ?>
				</div>

				<div class="np-note">
					<p>
						<strong><?php esc_html_e( 'Why this matters.', 'nili-ai-shopping-assistant' ); ?></strong>
						<?php esc_html_e( 'This is your chance to see how Nili answers before any shopper does. Start it on one private test page, ask it the questions your customers usually ask, and check the answers. Your shoppers will not see Nili, and the rest of your site stays exactly as it is.', 'nili-ai-shopping-assistant' ); ?>
					</p>
					<p>
						<strong><?php esc_html_e( 'You can change this at any time.', 'nili-ai-shopping-assistant' ); ?></strong>
						<?php esc_html_e( 'When you are happy with the answers, go to Nili, open the Appearance tab, and under "Where it appears" choose Every page or Shop and product pages only. Nothing else needs to be set up again.', 'nili-ai-shopping-assistant' ); ?>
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
				<div class="np-scope__pages" data-np-pagepicker <?php echo 'selected' === $np_scope ? '' : 'hidden'; ?>>
					<div class="np-actions np-actions--tight">
						<button type="button" class="np-button np-button--ghost" data-np-test-page>
							<?php esc_html_e( 'Create a private test page for me', 'nili-ai-shopping-assistant' ); ?>
						</button>
						<span class="np-status" data-np-test-page-status></span>
					</div>

					<label class="np-field">
						<span class="np-field__label"><?php esc_html_e( 'Which pages', 'nili-ai-shopping-assistant' ); ?></span>
						<select data-np="scoped_pages" multiple size="7">
							<?php foreach ( $pages as $page ) : ?>
								<option value="<?php echo esc_attr( $page->ID ); ?>" data-url="<?php echo esc_url( (string) get_permalink( $page ) ); ?>" <?php echo in_array( (int) $page->ID, $chosen, true ) ? 'selected' : ''; ?>>
									<?php echo esc_html( get_the_title( $page ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<span class="np-field__hint"><?php esc_html_e( 'Hold Command or Control to pick more than one.', 'nili-ai-shopping-assistant' ); ?></span>
					</label>
				</div>

				<div class="np-actions">
					<button type="button" class="np-button np-button--primary" data-np-save-step="4">
						<?php esc_html_e( 'Go live', 'nili-ai-shopping-assistant' ); ?>
					</button>
					<span class="np-status" data-np-scope-status></span>
				</div>
			</section>

			<?php // Step 5, go live. ?>
			<section class="np-card np-panel-step np-done" data-panel="5">
				<div class="np-done__mark" aria-hidden="true">✓</div>
				<h2 data-np-live-title><?php esc_html_e( 'Your assistant is live', 'nili-ai-shopping-assistant' ); ?></h2>

				<?php
				/*
				 * Which sentence applies is settled by admin.js from the choice they made.
				 * Telling someone who limited the assistant to one test page that it is now
				 * live for shoppers is what makes them pull the plugin.
				 */
				?>
				<p class="np-lead">
					<span data-np-live="all"><?php esc_html_e( 'It is now answering questions across your site, using only what it read from your store.', 'nili-ai-shopping-assistant' ); ?></span>
					<span data-np-live="products" hidden><?php esc_html_e( 'It is now answering questions on your shop and product pages, using only what it read from your store.', 'nili-ai-shopping-assistant' ); ?></span>
					<span data-np-live="selected" hidden><?php esc_html_e( 'It is answering only on the pages you chose, using only what it read from your store. The rest of your site is untouched. When you are ready for shoppers, open the Appearance tab and choose Every page under "Where it appears".', 'nili-ai-shopping-assistant' ); ?></span>
					<span data-np-live-admins hidden><?php esc_html_e( 'For now only you can see it, so you can try it in peace, your shoppers will not until you say so in Settings.', 'nili-ai-shopping-assistant' ); ?></span>
				</p>

				<div class="np-done__actions">
					<?php // Retargeted by admin.js at the chosen page, so the trial is one click away rather than a hunt. ?>
					<a class="np-button np-button--primary" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener" data-np-visit>
						<?php esc_html_e( 'See it on my site', 'nili-ai-shopping-assistant' ); ?>
					</a>
					<a class="np-button np-button--ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SLUG ) ); ?>">
						<?php esc_html_e( 'Open settings', 'nili-ai-shopping-assistant' ); ?>
					</a>
				</div>

				<p class="np-tip">
					<?php esc_html_e( 'Good to know: before their first question, shoppers see a short "Start chatting" step with your privacy link. You can change this under Settings, then Privacy.', 'nili-ai-shopping-assistant' ); ?>
				</p>

				<p class="np-tip">
					<?php esc_html_e( 'Tip: Nili caps how many questions it answers per day, and you can change that in Settings. If you use your own AI key, also set a spending limit in your AI account.', 'nili-ai-shopping-assistant' ); ?>
				</p>
			</section>

		</div>
		<?php
	}
}
