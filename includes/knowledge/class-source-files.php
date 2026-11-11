<?php
/**
 * Reads catalogues and documents the store owner uploads.
 *
 * @package Nili
 */

namespace Nili\Knowledge;

use Nili\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Handles admin-supplied knowledge files.
 *
 * Files are kept as ordinary media attachments flagged with a meta key, so they
 * appear in the media library and are removed by the normal delete flow.
 */
class Source_Files {

	const TYPE      = 'file';
	const META_FLAG = '_nili_knowledge';

	/**
	 * Extracted text, kept on the attachment.
	 *
	 * WordPress puts every upload in wp-content/uploads, which is served to
	 * anyone who knows the URL. That is fine for a product photo and wrong for
	 * the price list or returns policy a merchant hands a private assistant,
	 * the whole pitch is that this content is theirs.
	 *
	 * All we ever needed was the text. So it is read once, stored here, and the
	 * file itself is deleted. Nothing is left in the web root to be fetched.
	 */
	const META_TEXT = '_nili_text';

	/**
	 * Extensions accepted for upload.
	 *
	 * @return array<string>
	 */
	public static function allowed_extensions() {
		return array( 'txt', 'md', 'csv', 'tsv', 'json', 'pdf' );
	}

	/**
	 * Attachment ids flagged as knowledge sources.
	 *
	 * @return array<int>
	 */
	public static function attachment_ids() {
		$ids = get_posts(
			array(
				'post_type'              => 'attachment',
				'post_status'            => 'inherit',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'meta_key'               => self::META_FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'             => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Describe the uploaded files for the admin screen.
	 *
	 * @return array
	 */
	public static function listing() {
		$files = array();

		foreach ( self::attachment_ids() as $id ) {
			// The file is gone by design, so size is the length of the text we
			// kept from it, which is the honest figure anyway: it is what the
			// assistant actually holds, not what the merchant happened to send.
			$bytes = (int) get_post_meta( $id, '_nili_bytes', true );

			$files[] = array(
				'id'       => $id,
				'name'     => get_the_title( $id ),
				'size'     => $bytes,
				'uploaded' => get_post_time( 'c', true, $id ),
				'records'  => Vector_Store::count_for_source( self::TYPE, (string) $id ),
			);
		}

		return $files;
	}

	/**
	 * Build records for every uploaded file.
	 *
	 * @return array
	 */
	public static function records() {
		$records = array();

		foreach ( self::attachment_ids() as $id ) {
			$text = self::text_for( $id );

			if ( '' === trim( $text ) ) {
				Logger::error(
					'No readable text found in an uploaded knowledge file.',
					array( 'attachment' => $id )
				);
				continue;
			}

			$name   = get_the_title( $id );
			$chunks = Chunker::split( $text );
			$total  = count( $chunks );

			foreach ( $chunks as $index => $chunk ) {
				$record                = Record_Formatter::document( $name, $chunk, $index + 1, $total );
				$record['source_type'] = self::TYPE;
				$record['source_id']   = (string) $id;
				$record['chunk_index'] = $index;

				$records[] = $record;
			}
		}

		return $records;
	}

	/**
	 * The stored text for an uploaded source.
	 *
	 * Falls back to reading the file for anything uploaded before the text was
	 * kept on the attachment, and takes that chance to store the text and
	 * remove the file, so an existing install stops exposing its documents on
	 * the next index run rather than needing the merchant to re-upload.
	 *
	 * @param int $id Attachment id.
	 * @return string
	 */
	public static function text_for( $id ) {
		$stored = (string) get_post_meta( $id, self::META_TEXT, true );

		if ( '' !== trim( $stored ) ) {
			return $stored;
		}

		$path = get_attached_file( $id );
		if ( ! $path || ! file_exists( $path ) ) {
			return '';
		}

		$text = self::extract( $path );

		if ( '' !== trim( $text ) ) {
			self::keep_text( $id, $text );
		}

		return $text;
	}

	/**
	 * Store the extracted text and delete the file behind it.
	 *
	 * @param int    $id   Attachment id.
	 * @param string $text Extracted text.
	 * @return void
	 */
	public static function keep_text( $id, $text ) {
		update_post_meta( $id, self::META_TEXT, $text );
		update_post_meta( $id, '_nili_bytes', (int) strlen( $text ) );

		$path = get_attached_file( $id );

		if ( ! $path || ! file_exists( $path ) ) {
			return;
		}

		/*
		 * Delete the file, keep the attachment row. The row is what the admin
		 * list, the index and the delete button all refer to; the bytes on disk
		 * were only ever a means of getting the text out.
		 */
		if ( ! wp_delete_file( $path ) && file_exists( $path ) ) {
			Logger::error(
				'Could not remove an uploaded knowledge file from the web root; it stays readable by URL.',
				array( 'attachment' => $id )
			);
		}
	}

	/**
	 * Extract plain text from a supported file.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	public static function extract( $path ) {
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$raw       = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $raw ) {
			return '';
		}

		switch ( $extension ) {
			case 'csv':
			case 'tsv':
				return self::from_delimited( $raw, 'tsv' === $extension ? "\t" : ',' );

			case 'json':
				return self::from_json( $raw );

			case 'pdf':
				return self::from_pdf( $raw );

			default:
				return Record_Formatter::clean( $raw, true );
		}
	}

	/**
	 * Render a delimited file as labelled rows.
	 *
	 * "Name: Blue Widget | SKU: BW-1" retrieves far better than a bare comma
	 * separated line, because the header travels with every value.
	 *
	 * @param string $raw       File contents.
	 * @param string $delimiter Field separator.
	 * @return string
	 */
	private static function from_delimited( $raw, $delimiter ) {
		$lines = preg_split( '/\r\n|\r|\n/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $lines ) {
			return '';
		}

		// Escape and enclosure are passed explicitly: PHP 8.4 deprecates
		// relying on their defaults.
		$headers = str_getcsv( array_shift( $lines ), $delimiter, '"', '\\' );
		$headers = array_map( static function ( $header ) {
			return trim( (string) $header );
		}, (array) $headers );

		$out = array();

		foreach ( $lines as $line ) {
			$values = str_getcsv( $line, $delimiter, '"', '\\' );
			if ( ! is_array( $values ) ) {
				continue;
			}

			$pairs = array();
			foreach ( $values as $index => $value ) {
				$value = trim( (string) $value );
				if ( '' === $value ) {
					continue;
				}

				$label   = isset( $headers[ $index ] ) && '' !== $headers[ $index ]
					? $headers[ $index ]
					: 'Field ' . ( $index + 1 );
				$pairs[] = $label . ': ' . $value;
			}

			if ( $pairs ) {
				$out[] = implode( ' | ', $pairs );
			}
		}

		return implode( "\n\n", $out );
	}

	/**
	 * Flatten JSON into labelled lines.
	 *
	 * @param string $raw File contents.
	 * @return string
	 */
	private static function from_json( $raw ) {
		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return Record_Formatter::clean( $raw );
		}

		// A list of objects is almost always a catalogue export; one entry per
		// record keeps them separately retrievable.
		if ( self::is_list( $decoded ) ) {
			$entries = array();
			foreach ( $decoded as $item ) {
				$entries[] = is_array( $item ) ? self::flatten( $item ) : Record_Formatter::clean( (string) $item );
			}

			return implode( "\n\n", array_filter( $entries ) );
		}

		return self::flatten( $decoded );
	}

	/**
	 * Turn a nested array into "path: value" lines.
	 *
	 * @param array  $data   Source data.
	 * @param string $prefix Key path accumulated so far.
	 * @return string
	 */
	private static function flatten( array $data, $prefix = '' ) {
		$lines = array();

		foreach ( $data as $key => $value ) {
			$label = '' === $prefix ? (string) $key : $prefix . ' ' . $key;

			if ( is_array( $value ) ) {
				$nested = self::flatten( $value, $label );
				if ( '' !== $nested ) {
					$lines[] = $nested;
				}
				continue;
			}

			if ( is_bool( $value ) ) {
				$value = $value ? 'yes' : 'no';
			}

			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$lines[] = $label . ': ' . $value;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Whether an array is a zero-indexed list.
	 *
	 * @param array $data Array to test.
	 * @return bool
	 */
	private static function is_list( array $data ) {
		return array_keys( $data ) === range( 0, count( $data ) - 1 );
	}

	/**
	 * Pull text out of a PDF.
	 *
	 * This reads uncompressed and Flate-compressed content streams, which
	 * covers most text-based exports. Scanned PDFs contain images rather than
	 * text and will yield nothing; the admin screen says so rather than
	 * silently indexing an empty document.
	 *
	 * @param string $raw File contents.
	 * @return string
	 */
	private static function from_pdf( $raw ) {
		if ( ! function_exists( 'gzuncompress' ) ) {
			return '';
		}

		$text = '';

		if ( preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $raw, $matches ) ) {
			foreach ( $matches[1] as $stream ) {
				if ( strlen( $text ) > 4 * MB_IN_BYTES ) {
					break;
				}

				$decoded = @gzuncompress( $stream, 8 * MB_IN_BYTES ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

				if ( false === $decoded ) {
					// Some producers leave streams uncompressed.
					$decoded = $stream;
				}

				$text .= self::pdf_operators_to_text( $decoded ) . "\n";
			}
		}

		return Record_Formatter::clean( $text, true );
	}

	/**
	 * Extract the string arguments of PDF text-showing operators.
	 *
	 * @param string $stream Decoded content stream.
	 * @return string
	 */
	private static function pdf_operators_to_text( $stream ) {
		$out = '';

		// Tj and TJ carry the visible strings; parenthesised literals only.
		if ( preg_match_all( '/\(((?:\\\\.|[^\\\\()])*)\)\s*(?:Tj|TJ|\')/', $stream, $matches ) ) {
			foreach ( $matches[1] as $literal ) {
				$out .= str_replace(
					array( '\\(', '\\)', '\\\\', '\\n', '\\r', '\\t' ),
					array( '(', ')', '\\', "\n", "\r", "\t" ),
					$literal
				) . ' ';
			}
		}

		return $out;
	}
}
