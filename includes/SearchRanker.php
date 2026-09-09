<?php
namespace Nostalgie;

/**
 * Field-weighted relevance scorer (BM25F) for post search. Pure, both editions.
 * The caller gathers each candidate's field text; `score()` ranks it. No
 * `defined( 'ABSPATH' )` guard, so tests load it bare.
 */
class SearchRanker {

	/** Field identifiers, highest authority first. */
	public const FIELD_HASHTAG     = 'hashtag';
	public const FIELD_PLACE       = 'place';
	public const FIELD_CAPTION     = 'caption';
	public const FIELD_DESCRIPTION = 'description';

	/** The two token-set fields (whole labels) and the two free-text fields. */
	public const TOKEN_FIELDS = [ self::FIELD_HASHTAG, self::FIELD_PLACE ];
	public const TEXT_FIELDS  = [ self::FIELD_CAPTION, self::FIELD_DESCRIPTION ];

	/** Default field weights — the product priority as a boost vector. */
	public const WEIGHTS = [
		self::FIELD_HASHTAG     => 8.0,
		self::FIELD_PLACE       => 4.0,
		self::FIELD_CAPTION     => 2.0,
		self::FIELD_DESCRIPTION => 1.0,
	];

	/** Match-quality multipliers, applied to a unit's contribution. */
	public const MATCH_EXACT     = 1.0; // the whole token/word equals the term
	public const MATCH_PREFIX    = 0.7; // the token/word starts with the term
	public const MATCH_SUBSTRING = 0.4; // the term appears somewhere inside

	/** BM25 term-frequency saturation and free-text length-normalization. */
	public const K1 = 1.2;
	public const B  = 0.75;

	/**
	 * Lowercased, Unicode-aware alphanumeric word tokens (a leading '#' drops out).
	 *
	 * @return array<int,string>
	 */
	public static function tokenize( string $text ): array {
		$text = mb_strtolower( trim( $text ), 'UTF-8' );
		if ( $text === '' ) {
			return [];
		}
		$parts = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		return $parts === false ? [] : $parts;
	}

	/**
	 * Quality of a single lowercased string against a lowercased term:
	 * exact > prefix > substring > none.
	 */
	public static function whole_quality( string $value, string $term ): float {
		if ( $term === '' ) {
			return 0.0;
		}
		if ( $value === $term ) {
			return self::MATCH_EXACT;
		}
		if ( str_starts_with( $value, $term ) ) {
			return self::MATCH_PREFIX;
		}
		if ( str_contains( $value, $term ) ) {
			return self::MATCH_SUBSTRING;
		}
		return 0.0;
	}

	/**
	 * Effective term frequency for a token-set field (hashtags, place labels):
	 * each label at its best quality (whole or by one of its own words), summed.
	 *
	 * @param array<int,string> $values
	 */
	public static function token_field_tf( array $values, string $term ): float {
		$tf = 0.0;
		foreach ( $values as $value ) {
			$best = self::whole_quality( mb_strtolower( (string) $value, 'UTF-8' ), $term );
			foreach ( self::tokenize( (string) $value ) as $word ) {
				$best = max( $best, self::whole_quality( $word, $term ) );
			}
			$tf += $best;
		}
		return $tf;
	}

	/**
	 * Effective term frequency for a free-text field: the sum of each word's
	 * quality against the term.
	 *
	 * @param array<int,string> $words already-tokenized, lowercased
	 */
	public static function text_field_tf( array $words, string $term ): float {
		$tf = 0.0;
		foreach ( $words as $word ) {
			$tf += self::whole_quality( $word, $term );
		}
		return $tf;
	}

	/**
	 * BM25 saturation of a term frequency. `$normalize` (free-text fields only)
	 * folds in field-length normalization against `$avglen`; token fields pass
	 * false, so a label set is not length-penalized.
	 */
	public static function bm25_tf( float $tf, float $len = 0.0, float $avglen = 0.0, bool $normalize = false ): float {
		if ( $tf <= 0.0 ) {
			return 0.0;
		}
		if ( $normalize && $avglen > 0.0 ) {
			$denom = $tf + self::K1 * ( 1.0 - self::B + self::B * ( $len / $avglen ) );
		} else {
			$denom = $tf + self::K1;
		}
		return ( $tf * ( self::K1 + 1.0 ) ) / $denom;
	}

	/**
	 * Score one candidate against the query terms.
	 *
	 * @param array<int,string> $terms  lowercased query tokens (see tokenize()).
	 * @param array{hashtag?:array<int,string>,place?:array<int,string>,caption?:string,description?:string} $fields
	 * @param array{weights?:array<string,float>,avg?:array<string,float>,idf?:array<string,float>} $opts
	 */
	public static function score( array $terms, array $fields, array $opts = [] ): float {
		if ( ! $terms ) {
			return 0.0;
		}
		$weights = $opts['weights'] ?? self::WEIGHTS;
		$avg     = $opts['avg'] ?? [];
		$idf     = $opts['idf'] ?? [];

		// Tokenize the free-text fields once, not once per term.
		$text_words = [];
		foreach ( self::TEXT_FIELDS as $f ) {
			$text_words[ $f ] = self::tokenize( (string) ( $fields[ $f ] ?? '' ) );
		}

		$total = 0.0;
		foreach ( $terms as $term ) {
			$term_score = 0.0;

			foreach ( self::TOKEN_FIELDS as $f ) {
				$tf = self::token_field_tf( (array) ( $fields[ $f ] ?? [] ), $term );
				$term_score += ( $weights[ $f ] ?? 0.0 ) * self::bm25_tf( $tf );
			}

			foreach ( self::TEXT_FIELDS as $f ) {
				$words  = $text_words[ $f ];
				$len    = (float) count( $words );
				$avglen = $avg[ $f ] ?? $len; // neutral when the corpus mean is unknown
				$tf     = self::text_field_tf( $words, $term );
				$term_score += ( $weights[ $f ] ?? 0.0 ) * self::bm25_tf( $tf, $len, $avglen, true );
			}

			$total += $term_score * ( $idf[ $term ] ?? 1.0 );
		}
		return $total;
	}
}
