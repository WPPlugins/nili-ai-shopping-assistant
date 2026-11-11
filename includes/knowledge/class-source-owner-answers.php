<?php

namespace Nili\Knowledge;

use Nili\Owner_Answers;
use Nili\Providers\Provider_Factory;

defined( 'ABSPATH' ) || exit;

class Source_Owner_Answers {

	const TYPE = 'answer';

	public static function record( array $row ) {
		$question = Record_Formatter::clean( (string) ( $row['question'] ?? '' ) );
		$answer   = trim( (string) ( $row['answer'] ?? '' ) );

		$lines   = array();
		$lines[] = 'QUESTION SHOPPERS ASKED: ' . $question;
		$lines[] = 'STORE ANSWER, written by the shop owner: ' . str_replace( "\n", "\n  ", $answer );

		$body = implode( "\n", $lines );

		return array(
			'source_type'  => self::TYPE,
			'source_id'    => (string) (int) ( $row['id'] ?? 0 ),
			'chunk_index'  => 0,
			'title'        => $question,
			'url'          => '',
			'image'        => '',
			'body'         => $body,
			'content_hash' => sha1( $body ),
		);
	}

	public static function records() {
		$records = array();

		foreach ( Owner_Answers::all( 1000 ) as $row ) {
			if ( '' === trim( (string) $row['answer'] ) ) {
				continue;
			}

			$records[] = self::record( $row );
		}

		return $records;
	}

	public static function learn( array $row, $provider = null ) {
		$record = self::record( $row );

		if ( '0' === $record['source_id'] ) {
			return false;
		}

		$model = '';

		if ( null === $provider ) {
			$provider = Provider_Factory::current();
			$model    = Provider_Factory::model_for( 'embed' );
		}

		if ( is_object( $provider ) && method_exists( $provider, 'supports_embeddings' ) && $provider->supports_embeddings() ) {
			$result = $provider->embed(
				array( $record['body'] ),
				array(
					'model'   => $model,
					'purpose' => 'index',
				)
			);

			if ( ! is_wp_error( $result ) && ! empty( $result['vectors'][0] ) && is_array( $result['vectors'][0] ) ) {
				$record['embedding']       = $result['vectors'][0];
				$record['embedding_model'] = $model;
			}
		}

		return Vector_Store::upsert( $record );
	}

	public static function forget( $id ) {
		return Vector_Store::forget( self::TYPE, (string) (int) $id );
	}
}
