<?php
namespace TechDocPublisher\Docx;

defined( 'ABSPATH' ) || exit;

/**
 * Automatic numbering ("1.", "1.1", "a)", bullets).
 *
 * Fundamental concept: Word does NOT store the number "3.2" in the paragraph text. It stores "this paragraph belongs to list N at
 * level L" and computes the label when it draws the page. If we copied only the text we would silently lose every number, so we
 * replay Word's counters: each list has one counter per level; using level L increments counter L and resets all deeper counters.
 * The label pattern (e.g. "%1.%2") says which counters to print and how.
 */
final class Numbering {
	const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

	private $abstract = array(); // abstractId => ilvl => array( start, fmt, text )
	private $nums     = array(); // numId => array( abstractId, overrides => ilvl => array( start?, lvl? ) )
	private $counters = array(); // numId => ilvl => int

	public function __construct( $dom ) {
		if ( ! $dom instanceof \DOMDocument ) {
			return;
		}
		$xp = new \DOMXPath( $dom );
		$xp->registerNamespace( 'w', self::W );
		foreach ( $xp->query( '/w:numbering/w:abstractNum' ) as $a ) {
			$aid = $a->getAttributeNS( self::W, 'abstractNumId' );
			foreach ( $xp->query( 'w:lvl', $a ) as $l ) {
				$this->abstract[ $aid ][ (int) $l->getAttributeNS( self::W, 'ilvl' ) ] = self::lvl( $xp, $l );
			}
		}
		foreach ( $xp->query( '/w:numbering/w:num' ) as $n ) {
			$id  = (int) $n->getAttributeNS( self::W, 'numId' );
			$ab  = $xp->query( 'w:abstractNumId', $n )->item( 0 );
			$ovr = array();
			foreach ( $xp->query( 'w:lvlOverride', $n ) as $o ) {
				$lv   = (int) $o->getAttributeNS( self::W, 'ilvl' );
				$so   = $xp->query( 'w:startOverride', $o )->item( 0 );
				$lvl  = $xp->query( 'w:lvl', $o )->item( 0 );
				$ovr[ $lv ] = array( 'start' => $so ? (int) $so->getAttributeNS( self::W, 'val' ) : null, 'lvl' => $lvl ? self::lvl( $xp, $lvl ) : null );
			}
			$this->nums[ $id ] = array( 'abstract' => $ab ? $ab->getAttributeNS( self::W, 'val' ) : '', 'ovr' => $ovr );
		}
	}

	private static function lvl( \DOMXPath $xp, \DOMElement $l ) {
		$st = $xp->query( 'w:start', $l )->item( 0 );
		$nf = $xp->query( 'w:numFmt', $l )->item( 0 );
		$tx = $xp->query( 'w:lvlText', $l )->item( 0 );
		return array(
			'start' => $st ? (int) $st->getAttributeNS( self::W, 'val' ) : 1,
			'fmt'   => $nf ? $nf->getAttributeNS( self::W, 'val' ) : 'decimal',
			'text'  => $tx ? $tx->getAttributeNS( self::W, 'val' ) : '%' . ( (int) $l->getAttributeNS( self::W, 'ilvl' ) + 1 ) . '.',
		);
	}

	public function known( $numId ) {
		return isset( $this->nums[ $numId ] );
	}

	private function level( $numId, $ilvl ) {
		$n = $this->nums[ $numId ] ?? null;
		if ( ! $n ) {
			return null;
		}
		$lvl = $this->abstract[ $n['abstract'] ][ $ilvl ] ?? array( 'start' => 1, 'fmt' => 'decimal', 'text' => '%' . ( $ilvl + 1 ) . '.' );
		if ( isset( $n['ovr'][ $ilvl ] ) ) {
			$o = $n['ovr'][ $ilvl ];
			if ( $o['lvl'] ) {
				$lvl = $o['lvl'];
			}
			if ( null !== $o['start'] ) {
				$lvl['start'] = $o['start'];
			}
		}
		return $lvl;
	}

	/**
	 * Use level $ilvl of list $numId once (advance its counter) and describe the result.
	 *
	 * @return array|null  array( 'bullet' => bool, 'fmt' => string, 'label' => string, 'counter' => int, 'start' => int )
	 */
	public function take( $numId, $ilvl ) {
		$lvl = $this->level( $numId, $ilvl );
		if ( ! $lvl ) {
			return null;
		}
		$c = &$this->counters[ $numId ];
		if ( ! isset( $c[ $ilvl ] ) ) {
			$c[ $ilvl ] = $lvl['start'];
		} else {
			$c[ $ilvl ]++;
		}
		foreach ( array_keys( $c ) as $k ) {
			if ( $k > $ilvl ) {
				unset( $c[ $k ] );
			}
		}
		$bullet = 'bullet' === $lvl['fmt'];
		$label  = '';
		if ( ! $bullet && 'none' !== $lvl['fmt'] ) {
			$label = preg_replace_callback( '/%([1-9])/', function ( $m ) use ( $numId, $c ) {
				$k  = (int) $m[1] - 1;
				$lv = $this->level( $numId, $k );
				$v  = $c[ $k ] ?? ( $lv ? $lv['start'] : 1 );
				return self::format( $v, $lv ? $lv['fmt'] : 'decimal' );
			}, $lvl['text'] );
		}
		return array( 'bullet' => $bullet, 'fmt' => $lvl['fmt'], 'label' => trim( (string) $label ), 'counter' => $c[ $ilvl ], 'start' => $lvl['start'] );
	}

	public static function format( $n, $fmt ) {
		switch ( $fmt ) {
			case 'decimalZero':
				return sprintf( '%02d', $n );
			case 'lowerLetter':
			case 'upperLetter':
				$s = '';
				$k = $n;
				while ( $k > 0 ) {
					$k--;
					$s = chr( 97 + $k % 26 ) . $s;
					$k = intdiv( $k, 26 );
				}
				return 'upperLetter' === $fmt ? strtoupper( $s ) : $s;
			case 'lowerRoman':
			case 'upperRoman':
				$map = array( 1000 => 'm', 900 => 'cm', 500 => 'd', 400 => 'cd', 100 => 'c', 90 => 'xc', 50 => 'l', 40 => 'xl', 10 => 'x', 9 => 'ix', 5 => 'v', 4 => 'iv', 1 => 'i' );
				$s   = '';
				$k   = max( 1, min( 3999, $n ) );
				foreach ( $map as $v => $r ) {
					while ( $k >= $v ) {
						$s .= $r;
						$k -= $v;
					}
				}
				return 'upperRoman' === $fmt ? strtoupper( $s ) : $s;
			default:
				return (string) $n;
		}
	}

	/** The HTML ol type= for a Word number format. */
	public static function list_type( $fmt ) {
		return array( 'lowerLetter' => 'a', 'upperLetter' => 'A', 'lowerRoman' => 'i', 'upperRoman' => 'I' )[ $fmt ] ?? '1';
	}
}
