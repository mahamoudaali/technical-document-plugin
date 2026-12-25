<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * IR -> native Gutenberg block markup. Uses ONLY core blocks (heading, paragraph, list, table, image, separator),
 * so the body stays fully editable and survives deactivation of this plugin.
 */
final class BlockCompiler {
	private $notes = array(); // IR footnote block id => n
	private $images = array(); // IR file => array( id, url )
	private $lang   = 'en';
	private $first_ref = array();

	public function compile( array $ir, array $images, $lang ) {
		$this->images = $images;
		$this->lang   = $lang;
		$n = 0;
		foreach ( $ir['blocks'] as $b ) {
			if ( 'footnote' === $b['type'] ) {
				$this->notes[ $b['id'] ] = ++$n;
			}
		}
		$out   = array();
		$notes = array();
		foreach ( $ir['blocks'] as $b ) {
			switch ( $b['type'] ) {
				case 'heading':
					$lvl   = max( 2, min( 6, (int) $b['level'] + 1 ) );
					$out[] = sprintf( "<!-- wp:heading {\"level\":%d} -->\n<h%d class=\"wp-block-heading\">%s</h%d>\n<!-- /wp:heading -->", $lvl, $lvl, $this->runs( $b['runs'], true ), $lvl );
					break;
				case 'paragraph':
					$html  = $this->runs( $b['runs'] );
					$attrs = '';
					$cls   = '';
					$anchor = $this->anchor_for( $b['runs'] );
					if ( $anchor ) {
						$attrs = ' ' . wp_json_encode( array( 'anchor' => $anchor ) );
						$cls   = ' id="' . esc_attr( $anchor ) . '"';
					}
					$out[] = "<!-- wp:paragraph$attrs -->\n<p$cls>$html</p>\n<!-- /wp:paragraph -->";
					break;
				case 'list':
					$out[] = $this->list_block( $b['items'], ! empty( $b['ordered'] ), (int) ( $b['start'] ?? 1 ), $b['list_type'] ?? '1' );
					break;
				case 'table':
					$out[] = $this->table( $b );
					break;
				case 'image':
					$out[] = $this->image( $b );
					break;
				case 'footnote':
					$notes[] = $b;
					break;
			}
		}
		if ( $notes ) {
			$out[] = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->";
			foreach ( $notes as $b ) {
				$n    = $this->notes[ $b['id'] ];
				$back = 'el' === $this->lang ? 'Επιστροφή στο κείμενο' : 'Back to text';
				$back_html = isset( $this->first_ref[ $n ] ) ? ' <a href="#fnref-' . $n . '">' . esc_html( $back ) . '</a>' : '';
				$out[] = sprintf( "<!-- wp:paragraph {\"anchor\":\"fn-%1\$d\"} -->\n<p id=\"fn-%1\$d\">%1\$d. %2\$s%3\$s</p>\n<!-- /wp:paragraph -->", $n, $this->runs( $b['runs'] ), $back_html );
			}
		}
		return implode( "\n\n", $out ) . "\n";
	}

	private function anchor_for( $runs ) {
		foreach ( $runs as $r ) {
			if ( ! empty( $r['fnref'] ) && isset( $this->notes[ $r['fnref'] ] ) ) {
				$n = $this->notes[ $r['fnref'] ];
				if ( ! isset( $this->first_ref[ $n ] ) ) {
					$this->first_ref[ $n ] = true;
					return 'fnref-' . $n;
				}
			}
		}
		return '';
	}

	public function runs( $runs, $strip_bold = false ) {
		$h = '';
		foreach ( (array) $runs as $r ) {
			if ( ! empty( $r['br'] ) ) { // a soft line break inside a paragraph / table cell (Word: Shift+Enter)
				$h .= '<br>';
				continue;
			}
			$t = esc_html( (string) ( $r['text'] ?? '' ) );
			if ( '' === $t ) {
				continue;
			}
			if ( ! empty( $r['fnref'] ) && isset( $this->notes[ $r['fnref'] ] ) ) {
				$n  = $this->notes[ $r['fnref'] ];
				$h .= '<sup><a href="#fn-' . $n . '">' . $n . '</a></sup>';
				continue;
			}
			if ( ! empty( $r['bold'] ) && ! $strip_bold ) {
				$t = "<strong>$t</strong>";
			}
			if ( ! empty( $r['italic'] ) ) {
				$t = "<em>$t</em>";
			}
			if ( ! empty( $r['sup'] ) ) {
				$t = "<sup>$t</sup>";
			}
			if ( ! empty( $r['sub'] ) ) {
				$t = "<sub>$t</sub>";
			}
			if ( ! empty( $r['href'] ) && preg_match( '#^(https?:|mailto:|tel:)#i', $r['href'] ) ) {
				$t = '<a href="' . esc_url( $r['href'] ) . '">' . $t . '</a>';
			}
			$h .= $t;
		}
		return $h;
	}

	private function list_block( $items, $ordered, $start, $type, $nested = false ) {
		$attrs = array();
		$tag   = $ordered ? 'ol' : 'ul';
		$extra = '';
		if ( $ordered ) {
			$attrs['ordered'] = true;
			if ( $start > 1 ) {
				$attrs['start'] = $start;
				$extra         .= ' start="' . (int) $start . '"';
			}
			if ( in_array( $type, array( 'a', 'A', 'i', 'I' ), true ) ) {
				$attrs['type'] = $type;
				$extra        .= ' type="' . $type . '"';
			}
		}
		$li = '';
		foreach ( $items as $it ) {
			$inner = $this->runs( $it['runs'] );
			if ( ! empty( $it['children'] ) ) {
				$inner .= $this->list_block( $it['children'], $ordered, 1, $type, true );
			}
			$li .= "<!-- wp:list-item -->\n<li>$inner</li>\n<!-- /wp:list-item -->\n";
		}
		$a = $attrs ? ' ' . wp_json_encode( $attrs ) : '';
		return "<!-- wp:list$a -->\n<$tag$extra class=\"wp-block-list\">\n$li</$tag>\n<!-- /wp:list -->";
	}

	private function cell( $c, $tag ) {
		$a = '';
		if ( ( $c['colspan'] ?? 1 ) > 1 ) {
			$a .= ' colspan="' . (int) $c['colspan'] . '"';
		}
		if ( ( $c['rowspan'] ?? 1 ) > 1 ) {
			$a .= ' rowspan="' . (int) $c['rowspan'] . '"';
		}
		return "<$tag$a>" . $this->runs( $c['runs'] ?? array(), 'th' === $tag ) . "</$tag>";
	}

	private function table( $b ) {
		$h = (int) ( $b['header_rows'] ?? 0 );
		if ( $h >= count( $b['rows'] ) ) {
			$h = 0; // nothing under it, so it heads nothing; the editor also rejects a table with an empty body
		}
		$thead = '';
		$tbody = '';
		foreach ( $b['rows'] as $i => $row ) {
			$cells = '';
			foreach ( $row as $c ) {
				$cells .= $this->cell( $c, $i < $h ? 'th' : 'td' );
			}
			if ( $i < $h ) {
				$thead .= "<tr>$cells</tr>";
			} else {
				$tbody .= "<tr>$cells</tr>";
			}
		}
		$cap = ! empty( $b['caption'] ) ? '<figcaption class="wp-element-caption">' . $this->runs( $b['caption'] ) . '</figcaption>' : '';
		// Equal columns split words once there are many of them. Such a table follows its content and scrolls sideways.
		$wide = max( array_map( static function ( $row ) {
			return array_sum( array_map( static function ( $c ) {
				return max( 1, (int) ( $c['colspan'] ?? 1 ) );
			}, $row ) );
		}, $b['rows'] ) ) > 4;
		$t   = ( $wide ? '<table>' : '<table class="has-fixed-layout">' ) . ( $thead ? "<thead>$thead</thead>" : '' ) . "<tbody>$tbody</tbody></table>";
		return '<!-- wp:table ' . ( $wide ? '{"hasFixedLayout":false} ' : '' ) . "-->\n<figure class=\"wp-block-table\">$t$cap</figure>\n<!-- /wp:table -->";
	}

	private function image( $b ) {
		$im = $this->images[ $b['file'] ] ?? null;
		if ( ! $im ) {
			return '';
		}
		$cap = ! empty( $b['caption'] ) ? '<figcaption class="wp-element-caption">' . $this->runs( $b['caption'] ) . '</figcaption>' : '';
		$attrs = wp_json_encode( array( 'id' => $im['id'], 'sizeSlug' => 'large', 'linkDestination' => 'none' ) );
		// alt text comes from the source (Word "Alt Text" field) when the author wrote one; otherwise it stays empty and a review flag asks for it
		$alt = isset( $b['alt'] ) && is_string( $b['alt'] ) ? esc_attr( $b['alt'] ) : '';
		return "<!-- wp:image $attrs -->\n<figure class=\"wp-block-image size-large\"><img src=\"" . esc_url( $im['url'] ) . '" alt="' . $alt . '" class="wp-image-' . (int) $im['id'] . "\"/>$cap</figure>\n<!-- /wp:image -->";
	}
}
