<?php
/**
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

class Product_Cards {

	const MAX = 5;

	const MAX_REASON = 160;

	const TOKEN = '/^\[\[np-cards:(\d+(?:,\d+)*)\]\]$/';

	const STOCK_WORDS = '(?:currently\s+)?(?:in stock|out of stock|available|available now|on backorder|en stock|en existencia|disponible|agotado|sin stock|rupture de stock|auf lager|vorrätig|nicht vorrätig|nicht auf lager|in magazzino|disponibile|esaurito|em estoque|esgotado|op voorraad|niet op voorraad|na stanie|dostępny|brak w magazynie)';

	public static function build( $text, array $records, $facts = null ) {
		$text  = self::strip_tokens( (string) $text );
		$empty = array(
			'text'  => $text,
			'cards' => array(),
		);

		if ( '' === trim( $text ) ) {
			return $empty;
		}

		$products = array();

		foreach ( $records as $record ) {
			$url = trim( (string) ( $record['url'] ?? '' ) );

			if ( 'product' !== (string) ( $record['source_type'] ?? '' ) || '' === $url || isset( $products[ $url ] ) ) {
				continue;
			}

			$products[ $url ] = $record;
		}

		if ( ! $products ) {
			return $empty;
		}

		$text   = self::drop_repeats( $text, $products );
		$lookup = is_callable( $facts ) ? $facts : array( __CLASS__, 'facts' );
		$cards  = array();
		$index  = array();
		$known  = array();
		$images = array();

		$card_for = static function ( $url ) use ( &$cards, &$index, &$known, &$images, $products, $lookup ) {
			if ( isset( $index[ $url ] ) ) {
				return $index[ $url ];
			}

			if ( array_key_exists( $url, $known ) || count( $cards ) >= self::MAX ) {
				return null;
			}

			$found         = call_user_func( $lookup, $url, $products[ $url ] );
			$known[ $url ] = $found;

			if ( ! is_array( $found ) || empty( $found['name'] ) || empty( $found['url'] ) ) {
				return null;
			}

			$record_image = trim( (string) ( $products[ $url ]['image_url'] ?? ( $products[ $url ]['image'] ?? '' ) ) );

			if ( '' !== $record_image ) {
				$images[ $record_image ] = true;
			}

			if ( ! empty( $found['image'] ) ) {
				$images[ (string) $found['image'] ] = true;
			}

			$cards[]       = self::clean_card( $found );
			$index[ $url ] = count( $cards ) - 1;

			return $index[ $url ];
		};

		$blocks = preg_split( '/\n{2,}/', $text );
		$out    = array();
		$placed = array();

		foreach ( $blocks as $block ) {
			$kept  = array();
			$run   = array();
			$prose = array();

			$flush = static function () use ( &$kept, &$run ) {
				if ( $run ) {
					$kept[] = "\n[[np-cards:" . implode( ',', $run ) . "]]\n";
					$run    = array();
				}
			};

			foreach ( explode( "\n", $block ) as $line ) {
				if ( preg_match( '/^\s*!\[[^\]]*\]\(([^)\s]+)\)\s*$/', $line, $picture ) ) {
					$owner = self::image_owner( $picture[1], $products );

					if ( null !== $owner && isset( $index[ $owner ] ) ) {
						continue;
					}
				}

				$lead = self::leading_product( $line, $products );

				if ( null !== $lead ) {
					$at = $card_for( $lead['url'] );

					if ( null !== $at ) {
						if ( ! isset( $placed[ $at ] ) ) {
							$run[]         = $at;
							$placed[ $at ] = true;
						}

						if ( '' === $cards[ $at ]['reason'] ) {
							$cards[ $at ]['reason'] = self::reason( $lead['rest'], $cards[ $at ] );
						}

						continue;
					}
				}

				$flush();
				$kept[] = $line;

				if ( preg_match_all( '/(?<!!)\[[^\[\]]*\]\(([^)\s]+)\)/', $line, $links ) ) {
					foreach ( $links[1] as $url ) {
						if ( isset( $products[ $url ] ) && ! isset( $index[ $url ] ) && ! in_array( $url, $prose, true ) ) {
							$prose[] = $url;
						}
					}
				}
			}

			$flush();

			$later = array();

			foreach ( $prose as $url ) {
				if ( isset( $index[ $url ] ) ) {
					continue;
				}

				$at = $card_for( $url );

				if ( null !== $at && ! isset( $placed[ $at ] ) ) {
					$later[]       = $at;
					$placed[ $at ] = true;
				}
			}

			if ( $later ) {
				$kept[] = "\n[[np-cards:" . implode( ',', $later ) . "]]\n";
			}

			$out[] = implode( "\n", $kept );
		}

		if ( ! $cards ) {
			return $empty;
		}

		$joined = implode( "\n\n", $out );
		$joined = preg_replace_callback(
			'/^\s*!\[[^\]]*\]\(([^)\s]+)\)\s*$/m',
			static function ( $m ) use ( $images ) {
				return isset( $images[ $m[1] ] ) ? '' : $m[0];
			},
			$joined
		);
		$joined = preg_replace( '/\n{3,}/', "\n\n", (string) $joined );

		return array(
			'text'  => trim( (string) $joined ),
			'cards' => $cards,
		);
	}

	public static function token_indexes( $line ) {
		if ( ! preg_match( self::TOKEN, trim( (string) $line ), $m ) ) {
			return null;
		}

		return array_map( 'intval', explode( ',', $m[1] ) );
	}

	public static function strip_tokens( $text ) {
		return trim( (string) preg_replace( '/\n*^\s*\[\[np-cards:[\d,]+\]\]\s*$\n*/m', "\n\n", (string) $text ) );
	}

	private static function drop_repeats( $text, array $products ) {
		$lines = explode( "\n", rtrim( (string) $text ) );

		for ( $i = count( $lines ) - 1; $i > 0; $i-- ) {
			$line = trim( $lines[ $i ] );

			if ( '' === $line ) {
				continue;
			}

			$url = null;

			if ( preg_match( '/^!\[[^\]]*\]\(([^)\s]+)\)$/', $line, $m ) ) {
				$url = self::image_owner( $m[1], $products );
			} elseif ( preg_match( '/^\[[^\[\]]*\]\(([^)\s]+)\)[.!]?$/', $line, $m ) && isset( $products[ $m[1] ] ) ) {
				$url = $m[1];
			}

			if ( null === $url || false === strpos( implode( "\n", array_slice( $lines, 0, $i ) ), '](' . $url . ')' ) ) {
				break;
			}

			array_splice( $lines, $i, 1 );
		}

		return implode( "\n", $lines );
	}

	private static function leading_product( $line, array $products ) {
		$pattern = '/^\s*(?:(?:[-*]|\d+\.)\s+)?(?:\*\*)?\[([^\[\]]*)\]\(([^)\s]+)\)(?:\*\*)?(.*)$/u';

		if ( ! preg_match( $pattern, $line, $m ) || ! isset( $products[ $m[2] ] ) ) {
			return null;
		}

		$listed = (bool) preg_match( '/^\s*(?:[-*]|\d+\.)\s+/', $line );
		$rest   = trim( $m[3] );

		if ( ! $listed && '' !== trim( $rest, " \t.!:;,-–—" ) ) {
			return null;
		}

		return array(
			'url'  => $m[2],
			'rest' => $rest,
		);
	}

	private static function image_owner( $image, array $products ) {
		foreach ( $products as $url => $record ) {
			$own = trim( (string) ( $record['image_url'] ?? ( $record['image'] ?? '' ) ) );

			if ( '' !== $own && $own === $image ) {
				return $url;
			}
		}

		return null;
	}

	private static function reason( $rest, array $card ) {
		$rest = preg_replace( '/!\[[^\]]*\]\([^)]*\)/u', '', (string) $rest );
		$rest = preg_replace( '/\[([^\[\]]*)\]\([^)]*\)/u', '$1', (string) $rest );
		$rest = str_replace( array( '**', '__', '`' ), '', (string) $rest );
		$rest = preg_replace( '/(?<!\w)\*([^*]+)\*(?!\w)/u', '$1', (string) $rest );

		$prices = array();

		foreach ( array( $card['price'], $card['was'] ) as $money ) {
			$money = trim( (string) $money );

			if ( '' === $money ) {
				continue;
			}

			$prices[] = $money;
			$prices[] = preg_replace( '/[.,]0+(?=\D*$)/u', '', $money );
		}

		$parts = preg_split( '/\s*[,;]\s+|\s+[-–—]\s+|^\s*[:\-–—]\s*/u', (string) $rest );
		$keep  = array();

		foreach ( (array) $parts as $part ) {
			$part = trim( (string) $part, " \t.:" );

			if ( '' === $part ) {
				continue;
			}

			$bare = $part;

			foreach ( $prices as $price ) {
				$bare = str_replace( $price, '', $bare );
			}

			$bare = trim( (string) preg_replace( '/^(?:price|precio|prix|preis|prezzo|preço|cena)\b\s*:?\s*/iu', '', trim( $bare, " \t.:()" ) ) );

			if ( '' === $bare || preg_match( '/^[\p{Sc}\d\s.,()]*$/u', $bare ) || preg_match( '/^' . self::STOCK_WORDS . '(?:\s+now)?$/iu', $bare ) ) {
				continue;
			}

			$keep[] = $part;
		}

		$text = trim( implode( ', ', $keep ) );

		if ( '' === $text ) {
			return '';
		}

		$text = mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 );

		if ( mb_strlen( $text ) > self::MAX_REASON ) {
			$text = rtrim( mb_substr( $text, 0, self::MAX_REASON - 1 ) ) . '…';
		}

		return $text;
	}

	private static function clean_card( array $found ) {
		$stock = (string) ( $found['stock'] ?? '' );
		$buy   = (string) ( $found['buy'] ?? '' );

		return array(
			'id'     => (int) ( $found['id'] ?? 0 ),
			'name'   => wp_strip_all_tags( (string) $found['name'] ),
			'url'    => esc_url_raw( (string) $found['url'], array( 'http', 'https' ) ),
			'image'  => ! empty( $found['image'] ) ? esc_url_raw( (string) $found['image'], array( 'http', 'https' ) ) : '',
			'price'  => wp_strip_all_tags( (string) ( $found['price'] ?? '' ) ),
			'was'    => wp_strip_all_tags( (string) ( $found['was'] ?? '' ) ),
			'stock'  => in_array( $stock, array( 'in', 'out', 'backorder' ), true ) ? $stock : '',
			'buy'    => in_array( $buy, array( 'add', 'options' ), true ) ? $buy : '',
			'reason' => '',
		);
	}

	public static function facts( $url, array $record ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$id = (int) ( $record['source_id'] ?? 0 );

		if ( ! $id ) {
			$id = \Nili\Actions\Cart_Actions::id_from_link( (string) $url );
		}

		$product = $id ? wc_get_product( $id ) : null;

		if ( ! $product || ! $product->exists() || 'publish' !== $product->get_status() || ( method_exists( $product, 'is_visible' ) && ! $product->is_visible() ) ) {
			return null;
		}

		$link  = \Nili\Actions\Cart_Actions::own_url( (string) get_permalink( $product->get_id() ) );
		$image = '';

		if ( $product->get_image_id() && function_exists( 'wp_get_attachment_image_url' ) ) {
			$image = (string) wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' );
		}

		if ( '' === $image ) {
			$image = trim( (string) ( $record['image_url'] ?? ( $record['image'] ?? '' ) ) );
		}

		if ( '' !== $image && ! Answer_Formatter::image_allowed( $image ) ) {
			$image = '';
		}

		$price = '';
		$was   = '';

		if ( $product->is_type( 'variable' ) ) {
			$low  = $product->get_variation_price( 'min', true );
			$high = $product->get_variation_price( 'max', true );

			if ( '' !== (string) $low ) {
				/* translators: 1: lowest price, 2: highest price. */
				$price = (float) $low === (float) $high ? \Nili\Actions\Cart_Actions::money( $low ) : sprintf( __( '%1$s to %2$s', 'nili-ai-shopping-assistant' ), \Nili\Actions\Cart_Actions::money( $low ), \Nili\Actions\Cart_Actions::money( $high ) );
			}
		} elseif ( '' !== (string) $product->get_price() ) {
			$price = \Nili\Actions\Cart_Actions::money( wc_get_price_to_display( $product ) );

			if ( $product->is_on_sale() && '' !== (string) $product->get_regular_price() ) {
				$was = \Nili\Actions\Cart_Actions::money( wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) ) );
			}
		}

		$stock = $product->is_in_stock() ? ( $product->is_on_backorder() ? 'backorder' : 'in' ) : 'out';
		$buy   = '';

		if ( '' !== (string) $product->get_post_password() ) {
			return null;
		}

		if ( \Nili\Settings::get( 'ability_basket' ) && \Nili\Actions\Cart_Actions::sells_online() && $product->is_purchasable() && $product->is_in_stock() ) {
			if ( $product->is_type( 'simple' ) ) {
				$buy = 'add';
			} elseif ( $product->is_type( 'variable' ) ) {
				$buy = 'options';
			}
		}

		return array(
			'id'    => $product->get_id(),
			'name'  => $product->get_name(),
			'url'   => '' !== $link ? $link : $url,
			'image' => $image,
			'price' => $price,
			'was'   => $was,
			'stock' => $stock,
			'buy'   => $buy,
		);
	}
}
