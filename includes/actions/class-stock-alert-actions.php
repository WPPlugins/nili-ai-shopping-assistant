<?php

namespace Nili\Actions;

use Nili\Activity;
use Nili\Stock_Alerts;

defined( 'ABSPATH' ) || exit;

class Stock_Alert_Actions {

	const QUESTION = 'Can I email you once when this is back in stock? We will not use your email for anything else.';

	const YES = array( '1', 'true', 'yes' );

	public static function register() {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		Action_Registry::register(
			'notify_back_in_stock',
			array(
				'description'    => 'Take a request to email the shopper once when an out of stock product returns. Only for a product in STORE KNOWLEDGE whose AVAILABILITY says it is out of stock. Before anything is saved the shopper must answer yes to exactly this question, asked in their language: "' . self::QUESTION . '" When the shopper asks to be emailed and has written their own email address, use this action and the site tells you whether to ask the question first. Use it again only when the shopper answers yes in their very next message. Pass the product\'s LINK exactly as shown as product, the email address the shopper wrote as email, and consent as true only when they said yes. Never set consent to true for any other reason, never use an email address the shopper did not write themselves, and never sign up anyone other than the shopper who is writing, such as a friend or family member. If they ask you to sign up someone else, do not use this action: say kindly that only the person who wants the email can ask for it, with their own address, and that they are welcome to ask here themselves.',
				'requires_login' => false,
				'mutates'        => true,
				'ability'        => 'ability_back_in_stock',
				'args'           => array(
					'product' => array(
						'type'     => 'string',
						'required' => true,
					),
					'email'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'consent' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
				'handler'        => array( __CLASS__, 'notify' ),
			)
		);
	}

	const YES_WORDS = '/(^|[^\\p{L}])(yes|yeah|yep|yup|sure|ok|okay|please|of course|go ahead|do it|sounds good|absolutely|definitely|s[ií]|claro|vale|por favor|de acuerdo|perfecto|oui|ouais|d\'accord|bien s[uû]r|volontiers|ja|gerne|gern|klar|nat[uü]rlich|bitte|einverstanden|certo|va bene|per favore|volentieri|sim|pode|com certeza|graag|prima|ok[eé])($|[^\\p{L}])/u';

	const NO_WORDS = '/(^|[^\\p{L}])(no|nope|nah|not|don\'t|dont|never|non|nein|nicht|kein|keine|n[aã]o|nee|niet|nada|jamais|mai|pas)($|[^\\p{L}])/u';

	const SOMEONE_ELSE = array(
		'/(*UCP)\\b(my|our)\\s+(best\\s+)?(friends?|wife|husband|partner|mum|mom|mother|dad|father|parents?|sister|brother|sons?|daughters?|kids?|child|children|colleagues?|co-?workers?|boss|girlfriend|boyfriend|neighbou?r|aunt|uncle|cousin|grand(ma|mother|pa|father)|niece|nephew|fianc[ée]e?|clients?|customers?)\\b/u',
		'/(*UCP)\\b(his|her|their)\\s+(e-?mail|address)\\b/u',
		'/(*UCP)\\b(someone|somebody)\\s+else\\b/u',
		'/(*UCP)\\b(mi|mis|nuestr[oa]s?)\\s+(amig[oa]s?|espos[oa]|marido|mujer|pareja|madre|mam[aá]|padre|pap[aá]|herman[oa]s?|hij[oa]s?|novi[oa]|compa[nñ]er[oa]|jefe|vecin[oa])\\b/u',
		'/(*UCP)\\b(otra persona|alguien m[aá]s|outra pessoa|quelqu\'un d\'autre|jemand anders|jemand anderen|qualcun altro|iemand anders)\\b/u',
		'/(*UCP)\\b(mon|ma|mes|notre|nos)\\s+(ami|amie|amis|copain|copine|femme|mari|[ée]pou(se|x)|m[èe]re|maman|p[èe]re|papa|fr[èe]re|s(œ|oe)ur|fils|fille|coll[èe]gue|patron|voisine?)\\b/u',
		'/(*UCP)\\b(mein|meine|meinen|meinem|meiner|unser|unsere)\\s+(freund|freundin|frau|mann|ehemann|ehefrau|partner|partnerin|mutter|mama|vater|papa|bruder|schwester|sohn|tochter|kollege|kollegin|chef|chefin|nachbar|nachbarin)\\b/u',
		'/(*UCP)\\b(mio|mia|miei|mie)\\s+(amic[oaie]|moglie|marito|madre|mamma|padre|pap[aà]|fratello|sorella|figli[oa]|collega|capo|vicin[oa]|ragazz[oa])\\b/u',
		'/(*UCP)\\b(meu|minha|meus|minhas)\\s+(amig[oa]s?|espos[oa]|marido|mulher|m[ãa]e|pai|irm[ãa]o?|filh[oa]s?|colega|chefe|vizinh[oa]|namorad[oa])\\b/u',
		'/(*UCP)\\b(mijn|onze)\\s+(vriend|vriendin|vrouw|man|partner|moeder|vader|broer|zus|zoon|dochter|collega|baas|buurman|buurvrouw)\\b/u',
	);

	private static $asked = 0;

	private static $asked_for = '';

	public static function asked() {
		return self::$asked;
	}

	public static function asked_for() {
		return self::$asked_for;
	}

	public static function reset() {
		self::$asked     = 0;
		self::$asked_for = '';
	}

	public static function address_key( $email ) {
		$email = Stock_Alerts::normalise_email( $email );

		return '' === $email ? '' : hash( 'sha256', 'nili-consent|' . $email );
	}

	public static function said_yes( $text ) {
		$text = mb_strtolower( trim( (string) $text ) );

		if ( '' === $text || preg_match( self::NO_WORDS, $text ) ) {
			return false;
		}

		if ( preg_match( self::YES_WORDS, $text ) ) {
			return true;
		}

		return null;
	}

	public static function for_someone_else( $text ) {
		$text = mb_strtolower( (string) $text );

		foreach ( self::SOMEONE_ELSE as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				return true;
			}
		}

		return false;
	}

	public static function written_in( $email, array $messages ) {
		foreach ( array_reverse( $messages ) as $message ) {
			if ( false !== strpos( mb_strtolower( (string) $message ), $email ) ) {
				return (string) $message;
			}
		}

		return '';
	}

	public static function notify( array $args ) {
		$consent = strtolower( trim( (string) ( $args['consent'] ?? '' ) ) );
		$email   = Stock_Alerts::normalise_email( $args['email'] ?? '' );

		if ( '' === $email ) {
			return self::outcome( false, 'invalid_email', 'Nothing was saved. That email address does not look right. Ask the shopper to check it and write it again.' );
		}

		$product_id = Cart_Actions::id_from_link( (string) ( $args['product'] ?? '' ) );
		$product    = self::shop_product( $product_id );

		if ( ! $product ) {
			return self::outcome( false, 'no_such_product', 'Nothing was saved. That is not a product this shop sells. Say so plainly.' );
		}

		$name = html_entity_decode( wp_strip_all_tags( (string) $product->get_name() ), ENT_QUOTES, 'UTF-8' );

		if ( $product->is_in_stock() ) {
			return self::outcome( false, 'in_stock', 'Nothing was saved. This product is in stock now, so there is nothing to wait for. Tell the shopper it can be bought today.', $name );
		}

		$messages = Action_Registry::shopper_messages();

		if ( null === $messages ) {
			return self::outcome( false, 'not_saved', 'Nothing was saved. Suggest checking the product page again later.', $name );
		}

		$latest  = (string) end( $messages );
		$written = self::written_in( $email, $messages );

		if ( self::for_someone_else( $written ) || self::for_someone_else( $latest ) ) {
			return self::outcome( false, 'not_their_own', 'Nothing was saved. Only the person who wants the email can ask for it, with their own address. Say so kindly, and say the other person is welcome to ask here themselves. If the address is in fact the shopper\'s own, they can write it again and say so.', $name );
		}

		$yes = self::said_yes( $latest );

		$bound = (string) Action_Registry::asked_for();

		if ( (int) Action_Registry::asked_before() !== (int) $product_id || '' === $bound || ! hash_equals( $bound, self::address_key( $email ) ) || ! in_array( $consent, self::YES, true ) || false === $yes || ( null === $yes && preg_match( '/[a-z]/i', $latest ) ) ) {
			self::$asked     = (int) $product_id;
			self::$asked_for = self::address_key( $email );

			return self::outcome( false, 'needs_consent', 'Nothing was saved yet. Ask the shopper exactly this, in their language, and nothing else about it: "' . self::QUESTION . '" Save it only if their next message says yes.', $name );
		}

		$result = Stock_Alerts::request( $product_id, $email );
		switch ( $result ) {
			case 'taken':
				Activity::record( 'stock_alert', $name );

				return self::outcome( true, 'taken', 'Confirm in one sentence that the shop will email them once when this product is back. Do not repeat their email address.', $name );

			case 'already':
				return self::outcome( true, 'already_asked', 'Confirm in one sentence that the shop will email them once when this product is back. Do not repeat their email address.', $name );

			case 'limit':
				return self::outcome( false, 'limit', 'Nothing was saved: this shopper has already asked for as many of these emails as one person can today. Say so in those terms, without suggesting the shop has a problem, and suggest asking again tomorrow or checking the product page.', $name );

			default:
				return self::outcome( false, 'not_saved', 'The request could not be saved just now. Suggest checking the product page again later.', $name );
		}
	}

	private static function shop_product( $id ) {
		$product = $id ? wc_get_product( (int) $id ) : null;

		if ( ! $product || ! $product->exists() || 'publish' !== $product->get_status() ) {
			return null;
		}

		return 'hidden' === $product->get_catalog_visibility() ? null : $product;
	}

	private static function outcome( $ok, $reason, $note, $product = '' ) {
		$out = array(
			'ok'     => (bool) $ok,
			'reason' => $reason,
			'note'   => $note,
		);

		if ( '' !== $product ) {
			$out['product'] = $product;
		}

		return $out;
	}
}
