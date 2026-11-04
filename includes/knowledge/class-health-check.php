<?php
/**
 * Tells the store owner what is wrong with their own catalogue.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * The catalogue health report.
 *
 * This runs entirely on data the site already has: no AI call, no cost, no
 * network. That matters commercially, it means every plan including the free
 * one can have it, and it lands within a minute of installation, before a
 * single shopper has asked anything.
 *
 * It also does something subtler. When retrieval later struggles on a thin
 * product description, the owner has already been told that description is
 * thin. The failure reads as "my catalogue needs work" rather than "this
 * plugin is broken", which is the difference between a support ticket and a
 * task they complete themselves.
 */
class Health_Check {

	const OPTION = 'nili_health_report';

	/** Below this many words, a description gives retrieval almost nothing to match. */
	const THIN_DESCRIPTION_WORDS = 15;

	/** An attribute used on at least this share of products is treated as expected. */
	const ATTRIBUTE_EXPECTED_AT = 0.3;

	/** Above this share, the few products missing it are the exception worth flagging. */
	const ATTRIBUTE_UNIVERSAL_AT = 0.95;

	/** Name similarity above which two products are probably the same thing twice. */
	const DUPLICATE_SIMILARITY = 0.65;

	/**
	 * Topics shoppers reliably ask about, and the words that indicate a page
	 * covers each one.
	 *
	 * @return array<string,array>
	 */
	private static function expected_topics() {
		return array(
			'shipping'      => array(
				'label' => __( 'Delivery and shipping', 'nili-ai-shopping-assistant' ),
				'words' => array( 'shipping', 'delivery', 'dispatch', 'postage', 'courier', 'envío', 'envio', 'entrega', 'livraison', 'expédition', 'versand', 'lieferung', 'spedizione', 'consegna', 'verzending', 'levering', 'frete', 'شحن', 'توصيل', 'ارسال', 'حمل و نقل', '配送', '运输', '送货', '发货', '送料', '発送', 'доставка', 'kargo', 'teslimat', 'wysyłka', 'dostawa' ),
				'shop'  => true,
			),
			'returns'       => array(
				'label' => __( 'Returns and refunds', 'nili-ai-shopping-assistant' ),
				'words' => array( 'return', 'refund', 'exchange', 'money back', 'devolución', 'devoluciones', 'reembolso', 'retour', 'rembours', 'rückgabe', 'rücksendung', 'erstattung', 'widerruf', 'reso', 'resi', 'rimborso', 'terugbetaling', 'ruilen', 'devolução', 'troca', 'إرجاع', 'استرجاع', 'استرداد', 'مرجوعی', 'بازگشت وجه', '退货', '退款', '退换', '返品', '返金', 'возврат', 'iade', 'zwrot' ),
				'shop'  => true,
			),
			'sizing'        => array(
				'label' => __( 'Sizes and dimensions', 'nili-ai-shopping-assistant' ),
				'words' => array( 'size guide', 'size chart', 'sizing', 'measurement', 'dimension', 'width', 'height', 'fit guide', 'chest', 'waist', 'talla', 'medidas', 'taille', 'dimensions', 'größe', 'größen', 'maße', 'taglia', 'taglie', 'misure', 'maten', 'afmetingen', 'tamanho', 'مقاس', 'أبعاد', 'سایز', 'ابعاد', '尺码', '尺寸', 'サイズ', '寸法', 'размер', 'beden', 'ölçü', 'rozmiar', 'wymiary' ),
				'shop'  => true,
			),
			'warranty'      => array(
				'label' => __( 'Warranty and repairs', 'nili-ai-shopping-assistant' ),
				'words' => array( 'warranty', 'guarantee', 'repair', 'faulty', 'garantía', 'garantie', 'réparation', 'gewährleistung', 'reparatur', 'garanzia', 'riparazione', 'reparatie', 'garantia', 'reparo', 'ضمان', 'صيانة', 'گارانتی', 'ضمانت', '保修', '质保', '维修', '保証', '修理', 'гарантия', 'ремонт', 'garanti', 'gwarancja', 'naprawa' ),
				'shop'  => true,
			),
			'international' => array(
				'label' => __( 'International orders', 'nili-ai-shopping-assistant' ),
				'words' => array( 'international', 'worldwide', 'overseas', 'customs', 'duties', 'outside the', 'internacional', 'extranjero', 'aduana', 'étranger', 'douane', 'ausland', 'zoll', 'internazional', 'estero', 'dogana', 'internationaal', 'buitenland', 'exterior', 'alfândega', 'دولي', 'جمارك', 'بین‌المللی', 'گمرک', '国际', '海外', '关税', '国際', '関税', 'международн', 'таможн', 'uluslararası', 'yurt dışı', 'gümrük', 'międzynarodow', 'zagranic' ),
				'shop'  => true,
			),
			'contact'       => array(
				'label' => __( 'How to contact you', 'nili-ai-shopping-assistant' ),
				'words' => array( 'contact', 'email us', 'phone', 'opening hours', 'get in touch', 'contacto', 'teléfono', 'téléphone', 'kontakt', 'telefon', 'öffnungszeiten', 'contatt', 'telefono', 'telefoon', 'openingstijden', 'contato', 'telefone', 'اتصل', 'تواصل', 'هاتف', 'تماس', 'تلفن', '联系', '电话', 'お問い合わせ', '連絡', '電話', 'контакт', 'телефон', 'iletişim' ),
			),
		);
	}

	/**
	 * @return array<string,array>
	 */
	public static function topics() {
		return self::expected_topics();
	}

	/**
	 * Run every check and store the report.
	 *
	 * @return array
	 */
	public static function run() {
		$products = self::load_products();
		$pages    = self::load_pages();

		$findings = array();

		foreach (
			array(
				self::check_thin_descriptions( $products ),
				self::check_missing_attributes( $products ),
				self::check_duplicates( $products ),
				self::check_missing_images( $products ),
				self::check_missing_topics( $pages, count( $products ) > 0 ),
			) as $finding
		) {
			if ( $finding ) {
				$findings[] = $finding;
			}
		}

		/*
		 * Order the work, not just the warnings. Severity leads, but within a band
		 * the finding touching more of the catalogue comes first, because that is
		 * where the same hour of work buys more.
		 */
		usort(
			$findings,
			static function ( $a, $b ) {
				$weight = array(
					'high'   => 0,
					'medium' => 1,
					'low'    => 2,
				);

				$bands = $weight[ $a['severity'] ] <=> $weight[ $b['severity'] ];

				return 0 !== $bands ? $bands : ( (int) $b['count'] <=> (int) $a['count'] );
			}
		);

		/*
		 * How much of the shop each one touches, measured against the right
		 * denominator: a finding about pages is a share of the pages. Dividing four
		 * thin pages by nine hundred products would report 0%.
		 */
		foreach ( $findings as $index => $finding ) {
			$of = 'missing-topics' === $finding['id'] ? count( $pages ) : count( $products );

			$findings[ $index ]['rank']  = $index + 1;
			$findings[ $index ]['of']    = $of;
			$findings[ $index ]['share'] = min( 100, (int) round( ( (int) $finding['count'] / max( 1, $of ) ) * 100 ) );
		}

		$report = array(
			'score'     => self::score( $findings, count( $products ) ),
			'products'  => count( $products ),
			'pages'     => count( $pages ),
			'findings'  => $findings,
			'generated' => current_time( 'mysql', true ),
			/*
			 * Stamped so a report written by an older version can say so. The report is a
			 * stored snapshot, not a live view, so a change to what the checks look for
			 * does not reach a shop until it runs again.
			 */
			'version'   => NILI_VERSION,
		);

		$report['grade'] = self::grade( $report['score'] );

		update_option( self::OPTION, $report, false );

		return $report;
	}

	/**
	 * Read the stored report without recomputing.
	 *
	 * @return array|null
	 */
	public static function latest() {
		$report = get_option( self::OPTION, null );

		return is_array( $report ) ? $report : null;
	}

	/**
	 * Whether the stored report predates the running version.
	 *
	 * @return bool
	 */
	public static function is_stale() {
		$report = self::latest();

		if ( ! $report ) {
			return false;
		}

		return ! isset( $report['version'] ) || NILI_VERSION !== $report['version'];
	}

	/**
	 * Turn findings into a score out of 100.
	 *
	 * Deliberately generous. The number exists to give a sense of direction and
	 * something to improve, not to shame anyone into uninstalling.
	 *
	 * @param array $findings Findings.
	 * @param int   $total    Product count.
	 * @return int
	 */
	private static function score( array $findings, $total ) {
		$score = 100;

		foreach ( $findings as $finding ) {
			$share = $total > 0 ? min( 1, $finding['count'] / max( 1, $total ) ) : 0;

			$ceiling = array(
				'high'   => 22,
				'medium' => 14,
				'low'    => 7,
			);

			$cap = $ceiling[ $finding['severity'] ];

			// A finding affecting everything costs the full weight; one affecting
			// a couple of products costs proportionally little.
			$score -= (int) round( $cap * ( 0.35 + 0.65 * $share ) );
		}

		return max( 5, min( 100, $score ) );
	}

	/**
	 * A word for the score, since a bare number means little.
	 *
	 * @param int $score Score out of 100.
	 * @return string
	 */
	public static function grade( $score ) {
		if ( $score >= 85 ) {
			return __( 'Ready to sell', 'nili-ai-shopping-assistant' );
		}

		if ( $score >= 70 ) {
			return __( 'Good, with gaps', 'nili-ai-shopping-assistant' );
		}

		if ( $score >= 50 ) {
			return __( 'Needs some work', 'nili-ai-shopping-assistant' );
		}

		return __( 'Needs attention', 'nili-ai-shopping-assistant' );
	}

	/* ------------------------------------------------------------------ *
	 * Checks
	 * ------------------------------------------------------------------ */

	/**
	 * Products whose description is too short to match anything.
	 *
	 * @param array $products Products.
	 * @return array|null
	 */
	private static function check_thin_descriptions( array $products ) {
		$hits = array();

		foreach ( $products as $product ) {
			$words = str_word_count( $product['text'] );

			if ( $words < self::THIN_DESCRIPTION_WORDS ) {
				$hits[] = self::item( $product, sprintf( /* translators: %d: word count. */ _n( '%d word', '%d words', $words, 'nili-ai-shopping-assistant' ), $words ) );
			}
		}

		if ( ! $hits ) {
			return null;
		}

		return array(
			'id'       => 'thin-descriptions',
			'severity' => 'high',
			'count'    => count( $hits ),
			'title'    => sprintf(
				/* translators: %d: number of products. */
				_n( '%d product barely describes itself', '%d products barely describe themselves', count( $hits ), 'nili-ai-shopping-assistant' ),
				count( $hits )
			),
			'detail'   => __( 'When someone asks for "something waterproof for hiking", the assistant matches their words against your descriptions. A product described in three words has almost nothing to match, so it will rarely be recommended, however good it is.', 'nili-ai-shopping-assistant' ),
			'action'   => __( 'Add two or three sentences saying what it is made of, who it suits, and when you would use it.', 'nili-ai-shopping-assistant' ),
			'items'    => array_slice( $hits, 0, 20 ),
		);
	}

	/**
	 * Attributes most products have and some are missing.
	 *
	 * Nothing here is hardcoded to a particular shop. If most of a catalogue
	 * lists Material, then Material is what this shop's customers expect, and
	 * the products without it are the gap.
	 *
	 * @param array $products Products.
	 * @return array|null
	 */
	private static function check_missing_attributes( array $products ) {
		$total = count( $products );

		if ( $total < 4 ) {
			return null;
		}

		$coverage = array();

		foreach ( $products as $product ) {
			foreach ( array_keys( $product['attributes'] ) as $name ) {
				$key              = strtolower( $name );
				$coverage[ $key ] = isset( $coverage[ $key ] ) ? $coverage[ $key ] + 1 : 1;
			}
		}

		$gaps  = array();
		$worst = null;

		foreach ( $coverage as $name => $used ) {
			$share = $used / $total;

			if ( $share < self::ATTRIBUTE_EXPECTED_AT || $share >= self::ATTRIBUTE_UNIVERSAL_AT ) {
				continue;
			}

			$missing = array();

			foreach ( $products as $product ) {
				$has = false;

				foreach ( array_keys( $product['attributes'] ) as $existing ) {
					if ( strtolower( $existing ) === $name ) {
						$has = true;
						break;
					}
				}

				if ( ! $has ) {
					$missing[] = self::item( $product, '' );
				}
			}

			if ( ! $missing ) {
				continue;
			}

			$gaps[] = array(
				'name'    => $name,
				'missing' => count( $missing ),
				'items'   => $missing,
			);

			if ( ! $worst || count( $missing ) > $worst['missing'] ) {
				$worst = array(
					'name'    => $name,
					'missing' => count( $missing ),
					'items'   => $missing,
				);
			}
		}

		if ( ! $worst ) {
			return null;
		}

		$label = ucfirst( $worst['name'] );
		$other = array();

		foreach ( $gaps as $gap ) {
			if ( $gap['name'] !== $worst['name'] ) {
				$other[] = sprintf( '%s (%d)', ucfirst( $gap['name'] ), $gap['missing'] );
			}
		}

		return array(
			'id'       => 'missing-attributes',
			'severity' => 'high',
			'count'    => $worst['missing'],
			'title'    => sprintf(
				/* translators: 1: number of products, 2: attribute name. */
				__( '%1$d products do not say their %2$s', 'nili-ai-shopping-assistant' ),
				$worst['missing'],
				strtolower( $label )
			),
			'detail'   => $other
				? sprintf(
					/* translators: 1: attribute name, 2: comma separated list of other gaps. */
					__( 'Most of your catalogue lists %1$s, so shoppers will expect it everywhere and will ask when it is absent. Other gaps: %2$s.', 'nili-ai-shopping-assistant' ),
					strtolower( $label ),
					implode( ', ', $other )
				)
				: sprintf(
					/* translators: %s: attribute name. */
					__( 'Most of your catalogue lists %s, so shoppers will expect it everywhere and will ask when it is absent.', 'nili-ai-shopping-assistant' ),
					strtolower( $label )
				),
			'action'   => sprintf(
				/* translators: %s: attribute name. */
				__( 'Add the %s attribute to these products, or mention it in the description.', 'nili-ai-shopping-assistant' ),
				strtolower( $label )
			),
			'items'    => array_slice( $worst['items'], 0, 20 ),
		);
	}

	/**
	 * Products that look like the same thing entered twice.
	 *
	 * @param array $products Products.
	 * @return array|null
	 */
	private static function check_duplicates( array $products ) {
		$pairs = array();
		$count = count( $products );

		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$similarity = self::similarity( $products[ $i ]['name'], $products[ $j ]['name'] );

				if ( $similarity >= self::DUPLICATE_SIMILARITY ) {
					$pairs[] = array(
						'name' => $products[ $i ]['name'] . '  ·  ' . $products[ $j ]['name'],
						'url'  => $products[ $i ]['url'],
						'edit' => $products[ $i ]['edit'],
						'note' => sprintf( '%d%% alike', (int) round( $similarity * 100 ) ),
					);
				}
			}
		}

		if ( ! $pairs ) {
			return null;
		}

		return array(
			'id'       => 'duplicates',
			'severity' => 'medium',
			'count'    => count( $pairs ),
			'title'    => sprintf(
				/* translators: %d: number of pairs. */
				_n( '%d pair of products looks like a duplicate', '%d pairs of products look like duplicates', count( $pairs ), 'nili-ai-shopping-assistant' ),
				count( $pairs )
			),
			'detail'   => __( 'Near-identical products split your shoppers between two pages, and the assistant may recommend the one with less stock or an older price.', 'nili-ai-shopping-assistant' ),
			'action'   => __( 'Merge them, or make the difference explicit in the name so both you and the assistant can tell them apart.', 'nili-ai-shopping-assistant' ),
			'items'    => array_slice( $pairs, 0, 20 ),
		);
	}

	/**
	 * Products with no image.
	 *
	 * @param array $products Products.
	 * @return array|null
	 */
	private static function check_missing_images( array $products ) {
		$hits = array();

		foreach ( $products as $product ) {
			if ( '' === $product['image'] ) {
				$hits[] = self::item( $product, '' );
			}
		}

		if ( ! $hits ) {
			return null;
		}

		return array(
			'id'       => 'missing-images',
			'severity' => 'medium',
			'count'    => count( $hits ),
			'title'    => sprintf(
				/* translators: %d: number of products. */
				_n( '%d product has no photo', '%d products have no photo', count( $hits ), 'nili-ai-shopping-assistant' ),
				count( $hits )
			),
			'detail'   => __( 'The assistant shows a picture with every recommendation. Products without one look unfinished next to the rest, and cannot be found by photo search.', 'nili-ai-shopping-assistant' ),
			'action'   => __( 'Add a main image to each of these.', 'nili-ai-shopping-assistant' ),
			'items'    => array_slice( $hits, 0, 20 ),
		);
	}

	/**
	 * Questions the shop has no page to answer.
	 *
	 * @param array $pages Page texts.
	 * @return array|null
	 */
	private static function check_missing_topics( array $pages, $has_shop = true ) {
		$haystack = mb_strtolower( implode( ' ', $pages ) );
		$missing  = array();

		foreach ( self::expected_topics() as $topic ) {
			/*
			 * Most of these are shop questions, and a site with no catalogue is not
			 * failing its shoppers by having no delivery page. Advice for a business
			 * someone is not in makes every other finding easier to dismiss.
			 */
			if ( ! empty( $topic['shop'] ) && ! $has_shop ) {
				continue;
			}

			$found = false;

			foreach ( $topic['words'] as $word ) {
				if ( false !== strpos( $haystack, mb_strtolower( $word ) ) ) {
					$found = true;
					break;
				}
			}

			if ( ! $found ) {
				$missing[] = array(
					'name' => $topic['label'],
					'url'  => '',
					'edit' => admin_url( 'post-new.php?post_type=page' ),
					'note' => __( 'nothing found', 'nili-ai-shopping-assistant' ),
				);
			}
		}

		if ( ! $missing ) {
			return null;
		}

		return array(
			'id'       => 'missing-topics',
			'severity' => 'high',
			'count'    => count( $missing ),
			'title'    => sprintf(
				/* translators: %d: number of topics. */
				_n( '%d thing shoppers ask about is not written down anywhere', '%d things shoppers ask about are not written down anywhere', count( $missing ), 'nili-ai-shopping-assistant' ),
				count( $missing )
			),
			'detail'   => __( 'The assistant only answers from what you have published. Where there is no page, it will say it does not know, which is honest, but it is a sale you did not have to lose.', 'nili-ai-shopping-assistant' ),
			'action'   => __( 'Write a short page for each. A few sentences is enough.', 'nili-ai-shopping-assistant' ),
			'items'    => $missing,
		);
	}

	/* ------------------------------------------------------------------ *
	 * Data loading
	 * ------------------------------------------------------------------ */

	/**
	 * Read the catalogue in a shape the checks can use.
	 *
	 * @return array
	 */
	private static function load_products() {
		if ( ! Source_Products::is_available() ) {
			return array();
		}

		$products = array();
		$page     = 1;

		do {
			$request = new \WP_REST_Request( 'GET', Source_Products::ROUTE );
			$request->set_query_params(
				array(
					'page'     => $page,
					'per_page' => 100,
					'orderby'  => 'id',
					'order'    => 'asc',
				)
			);

			$response = rest_do_request( $request );

			if ( $response->is_error() ) {
				break;
			}

			$batch = Source_Products::to_arrays( $response->get_data() );
			if ( ! is_array( $batch ) || ! $batch ) {
				break;
			}

			foreach ( $batch as $raw ) {
				$attributes = array();

				foreach ( (array) ( isset( $raw['attributes'] ) ? $raw['attributes'] : array() ) as $attribute ) {
					if ( ! empty( $attribute['name'] ) ) {
						$attributes[ $attribute['name'] ] = true;
					}
				}

				$products[] = array(
					'id'         => (int) $raw['id'],
					'name'       => Record_Formatter::clean( isset( $raw['name'] ) ? $raw['name'] : '' ),
					'url'        => isset( $raw['permalink'] ) ? esc_url_raw( $raw['permalink'] ) : '',
					'edit'       => admin_url( 'post.php?post=' . (int) $raw['id'] . '&action=edit' ),
					'image'      => ! empty( $raw['images'][0]['src'] ) ? esc_url_raw( $raw['images'][0]['src'] ) : '',
					'attributes' => $attributes,
					'text'       => Record_Formatter::clean(
						( isset( $raw['short_description'] ) ? $raw['short_description'] : '' ) . ' ' .
						( isset( $raw['description'] ) ? $raw['description'] : '' )
					),
				);
			}

			$headers = $response->get_headers();
			$total   = isset( $headers['X-WP-TotalPages'] ) ? (int) $headers['X-WP-TotalPages'] : 1;
			$page++;
		} while ( $page <= $total && $page <= 40 );

		return $products;
	}

	/**
	 * Read published page and post text.
	 *
	 * @return array<string>
	 */
	private static function load_pages() {
		$query = new WP_Query(
			array(
				'post_type'              => array( 'page', 'post' ),
				'post_status'            => 'publish',
				'posts_per_page'         => 200,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$texts = array();

		foreach ( $query->posts as $post ) {
			$texts[] = $post->post_title . ' ' . Record_Formatter::clean( strip_shortcodes( $post->post_content ) );
		}

		return $texts;
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Shape a product for display in a finding.
	 *
	 * @param array  $product Product.
	 * @param string $note    Short annotation.
	 * @return array
	 */
	private static function item( array $product, $note ) {
		return array(
			'name' => $product['name'],
			'url'  => $product['url'],
			'edit' => $product['edit'],
			'note' => $note,
		);
	}

	/**
	 * Word-overlap similarity between two names.
	 *
	 * Jaccard on lowercased word sets. Crude, but it reliably catches the real
	 * case this is for: the same product entered twice years apart, with a
	 * suffix like "(Mens)" or a hyphen moved.
	 *
	 * @param string $a First name.
	 * @param string $b Second name.
	 * @return float Between 0 and 1.
	 */
	private static function similarity( $a, $b ) {
		$tokens = static function ( $value ) {
			$value = strtolower( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $value ) );
			$parts = preg_split( '/\s+/', trim( $value ), -1, PREG_SPLIT_NO_EMPTY );

			return $parts ? array_unique( $parts ) : array();
		};

		$left  = $tokens( $a );
		$right = $tokens( $b );

		if ( ! $left || ! $right ) {
			return 0.0;
		}

		$shared = count( array_intersect( $left, $right ) );
		$union  = count( array_unique( array_merge( $left, $right ) ) );

		return $union > 0 ? $shared / $union : 0.0;
	}
}
