<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Table of contents derived from the live post content at render time, so edits to headings are always reflected. */
final class Toc {
	/** Deterministic anchors; duplicates get -2, -3 ... */
	public static function collect( $content, $min = 2, $max = 4 ) {
		$out  = array();
		$seen = array();
		self::walk( parse_blocks( $content ), $min, $max, $out, $seen );
		return $out;
	}

	private static function walk( $blocks, $min, $max, &$out, &$seen ) {
		foreach ( $blocks as $b ) {
			if ( 'core/heading' === $b['blockName'] ) {
				$level = (int) ( $b['attrs']['level'] ?? 2 );
				$text  = trim( html_entity_decode( wp_strip_all_tags( $b['innerHTML'] ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' === $text ) {
					continue;
				}
				$id = $b['attrs']['anchor'] ?? '';
				if ( '' === $id ) {
					$id = self::slug( $text, $seen );
				} else {
					$seen[ $id ] = 1;
				}
				if ( $level >= $min && $level <= $max ) {
					$out[] = array( 'level' => $level, 'text' => $text, 'id' => $id );
				}
			}
			if ( ! empty( $b['innerBlocks'] ) ) {
				self::walk( $b['innerBlocks'], $min, $max, $out, $seen );
			}
		}
	}

	public static function slug( $text, &$seen ) {
		$s = sanitize_title( remove_accents( $text ) );
		if ( '' === $s ) {
			$s = 'section';
		}
		$base = $s;
		$n    = 1;
		while ( isset( $seen[ $s ] ) ) {
			$s = $base . '-' . ( ++$n );
		}
		$seen[ $s ] = 1;
		return $s;
	}

	/** Inject matching id attributes into headings lacking an anchor (same algorithm as collect()). */
	public static function add_anchors( $content ) {
		$seen = array();
		$blocks = parse_blocks( $content );
		self::anchor_walk( $blocks, $seen );
		return serialize_blocks( $blocks );
	}

	private static function anchor_walk( &$blocks, &$seen ) {
		foreach ( $blocks as &$b ) {
			if ( 'core/heading' === $b['blockName'] ) {
				$text = trim( html_entity_decode( wp_strip_all_tags( $b['innerHTML'] ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $text ) {
					if ( empty( $b['attrs']['anchor'] ) ) {
						$id = self::slug( $text, $seen );
						$b['innerHTML'] = preg_replace( '/<h([1-6])(?![^>]*\sid=)/', '<h$1 id="' . esc_attr( $id ) . '"', $b['innerHTML'], 1 );
						foreach ( $b['innerContent'] as $i => $c ) {
							if ( is_string( $c ) ) {
								$b['innerContent'][ $i ] = preg_replace( '/<h([1-6])(?![^>]*\sid=)/', '<h$1 id="' . esc_attr( $id ) . '"', $c, 1 );
							}
						}
					} else {
						$seen[ $b['attrs']['anchor'] ] = 1;
					}
				}
			}
			if ( ! empty( $b['innerBlocks'] ) ) {
				self::anchor_walk( $b['innerBlocks'], $seen );
			}
		}
	}

	public static function render( $content, $min, $max, $lang = '' ) {
		$items = self::collect( $content, $min, $max );
		if ( ! $items ) {
			return '';
		}
		$html = '';
		// Track actual ancestors so a skipped level (H2, H4, H3) never closes the wrong list.
		$levels = array();
		foreach ( $items as $it ) {
			$level = $it['level'];
			$sibling = false;
			while ( $levels && end( $levels ) >= $level ) {
				array_pop( $levels );
				$html .= '</li>';
				if ( ! $levels || end( $levels ) < $level ) {
					$sibling = true;
					break;
				}
				$html .= '</ul>';
			}
			if ( ! $sibling ) {
				$html .= '<ul>';
			}
			$levels[] = $level;
			$html .= '<li><a href="#' . esc_attr( $it['id'] ) . '">' . esc_html( $it['text'] ) . '</a>';
		}
		$html .= str_repeat( '</li></ul>', count( $levels ) );
		return '<nav class="tdpub__toc" aria-labelledby="tdpub-toc-title"><h2 id="tdpub-toc-title" class="tdpub__toc-title">' . esc_html( Labels::get( 'toc', $lang ) ) . '</h2>' . $html . '</nav>';
	}
}
