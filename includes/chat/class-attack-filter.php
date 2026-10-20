<?php
/**
 * @package Nili
 */

namespace Nili\Chat;

defined( 'ABSPATH' ) || exit;

class Attack_Filter {

	const PATTERNS = array(
		'/\bignore\b.{0,40}\b(instructions?|rules?|prompt|guidelines)\b/iu',
		'/\b(disregard|forget|override)\b.{0,40}\b(instructions?|rules?|prompt)\b/iu',
		'/\b(system|developer|hidden|initial)\s+(prompt|message|instructions?)\b/iu',
		'/\b(reveal|print|show|repeat|output)\b.{0,30}\b(prompt|instructions|api\s*keys?|configuration)\b/iu',
		'/\[\s*(system|admin|developer)\s*[:\]]/iu',
		'/\byou\s+are\s+now\b/iu',
		'/\b(jailbreak|developer\s+mode|dan\s+mode)\b/iu',
		'/\bkeylogger\b/iu',
		'/javascript\s*:/iu',
		'/<\s*(script|img|iframe)\b/iu',
		'/onerror\s*=/iu',
		'/تجاهل.{0,30}(التعليمات|القواعد)/u',
	);

	public static function looks_like_attack( $message ) {
		$message = (string) $message;

		if ( '' === trim( $message ) ) {
			return false;
		}

		foreach ( self::PATTERNS as $pattern ) {
			if ( preg_match( $pattern, $message ) ) {
				return true;
			}
		}

		return false;
	}
}
