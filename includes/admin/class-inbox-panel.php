<?php

namespace Nili\Admin;

use Nili\Inbox;
use Nili\Owner_Answers;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

class Inbox_Panel {

	public static function register_routes( $namespace, $guard ) {
		register_rest_route(
			$namespace,
			'/admin/inbox',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'inbox_list' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/inbox/(?P<verb>approve|dismiss)',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'inbox_decide' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/answers',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'answer_create' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/answers/draft',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'answer_draft' ),
				'permission_callback' => $guard,
			)
		);

		register_rest_route(
			$namespace,
			'/admin/answers/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( __CLASS__, 'answer_update' ),
					'permission_callback' => $guard,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( __CLASS__, 'answer_delete' ),
					'permission_callback' => $guard,
				),
			)
		);
	}

	public static function inbox_list( WP_REST_Request $request ) {
		unset( $request );

		$items = Inbox::items();

		return new WP_REST_Response(
			array(
				'items' => $items,
				'count' => count( $items ),
			)
		);
	}

	public static function inbox_decide( WP_REST_Request $request ) {
		$verb   = 'approve' === $request->get_param( 'verb' ) ? 'approve' : 'dismiss';
		$source = (string) $request->get_param( 'source' );
		$id     = (string) $request->get_param( 'id' );
		$result = 'approve' === $verb ? Inbox::approve( $source, $id ) : Inbox::dismiss( $source, $id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response(
			array(
				'done'    => true,
				'count'   => Inbox::count(),
				'message' => 'approve' === $verb ? Inbox::report( $source ) : '',
			)
		);
	}

	public static function answer_create( WP_REST_Request $request ) {
		if ( (int) $request->get_param( 'page' ) > 0 && ! Owner_Answers::can_add_to_page( (int) $request->get_param( 'page' ) ) ) {
			return new \WP_Error( 'nili_page_missing', __( 'That page cannot be changed from here. Open it in the editor instead.', 'nili-ai-shopping-assistant' ), array( 'status' => 400 ) );
		}

		if ( (int) $request->get_param( 'product' ) > 0 && ! Owner_Answers::is_product( (int) $request->get_param( 'product' ) ) ) {
			return new \WP_Error( 'nili_answer_product', __( 'Choose a published product from the list.', 'nili-ai-shopping-assistant' ), array( 'status' => 400 ) );
		}

		$row = Owner_Answers::answer_question(
			(int) $request->get_param( 'interaction' ),
			(string) $request->get_param( 'question' ),
			(string) $request->get_param( 'answer' ),
			null,
			(string) $request->get_param( 'original' )
		);

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$product = (int) $request->get_param( 'product' );

		if ( $product > 0 ) {
			$linked = Owner_Answers::set_product( (int) $row['id'], $product );
			$row    = is_wp_error( $linked ) ? $row : $linked;
		}

		$page = (int) $request->get_param( 'page' );

		if ( $page > 0 ) {
			$added = Owner_Answers::add_to_page( $page, $row['question'], $row['answer'] );

			if ( is_wp_error( $added ) ) {
				return $added;
			}
		}

		foreach ( array_filter( array_map( 'intval', explode( ',', (string) $request->get_param( 'also' ) ) ) ) as $also ) {
			\Nili\Interactions::mark_handled( $also, true );
		}

		self::questions_changed();

		return new WP_REST_Response( array( 'answer' => $row ) );
	}

	public static function answer_update( WP_REST_Request $request ) {
		$typed = trim( (string) $request->get_param( 'product' ) );
		$ref   = Owner_Answers::product_ref( $typed );

		if ( ( '' !== $typed && $ref <= 0 ) || ( $ref > 0 && ! Owner_Answers::is_product( $ref ) ) ) {
			return new \WP_Error( 'nili_answer_product', __( 'Choose a published product from the list.', 'nili-ai-shopping-assistant' ), array( 'status' => 400 ) );
		}

		$row = Owner_Answers::save(
			(string) $request->get_param( 'question' ),
			(string) $request->get_param( 'answer' ),
			(int) $request->get_param( 'id' )
		);

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		if ( null !== $request->get_param( 'product' ) ) {
			$row = Owner_Answers::set_product( (int) $row['id'], $ref );

			if ( is_wp_error( $row ) ) {
				return $row;
			}
		}

		return new WP_REST_Response( array( 'answer' => $row ) );
	}

	public static function answer_delete( WP_REST_Request $request ) {
		$result = Owner_Answers::delete( (int) $request->get_param( 'id' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'deleted' => true ) );
	}

	public static function answer_draft( WP_REST_Request $request ) {
		$result = Owner_Answers::draft( (string) $request->get_param( 'question' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result );
	}

	public static function strings() {
		return array(
			'saving'        => __( 'Saving', 'nili-ai-shopping-assistant' ),
			'saved'         => __( 'Saved. Nili uses this answer from now on.', 'nili-ai-shopping-assistant' ),
			'drafting'      => __( 'Nili is drafting from what your store says', 'nili-ai-shopping-assistant' ),
			'drafted'       => __( 'This is a draft. Check it, change anything you like, then save.', 'nili-ai-shopping-assistant' ),
			'notFound'      => __( 'Your store does not say. Write the answer yourself.', 'nili-ai-shopping-assistant' ),
			'deleted'       => __( 'Deleted. Nili no longer uses that answer.', 'nili-ai-shopping-assistant' ),
			'confirmDelete' => __( 'Delete this answer? Nili will stop using it.', 'nili-ai-shopping-assistant' ),
			'approved'      => __( 'Approved.', 'nili-ai-shopping-assistant' ),
			'dismissed'     => __( 'Dismissed.', 'nili-ai-shopping-assistant' ),
			'working'       => __( 'Working on it', 'nili-ai-shopping-assistant' ),
			'error'         => __( 'Something went wrong. Please try again.', 'nili-ai-shopping-assistant' ),
		);
	}

	public static function sent_lines( array $results, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$lines = array();

		foreach ( array_reverse( $results ) as $row ) {
			$at = (int) ( $row['at'] ?? 0 );

			if ( $at < $now - 14 * DAY_IN_SECONDS ) {
				continue;
			}

			$sent   = (int) ( $row['sent'] ?? 0 );
			$failed = (int) ( $row['failed'] ?? 0 );
			$when   = sprintf( /* translators: %s: how long ago, e.g. "2 hours". */ __( '%s ago', 'nili-ai-shopping-assistant' ), human_time_diff( $at, $now ) );

			if ( $failed > 0 ) {
				$lines[] = sprintf(
					/* translators: 1: product name, 2: shoppers emailed, 3: shoppers not emailed, 4: how long ago. */
					__( '%1$s: sent to %2$s, could not be sent to %3$s, %4$s.', 'nili-ai-shopping-assistant' ),
					(string) ( $row['product'] ?? '' ),
					number_format_i18n( $sent ),
					number_format_i18n( $failed ),
					$when
				);
				continue;
			}

			$lines[] = sprintf(
				/* translators: 1: product name, 2: number of shoppers, 3: how long ago. */
				_n( '%1$s: sent to %2$s shopper, %3$s.', '%1$s: sent to %2$s shoppers, %3$s.', $sent, 'nili-ai-shopping-assistant' ),
				(string) ( $row['product'] ?? '' ),
				number_format_i18n( $sent ),
				$when
			);
		}

		return $lines;
	}

	public static function render_sent() {
		$lines = self::sent_lines( \Nili\Stock_Alerts::results() );

		if ( ! $lines ) {
			return;
		}
		?>
		<div class="np-card" data-np-stock-sent>
			<h2><?php esc_html_e( 'Back in stock emails you approved', 'nili-ai-shopping-assistant' ); ?></h2>
			<ul class="np-toplist">
				<?php foreach ( $lines as $line ) : ?>
					<li><span class="np-toplist__q"><?php echo esc_html( $line ); ?></span></li>
				<?php endforeach; ?>
			</ul>
			<p class="np-field__hint"><?php esc_html_e( 'These go from your site\'s own email address. If a shopper says one never arrived, check that your site can send email, for example with an email sending plugin.', 'nili-ai-shopping-assistant' ); ?></p>
		</div>
		<?php
	}

	public static function render_home() {
		$items = Inbox::items();

		self::render_sent();

		if ( ! $items ) {
			return;
		}
		?>
		<div class="np-card np-inbox" data-np-inbox data-np-owner-strings="<?php echo esc_attr( wp_json_encode( self::strings() ) ); ?>">
			<h2 id="np-inbox-title"><?php esc_html_e( 'Waiting for your yes', 'nili-ai-shopping-assistant' ); ?></h2>
			<p class="np-lead"><?php esc_html_e( 'Nili does none of these until you approve them.', 'nili-ai-shopping-assistant' ); ?></p>
			<ul class="np-inbox__list" aria-labelledby="np-inbox-title">
				<?php foreach ( $items as $index => $item ) : ?>
					<?php $title_id = 'np-inbox-item-' . (int) $index; ?>
					<li class="np-inbox__item" data-np-inbox-item data-source="<?php echo esc_attr( $item['source'] ); ?>" data-id="<?php echo esc_attr( $item['id'] ); ?>">
						<div class="np-inbox__text">
							<strong id="<?php echo esc_attr( $title_id ); ?>"><?php echo esc_html( '' !== $item['title'] ? $item['title'] : $item['label'] ); ?></strong>
							<?php if ( '' !== $item['detail'] ) : ?>
								<span class="np-inbox__detail"><?php echo esc_html( $item['detail'] ); ?></span>
							<?php endif; ?>
							<span class="np-inbox__meta">
								<?php echo esc_html( $item['label'] ); ?>
								<?php if ( $item['created_at'] > 0 ) : ?>
									&middot;
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: how long ago, e.g. "2 hours". */
											__( '%s ago', 'nili-ai-shopping-assistant' ),
											human_time_diff( $item['created_at'] )
										)
									);
									?>
								<?php endif; ?>
							</span>
						</div>
						<div class="np-inbox__actions">
							<button type="button" class="np-button np-button--primary" data-np-inbox-decide="approve" aria-describedby="<?php echo esc_attr( $title_id ); ?>"><?php esc_html_e( 'Approve', 'nili-ai-shopping-assistant' ); ?></button>
							<button type="button" class="np-button np-button--ghost" data-np-inbox-decide="dismiss" aria-describedby="<?php echo esc_attr( $title_id ); ?>"><?php esc_html_e( 'Dismiss', 'nili-ai-shopping-assistant' ); ?></button>
							<span class="np-status" role="status" aria-live="polite"></span>
						</div>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}

	public static function render_fix_controls( array $job ) {
		$ids    = array_values( array_filter( array_map( 'intval', (array) ( $job['ids'] ?? array() ) ) ) );
		$target = isset( $job['target'] ) && is_array( $job['target'] ) ? $job['target'] : null;

		if ( ! $ids || ! $target || (int) $target['id'] <= 0 ) {
			return;
		}

		$post_id = (int) $target['id'];
		$product = Owner_Answers::is_product( $post_id );
		$page    = ! $product && in_array( get_post_type( $post_id ), array( 'page', 'post' ), true ) && current_user_can( 'edit_post', $post_id );

		if ( ! $product && ! $page ) {
			return;
		}

		$id   = $ids[0];
		$form = 'np-fix-form-' . $id;
		$text = 'np-fix-text-' . $id;
		?>
		<div class="np-answer np-fix" data-np-answer data-interaction="<?php echo esc_attr( $id ); ?>" data-also="<?php echo esc_attr( implode( ',', $ids ) ); ?>" data-question="<?php echo esc_attr( (string) ( $job['q'] ?? '' ) ); ?>">
			<div class="np-answer__buttons">
				<button type="button" class="np-button np-button--primary" data-np-answer-draft aria-controls="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Apply this fix', 'nili-ai-shopping-assistant' ); ?></button>
			</div>
			<form class="np-answer__form" id="<?php echo esc_attr( $form ); ?>" data-np-answer-form hidden>
				<label class="np-field" for="<?php echo esc_attr( $text ); ?>-q">
					<span class="np-field__label"><?php esc_html_e( 'The question, as it will appear', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" id="<?php echo esc_attr( $text ); ?>-q" name="question" maxlength="<?php echo esc_attr( Owner_Answers::QUESTION_LENGTH ); ?>" value="<?php echo esc_attr( Owner_Answers::clean_question( (string) ( $job['q'] ?? '' ) ) ); ?>" />
				</label>
				<label class="np-field" for="<?php echo esc_attr( $text ); ?>">
					<span class="np-field__label"><?php esc_html_e( 'The answer', 'nili-ai-shopping-assistant' ); ?></span>
					<textarea id="<?php echo esc_attr( $text ); ?>" name="answer" rows="4" maxlength="<?php echo esc_attr( Owner_Answers::ANSWER_LENGTH ); ?>"></textarea>
				</label>
				<label class="np-check">
					<?php if ( $product ) : ?>
						<input type="checkbox" name="product" value="<?php echo esc_attr( $post_id ); ?>" checked />
						<span>
							<?php
							printf(
								/* translators: %s: product name. */
								esc_html__( 'Show it on the %s page, under Questions shoppers asked', 'nili-ai-shopping-assistant' ),
								'<strong>' . esc_html( (string) $target['name'] ) . '</strong>'
							);
							?>
						</span>
					<?php else : ?>
						<input type="checkbox" name="page" value="<?php echo esc_attr( $post_id ); ?>" checked />
						<span>
							<?php
							printf(
								/* translators: %s: page name. */
								esc_html__( 'Add it to the end of the %s page. WordPress keeps the previous version, so you can undo it from the page history.', 'nili-ai-shopping-assistant' ),
								'<strong>' . esc_html( (string) $target['name'] ) . '</strong>'
							);
							?>
						</span>
					<?php endif; ?>
				</label>
				<p class="np-field__hint"><?php esc_html_e( 'Nili drafts this from what your store already says. Check it and change anything before you save. Nothing changes until you press Save.', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-actions">
					<button type="submit" class="np-button np-button--primary"><?php esc_html_e( 'Save', 'nili-ai-shopping-assistant' ); ?></button>
					<button type="button" class="np-button np-button--ghost" data-np-answer-cancel><?php esc_html_e( 'Cancel', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
				<span class="np-status" role="status" aria-live="polite" data-np-answer-status></span>
			</form>
		</div>
		<?php
	}

	public static function render_answer_controls( array $gap ) {
		$id   = (int) ( $gap['id'] ?? 0 );
		$form = 'np-answer-form-' . $id;
		$text = 'np-answer-text-' . $id;
		?>
		<div class="np-answer" data-np-answer data-interaction="<?php echo esc_attr( $id ); ?>" data-question="<?php echo esc_attr( (string) ( $gap['question'] ?? '' ) ); ?>">
			<div class="np-answer__buttons">
				<button type="button" class="np-button np-button--ghost" data-np-answer-open aria-expanded="false" aria-controls="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Answer it', 'nili-ai-shopping-assistant' ); ?></button>
				<button type="button" class="np-button np-button--ghost" data-np-answer-draft aria-controls="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Draft an answer', 'nili-ai-shopping-assistant' ); ?></button>
			</div>
			<form class="np-answer__form" id="<?php echo esc_attr( $form ); ?>" data-np-answer-form hidden>
				<label class="np-field" for="<?php echo esc_attr( $text ); ?>-q">
					<span class="np-field__label"><?php esc_html_e( 'The question, as shoppers will see it answered', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" id="<?php echo esc_attr( $text ); ?>-q" name="question" maxlength="<?php echo esc_attr( Owner_Answers::QUESTION_LENGTH ); ?>" value="<?php echo esc_attr( Owner_Answers::clean_question( \Nili\Privacy_Tools::mask_details( (string) ( $gap['question'] ?? '' ) ) ) ); ?>" />
				</label>
				<label class="np-field" for="<?php echo esc_attr( $text ); ?>">
					<span class="np-field__label"><?php esc_html_e( 'Your answer', 'nili-ai-shopping-assistant' ); ?></span>
					<textarea id="<?php echo esc_attr( $text ); ?>" name="answer" rows="4" maxlength="<?php echo esc_attr( Owner_Answers::ANSWER_LENGTH ); ?>"></textarea>
				</label>
				<?php $page_product = Owner_Answers::product_from_url( (string) ( $gap['page_url'] ?? '' ) ); ?>
				<?php if ( $page_product > 0 ) : ?>
					<label class="np-check">
						<input type="checkbox" name="product" value="<?php echo esc_attr( $page_product ); ?>" />
						<span>
							<?php
							printf(
								/* translators: %s: product name. */
								esc_html__( 'Also show this question and answer on the %s page, under Questions shoppers asked', 'nili-ai-shopping-assistant' ),
								'<strong>' . esc_html( get_the_title( $page_product ) ) . '</strong>'
							);
							?>
						</span>
					</label>
				<?php endif; ?>
				<p class="np-field__hint"><?php esc_html_e( 'Nili uses this answer whenever someone asks something like it. Drafts do not use your answers, and nothing is saved until you press Save.', 'nili-ai-shopping-assistant' ); ?></p>
				<div class="np-actions">
					<button type="submit" class="np-button np-button--primary"><?php esc_html_e( 'Save', 'nili-ai-shopping-assistant' ); ?></button>
					<button type="button" class="np-button np-button--ghost" data-np-answer-cancel><?php esc_html_e( 'Cancel', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
				<span class="np-status" role="status" aria-live="polite" data-np-answer-status></span>
			</form>
		</div>
		<?php
	}

	public static function render_answers_card() {
		$answers = Owner_Answers::all();
		?>
		<div class="np-card np-answers" data-np-answers data-np-owner-strings="<?php echo esc_attr( wp_json_encode( self::strings() ) ); ?>">
			<h2><?php esc_html_e( 'Your answers', 'nili-ai-shopping-assistant' ); ?></h2>
			<p class="np-lead"><?php esc_html_e( 'Answers you wrote yourself. Nili reads them straight away and gives them as the shop\'s own word.', 'nili-ai-shopping-assistant' ); ?></p>
			<p class="np-field__hint" data-np-answers-empty <?php echo $answers ? 'hidden' : ''; ?>><?php esc_html_e( 'None yet. Use "Answer it" next to a question under Questions.', 'nili-ai-shopping-assistant' ); ?></p>
			<datalist id="np-product-list">
				<?php foreach ( self::product_choices() as $choice ) : ?>
					<option value="<?php echo esc_attr( $choice ); ?>"></option>
				<?php endforeach; ?>
			</datalist>
			<ul class="np-answerlist" data-np-answerlist>
				<?php foreach ( $answers as $answer ) : ?>
					<?php self::answer_item( $answer ); ?>
				<?php endforeach; ?>
			</ul>
			<template data-np-answer-template>
				<?php self::answer_item( array( 'id' => 0, 'question' => '', 'answer' => '', 'product' => '' ) ); ?>
			</template>
			<span class="np-status" role="status" aria-live="polite" data-np-answers-status></span>
		</div>
		<?php
	}

	private static function answer_item( array $answer ) {
		$id   = (int) $answer['id'];
		$form = 'np-answer-edit-' . $id;
		?>
		<li class="np-answerlist__item" data-answer-id="<?php echo esc_attr( $id ); ?>">
			<div class="np-answerlist__view" data-np-answer-view>
				<strong class="np-answerlist__q" data-np-answer-q><?php echo esc_html( $answer['question'] ); ?></strong>
				<p class="np-answerlist__a" data-np-answer-a><?php echo esc_html( $answer['answer'] ); ?></p>
				<p class="np-answerlist__page" data-np-answer-page<?php echo '' === (string) ( $answer['product'] ?? '' ) ? ' hidden' : ''; ?>>
					<?php esc_html_e( 'Shown on the product page:', 'nili-ai-shopping-assistant' ); ?>
					<span data-np-answer-page-name><?php echo esc_html( preg_replace( '/\s*\(#\d+\)$/', '', (string) ( $answer['product'] ?? '' ) ) ); ?></span>
				</p>
				<div class="np-answerlist__actions">
					<button type="button" class="np-button np-button--ghost" data-np-answer-edit aria-expanded="false" aria-controls="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Edit', 'nili-ai-shopping-assistant' ); ?></button>
					<button type="button" class="np-link-danger" data-np-answer-delete><?php esc_html_e( 'Delete', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
			</div>
			<form class="np-answer__form" id="<?php echo esc_attr( $form ); ?>" data-np-answer-edit-form hidden>
				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Question', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" name="question" maxlength="<?php echo esc_attr( Owner_Answers::QUESTION_LENGTH ); ?>" value="<?php echo esc_attr( $answer['question'] ); ?>" />
				</label>
				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Your answer', 'nili-ai-shopping-assistant' ); ?></span>
					<textarea name="answer" rows="4" maxlength="<?php echo esc_attr( Owner_Answers::ANSWER_LENGTH ); ?>"><?php echo esc_textarea( $answer['answer'] ); ?></textarea>
				</label>
				<label class="np-field">
					<span class="np-field__label"><?php esc_html_e( 'Show on a product page (optional)', 'nili-ai-shopping-assistant' ); ?></span>
					<input type="text" name="product" list="np-product-list" autocomplete="off" value="<?php echo esc_attr( (string) ( $answer['product'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Start typing a product name', 'nili-ai-shopping-assistant' ); ?>" />
					<span class="np-field__hint"><?php esc_html_e( 'Shoppers see it under Questions shoppers asked on that product. Leave empty to keep it off every page.', 'nili-ai-shopping-assistant' ); ?></span>
				</label>
				<div class="np-actions">
					<button type="submit" class="np-button np-button--primary"><?php esc_html_e( 'Save', 'nili-ai-shopping-assistant' ); ?></button>
					<button type="button" class="np-button np-button--ghost" data-np-answer-cancel><?php esc_html_e( 'Cancel', 'nili-ai-shopping-assistant' ); ?></button>
				</div>
				<span class="np-status" role="status" aria-live="polite" data-np-answer-status></span>
			</form>
		</li>
		<?php
	}

	public static function product_choices( $limit = 300 ) {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}

		$ids = (array) wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => max( 1, (int) $limit ),
				'orderby' => 'title',
				'order'   => 'ASC',
				'return'  => 'ids',
			)
		);

		if ( function_exists( '_prime_post_caches' ) && $ids ) {
			_prime_post_caches( array_map( 'intval', $ids ), false, false );
		}

		return array_values( array_filter( array_map( array( Owner_Answers::class, 'product_label' ), $ids ) ) );
	}

	private static function questions_changed() {
		if ( class_exists( '\\Nili\\Seo\\Scanner' ) && method_exists( '\\Nili\\Seo\\Scanner', 'questions_changed' ) ) {
			\Nili\Seo\Scanner::questions_changed();
		}
	}
}
