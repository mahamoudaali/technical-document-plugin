<?php
namespace TechDocPublisher\Docx;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the title and the section headings that an author made by formatting instead of with Word's Heading styles.
 *
 * Works on the Reader's list of units, before blocks are built. Every rule is about form (numbering, weight, length,
 * position, what follows), never about the wording of a particular document. Text is moved, never written or dropped.
 */
final class VisualHeadings {
	const MAX_HEADING = 160;
	const BOLD        = 0.9;
	const STATE       = 'ΚΥΠΡΙΑΚΗ ΔΗΜΟΚΡΑΤΙΑ|ΕΛΛΗΝΙΚΗ ΔΗΜΟΚΡΑΤΙΑ|REPUBLIC OF CYPRUS|HELLENIC REPUBLIC';
	const OFFICE      = 'ΥΠΟΥΡΓΕΙΟ|ΥΦΥΠΟΥΡΓΕΙΟ|ΓΕΝΙΚΗ|ΔΙΕΥΘΥΝΣΗ|ΤΜΗΜΑ|MINISTRY|DEPUTY MINISTRY|DIRECTORATE|DEPARTMENT';

	private $notes  = array(); // code => count, reported as review flags by the Reader
	private $copied = 0;       // visible characters that now appear twice (repeated column headings)
	private $last   = array( 'letter' => '', 'roman' => 0 );

	/** @return array{units:array, notes:array, copied:int} */
	public static function apply( array $units ) {
		$me    = new self();
		$units = array_values( $units );
		$units = $me->title( $units );
		$units = $me->headings( $units );
		return array( 'units' => $units, 'notes' => $me->notes, 'copied' => $me->copied );
	}

	private function note( $code ) {
		$this->notes[ $code ] = ( $this->notes[ $code ] ?? 0 ) + 1;
	}

	/* ---------- reading text ---------- */
	private static function len( $s ) {
		return mb_strlen( preg_replace( '/\s+/u', '', (string) $s ), 'UTF-8' );
	}

	public static function text( array $runs ) {
		$t = '';
		foreach ( $runs as $r ) {
			$t .= ! empty( $r['br'] ) ? ' ' : ( empty( $r['fnref'] ) ? $r['text'] : '' );
		}
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	private static function bold( array $runs ) {
		$all = 0;
		$b   = 0;
		foreach ( $runs as $r ) {
			if ( ! empty( $r['fnref'] ) || ! empty( $r['br'] ) ) {
				continue;
			}
			$l    = self::len( $r['text'] );
			$all += $l;
			$b   += $r['bold'] ? $l : 0;
		}
		return $all ? $b / $all : 0;
	}

	private static function capitals( $t ) {
		return preg_match( '/\p{Lu}{2}/u', $t ) && ! preg_match( '/\p{Ll}/u', $t );
	}

	/** @return array{0:array,1:array} runs of the first line, runs of the others */
	private static function first_line( array $runs ) {
		foreach ( $runs as $i => $r ) {
			if ( ! empty( $r['br'] ) ) {
				return array( array_slice( $runs, 0, $i ), array_slice( $runs, $i + 1 ) );
			}
		}
		return array( $runs, array() );
	}

	private static function plain( $s ) {
		return strtr( mb_strtoupper( $s, 'UTF-8' ), array( 'Ά' => 'Α', 'Έ' => 'Ε', 'Ή' => 'Η', 'Ί' => 'Ι', 'Ϊ' => 'Ι', 'Ό' => 'Ο', 'Ύ' => 'Υ', 'Ϋ' => 'Υ', 'Ώ' => 'Ω' ) );
	}

	private static function roman( $s ) {
		// Authors mix Greek capital iota with Latin I, as in "ΙΙ." and "ΙV.". They look the same on paper.
		$s = strtr( $s, array( 'Ι' => 'I', 'Χ' => 'X', 'Μ' => 'M' ) );
		if ( ! preg_match( '/^(X{0,3})(IX|IV|V?I{0,3})$/', $s, $m ) || '' === $s ) {
			return 0;
		}
		return 10 * strlen( $m[1] ) + array( '' => 0, 'I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6, 'VII' => 7, 'VIII' => 8, 'IX' => 9 )[ $m[2] ];
	}

	/** Section number at the start of a line. @return array{kind:string,depth:int,value:int}|null */
	private function number( $t ) {
		if ( preg_match( '/^\p{Lu}((?:\.\d{1,2}){1,3})[.)]?\s+(?=\p{L})/u', $t, $m ) ) { // "A.2.1 Scope" inside part A
			return array( 'kind' => 'lettered', 'depth' => substr_count( $m[1], '.' ), 'value' => 0 );
		}
		if ( preg_match( '/^(\d{1,2}(?:\.\d{1,2}){0,3})(\.|\)|\s?:)?\s+(?=\p{L})/u', $t, $m ) ) {
			$parts = explode( '.', $m[1] );
			return 1 === count( $parts ) && empty( $m[2] ) ? null : array( 'kind' => 'decimal', 'depth' => count( $parts ), 'value' => (int) end( $parts ) );
		}
		if ( preg_match( '/^(?:(ΚΕΦΑΛΑΙΟ|ΜΕΡΟΣ|ΠΑΡΑΡΤΗΜΑ|ΠΡΟΣΑΡΤΗΜΑ|CHAPTER|PART|ANNEX|APPENDIX)|(ΕΝΟΤΗΤΑ|ΤΜΗΜΑ|SECTION)|(ΑΡΘΡΟ|ARTICLE))\s*(?:[\p{Lu}\d]{1,8}\b|[:.\-–]|$)/u', self::plain( $t ), $m ) ) {
			return array( 'kind' => ! empty( $m[1] ) ? 'part' : ( ! empty( $m[2] ) ? 'section' : 'article' ), 'depth' => 1, 'value' => 0 );
		}
		if ( preg_match( "/^(\p{Lu}{1,5})['΄’]?\s*[.:)]\s*(?=[\p{L}\"«])/u", $t, $m ) && ! preg_match( '/^\p{Lu}\.\s*\p{Lu}\./u', $t ) ) {
			$value = self::roman( $m[1] );
			$one   = 1 === mb_strlen( $m[1] );
			if ( $value && ( ! $one || ( 1 === $value ? ! in_array( $this->last['letter'], array( 'Θ', 'H' ), true ) : $value === $this->last['roman'] + 1 ) ) ) {
				$this->last['roman'] = $value;
				return array( 'kind' => 'roman', 'depth' => 1, 'value' => $value );
			}
			if ( $one || 'ΣΤ' === $m[1] ) {
				$this->last = array( 'letter' => $m[1], 'roman' => 0 );
				return array( 'kind' => 'letter', 'depth' => 1, 'value' => 0 );
			}
		}
		return null;
	}

	/* ---------- title ---------- */
	private static function row_text_cell( array $row ) {
		$with = array_keys( array_filter( $row, static function ( $c ) {
			return '' !== VisualHeadings::text( $c['runs'] );
		} ) );
		return 1 === count( $with ) ? $with[0] : null;
	}

	private static function is_letterhead( array $table ) {
		$t = '';
		foreach ( $table['rows'] as $row ) {
			foreach ( $row as $c ) {
				$t .= ' ' . self::text( $c['runs'] );
			}
		}
		return (bool) preg_match( '/^\s*(' . self::STATE . ')\b/u', self::plain( $t ) );
	}

	/** A letterhead inside the document, such as the one of an attached draft: the state, then its offices. None of it is a section. */
	private function letterheads( array $units ) {
		$in = false;
		foreach ( $units as &$u ) {
			$line = in_array( $u['k'], array( 'para', 'heading' ), true ) && empty( $u['styled'] ) && self::len( $u['text'] ) <= self::MAX_HEADING;
			$in   = $line && ( preg_match( '/^\s*(' . self::STATE . ')\s*$/u', self::plain( $u['text'] ) ) || ( $in && preg_match( '/^(' . self::OFFICE . ')\s/u', self::plain( $u['text'] ) ) ) );
			if ( $in ) {
				$u['k']          = 'para';
				$u['letterhead'] = true;
			}
		}
		return $units;
	}

	private function title( array $units ) {
		foreach ( $units as $u ) {
			if ( 'title' === $u['k'] ) {
				return $units;
			}
		}
		if ( count( $units ) < 2 ) {
			return $units;
		}
		$first = $units[0];
		if ( 'table' === $first['k'] && 'para' === $units[1]['k'] && self::is_letterhead( $first ) ) {
			return array_merge( array( $first ), $this->title( array_slice( $units, 1 ) ) );
		}
		if ( 'table' === $first['k'] && $first['rows'] && 0 === self::row_text_cell( $first['rows'][0] ) && 1 === count( $first['rows'][0] ) ) {
			$runs = $first['rows'][0][0]['runs'];
			$t    = self::text( $runs );
			if ( self::bold( $runs ) >= self::BOLD && self::len( $t ) <= self::MAX_HEADING && ! $this->number( $t ) ) {
				$rest = $this->without_first_row( $first );
				$this->note( 'title_inferred' );
				return array_merge( array( $this->title_unit( $runs ) ), $rest ? array( $rest ) : array(), array_slice( $units, 1 ) );
			}
			return $units;
		}
		// One or more bold lines at the very top, up to the first line that is something else.
		$take = array();
		foreach ( $units as $u ) {
			if ( 'para' !== $u['k'] || count( $take ) >= 4 || self::bold( $u['runs'] ) < self::BOLD || preg_match( '/[.:;,]$/u', self::text( $u['runs'] ) ) || preg_match( '/^\s*(version|έκδοση|αναθεώρηση|date|ημερομηνία)\b|^\d/iu', $u['text'] ) || $this->number( $u['text'] ) || ( $take && self::capitals( $u['text'] ) !== self::capitals( $take[0]['text'] ) ) ) {
				break;
			}
			$take[] = $u;
		}
		$next = $units[ count( $take ) ] ?? null;
		if ( ! $take || ! $next || array_sum( array_map( static function ( $u ) {
			return VisualHeadings::len_of( $u );
		}, $take ) ) > self::MAX_HEADING ) {
			return $units;
		}
		$runs = array();
		foreach ( $take as $u ) {
			if ( $runs ) {
				$runs[] = array( 'text' => ' ', 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null, 'br' => true );
			}
			$runs = array_merge( $runs, $u['runs'] );
		}
		$this->note( 'title_inferred' );
		return array_merge( array( $this->title_unit( $runs ) ), array_slice( $units, count( $take ) ) );
	}

	public static function len_of( array $u ) {
		return self::len( $u['text'] );
	}

	private function title_unit( array $runs ) {
		return array( 'k' => 'title', 'runs' => $runs, 'text' => self::text( $runs ), 'italic' => 0, 'inferred' => true );
	}

	/** @return array|null the table without its first row, or null when nothing but empty cells is left */
	private function without_first_row( array $table ) {
		array_shift( $table['rows'] );
		$table['header_rows'] = max( 0, $table['header_rows'] - 1 );
		foreach ( $table['rows'] as $row ) {
			foreach ( $row as $c ) {
				if ( '' !== self::text( $c['runs'] ) || $c['runs'] ) {
					return $table;
				}
			}
		}
		return null;
	}

	/* ---------- headings ---------- */

	/** An outline level can be set on any paragraph by hand. Does this one read as running text all the same? */
	private function is_body_text( array $u ) {
		if ( ! empty( $u['styled'] ) || isset( $u['number'] ) ) {
			return false;
		}
		return self::len( $u['text'] ) > self::MAX_HEADING || ( self::bold( $u['runs'] ) < 0.5 && ! $this->number( $u['text'] ) && preg_match( '/[.:;,·]$|^[\p{Ll}(\-–]/u', $u['text'] ) );
	}

	/** Colours that the author uses for short bold lines, at least three times, and hardly for anything else. @return string[] */
	private static function heading_colours( array $units ) {
		$short = array();
		$other = array();
		foreach ( $units as $u ) {
			if ( empty( $u['colour'] ) ) {
				continue;
			}
			if ( self::coloured_line( $u ) ) {
				$short[ $u['colour'] ] = ( $short[ $u['colour'] ] ?? 0 ) + 1;
			} elseif ( self::bold( $u['runs'] ) < self::BOLD ) {
				$other[ $u['colour'] ] = ( $other[ $u['colour'] ] ?? 0 ) + 1;
			}
		}
		return array_map( 'strval', array_keys( array_filter( $short, static function ( $n, $c ) use ( $other ) {
			return $n >= 3 && $n > 3 * ( $other[ $c ] ?? 0 );
		}, ARRAY_FILTER_USE_BOTH ) ) );
	}

	private static function coloured_line( array $u ) {
		return in_array( $u['k'], array( 'para', 'li' ), true ) && self::bold( $u['runs'] ) >= self::BOLD && self::len( $u['text'] ) <= self::MAX_HEADING && preg_match( '/^[\p{Lu}\d]/u', $u['text'] ) && preg_match( '/\p{L}{3}/u', $u['text'] ) && ! preg_match( '/[.;,]$/u', $u['text'] );
	}

	/**
	 * A short bold line in a box of its own is a heading when the numbering starts again after each such box:
	 * "First year", Unit 1, Unit 2, "Second year", Unit 1. The boxes are then the outer level.
	 */
	private function boxes( array $units ) {
		$boxes = array();
		$after = array();
		$open  = false;
		foreach ( $units as $i => $u ) {
			if ( 'table' === $u['k'] && 1 === count( $u['rows'] ) && 1 === count( $u['rows'][0] ) ) {
				$t = self::text( $u['rows'][0][0]['runs'] );
				if ( self::bold( $u['rows'][0][0]['runs'] ) >= self::BOLD && self::len( $t ) <= 60 && preg_match( '/^\p{Lu}/u', $t ) && ! preg_match( '/[.:;,]$/u', $t ) ) {
					$boxes[] = $i;
					$open    = true;
				}
			} elseif ( $open && in_array( $u['k'], array( 'para', 'heading' ), true ) && self::bold( $u['runs'] ) >= self::BOLD && $this->number( $u['text'] ) ) {
				$after[] = implode( ' ', array_slice( preg_split( '/[\s.:]+/u', self::plain( $u['text'] ) ), 0, 2 ) );
				$open    = false;
			}
		}
		if ( count( $boxes ) < 2 || count( $after ) !== count( $boxes ) || 1 !== count( array_unique( $after ) ) ) {
			return $units;
		}
		foreach ( $boxes as $i ) {
			$runs        = $units[ $i ]['rows'][0][0]['runs'];
			$units[ $i ] = array( 'k' => 'heading', 'visual' => true, 'box' => true, 'runs' => $runs, 'text' => self::text( $runs ), 'italic' => 0 );
		}
		return $units;
	}

	/** "Article 5" on one line and its title on the next are one heading. */
	private function join_article_titles( array $units ) {
		$out = array();
		foreach ( $units as $u ) {
			$p = $out ? $out[ count( $out ) - 1 ] : null;
			if ( $p && 'para' === $p['k'] && 'para' === $u['k'] && preg_match( '/^(ΑΡΘΡΟ|ARTICLE)\s+\d{1,3}$/u', self::plain( $p['text'] ) ) && self::bold( $p['runs'] ) >= self::BOLD && self::bold( $u['runs'] ) >= self::BOLD && self::len( $u['text'] ) <= self::MAX_HEADING && ! $this->number( $u['text'] ) ) {
				$p['runs'][] = array( 'text' => ' ', 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null );
				$p['runs']   = array_merge( $p['runs'], $u['runs'] );
				$p['text']  .= ' ' . $u['text'];
				$out[ count( $out ) - 1 ] = $p;
				continue;
			}
			$out[] = $u;
		}
		return $out;
	}

	/** Decide for each line and table row whether it is a heading, then set levels once the whole outline is known. */
	private function headings( array $units ) {
		$units   = $this->letterheads( $this->boxes( $this->join_article_titles( $units ) ) );
		$colours = self::heading_colours( $units );
		$styled = count( array_filter( $units, static function ( $u ) {
			return 'heading' === $u['k'] && ! empty( $u['styled'] );
		} ) );
		$out    = array();
		$count  = count( $units );
		$fields = array( 'any' => 0, 'wide' => 0 ); // last number in a series of numbered form fields
		foreach ( $units as $i => $u ) {
			$next = $units[ $i + 1 ] ?? null;
			if ( 'table' === $u['k'] ) {
				foreach ( $this->split( $u, $fields ) as $part ) {
					$out[] = $part;
				}
				continue;
			}
			if ( 'heading' === $u['k'] && $this->is_body_text( $u ) ) {
				$u['k'] = 'para';
				$this->note( 'heading_possible' );
				$out[] = $u;
				continue;
			}
			if ( 'heading' === $u['k'] ) {
				// "We decide" + "that the project..." is one sentence over two paragraphs, whatever its outline level says.
				if ( empty( $u['styled'] ) && ! isset( $u['number'] ) && ! $this->number( $u['text'] ) && $next && 'para' === $next['k'] && preg_match( '/^\p{Ll}/u', $next['text'] ) ) {
					$u['k'] = 'para';
					$out[]  = $u;
					continue;
				}
				$u['num'] = $this->number( $u['text'] );
				$out[]    = $u;
				continue;
			}
			if ( ! empty( $u['colour'] ) && in_array( $u['colour'], $colours, true ) && self::coloured_line( $u ) && 'para' === $u['k'] ) {
				$out[] = array( 'k' => 'heading', 'visual' => true, 'num' => $this->number( $u['text'] ) ) + $u;
				continue;
			}
			if ( 'para' !== $u['k'] || ! empty( $u['letterhead'] ) || $i === $count - 1 || self::bold( $u['runs'] ) < self::BOLD || self::len( $u['text'] ) > self::MAX_HEADING || preg_match( Reader::CAPTION, $u['text'] ) ) {
				$out[] = $u;
				continue;
			}
			$n = $this->number( $u['text'] );
			if ( $n ) {
				$out[] = array( 'k' => 'heading', 'visual' => true, 'num' => $n ) + $u;
				continue;
			}
			$words = preg_match_all( '/\p{L}{2,}/u', $u['text'] );
			$plain = $words >= 2 && $words <= 14 && preg_match( '/^\p{Lu}/u', $u['text'] ) && ! preg_match( '/[.:;,!)\]>]$/u', $u['text'] ) && $next && ( 'table' === $next['k'] || ( 'para' === $next['k'] && self::bold( $next['runs'] ) < 0.5 && ! preg_match( '/^\p{Ll}/u', $next['text'] ) ) );
			if ( $plain && ! $styled ) {
				$out[] = array( 'k' => 'heading', 'visual' => true, 'num' => null ) + $u;
				continue;
			}
			if ( $plain ) {
				$this->note( 'heading_possible' ); // the author used real headings elsewhere, so this one is left to the editor
			}
			$out[] = $u;
		}
		return $this->levels( $out );
	}

	/** Take section titles out of a table that is used as a form, and split the table there. */
	private function split( array $table, &$fields ) {
		$width = 0;
		foreach ( $table['rows'] as $row ) {
			$width = max( $width, array_sum( array_column( $row, 'colspan' ) ) );
		}
		$parts  = array();
		$rows   = array();
		$head   = array_slice( $table['rows'], 0, $table['header_rows'] );
		$hdr    = $table['header_rows'];
		$busy   = 0; // rows still covered by a cell that spans downwards
		$flush  = function () use ( &$parts, &$rows, &$hdr, $table ) {
			if ( $rows ) {
				$parts[] = array( 'rows' => $rows, 'header_rows' => min( $hdr, count( $rows ) ) ) + $table;
			}
			$rows = array();
		};
		foreach ( $table['rows'] as $i => $row ) {
			$free = $busy <= 0;
			--$busy;
			foreach ( $row as $c ) {
				$busy = max( $busy, $c['rowspan'] - 1 );
			}
			$at   = self::row_text_cell( $row );
			$cell = null === $at ? null : $row[ $at ];
			$wide = $cell && 0 === $at && $cell['colspan'] > $width / 2;
			if ( $free && $wide && $width > 1 ) {
				list( $line, $rest ) = self::first_line( $cell['runs'] );
				$t  = self::text( $line );
				$n  = $this->number( $t );
				$ok = self::bold( $line ) >= self::BOLD && self::len( $t ) <= self::MAX_HEADING && ! preg_match( Reader::CAPTION, $t );
				if ( $ok && $n && 'decimal' === $n['kind'] ) {
					// "6. Category" after rows 1 to 5 is the next field of the form, not a section of the document.
					// Its options can be numbered 1, 2, 3 again, so the outer series is remembered separately.
					$near = static function ( $seen ) use ( $n ) {
						return $seen > 0 && $n['value'] > $seen && $n['value'] <= $seen + 2;
					};
					$ok   = 1 !== $n['depth'] || ! ( $near( $fields['any'] ) || $near( $fields['wide'] ) );
					if ( ! $ok ) {
						$fields['wide'] = $n['value'];
					}
				} elseif ( $ok && ! $n ) {
					$ok = 0 === $i && self::capitals( $t );
				}
				if ( $ok ) {
					$flush();
					$parts[] = array( 'k' => 'heading', 'visual' => true, 'num' => $n, 'runs' => $line, 'text' => $t, 'italic' => 0 );
					$fields  = array( 'any' => 0, 'wide' => 0 );
					$hdr     = 0;
					if ( $i >= $table['header_rows'] && $head ) {
						foreach ( $head as $h ) { // Word repeats these on every page; each part of the table needs them just as much
							$rows[] = $h;
							foreach ( $h as $c ) {
								$this->copied += self::len( self::text( $c['runs'] ) );
							}
						}
						$hdr = count( $head );
						$this->note( 'table_split' );
					} elseif ( $i < $table['header_rows'] ) {
						array_shift( $head );
						$hdr = max( 0, $table['header_rows'] - $i - 1 );
					}
					if ( $rest ) {
						$row[ $at ]['runs'] = $rest;
						$rows[]             = $row;
					}
					continue;
				}
			}
			if ( 0 === $i && count( $row ) > 1 ) { // a section title used as a column heading: "No. | B. Criteria | Yes | No"
				$found = array();
				foreach ( $row as $c ) {
					$t = self::text( $c['runs'] );
					if ( self::bold( $c['runs'] ) >= self::BOLD && self::capitals( $t ) && self::len( $t ) <= self::MAX_HEADING && preg_match_all( '/\p{L}{3,}/u', $t ) >= 2 ) {
						$n = $this->number( $t );
						if ( $n && 'decimal' !== $n['kind'] ) {
							$found[] = array( 'k' => 'heading', 'visual' => true, 'num' => $n, 'runs' => $c['runs'], 'text' => $t, 'italic' => 0 );
						}
					}
				}
				if ( 1 === count( $found ) ) { // several lettered columns would be ordinary column labels
					$parts[]       = $found[0];
					$this->copied += self::len( $found[0]['text'] );
					$fields        = array( 'any' => 0, 'wide' => 0 );
				}
			}
			if ( $row && preg_match( '/^(\d{1,3})[.)]?(?:\s|$)/u', self::text( $row[0]['runs'] ), $m ) ) {
				$fields['any'] = (int) $m[1];
			}
			$rows[] = $row;
		}
		$flush();
		return $parts;
	}

	/** Does every word of this line come back in the title, whatever its ending? "DECISION" under "Draft decision on ..." does. */
	private static function repeats_title( $line, $title ) {
		preg_match_all( '/\p{L}{3,}/u', self::plain( $line ), $a );
		preg_match_all( '/\p{L}{3,}/u', self::plain( $title ), $b );
		foreach ( $a[0] as $w ) {
			$stem = mb_substr( $w, 0, max( 4, mb_strlen( $w ) - 1 ) );
			if ( mb_strlen( $w ) < 4 || ! array_filter( $b[0], static function ( $t ) use ( $stem, $w ) {
				return 0 === mb_strpos( $t, $stem ) && mb_strlen( $t ) <= mb_strlen( $w ) + 2;
			} ) ) {
				return false;
			}
		}
		return (bool) $a[0];
	}

	/** Same principle as the PDF converter: the first kind of number is the outer one, a new kind opens a level below it. */
	private function levels( array $units ) {
		$seen = array();
		foreach ( $units as $u ) {
			if ( 'heading' === $u['k'] && ! empty( $u['num'] ) ) {
				$seen[ $u['num']['kind'] ] = ( $seen[ $u['num']['kind'] ] ?? 0 ) + 1;
			}
		}
		$title = implode( ' ', array_column( array_filter( $units, static function ( $u ) {
			return 'title' === $u['k'];
		} ), 'text' ) );
		$front = array_sum( $seen ) >= 2; // still before the first of several numbered sections
		$order = array();
		$place = array(); // kind of number => position it was first given
		$annex = null;    // the author's own "Annex" or "Part" heading that is open: array( word, level )
		$last  = 0;
		foreach ( $units as &$u ) {
			if ( 'heading' !== $u['k'] ) {
				continue;
			}
			$n = $u['num'] ?? null;
			unset( $u['num'] );
			$front = $front && ! $n;
			if ( $front && empty( $u['visual'] ) && empty( $u['styled'] ) && ! isset( $u['number'] ) && self::repeats_title( $u['text'], $title ) ) {
				$u['k'] = 'para'; // it names the document once more above its numbered sections, and is not one of them
				$this->note( 'heading_possible' );
				continue;
			}
			if ( empty( $u['visual'] ) ) {
				if ( $n || ! empty( $u['styled'] ) ) { // the author's own level is the fixed point that visual headings are placed under
					$order = array();
					for ( $k = 1; $k <= $u['level']; $k++ ) {
						$order[] = 'level' . $k;
					}
					if ( $n ) {
						$order[ max( 0, $u['level'] - $n['depth'] ) ] = $n['kind'];
					}
					if ( $n && 'part' === $n['kind'] ) {
						$annex = array( strtok( self::plain( $u['text'] ), ' ' ), $u['level'] );
					} elseif ( $annex && $u['level'] <= $annex[1] ) {
						$annex = null;
					}
				}
				$last = $n || ! empty( $u['styled'] ) ? $u['level'] : $last;
				continue;
			}
			if ( $n && in_array( $n['kind'], array( 'letter', 'roman' ), true ) && $seen[ $n['kind'] ] < 2 ) {
				$u['k'] = 'para'; // one lone "A. Name" is more likely an initial than a section
				unset( $u['visual'] );
				continue;
			}
			if ( ! empty( $u['box'] ) ) {
				unset( $u['box'] );
				$order      = array( 'box' );
				$place      = array();
				$u['level'] = 1;
				$last       = 1;
			} elseif ( ! $n ) {
				$u['level'] = min( 5, $last + 1 );
			} elseif ( 'part' === $n['kind'] ) { // "Part A" inside "Annex I" is one level below it
				$at         = $annex && strtok( self::plain( $u['text'] ), ' ' ) !== $annex[0] ? $annex[1] : 0;
				$order      = array_slice( array( 'level1', 'level2', 'level3', 'level4' ), 0, $at );
				$order[]    = 'part';
				$u['level'] = min( 5, $at + 1 );
				$last       = $u['level'];
			} else {
				$at = array_search( $n['kind'], $order, true );
				if ( false === $at && in_array( $n['kind'], array( 'section', 'article' ), true ) && isset( $place[ $n['kind'] ] ) && $place[ $n['kind'] ] < count( $order ) ) {
					$at           = $place[ $n['kind'] ]; // "Unit 4" stands where "Unit 1" stood, however deep unit 3 went
					$order[ $at ] = $n['kind'];
				}
				if ( false === $at ) {
					$at      = count( $order );
					$order[] = $n['kind'];
				}
				$place[ $n['kind'] ] = $place[ $n['kind'] ] ?? $at;
				$order      = array_slice( $order, 0, $at + 1 );
				$u['level'] = min( 5, $at + $n['depth'] );
				$last       = $u['level'];
			}
			$this->note( 'heading_visual' );
		}
		return $units;
	}
}
