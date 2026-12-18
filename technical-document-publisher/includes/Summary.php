<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** A revision-local extract. No model, network request or generated facts. */
final class Summary {
	public static function for_post( $post ) {
		if ( '' !== trim( $post->post_excerpt ) ) {
			return wp_trim_words( wp_strip_all_tags( $post->post_excerpt ), 55, '…' );
		}
		$text = array();
		foreach ( parse_blocks( $post->post_content ) as $block ) {
			if ( 'core/paragraph' === $block['blockName'] ) {
				$text[] = wp_strip_all_tags( strip_shortcodes( $block['innerHTML'] ) );
			}
			if ( count( $text ) >= 60 ) {
				break;
			}
		}
		$source = trim( implode( "\n", $text ) );
		return self::extract( $source ?: ( Lifecycle::meta( $post->ID, 'description' ) ?: wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) ) );
	}

	public static function extract( $source ) {
		$text = html_entity_decode( mb_substr( $source, 0, 24000 ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\p{Z}\t]+/u', ' ', $text );
		$sentences = preg_split( '/(?<=[.!?;…])\s+|\R+/u', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		$weights = array();
		$terms = array();
		$words = array();
		foreach ( $sentences as $i => $line ) {
			$words[ $i ] = count( preg_split( '/\s+/u', trim( $line ) ) );
			if ( $words[ $i ] < 5 || $words[ $i ] > 55 || preg_match( '~https?://|www\.|\.{3,}\s*\d+$~iu', $line ) ) {
				continue;
			}
			preg_match_all( '/\p{L}{5,}/u', mb_strtolower( $line, 'UTF-8' ), $matches );
			$terms[ $i ] = array_unique( $matches[0] );
			foreach ( $terms[ $i ] as $word ) {
				$weights[ $word ] = ( $weights[ $word ] ?? 0 ) + 1;
			}
		}
		if ( ! $terms ) {
			return wp_trim_words( $text, 55, '…' );
		}
		// Prefer a complete opening sentence, then add a related sentence in source order.
		$lead = array_key_first( $terms );
		$best = 0;
		$next = null;
		foreach ( $terms as $i => $tokens ) {
			if ( $i === $lead || $words[ $lead ] + $words[ $i ] > 55 || $sentences[ $lead ] === $sentences[ $i ] ) {
				continue;
			}
			$score = 1 / ( 1 + $i );
			foreach ( $tokens as $word ) {
				$score += min( 5, $weights[ $word ] - 1 ) / sqrt( $words[ $i ] );
			}
			if ( $score > $best ) {
				$next = $i;
				$best = $score;
			}
		}
		return trim( $sentences[ $lead ] . ( null === $next ? '' : ' ' . $sentences[ $next ] ) );
	}
}
