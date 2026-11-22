<?php
/**
 * @package Nili
 */

namespace Nili;

use Nili\Seo\Classifier;

defined( 'ABSPATH' ) || exit;

class Ability_Hints {

	const INTENTS = array( 'orders', 'purchase_help', 'returns', 'stock', 'basket', 'compare', 'choose' );

	const WORDS = array(
		'orders'        => array(
			'where is my order', "where's my order", 'where is my parcel', "where's my parcel", 'where is my package', "where's my package", 'where is my delivery',
			'order status', 'status of my order', 'track my', 'tracking number', 'tracking code', 'has my order', 'did my order', 'my order arrive', 'when will my order',
			'my parcel', 'my package', 'not arrived', "hasn't arrived", 'has not arrived', "didn't arrive", 'did not arrive', 'not received', "haven't received", 'have not received', 'never received', 'order number',
			'mi pedido', 'estado del pedido', 'seguimiento del pedido', 'no ha llegado', 'número de pedido',
			'ma commande', 'mon colis', 'suivi de commande', 'pas reçu', 'numéro de commande',
			'meine bestellung', 'mein paket', 'sendungsverfolgung', 'bestellnummer', 'nicht angekommen',
			'il mio ordine', 'tracciamento', 'numero ordine', 'non è arrivato',
			'mijn bestelling', 'mijn pakket', 'track en trace', 'bestelnummer',
			'meu pedido', 'minha encomenda', 'rastreio', 'rastreamento', 'número do pedido',
			'طلبي', 'رقم الطلب', 'تتبع الطلب',
			'سفارش من', 'سفارشم', 'کد رهگیری', 'پیگیری سفارش',
			'我的订单', '订单号', '物流信息', '快递到哪',
			'注文番号', '配送状況', '届かない',
			'siparişim', 'sipariş numarası', 'kargom', 'kargo takip',
			'moje zamówienie', 'numer zamówienia', 'moja przesyłka',
			'мой заказ', 'номер заказа', 'отследить',
		),
		'purchase_help' => array(
			'can i still return', 'can i still send', 'still return', 'still be returned', 'can i still get a refund', 'can i still exchange', 'too late to return',
			'still within the return', 'still in the return', 'eligible for a return', 'eligible for a refund', 'still under warranty', 'is it still under', 'still covered by',
			'todavía puedo devolver', 'aún puedo devolver', 'sigue en garantía',
			'puis-je encore retourner', 'encore retourner', 'encore sous garantie',
			'kann ich noch zurückgeben', 'kann ich noch zurückschicken', 'noch garantie',
			'posso ancora restituire', 'ancora in garanzia',
			'kan ik nog terugsturen', 'nog garantie',
			'ainda posso devolver', 'ainda na garantia',
		),
		'returns'       => array(
			'i want to return', 'i would like to return', "i'd like to return", 'i need to return', 'return my', 'return this', 'return it', 'return these',
			'exchange my', 'exchange it', 'exchange this', 'exchange for', 'swap it for', 'send it back', 'wrong size', "doesn't fit", 'does not fit', "don't fit", 'start a return', 'make a return', 'how do i return',
			'quiero devolver', 'devolver mi', 'cambiar mi', 'cambiar por',
			'je veux retourner', 'retourner ma', 'retourner mon', 'échanger mon', 'échanger ma', 'renvoyer mon', 'renvoyer ma',
			'zurückschicken', 'zurückgeben', 'umtauschen',
			'voglio restituire', 'restituire il', 'cambiare la taglia',
			'terugsturen', 'ruilen', 'retourneren',
			'quero devolver', 'quero trocar',
			'أريد إرجاع', 'أريد استبدال',
			'مرجوع کنم', 'تعویض کنم',
			'我要退货', '我要换货', '退回',
			'返品したい', '交換したい',
			'iade etmek istiyorum', 'değiştirmek istiyorum',
			'chcę zwrócić', 'chcę wymienić',
			'хочу вернуть', 'хочу обменять',
		),
		'stock'         => array(
			'back in stock', 'in stock again', 'restock', 'out of stock', 'sold out', 'available again', 'notify me', 'when will it be back', 'come back in stock', 'coming back',
			'agotado', 'disponible de nuevo', 'cuándo vuelve',
			'rupture de stock', 'de nouveau disponible', 'épuisé',
			'ausverkauft', 'wieder verfügbar', 'wieder lieferbar',
			'esaurito', 'di nuovo disponibile',
			'uitverkocht', 'weer op voorraad',
			'esgotado', 'disponível novamente',
			'نفد', 'متى يتوفر',
			'ناموجود', 'کی موجود',
			'缺货', '补货', '到货',
			'在庫切れ', '再入荷',
			'stokta yok', 'tekrar stok',
			'niedostępny', 'kiedy będzie dostępny',
			'нет в наличии', 'когда появится',
		),
		'basket'        => array(
			'add to cart', 'add to my cart', 'add to basket', 'add to my basket', 'add it to', 'put it in my', 'i want to buy', 'i would like to buy', "i'd like to buy", "i'll take", 'i will take', 'how do i order', 'how can i order', 'can you add',
			'añadir al carrito', 'agregar al carrito', 'quiero comprar',
			'ajouter au panier', 'je veux acheter',
			'in den warenkorb', 'ich möchte kaufen',
			'aggiungi al carrello', 'voglio comprare',
			'in winkelwagen', 'wil kopen',
			'adicionar ao carrinho', 'quero comprar',
			'أضف إلى السلة', 'أريد شراء',
			'به سبد', 'می‌خواهم بخرم',
			'加入购物车', '我要买',
			'カートに入れ', '購入したい',
			'sepete ekle', 'satın almak istiyorum',
			'dodaj do koszyka', 'chcę kupić',
			'добавь в корзину', 'хочу купить',
		),
		'compare'       => array(
			'difference between', "what's the difference", 'what is the difference', 'compare', 'comparison', 'vs', 'versus', 'which is better', 'which one is better',
			'diferencia entre', 'comparar', 'cuál es mejor',
			'différence entre', 'comparer', 'lequel est mieux',
			'unterschied zwischen', 'vergleich', 'welche ist besser',
			'differenza tra', 'confrontare',
			'verschil tussen', 'vergelijk',
			'diferença entre',
			'الفرق بين', 'مقارنة',
			'فرق بین', 'مقایسه',
			'区别', '比较', '哪个好',
			'違い', '比較',
			'arasındaki fark', 'karşılaştır',
			'różnica między', 'porównaj',
			'разница между', 'сравнить',
		),
		'choose'        => array(
			'help me choose', 'help me pick', 'help me decide', 'which should i', 'which one should i', 'what should i get', 'what should i buy', 'what do you recommend', 'can you recommend', 'recommend me', 'any recommendations', 'gift for', 'present for', 'not sure which',
			'ayúdame a elegir', 'qué me recomiendas', 'regalo para',
			'aidez-moi à choisir', 'que me conseillez', 'cadeau pour',
			'hilf mir bei der auswahl', 'was empfehlen sie', 'geschenk für',
			'aiutami a scegliere', 'cosa mi consigli', 'regalo per',
			'help me kiezen', 'wat raad je aan', 'cadeau voor',
			'ajude-me a escolher', 'o que recomenda', 'presente para',
			'ساعدني في الاختيار', 'هدية ل',
			'کمکم کن انتخاب', 'هدیه برای',
			'帮我选', '送礼',
			'選んで', 'プレゼント',
			'seçmeme yardım', 'ne önerirsiniz', 'hediye',
			'pomóż mi wybrać', 'co polecasz', 'prezent dla',
			'помогите выбрать', 'что посоветуете', 'подарок',
		),
	);

	public static function intent_of( $text ) {
		$text = str_replace( array( "\u{2019}", "\u{2018}", '`' ), "'", (string) $text );

		if ( '' === trim( $text ) ) {
			return '';
		}

		foreach ( self::INTENTS as $intent ) {
			if ( 'orders' === $intent && self::order_number( $text ) ) {
				return 'orders';
			}

			if ( self::mentions( $text, self::WORDS[ $intent ] ) ) {
				return $intent;
			}
		}

		return '';
	}

	public static function order_number( $text ) {
		return (bool) preg_match( '/#\s?\d{3,}\b|\border\s*(?:no\.?|number|nr\.?|#)?\s*:?\s*\d{3,}\b/iu', (string) $text );
	}

	private static function mentions( $text, array $words ) {
		if ( class_exists( Classifier::class ) ) {
			return Classifier::mentions( $text, $words );
		}

		$text = mb_strtolower( (string) $text );

		foreach ( $words as $word ) {
			if ( false !== mb_strpos( $text, mb_strtolower( $word ) ) ) {
				return true;
			}
		}

		return false;
	}
}
