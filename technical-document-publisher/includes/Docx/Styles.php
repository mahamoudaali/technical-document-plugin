<?php
namespace TechDocPublisher\Docx;

defined( 'ABSPATH' ) || exit;

/**
 * Word style lookup.
 *
 * Fundamental concept: in a .docx the paragraph itself usually says only "I am style X". What X means (bold? a heading? level 2?)
 * lives in styles.xml, and styles INHERIT (basedOn) from other styles. To know whether a run is bold or a paragraph is a
 * heading we therefore walk the inheritance chain from the most specific style up to the document defaults.
 * Style NAMES such as "heading 1" are stored in English by Word whatever the interface language, so they are reliable;
 * style IDs ("Heading1", "Επικεφαλίδα1") are not.
 */
final class Styles {
	const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

	private $styles   = array(); // id => array( name, based, type, rpr, numpr, outline )
	private $defaults = array();
	private $cache    = array();

	public function __construct( $dom ) {
		if ( ! $dom instanceof \DOMDocument ) {
			return;
		}
		$xp = new \DOMXPath( $dom );
		$xp->registerNamespace( 'w', self::W );
		foreach ( $xp->query( '/w:styles/w:docDefaults/w:rPrDefault/w:rPr' ) as $rpr ) {
			$this->defaults = self::rpr( $rpr );
		}
		foreach ( $xp->query( '/w:styles/w:style' ) as $s ) {
			$id   = $s->getAttributeNS( self::W, 'styleId' );
			$name = $xp->query( 'w:name', $s )->item( 0 );
			$base = $xp->query( 'w:basedOn', $s )->item( 0 );
			$rpr  = $xp->query( 'w:rPr', $s )->item( 0 );
			$np   = $xp->query( 'w:pPr/w:numPr', $s )->item( 0 );
			$ol   = $xp->query( 'w:pPr/w:outlineLvl', $s )->item( 0 );
			$this->styles[ $id ] = array(
				'name'    => $name ? strtolower( $name->getAttributeNS( self::W, 'val' ) ) : '',
				'based'   => $base ? $base->getAttributeNS( self::W, 'val' ) : '',
				'type'    => $s->getAttributeNS( self::W, 'type' ),
				'rpr'     => $rpr ? self::rpr( $rpr ) : array(),
				'numpr'   => $np ? self::numpr( $np ) : null,
				'outline' => $ol ? (int) $ol->getAttributeNS( self::W, 'val' ) : null,
			);
		}
	}

	/** Word's on/off elements: present without a value means ON; val 0/false/off means OFF. */
	public static function on( \DOMElement $e ) {
		$v = $e->getAttributeNS( self::W, 'val' );
		return ! in_array( strtolower( $v ), array( '0', 'false', 'off' ), true );
	}

	/** Run properties we care about: b, i, vert ('superscript'|'subscript'|'baseline'). Missing keys mean "not specified". */
	public static function rpr( \DOMElement $rpr ) {
		$o = array();
		foreach ( $rpr->childNodes as $c ) {
			if ( ! $c instanceof \DOMElement || self::W !== $c->namespaceURI ) {
				continue;
			}
			switch ( $c->localName ) {
				case 'b':
					$o['b'] = self::on( $c );
					break;
				case 'i':
					$o['i'] = self::on( $c );
					break;
				case 'vertAlign':
					$o['vert'] = $c->getAttributeNS( self::W, 'val' );
					break;
				case 'rStyle':
					$o['rstyle'] = $c->getAttributeNS( self::W, 'val' );
					break;
			}
		}
		return $o;
	}

	public static function numpr( \DOMElement $np ) {
		$id = null;
		$lv = null;
		foreach ( $np->childNodes as $c ) {
			if ( $c instanceof \DOMElement && self::W === $c->namespaceURI ) {
				if ( 'numId' === $c->localName ) {
					$id = (int) $c->getAttributeNS( self::W, 'val' );
				} elseif ( 'ilvl' === $c->localName ) {
					$lv = (int) $c->getAttributeNS( self::W, 'val' );
				}
			}
		}
		return array( $id, $lv );
	}

	public function name( $id ) {
		return $this->styles[ $id ]['name'] ?? '';
	}

	/** Style ids from the given style up through its basedOn ancestors (most specific first), cycle-safe. */
	public function chain( $id ) {
		$orig = $id;
		if ( isset( $this->cache[ $orig ] ) ) {
			return $this->cache[ $orig ];
		}
		$out  = array();
		$seen = array();
		while ( '' !== $id && isset( $this->styles[ $id ] ) && ! isset( $seen[ $id ] ) ) {
			$seen[ $id ] = true;
			$out[]       = $id;
			$id          = $this->styles[ $id ]['based'];
		}
		return $this->cache[ $orig ] = $out;
	}

	/** Lower-cased style NAMES along the chain, most specific first. */
	public function names( $id ) {
		return array_map( fn( $s ) => $this->styles[ $s ]['name'], $this->chain( $id ) );
	}

	/** Effective bold/italic/vertical-align for a run in paragraph style $pstyle, character style $rstyle, with direct props $direct. */
	public function run_props( $pstyle, $rstyle, array $direct ) {
		$p = $this->defaults;
		foreach ( array_reverse( $this->chain( $pstyle ) ) as $s ) {
			$p = array_merge( $p, $this->styles[ $s ]['rpr'] );
		}
		foreach ( array_reverse( $this->chain( $rstyle ) ) as $s ) {
			$p = array_merge( $p, $this->styles[ $s ]['rpr'] );
		}
		$p = array_merge( $p, $direct );
		return array( ! empty( $p['b'] ), ! empty( $p['i'] ), $p['vert'] ?? 'baseline' );
	}

	/** numPr (numId, ilvl) from the style chain, or null. */
	public function style_numpr( $id ) {
		foreach ( $this->chain( $id ) as $s ) {
			if ( $this->styles[ $s ]['numpr'] ) {
				return $this->styles[ $s ]['numpr'];
			}
		}
		return null;
	}

	public function style_outline( $id ) {
		foreach ( $this->chain( $id ) as $s ) {
			if ( null !== $this->styles[ $s ]['outline'] ) {
				return $this->styles[ $s ]['outline'];
			}
		}
		return null;
	}
}
