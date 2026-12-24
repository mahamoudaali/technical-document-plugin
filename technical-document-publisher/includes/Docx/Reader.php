<?php
namespace TechDocPublisher\Docx;

use TechDocPublisher\ConverterClient;
use TechDocPublisher\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Convert WordprocessingML into the document schema shared with the PDF converter.
 * Record unsupported content for editorial review and check extraction coverage.
 */
final class Reader {
	/** "Table 1:", "Πίνακας Α.2 –" */
	const CAPTION = '/^\s*(figure|fig\.?|table|chart|diagram|εικόνα|σχήμα|πίνακας|διάγραμμα|γράφημα)\s*(?:\d+[A-Za-z]?|\p{Lu})(?:\.\d+)*\s*[.:)\-–—]/iu';
	const W   = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	const R   = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	const WP  = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';
	const A   = 'http://schemas.openxmlformats.org/drawingml/2006/main';
	const MC  = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
	const M   = 'http://schemas.openxmlformats.org/officeDocument/2006/math';
	const V   = 'urn:schemas-microsoft-com:vml';
	const CONVERTER = '1.2.0';
	const MAX_IMAGES = 500;
	const MAX_IMAGE_BYTES = 26214400;
	const MAX_PIXELS = 120000000;
	const MIN_COVERAGE = 0.995;

	/** @var Package */
	private $pkg;
	/** @var Styles */
	private $styles;
	/** @var Numbering */
	private $num;
	private $rels = array();
	private $doc_part = 'word/document.xml';
	private $out = '';
	private $flags = array();
	private $removed = array();
	private $units = array();
	private $fn_dom = array();   // 'fn12' => DOMElement
	private $fn_order = array(); // ids in order of first reference
	private $images = 0;
	private $synthetic = 0;      // characters we ADD (list labels, footnote markers): excluded from the completeness check
	private $field = array();
	private $tracked = false;
	private $in_toc = false;

	/* ------------------------------------------------------------------ public API ------------------------------------------------------------------ */

	/** Cheap safety check used at upload time: is this a readable, safe, non-macro .docx? @return true|\WP_Error */
	public static function inspect( $file ) {
		$pkg = Package::open( $file );
		if ( is_wp_error( $pkg ) ) {
			return $pkg;
		}
		return self::check_package( $pkg );
	}

	private static function check_package( Package $pkg ) {
		if ( ! $pkg->has( '[Content_Types].xml' ) ) {
			return Package::error( 'NOT_DOCX', __( 'The file is not a Word (.docx) document.', 'technical-document-publisher' ) );
		}
		foreach ( $pkg->names() as $n ) {
			if ( preg_match( '#(^|/)vbaProject\.bin$#i', $n ) || preg_match( '#^word/(activeX|embeddings)/#i', $n ) && preg_match( '#\.(exe|dll|bat|cmd|js|vbs|scr|com)$#i', $n ) ) {
				return Package::error( 'MACROS', __( 'The document contains macros or embedded programs. Save a clean copy as a macro-free .docx and try again.', 'technical-document-publisher' ) );
			}
		}
		$ct = $pkg->xml( '[Content_Types].xml' );
		if ( is_wp_error( $ct ) ) {
			return $ct;
		}
		$main = '';
		foreach ( $ct->getElementsByTagName( 'Override' ) as $o ) {
			if ( '/word/document.xml' === $o->getAttribute( 'PartName' ) ) {
				$main = $o->getAttribute( 'ContentType' );
			}
		}
		if ( false !== strpos( $main, 'macroEnabled' ) ) {
			return Package::error( 'MACROS', __( 'This is a macro-enabled document (.docm). Save it as a normal .docx and try again.', 'technical-document-publisher' ) );
		}
		if ( Package::MAIN_TYPE !== $main || ! $pkg->has( 'word/document.xml' ) ) {
			return Package::error( 'NOT_DOCX', __( 'The file is not a Word (.docx) text document.', 'technical-document-publisher' ) );
		}
		// Look INSIDE the XML at upload time too, so an attack file or an unsupported format is refused before it is stored or queued.
		foreach ( $pkg->names() as $n ) {
			if ( ! preg_match( '#^(word/[^/]+|docProps/[^/]+|word/_rels/[^/]+)\.(xml|rels)$#', $n ) ) {
				continue;
			}
			$data = $pkg->read( $n, Package::MAX_XML_PART );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$ok = Package::reject_dtd( $data );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			if ( 'word/document.xml' === $n ) {
				$root = self::root_of( $data );
				if ( null === $root ) {
					return Package::error( 'NOT_DOCX', __( 'The Word document contains damaged XML.', 'technical-document-publisher' ) );
				}
				if ( self::W !== $root[0] || 'document' !== $root[1] ) {
					return Package::error( 'UNSUPPORTED_FORMAT', __( 'This Word file uses the "Strict Open XML" format, which is not supported. In Word choose Save As ▸ Word Document (.docx).', 'technical-document-publisher' ) );
				}
			}
		}
		return true;
	}

	/** Namespace and local name of the first element of an XML string, read without building a tree. @return array|null */
	private static function root_of( $data ) {
		$prev = libxml_use_internal_errors( true );
		$rd   = new \XMLReader();
		$out  = null;
		if ( $rd->XML( ltrim( $data, "\xEF\xBB\xBF" ), null, LIBXML_NONET ) ) {
			while ( @$rd->read() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				if ( \XMLReader::ELEMENT === $rd->nodeType ) {
					$out = array( $rd->namespaceURI, $rd->localName );
					break;
				}
			}
			$rd->close();
		}
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $out;
	}

	/** Convert $file into a job directory (ir.json + images/). @return array|\WP_Error array( 'dir' => path ) */
	public static function convert( $file, $lang, $job_id ) {
		if ( ! PrivateStorage::ready() ) {
			return Package::error( 'PRIVATE_STORAGE_UNSAFE', PrivateStorage::error()->get_error_message() );
		}
		$out = ConverterClient::work_dir( 'job-' . (int) $job_id . '-' . substr( bin2hex( random_bytes( 4 ) ), 0, 8 ) );
		if ( '' === $out || ! wp_mkdir_p( $out . '/images' ) ) {
			return Package::error( 'PRIVATE_STORAGE_UNSAFE', __( 'No private working directory is available.', 'technical-document-publisher' ) );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$r = ( new self() )->build( $file, $out, $lang );
		if ( is_wp_error( $r ) ) {
			ConverterClient::rrmdir( $out );
			return $r;
		}
		return array( 'dir' => $out );
	}

	/* ------------------------------------------------------------------ build ------------------------------------------------------------------ */

	private function flag( $code, $severity, $message, array $extra = array() ) {
		foreach ( $this->flags as &$f ) { // one flag per code+block; repeated occurrences only raise the counter
			if ( $f['code'] === $code && ( $f['block'] ?? '' ) === ( $extra['block'] ?? '' ) && ! isset( $extra['block'] ) ) {
				$f['count'] = ( $f['count'] ?? 1 ) + 1;
				return;
			}
		}
		unset( $f );
		$this->flags[] = array_merge( array( 'code' => $code, 'severity' => $severity, 'message' => $message ), $extra );
	}

	private function build( $file, $out, $lang ) {
		$this->out = $out;
		$pkg = Package::open( $file );
		if ( is_wp_error( $pkg ) ) {
			return $pkg;
		}
		$this->pkg = $pkg;
		$chk = self::check_package( $pkg );
		if ( is_wp_error( $chk ) ) {
			return $chk;
		}
		$doc = $pkg->xml( $this->doc_part );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		if ( self::W !== $doc->documentElement->namespaceURI || 'document' !== $doc->documentElement->localName ) {
			return Package::error( 'UNSUPPORTED_FORMAT', __( 'This Word file uses the "Strict Open XML" format, which is not supported. In Word choose Save As ▸ Word Document (.docx).', 'technical-document-publisher' ) );
		}
		$this->rels = $pkg->rels( $this->doc_part );
		$parts      = array();
		foreach ( $this->rels as $rel ) {
			if ( ! $rel['external'] ) {
				$parts[ $rel['type'] ][] = $rel['target'];
			}
		}
		$xml = function ( $type ) use ( $parts, $pkg ) {
			$p = $parts[ $type ][0] ?? '';
			if ( '' === $p ) {
				return null;
			}
			$d = $pkg->xml( $p, true );
			return is_wp_error( $d ) ? $d : $d;
		};
		$sd = $xml( 'styles' );
		$nd = $xml( 'numbering' );
		foreach ( array( $sd, $nd ) as $d ) {
			if ( is_wp_error( $d ) ) {
				return $d;
			}
		}
		$this->styles = new Styles( $sd );
		$this->num    = new Numbering( $nd );

		foreach ( array( 'footnotes' => 'fn', 'endnotes' => 'en' ) as $type => $pre ) {
			$d = $xml( $type );
			if ( is_wp_error( $d ) ) {
				return $d;
			}
			if ( $d ) {
				foreach ( $d->documentElement->childNodes as $n ) {
					if ( $n instanceof \DOMElement && self::W === $n->namespaceURI && ( 'footnote' === $n->localName || 'endnote' === $n->localName ) && '' === $n->getAttributeNS( self::W, 'type' ) ) {
						$this->fn_dom[ $pre . $n->getAttributeNS( self::W, 'id' ) ] = $n;
					}
				}
			}
		}

		$body = null;
		foreach ( $doc->documentElement->childNodes as $c ) {
			if ( $c instanceof \DOMElement && self::W === $c->namespaceURI && 'body' === $c->localName ) {
				$body = $c;
			}
		}
		if ( ! $body ) {
			return Package::error( 'NOT_DOCX', __( 'The Word document has no body.', 'technical-document-publisher' ) );
		}
		$this->walk_block_container( $body );

		$xp = new \DOMXPath( $doc );
		$xp->registerNamespace( 'w', self::W );
		$xp->registerNamespace( 'mc', self::MC );
		$xp->registerNamespace( 'm', self::M );
		if ( $this->tracked || $xp->query( '//w:ins | //w:del | //w:moveFrom | //w:moveTo' )->length ) {
			$this->flag( 'tracked_changes', 'warning', __( 'The document contains tracked changes. Inserted text was imported and deleted text was left out. Accept or reject the changes in Word and re-import if you are unsure.', 'technical-document-publisher' ) );
		}
		if ( $xp->query( '//w:vanish' )->length ) {
			$this->flag( 'hidden_text_included', 'warning', __( 'The document contains hidden text. It was imported like normal text; check whether it should be visible.', 'technical-document-publisher' ) );
		}

		$this->collect_headers_footers( $parts );
		$cm = $xml( 'comments' );
		if ( $cm && ! is_wp_error( $cm ) && $cm->documentElement->childNodes->length ) {
			$this->flag( 'comments_ignored', 'info', __( 'The document contains comments. Comments are not part of the published text and were not imported.', 'technical-document-publisher' ) );
		}

		$core  = $this->core_props();
		$ir    = $this->assemble( $file, $lang, $core, $xp, $doc );
		if ( is_wp_error( $ir ) ) {
			return $ir;
		}
		$json = wp_json_encode( $ir, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json || false === file_put_contents( $out . '/ir.json', $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return Package::error( 'INTERNAL_ERROR', __( 'The conversion result could not be written.', 'technical-document-publisher' ) );
		}
		return true;
	}

	/* ------------------------------------------------------------------ body walk ------------------------------------------------------------------ */

	private static function w( \DOMNode $n, $local ) {
		return $n instanceof \DOMElement && self::W === $n->namespaceURI && $local === $n->localName;
	}

	private static function child( \DOMNode $n, $ns, $local ) {
		foreach ( $n->childNodes as $c ) {
			if ( $c instanceof \DOMElement && $ns === $c->namespaceURI && $local === $c->localName ) {
				return $c;
			}
		}
		return null;
	}

	private static function val( ?\DOMElement $e ) {
		return $e ? $e->getAttributeNS( self::W, 'val' ) : '';
	}

	/** Paragraphs, tables and wrappers (content controls, custom XML) in document order. */
	private function walk_block_container( \DOMElement $c ) {
		foreach ( $c->childNodes as $n ) {
			if ( ! $n instanceof \DOMElement ) {
				continue;
			}
			if ( self::W === $n->namespaceURI ) {
				switch ( $n->localName ) {
					case 'p':
						$this->body_paragraph( $n );
						break;
					case 'tbl':
						$this->body_table( $n );
						break;
					case 'sdt':
						$was = $this->in_toc;
						$pr  = self::child( $n, self::W, 'sdtPr' );
						if ( $pr && ( new \DOMXPath( $n->ownerDocument ) ) && false !== stripos( $this->sdt_gallery( $pr ), 'table of contents' ) ) {
							$this->in_toc = true;
						}
						$sc = self::child( $n, self::W, 'sdtContent' );
						if ( $sc ) {
							$this->walk_block_container( $sc );
						}
						$this->in_toc = $was;
						break;
					case 'customXml':
					case 'ins':
					case 'moveTo':
						$this->walk_block_container( $n );
						break;
					case 'del':
					case 'moveFrom':
						$this->tracked = true;
						break;
				}
			} elseif ( self::MC === $n->namespaceURI && 'AlternateContent' === $n->localName ) {
				$ch = self::child( $n, self::MC, 'Choice' );
				if ( $ch ) {
					$this->walk_block_container( $ch );
				}
			}
		}
	}

	private function sdt_gallery( \DOMElement $pr ) {
		foreach ( $pr->getElementsByTagNameNS( 'http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'docPartGallery' ) as $g ) {
			return $g->getAttributeNS( self::W, 'val' );
		}
		return '';
	}

	/** Classify a paragraph: array( kind, level, numpr ) */
	private function classify( $pstyle, ?\DOMElement $ppr ) {
		$names = $this->styles->names( $pstyle );
		foreach ( $names as $nm ) {
			if ( preg_match( '/^toc [1-9]$/', $nm ) || 'toc heading' === $nm || 'table of contents' === $nm ) {
				return array( 'toc', 0, null );
			}
		}
		if ( $this->in_toc ) {
			return array( 'toc', 0, null );
		}
		$direct_num = null;
		$outline    = null;
		if ( $ppr ) {
			$np = self::child( $ppr, self::W, 'numPr' );
			$direct_num = $np ? Styles::numpr( $np ) : null;
			$ol = self::child( $ppr, self::W, 'outlineLvl' );
			$outline = $ol ? (int) self::val( $ol ) : null;
		}
		$numpr = $direct_num ?: $this->styles->style_numpr( $pstyle );
		if ( $numpr && ( null === $numpr[0] || 0 === $numpr[0] ) && $direct_num ) {
			$numpr = null; // numId 0 = "no numbering" explicitly
		}
		if ( $numpr && ( ! $numpr[0] || ! $this->num->known( $numpr[0] ) ) ) {
			$numpr = null;
		}
		foreach ( $names as $nm ) {
			if ( 'title' === $nm ) {
				return array( 'title', 0, null );
			}
			if ( 'subtitle' === $nm ) {
				return array( 'subtitle', 0, null );
			}
			if ( 'caption' === $nm ) {
				return array( 'caption', 0, null );
			}
			if ( preg_match( '/^heading ([1-9])$/', $nm, $m ) ) {
				return array( 'heading', (int) $m[1], $numpr );
			}
		}
		if ( null === $outline ) {
			$outline = $this->styles->style_outline( $pstyle );
		}
		if ( null !== $outline && $outline >= 0 && $outline <= 8 ) {
			return array( 'heading', $outline + 1, $numpr );
		}
		if ( $numpr ) {
			return array( 'list', 0, $numpr );
		}
		return array( 'para', 0, null );
	}

	private function body_paragraph( \DOMElement $p ) {
		$ppr    = self::child( $p, self::W, 'pPr' );
		$ps     = $ppr ? self::val( self::child( $ppr, self::W, 'pStyle' ) ) : '';
		list( $kind, $level, $numpr ) = $this->classify( $ps, $ppr );
		$label = null;
		$info  = null;
		if ( $numpr ) { // counters advance even for empty numbered paragraphs, exactly as Word does
			$info = $this->num->take( $numpr[0], (int) $numpr[1] );
			if ( $info && ! $info['bullet'] && '' !== $info['label'] && 'heading' === $kind ) {
				$label = $info['label'];
			}
		}
		$segs = $this->paragraph( $p, $ps );
		foreach ( $segs as $s ) {
			if ( isset( $s['image'] ) ) {
				$this->units[] = array( 'k' => 'image' ) + $s['image'];
			} elseif ( isset( $s['textbox'] ) ) {
				foreach ( $s['textbox'] as $tp ) {
					$this->body_paragraph( $tp );
				}
			} elseif ( isset( $s['runs'] ) ) {
				$runs = $this->trim_runs( $s['runs'] );
				if ( ! $runs ) {
					continue;
				}
				if ( 'toc' === $kind ) {
					$this->units[] = array( 'k' => 'toc', 'text' => $this->text_of( $runs ) );
					continue;
				}
				$u = array( 'k' => $kind, 'runs' => $runs, 'text' => $this->text_of( $runs ), 'italic' => $this->italic_ratio( $runs ) );
				$u['colour'] = $this->colour( $p );
				if ( 'heading' === $kind ) {
					$u['level']  = $level;
					$u['styled'] = preg_grep( '/^heading [1-9]$/', $this->styles->names( $ps ) ) || null !== $this->styles->style_outline( $ps ); // declared by a style, not set on this one paragraph
					if ( null !== $label ) {
						$u['number'] = $label;
						array_unshift( $u['runs'], $this->run_obj( $label . ' ', false, false, false, null ) );
						$this->synthetic += $this->visible_len( $label );
						$u['text'] = $label . ' ' . $u['text'];
					}
				} elseif ( 'list' === $kind && $info ) {
					$u['k']       = 'li';
					$u['ilvl']    = (int) $numpr[1];
					$u['numId']   = (int) $numpr[0];
					$u['ordered'] = ! $info['bullet'];
					$u['ltype']   = Numbering::list_type( $info['fmt'] );
					$u['start']   = (int) $info['counter'];
				}
				$this->units[] = $u;
			}
		}
	}

	/** The one text colour that the author gave to a whole paragraph, or '' for black, automatic or mixed colours. */
	private function colour( \DOMElement $p ) {
		$seen = array();
		foreach ( $p->getElementsByTagNameNS( self::W, 'r' ) as $r ) {
			if ( '' === trim( $r->textContent ) ) {
				continue;
			}
			$rpr = self::child( $r, self::W, 'rPr' );
			$c   = $rpr ? self::child( $rpr, self::W, 'color' ) : null;
			$seen[ $c ? strtoupper( (string) self::val( $c ) ) : '' ] = true;
		}
		$one = 1 === count( $seen ) ? (string) key( $seen ) : '';
		return in_array( $one, array( 'AUTO', '000000' ), true ) ? '' : $one;
	}

	/* ------------------------------------------------------------------ inline content ------------------------------------------------------------------ */

	private function run_obj( $text, $b, $i, $sup, $href, $sub = false ) {
		$r = array( 'text' => $text, 'bold' => (bool) $b, 'italic' => (bool) $i, 'sup' => (bool) $sup, 'href' => $href );
		if ( $sub ) {
			$r['sub'] = true;
		}
		return $r;
	}

	private function push( array &$runs, $text, $b, $i, $vert, $href ) {
		if ( '' === $text ) {
			return;
		}
		$sup = 'superscript' === $vert;
		$sub = 'subscript' === $vert;
		$n   = count( $runs );
		if ( $n ) {
			$l = $runs[ $n - 1 ];
			if ( empty( $l['fnref'] ) && empty( $l['br'] ) && $l['bold'] === (bool) $b && $l['italic'] === (bool) $i && $l['sup'] === $sup && ! empty( $l['sub'] ) === $sub && $l['href'] === $href ) {
				$runs[ $n - 1 ]['text'] .= $text;
				return;
			}
		}
		$runs[] = $this->run_obj( $text, $b, $i, $sup, $href, $sub );
	}

	/** @return array list of segments: array( 'runs' => [...] ) | array( 'image' => [...] ) | array( 'textbox' => [DOMElement paragraphs] ) */
	private function paragraph( \DOMElement $p, $pstyle ) {
		$st = array( 'segs' => array(), 'runs' => array(), 'href' => null );
		$this->field = array();
		$this->inline( $p, $st, $pstyle, null );
		if ( $st['runs'] ) {
			$st['segs'][] = array( 'runs' => $st['runs'] );
		}
		return $st['segs'];
	}

	private function flush_runs( array &$st ) {
		if ( $st['runs'] ) {
			$st['segs'][] = array( 'runs' => $st['runs'] );
			$st['runs']   = array();
		}
	}

	private function inline( \DOMElement $par, array &$st, $ps, $href ) {
		foreach ( $par->childNodes as $n ) {
			if ( ! $n instanceof \DOMElement ) {
				continue;
			}
			$ns = $n->namespaceURI;
			if ( self::W === $ns ) {
				switch ( $n->localName ) {
					case 'r':
						$this->run( $n, $st, $ps, $href );
						break;
					case 'hyperlink':
						$h    = $href;
						$rid  = $n->getAttributeNS( self::R, 'id' );
						if ( '' !== $rid && isset( $this->rels[ $rid ] ) && $this->rels[ $rid ]['external'] ) {
							$h = $this->rels[ $rid ]['target'];
						}
						$this->inline( $n, $st, $ps, $h );
						break;
					case 'fldSimple':
						$h = $href;
						if ( preg_match( '/^\s*HYPERLINK\s+"([^"]+)"/i', $n->getAttributeNS( self::W, 'instr' ), $m ) ) {
							$h = $m[1];
						}
						$this->inline( $n, $st, $ps, $h );
						break;
					case 'ins':
					case 'moveTo':
					case 'smartTag':
					case 'customXml':
					case 'bdo':
					case 'dir':
						if ( 'ins' === $n->localName || 'moveTo' === $n->localName ) {
							$this->tracked = true;
						}
						$this->inline( $n, $st, $ps, $href );
						break;
					case 'sdt':
						$sc = self::child( $n, self::W, 'sdtContent' );
						if ( $sc ) {
							$this->inline( $sc, $st, $ps, $href );
						}
						break;
					case 'del':
					case 'moveFrom':
						$this->tracked = true;
						break;
				}
			} elseif ( self::M === $ns && ( 'oMath' === $n->localName || 'oMathPara' === $n->localName ) ) {
				$t = '';
				foreach ( $n->getElementsByTagNameNS( self::M, 't' ) as $mt ) {
					$t .= $mt->nodeValue;
				}
				$this->flag( 'equation_text_only', 'warning', __( 'The document contains equations. Only their plain text was imported; check them against the original.', 'technical-document-publisher' ) );
				$this->push( $st['runs'], $t, false, false, 'baseline', $href );
			} elseif ( self::MC === $ns && 'AlternateContent' === $n->localName ) {
				$ch = self::child( $n, self::MC, 'Choice' );
				if ( $ch ) {
					$this->inline( $ch, $st, $ps, $href );
				}
			}
		}
	}

	private function run( \DOMElement $r, array &$st, $ps, $href ) {
		$rpr    = self::child( $r, self::W, 'rPr' );
		$direct = $rpr ? Styles::rpr( $rpr ) : array();
		list( $b, $i, $vert ) = $this->styles->run_props( $ps, $direct['rstyle'] ?? '', $direct );
		$h = $href;
		if ( $this->field && end( $this->field )['href'] ) {
			$h = end( $this->field )['href'];
		}
		$in_instr = $this->field && 'instr' === end( $this->field )['phase'];
		$buf      = '';
		$emit     = function () use ( &$buf, &$st, $b, $i, $vert, &$h ) {
			$this->push( $st['runs'], $buf, $b, $i, $vert, $h );
			$buf = '';
		};
		foreach ( $r->childNodes as $c ) {
			if ( ! $c instanceof \DOMElement ) {
				continue;
			}
			if ( self::MC === $c->namespaceURI && 'AlternateContent' === $c->localName ) {
				$ch = self::child( $c, self::MC, 'Choice' );
				if ( $ch ) {
					foreach ( $ch->childNodes as $cc ) {
						if ( $cc instanceof \DOMElement && self::W === $cc->namespaceURI && in_array( $cc->localName, array( 'drawing', 'pict' ), true ) ) {
							$emit();
							$this->flush_runs( $st );
							$this->object( $cc, $st );
						}
					}
				}
				continue;
			}
			if ( self::W !== $c->namespaceURI ) {
				continue;
			}
			switch ( $c->localName ) {
				case 't':
					if ( ! $in_instr ) {
						$buf .= $c->nodeValue;
					}
					break;
				case 'tab':
					$buf .= ' ';
					break;
				case 'noBreakHyphen':
					$buf .= '-';
					break;
				case 'br':
				case 'cr':
					$type = $c->getAttributeNS( self::W, 'type' );
					if ( 'page' !== $type && 'column' !== $type ) {
						$emit();
						$st['runs'][] = array( 'text' => ' ', 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null, 'br' => true );
					}
					break;
				case 'sym':
					$this->flag( 'symbol_character_skipped', 'info', __( 'The document uses special symbol characters that could not be converted to text and were left out.', 'technical-document-publisher' ) );
					break;
				case 'footnoteReference':
				case 'endnoteReference':
					$emit();
					$id  = ( 'footnoteReference' === $c->localName ? 'fn' : 'en' ) . $c->getAttributeNS( self::W, 'id' );
					if ( isset( $this->fn_dom[ $id ] ) ) {
						if ( ! in_array( $id, $this->fn_order, true ) ) {
							$this->fn_order[] = $id;
						}
						$mark = (string) ( array_search( $id, $this->fn_order, true ) + 1 );
						$st['runs'][] = array( 'text' => $mark, 'bold' => false, 'italic' => false, 'sup' => true, 'href' => null, 'fnref' => $id );
						// the marker is excluded from the output count in assemble(), so it is NOT added to $this->synthetic
					}
					break;
				case 'drawing':
				case 'pict':
				case 'object':
					$emit();
					$this->flush_runs( $st );
					$this->object( $c, $st );
					break;
				case 'fldChar':
					$emit();
					$t = $c->getAttributeNS( self::W, 'fldCharType' );
					if ( 'begin' === $t ) {
						$this->field[] = array( 'instr' => '', 'phase' => 'instr', 'href' => null );
					} elseif ( 'separate' === $t && $this->field ) {
						$k = count( $this->field ) - 1;
						$this->field[ $k ]['phase'] = 'result';
						if ( preg_match( '/^\s*HYPERLINK\s+(?:\\\\[a-z]\s+)*"([^"]+)"/i', $this->field[ $k ]['instr'], $m ) && ! preg_match( '/\\\\l\s/i', $this->field[ $k ]['instr'] ) ) {
							$this->field[ $k ]['href'] = $m[1];
						}
						$h = $this->field[ $k ]['href'] ?: $h;
						$in_instr = false;
					} elseif ( 'end' === $t && $this->field ) {
						array_pop( $this->field );
						$h = $href;
						$in_instr = $this->field && 'instr' === end( $this->field )['phase'];
					}
					break;
				case 'instrText':
					if ( $this->field ) {
						$k = count( $this->field ) - 1;
						$this->field[ $k ]['instr'] .= $c->nodeValue;
					}
					break;
				case 'ruby':
					foreach ( $c->childNodes as $rc ) {
						if ( $rc instanceof \DOMElement && self::W === $rc->namespaceURI && 'rubyBase' === $rc->localName ) {
							$this->inline( $rc, $st, $ps, $h );
						}
					}
					$rt = self::child( $c, self::W, 'rt' );
					if ( $rt ) {
						$t = '';
						foreach ( $rt->getElementsByTagNameNS( self::W, 't' ) as $x ) {
							$t .= $x->nodeValue;
						}
						$buf .= '(' . $t . ')';
						$this->synthetic += 2;
					}
					break;
			}
		}
		$emit();
	}

	/** Drawings and legacy VML objects: pictures become image blocks, text boxes become paragraphs, the rest is flagged. */
	private function object( \DOMElement $o, array &$st ) {
		$xp = new \DOMXPath( $o->ownerDocument );
		$xp->registerNamespace( 'w', self::W );
		$xp->registerNamespace( 'a', self::A );
		$xp->registerNamespace( 'wp', self::WP );
		$xp->registerNamespace( 'v', self::V );
		$xp->registerNamespace( 'r', self::R );
		$xp->registerNamespace( 'mc', self::MC );
		$found = false;
		$rid   = '';
		$blip  = $xp->query( './/a:blip[@r:embed]', $o )->item( 0 );
		if ( $blip ) {
			$rid = $blip->getAttributeNS( self::R, 'embed' );
		} else {
			$vi = $xp->query( './/v:imagedata[@r:id]', $o )->item( 0 );
			$rid = $vi ? $vi->getAttributeNS( self::R, 'id' ) : '';
		}
		if ( '' !== $rid ) {
			$alt = '';
			$dp  = $xp->query( './/wp:docPr', $o )->item( 0 );
			if ( $dp ) {
				$alt = trim( $dp->getAttribute( 'descr' ) ) ?: trim( $dp->getAttribute( 'title' ) );
			}
			$img = $this->image( $rid, $alt );
			if ( is_wp_error( $img ) ) {
				$this->fatal = $img;
			} elseif ( $img ) {
				$st['segs'][] = array( 'image' => $img );
			}
			$found = true;
		}
		$tb = array();
		foreach ( $xp->query( './/w:txbxContent', $o ) as $t ) {
			foreach ( $t->childNodes as $pp ) {
				if ( $pp instanceof \DOMElement && self::W === $pp->namespaceURI && 'p' === $pp->localName ) {
					$tb[] = $pp;
				}
			}
			$found = true;
		}
		if ( $tb ) {
			$this->flag( 'text_box', 'info', __( 'The document contains text boxes. Their text was imported as ordinary paragraphs at the position of the box; check the reading order.', 'technical-document-publisher' ) );
			$st['segs'][] = array( 'textbox' => $tb );
		}
		if ( ! $found ) {
			$kind = 'drawing';
			$gd   = $xp->query( './/a:graphicData/@uri', $o )->item( 0 );
			if ( $gd ) {
				$kind = basename( rtrim( $gd->nodeValue, '/' ) );
			}
			if ( preg_match( '/chart|diagram|ole|smart/i', $kind ) || 'object' === $o->localName ) {
				$this->flag( 'unsupported_object', 'warning', sprintf( /* translators: %s object kind */ __( 'The document contains an object that cannot be converted (%s: chart, diagram, embedded object). It is NOT in the draft; insert it manually from the original.', 'technical-document-publisher' ), $kind ) );
				$this->removed[] = array( 'kind' => 'unsupported_object', 'text' => $kind, 'pages' => array(), 'reason' => 'Chart, diagram or embedded object that has no text equivalent.' );
			} else {
				$this->flag( 'decorative_shape_skipped', 'info', __( 'Shapes or lines without text or picture were skipped.', 'technical-document-publisher' ) );
			}
		}
	}

	/** @var \WP_Error|null  a fatal problem found while reading (too many images ...) */
	private $fatal = null;

	private function image( $rid, $alt ) {
		$rel = $this->rels[ $rid ] ?? null;
		if ( ! $rel ) {
			$this->flag( 'image_unreadable', 'warning', __( 'A picture is referenced but missing from the document and was not imported.', 'technical-document-publisher' ) );
			return null;
		}
		if ( $rel['external'] ) {
			$this->flag( 'image_external', 'warning', __( 'A picture is linked from the web rather than embedded and was not imported.', 'technical-document-publisher' ) );
			return null;
		}
		if ( $this->images >= self::MAX_IMAGES ) {
			return Package::error( 'TOO_MANY_IMAGES', __( 'The document contains too many pictures to import safely.', 'technical-document-publisher' ) );
		}
		$data = $this->pkg->has( $rel['target'] ) ? $this->pkg->read( $rel['target'], self::MAX_IMAGE_BYTES ) : Package::error( 'NOT_DOCX', 'missing' );
		if ( is_wp_error( $data ) ) {
			$this->flag( 'image_unreadable', 'warning', __( 'A picture could not be read (missing or too large) and was not imported.', 'technical-document-publisher' ) );
			return null;
		}
		$info = @getimagesizefromstring( $data ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$ext  = $info ? array( IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp' )[ $info[2] ] ?? '' : '';
		if ( ! $info || '' === $ext || $info[0] * $info[1] > self::MAX_PIXELS || $info[0] < 1 || $info[1] < 1 ) {
			$this->flag( 'image_unsupported_format', 'warning', __( 'A picture is in a format that cannot be shown on the web (for example EMF, WMF, TIFF or SVG) and was not imported. Export it as PNG or JPEG in Word and add it manually.', 'technical-document-publisher' ) );
			$this->removed[] = array( 'kind' => 'image_unsupported', 'text' => basename( $rel['target'] ), 'pages' => array(), 'reason' => 'Unsupported picture format.' );
			return null;
		}
		++$this->images;
		$file = sprintf( 'img-%04d.%s', $this->images, $ext );
		if ( false === file_put_contents( $this->out . '/images/' . $file, $data ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return Package::error( 'INTERNAL_ERROR', __( 'A picture could not be saved.', 'technical-document-publisher' ) );
		}
		return array( 'file' => $file, 'width' => $info[0], 'height' => $info[1], 'alt' => '' !== $alt ? $alt : null, 'caption' => null );
	}

	/* ------------------------------------------------------------------ tables ------------------------------------------------------------------ */

	private function body_table( \DOMElement $t ) {
		$tb = $this->table( $t );
		$this->units[] = $tb['unit'];
		foreach ( $tb['images'] as $img ) {
			$this->units[] = array( 'k' => 'image' ) + $img;
		}
	}

	private function table( \DOMElement $t ) {
		$grid   = array(); // [row][] => cell
		$images = array();
		$hdr    = 0;
		$look   = self::child( $t, self::W, 'tblPr' );
		$look   = $look ? self::child( $look, self::W, 'tblLook' ) : null;
		foreach ( $t->childNodes as $tr ) {
			if ( ! self::w( $tr, 'tr' ) ) {
				continue;
			}
			$pr    = self::child( $tr, self::W, 'trPr' );
			$is_h  = $pr && self::child( $pr, self::W, 'tblHeader' );
			$row   = array();
			$gc    = 0;
			if ( $pr ) {
				$gb = self::child( $pr, self::W, 'gridBefore' );
				$gc = $gb ? (int) self::val( $gb ) : 0;
			}
			foreach ( $tr->childNodes as $tc ) {
				if ( ! self::w( $tc, 'tc' ) ) {
					if ( $tc instanceof \DOMElement && self::W === $tc->namespaceURI && 'sdt' === $tc->localName ) {
						$sc = self::child( $tc, self::W, 'sdtContent' );
						if ( $sc ) {
							foreach ( $sc->childNodes as $x ) {
								if ( self::w( $x, 'tc' ) ) {
									$tc = $x;
									break;
								}
							}
						}
					}
					if ( ! self::w( $tc, 'tc' ) ) {
						continue;
					}
				}
				$tcpr = self::child( $tc, self::W, 'tcPr' );
				$span = 1;
				$vm   = null;
				$hm   = null;
				if ( $tcpr ) {
					$gs   = self::child( $tcpr, self::W, 'gridSpan' );
					$span = $gs ? max( 1, (int) self::val( $gs ) ) : 1;
					$v    = self::child( $tcpr, self::W, 'vMerge' );
					$vm   = $v ? ( 'restart' === self::val( $v ) ? 'restart' : 'cont' ) : null;
					$h    = self::child( $tcpr, self::W, 'hMerge' );
					$hm   = $h ? ( 'restart' === self::val( $h ) ? 'restart' : 'cont' ) : null;
				}
				$cell = $this->cell( $tc, $images );
				if ( 'cont' === $hm && $row ) {
					$row[ count( $row ) - 1 ]['span'] += $span;
					$gc += $span;
					continue;
				}
				$row[] = array( 'gc' => $gc, 'span' => $span, 'vm' => $vm, 'runs' => $cell );
				$gc   += $span;
			}
			$grid[] = array( 'cells' => $row, 'hdr' => (bool) $is_h );
		}
		// vertical merges: a "restart" cell spans the following rows whose cell at the same grid column is a "continue" cell
		$rows = array();
		foreach ( $grid as $ri => $row ) {
			$out = array();
			foreach ( $row['cells'] as $c ) {
				if ( 'cont' === $c['vm'] ) {
					if ( $c['runs'] ) {
						$out[] = array( 'runs' => $c['runs'], 'header' => false, 'colspan' => $c['span'], 'rowspan' => 1 ); // text in a "continued" cell: keep it, never lose it
						$this->flag( 'table_merged_text_kept', 'info', __( 'A merged table cell contained extra text; it was kept as a separate cell.', 'technical-document-publisher' ) );
					}
					continue;
				}
				$rs = 1;
				if ( 'restart' === $c['vm'] ) {
					for ( $k = $ri + 1; $k < count( $grid ); $k++ ) {
						$hit = false;
						foreach ( $grid[ $k ]['cells'] as $cc ) {
							if ( $cc['gc'] === $c['gc'] && 'cont' === $cc['vm'] ) {
								$hit = true;
							}
						}
						if ( ! $hit ) {
							break;
						}
						$rs++;
					}
				}
				$out[] = array( 'runs' => $c['runs'], 'header' => false, 'colspan' => $c['span'], 'rowspan' => $rs );
			}
			$rows[] = $out;
		}
		foreach ( $grid as $row ) {
			if ( ! $row['hdr'] ) {
				break;
			}
			$hdr++;
		}
		$assumed = false;
		if ( 0 === $hdr && $rows && ( ! $look || '0' !== $look->getAttributeNS( self::W, 'firstRow' ) ) && $look && '1' === $look->getAttributeNS( self::W, 'firstRow' ) ) {
			$hdr     = 1;
			$assumed = true;
		}
		foreach ( $rows as $i => &$r ) {
			foreach ( $r as &$c ) {
				$c['header'] = $i < $hdr;
			}
		}
		unset( $r, $c );
		if ( $assumed ) {
			$this->flag( 'table_header_assumed', 'info', __( 'A table has no marked header row; its first row was treated as the header. Check it.', 'technical-document-publisher' ) );
		}
		foreach ( $rows as $r ) {
			foreach ( $r as $c ) {
				if ( $c['rowspan'] > 1 || $c['colspan'] > 1 ) {
					$this->flag( 'table_merged_cells', 'info', __( 'A table has merged cells; the merge was kept. Check the table on the page.', 'technical-document-publisher' ) );
					break 2;
				}
			}
		}
		return array( 'unit' => array( 'k' => 'table', 'rows' => $rows, 'header_rows' => $hdr ), 'images' => $images );
	}

	/** Runs of a cell. Paragraphs are separated by line breaks; list labels are written out so nothing is lost. */
	private function cell( \DOMElement $tc, array &$images ) {
		$runs = array();
		$sep  = function () use ( &$runs ) {
			if ( $runs ) {
				$runs[] = array( 'text' => ' ', 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null, 'br' => true );
			}
		};
		foreach ( $tc->childNodes as $n ) {
			if ( self::w( $n, 'p' ) ) {
				$ppr = self::child( $n, self::W, 'pPr' );
				$ps  = $ppr ? self::val( self::child( $ppr, self::W, 'pStyle' ) ) : '';
				list( $kind, , $numpr ) = $this->classify( $ps, $ppr );
				$prefix = '';
				if ( $numpr ) {
					$info = $this->num->take( $numpr[0], (int) $numpr[1] );
					if ( $info ) {
						$prefix = $info['bullet'] ? '• ' : ( '' !== $info['label'] ? $info['label'] . ' ' : '' );
						$this->synthetic += $this->visible_len( $prefix );
					}
				}
				$pr = array();
				foreach ( $this->paragraph( $n, $ps ) as $s ) {
					if ( isset( $s['runs'] ) ) {
						$pr = array_merge( $pr, $s['runs'] );
					} elseif ( isset( $s['image'] ) ) {
						$images[] = $s['image'];
						$this->flag( 'image_moved_from_table', 'warning', __( 'A picture inside a table cell was moved below the table (cells can only hold text). Check its position.', 'technical-document-publisher' ) );
					} elseif ( isset( $s['textbox'] ) ) {
						foreach ( $s['textbox'] as $tp ) {
							foreach ( $this->paragraph( $tp, '' ) as $ts ) {
								if ( isset( $ts['runs'] ) ) {
									$pr = array_merge( $pr, $ts['runs'] );
								}
							}
						}
					}
				}
				$pr = $this->trim_runs( $pr );
				if ( $pr ) {
					$sep();
					if ( '' !== $prefix ) {
						array_unshift( $pr, $this->run_obj( $prefix, false, false, false, null ) );
					}
					$runs = array_merge( $runs, $pr );
				}
			} elseif ( self::w( $n, 'tbl' ) ) {
				$nt = $this->table( $n );
				$this->flag( 'nested_table_flattened', 'warning', __( 'A table inside a table cell was flattened to text lines. Check it.', 'technical-document-publisher' ) );
				foreach ( $nt['unit']['rows'] as $row ) {
					$line = array();
					foreach ( $row as $ci => $c ) {
						if ( $ci ) {
							$line[] = $this->run_obj( ' | ', false, false, false, null );
							$this->synthetic += 1;
						}
						$line = array_merge( $line, $c['runs'] );
					}
					if ( $line ) {
						$sep();
						$runs = array_merge( $runs, $line );
					}
				}
				foreach ( $nt['images'] as $im ) {
					$images[] = $im;
				}
			} elseif ( self::w( $n, 'sdt' ) ) {
				$sc = self::child( $n, self::W, 'sdtContent' );
				if ( $sc ) {
					$tmp = $this->cell_wrap( $sc, $images );
					if ( $tmp ) {
						$sep();
						$runs = array_merge( $runs, $tmp );
					}
				}
			}
		}
		return $this->trim_runs( $runs );
	}

	private function cell_wrap( \DOMElement $sc, array &$images ) {
		$fake = $sc->ownerDocument->createElementNS( self::W, 'w:tc' );
		foreach ( $sc->childNodes as $c ) {
			$fake->appendChild( $c->cloneNode( true ) );
		}
		return $this->cell( $fake, $images );
	}

	/* ------------------------------------------------------------------ helpers ------------------------------------------------------------------ */

	private function trim_runs( array $runs ) {
		while ( $runs && ! empty( $runs[0]['br'] ) ) {
			array_shift( $runs );
		}
		while ( $runs && ! empty( $runs[ count( $runs ) - 1 ]['br'] ) ) {
			array_pop( $runs );
		}
		if ( ! $runs ) {
			return array();
		}
		if ( empty( $runs[0]['fnref'] ) && empty( $runs[0]['br'] ) ) {
			$runs[0]['text'] = ltrim( $runs[0]['text'], " \t\r\n" );
		}
		$k = count( $runs ) - 1;
		if ( empty( $runs[ $k ]['fnref'] ) && empty( $runs[ $k ]['br'] ) ) {
			$runs[ $k ]['text'] = rtrim( $runs[ $k ]['text'], " \t\r\n" );
		}
		$out = array();
		foreach ( $runs as $r ) {
			if ( '' !== $r['text'] ) {
				$out[] = $r;
			}
		}
		$has = false;
		foreach ( $out as $r ) {
			if ( empty( $r['br'] ) && '' !== trim( $r['text'] ) ) {
				$has = true;
			}
		}
		return $has ? $out : array();
	}

	private function text_of( array $runs ) {
		$t = '';
		foreach ( $runs as $r ) {
			$t .= ! empty( $r['br'] ) ? ' ' : $r['text'];
		}
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	private function italic_ratio( array $runs ) {
		$all = 0;
		$it  = 0;
		foreach ( $runs as $r ) {
			$l    = $this->visible_len( $r['text'] );
			$all += $l;
			$it  += $r['italic'] ? $l : 0;
		}
		return $all ? $it / $all : 0;
	}

	private function visible_len( $s ) {
		return mb_strlen( preg_replace( '/\s+/u', '', (string) $s ), 'UTF-8' );
	}

	private function core_props() {
		$o = array( 'title' => '', 'pages' => null );
		$d = $this->pkg->xml( 'docProps/core.xml', true );
		if ( $d && ! is_wp_error( $d ) ) {
			foreach ( $d->getElementsByTagNameNS( 'http://purl.org/dc/elements/1.1/', 'title' ) as $t ) {
				$o['title'] = trim( $t->nodeValue );
			}
		}
		$a = $this->pkg->xml( 'docProps/app.xml', true );
		if ( $a && ! is_wp_error( $a ) ) {
			foreach ( $a->getElementsByTagName( 'Pages' ) as $p ) {
				$o['pages'] = (int) $p->nodeValue ?: null;
			}
		}
		return $o;
	}

	private function collect_headers_footers( array $parts ) {
		$seen = array();
		foreach ( array( 'header' => 'running_header', 'footer' => 'running_footer' ) as $type => $kind ) {
			foreach ( $parts[ $type ] ?? array() as $part ) {
				$d = $this->pkg->xml( $part, true );
				if ( ! $d || is_wp_error( $d ) ) {
					continue;
				}
				foreach ( $d->getElementsByTagNameNS( self::W, 'p' ) as $p ) {
					$t = '';
					foreach ( $p->getElementsByTagNameNS( self::W, 't' ) as $x ) {
						$t .= $x->nodeValue;
					}
					$t = trim( preg_replace( '/\s+/u', ' ', $t ) );
					if ( '' === $t || preg_match( '/^\d{1,4}$/', $t ) || isset( $seen[ $kind . $t ] ) ) {
						continue;
					}
					$seen[ $kind . $t ] = true;
					$this->removed[]    = array( 'kind' => $kind, 'text' => $t, 'pages' => array(), 'reason' => 'Page header or footer text; replaced by the page template.' );
				}
			}
		}
		if ( $seen ) {
			$this->flag( 'headers_footers_replaced', 'info', __( 'The Word page headers and footers were not copied into the body; they are listed under "removed" for review.', 'technical-document-publisher' ) );
		}
	}

	/* ------------------------------------------------------------------ assemble the IR ------------------------------------------------------------------ */

	private function parse_date( $s ) {
		$s = trim( $s );
		if ( preg_match( '#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$#', $s ) ) {
			return $s;
		}
		if ( preg_match( '#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $s, $m ) ) {
			return sprintf( '%02d/%02d/%04d', $m[3], $m[2], $m[1] );
		}
		$mon = array(
			'january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6, 'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12,
			'ιανουαρίου' => 1, 'φεβρουαρίου' => 2, 'μαρτίου' => 3, 'απριλίου' => 4, 'μαΐου' => 5, 'μαΐου' => 5, 'ιουνίου' => 6, 'ιουλίου' => 7, 'αυγούστου' => 8, 'σεπτεμβρίου' => 9, 'οκτωβρίου' => 10, 'νοεμβρίου' => 11, 'δεκεμβρίου' => 12,
		);
		$l = mb_strtolower( $s, 'UTF-8' );
		if ( preg_match( '/^(\d{1,2})\s+(\p{L}+)\s+(\d{4})$/u', $l, $m ) && isset( $mon[ $m[2] ] ) ) {
			return sprintf( '%02d/%02d/%04d', $m[1], $mon[ $m[2] ], $m[3] );
		}
		if ( preg_match( '/^(\p{L}+)\s+(\d{1,2}),?\s+(\d{4})$/u', $l, $m ) && isset( $mon[ $m[1] ] ) ) {
			return sprintf( '%02d/%02d/%04d', $m[2], $mon[ $m[1] ], $m[3] );
		}
		return '';
	}

	/**
	 * Some authors give every heading the same style and express the outline only through Word's own numbering
	 * ("2", "2.1", "2.1.3"). Where numbers of different depth share one heading level, the number decides the level.
	 */
	private static function numbered_depth( array $units ) {
		$parts = array();
		foreach ( $units as $i => $u ) {
			if ( 'heading' === $u['k'] && isset( $u['number'] ) && preg_match( '/^\d+(?:\.\d+)*\.?$/', $u['number'] ) ) {
				$parts[ $u['level'] ][ $i ] = substr_count( rtrim( $u['number'], '.' ), '.' );
			}
		}
		foreach ( $parts as $level => $depths ) {
			$top = min( $depths );
			foreach ( $depths as $i => $depth ) {
				$units[ $i ]['level'] = $level + $depth - $top;
			}
		}
		return $units;
	}

	/**
	 * What readers see at the top of page 1 is a better title than file properties, which often survive from a template.
	 * A real Heading 1 style is different: its author declared a section, so the properties keep priority there.
	 */
	private function only_heading_is_title( array $units, $property ) {
		$h1 = array_keys( array_filter( $units, fn( $u ) => 'heading' === $u['k'] && 1 === $u['level'] && empty( $u['visual'] ) ) );
		return array( 0 ) === $h1 && empty( $units[0]['styled'] ) && ! isset( $units[0]['number'] ) && $property !== mb_strtolower( $units[0]['text'], 'UTF-8' );
	}

	/** Form templates print "Form D1" and "Version 1.2" in the page footer only. */
	private function from_margins( array &$md ) {
		$found = array( 'version' => array(), 'identifier' => array() );
		foreach ( $this->removed as $r ) {
			if ( ! in_array( $r['kind'], array( 'running_header', 'running_footer' ), true ) ) {
				continue;
			}
			if ( preg_match( '/(?:^|\s)(?:version|έκδοση|εκδοση|αναθεώρηση|revision)\s*[:.\-]?\s*(\d+(?:\.\d+){0,3})(?=\s|$|[,;)])/iu', $r['text'], $m ) ) {
				$found['version'][ $m[1] ] = ( $found['version'][ $m[1] ] ?? 0 ) + 1;
			}
			if ( preg_match( '/(?:^|\s)(?:έντυπο|εντυπο|κωδικός(?:\s+εντύπου)?|form|document\s+(?:no|code))\s*[:.]?\s*(?=\S*\d)(\p{L}[\p{L}\d_.\/\-]{1,30})/iu', $r['text'], $m ) ) {
				$found['identifier'][ rtrim( $m[1], '.' ) ] = 1;
			}
		}
		foreach ( $found as $k => $values ) {
			if ( ! empty( $md[ $k ] ) || ! $values ) {
				continue;
			}
			arsort( $values );
			$md[ $k ] = array( 'text' => (string) array_key_first( $values ), 'page' => 1, 'confidence' => 1 === count( $values ) ? 0.9 : 0.5, 'source' => 'header_footer' );
			if ( count( $values ) > 1 && 'version' === $k ) {
				$this->flag( 'version_conflict', 'warning', __( 'The page headers or footers show different version numbers. Check the version before publishing.', 'technical-document-publisher' ) );
			}
		}
	}

	private function assemble( $file, $lang, array $core, \DOMXPath $xp, \DOMDocument $doc ) {
		if ( $this->fatal ) {
			return $this->fatal;
		}
		$units = array_values( array_filter( $this->units, fn( $u ) => 'toc' !== $u['k'] ) );
		$toc   = array_filter( $this->units, fn( $u ) => 'toc' === $u['k'] );
		$units = self::numbered_depth( $units );
		$seen  = VisualHeadings::apply( $units );
		$units = $seen['units'];
		$this->synthetic += $seen['copied'];
		$notes = array(
			'title_inferred'   => array( 'warning', __( 'The document has no Title style. The bold text at the top was used as the title. Verify it.', 'technical-document-publisher' ) ),
			'heading_visual'   => array( 'info', __( 'Some headings were recognised by their numbering and formatting, because the document does not use Heading styles for them. Check the table of contents.', 'technical-document-publisher' ) ),
			'heading_possible' => array( 'info', __( 'Some short bold lines may be headings. They were kept as paragraphs. Change them to headings in the editor if needed.', 'technical-document-publisher' ) ),
			'table_split'      => array( 'info', __( 'A long table was divided at its section titles, so that they appear in the table of contents. Its column headings were repeated.', 'technical-document-publisher' ) ),
		);
		foreach ( $seen['notes'] as $code => $times ) {
			$this->flags[] = array( 'code' => $code, 'severity' => $notes[ $code ][0], 'message' => $notes[ $code ][1], 'count' => $times );
		}
		if ( $toc ) {
			$this->removed[] = array( 'kind' => 'source_toc', 'text' => implode( "\n", array_map( fn( $u ) => $u['text'], $toc ) ), 'pages' => array(), 'reason' => "The document's table of contents was not copied; the generated table of contents replaces it." );
			$this->flag( 'source_toc_replaced', 'info', __( "The Word table of contents was not copied; the generated table of contents replaces it.", 'technical-document-publisher' ) );
		}

		/* ---- front matter: title, description, version, date ---- */
		$md = array( 'title' => null, 'description' => null, 'version' => null, 'date' => null, 'identifier' => null, 'authority' => null );
		$norm = fn( $s ) => mb_strtolower( preg_replace( '/\s+/u', ' ', trim( (string) $s ) ), 'UTF-8' );
		$first_head = null;
		foreach ( $units as $i => $u ) {
			if ( 'heading' === $u['k'] ) {
				$first_head = $i;
				break;
			}
		}
		$lead_end = null === $first_head ? min( count( $units ), 12 ) : $first_head;
		$drop     = array();
		$title_i  = null;
		for ( $i = 0; $i < $lead_end; $i++ ) {
			if ( 'title' === $units[ $i ]['k'] ) {
				$title_i = $i;
				break;
			}
		}
		if ( null !== $title_i ) {
			$md['title'] = array( 'text' => $units[ $title_i ]['text'], 'page' => 1, 'confidence' => empty( $units[ $title_i ]['inferred'] ) ? 1.0 : 0.8, 'source' => empty( $units[ $title_i ]['inferred'] ) ? 'title_style' : 'visual_title' );
			$drop[ $title_i ] = true;
		} elseif ( '' !== $core['title'] && ! $this->only_heading_is_title( $units, $norm( $core['title'] ) ) ) {
			$md['title'] = array( 'text' => $core['title'], 'page' => 1, 'confidence' => 0.6, 'source' => 'document_properties' );
			$this->flag( 'title_from_metadata', 'warning', __( 'No title paragraph was found; the document-property title was used. Verify it.', 'technical-document-publisher' ) );
			if ( $units && in_array( $units[0]['k'], array( 'para', 'heading' ), true ) && $norm( $units[0]['text'] ) === $norm( $core['title'] ) ) {
				$title_i = 0;
				$drop[0] = true;
			}
		} else {
			$h1 = array_keys( array_filter( $units, fn( $u ) => 'heading' === $u['k'] && 1 === $u['level'] && empty( $u['visual'] ) ) );
			if ( 1 === count( $h1 ) && $h1[0] === 0 ) {
				$t = $units[0]['text'];
				if ( isset( $units[0]['number'] ) ) {
					$t = trim( substr( $t, strlen( $units[0]['number'] ) ) );
				}
				$md['title'] = array( 'text' => $t, 'page' => 1, 'confidence' => 0.65, 'source' => 'first_heading' );
				$this->flag( 'title_inferred', 'warning', __( 'The title was inferred from the only top-level heading; verify it.', 'technical-document-publisher' ) );
				$title_i = 0;
				$drop[0] = true;
			}
		}
		for ( $i = 0; $i < $lead_end; $i++ ) {
			if ( 'subtitle' === $units[ $i ]['k'] && ! $md['description'] ) {
				$md['description'] = array( 'text' => $units[ $i ]['text'], 'page' => 1, 'confidence' => 0.95 );
				$md['description_runs'] = $units[ $i ]['runs'];
				$drop[ $i ] = true;
			}
		}
		$vre = '/^\s*(?:version|έκδοση|εκδοση)\s*[:\-]?\s*(?P<v>\d+(?:\.\d+){0,3})\s*$/iu';
		$dre = '/^\s*(?:(?:date|ημερομηνία)\s*[:\-]?\s*)?(?P<d>.{5,30}?)\s*$/iu';
		for ( $i = ( null === $title_i ? 0 : $title_i + 1 ); $i < $lead_end; $i++ ) {
			if ( isset( $drop[ $i ] ) ) {
				continue;
			}
			$u = $units[ $i ];
			if ( ! in_array( $u['k'], array( 'para' ), true ) ) {
				break;
			}
			$t = $u['text'];
			if ( ! $md['version'] && preg_match( $vre, $t, $m ) ) {
				$md['version'] = array( 'text' => $m['v'], 'raw' => $t, 'page' => 1, 'confidence' => 0.95 );
				$drop[ $i ]    = true;
				continue;
			}
			if ( ! $md['date'] && preg_match( $dre, $t, $m ) && ( $d = $this->parse_date( $m['d'] ) ) && preg_match( '/\d/', $m['d'] ) && mb_strlen( $t ) < 40 ) {
				$md['date'] = array( 'text' => $d, 'raw' => $t, 'page' => 1, 'confidence' => 0.8 );
				$drop[ $i ] = true;
				continue;
			}
			if ( ! $md['description'] && null !== $title_i && mb_strlen( $t ) <= 420 ) {
				$nx   = $units[ $i + 1 ]['text'] ?? '';
				$next = $i + 1 < $lead_end && ( preg_match( $vre, $nx ) || ( preg_match( $dre, $nx, $mm ) && $this->parse_date( $mm['d'] ?? '' ) ) );
				if ( $u['italic'] >= 0.6 || $next ) {
					$md['description'] = array( 'text' => $t, 'page' => 1, 'confidence' => $u['italic'] >= 0.6 ? 0.85 : 0.6 );
					$md['description_runs'] = $u['runs'];
					if ( $u['italic'] < 0.6 ) {
						$this->flag( 'description_inferred', 'warning', __( 'The description was inferred from the text under the title; verify it.', 'technical-document-publisher' ) );
					}
					$drop[ $i ] = true;
					continue;
				}
			}
			break;
		}
		$this->from_margins( $md );
		$moved = 0;
		foreach ( $drop as $i => $_ ) {
			// Full visible length INCLUDING any auto-number label: the label was added to $this->synthetic when it was generated, so it is
			// subtracted again below. Subtracting the label here as well would count it twice and falsely lower the coverage.
			$moved += $this->visible_len( $units[ $i ]['text'] );
		}
		$units = array_values( array_filter( $units, fn( $k ) => ! isset( $drop[ $k ] ), ARRAY_FILTER_USE_KEY ) );

		/* ---- blocks ---- */
		$blocks = array();
		$n      = 0;
		$id     = function () use ( &$n ) {
			return sprintf( 'b%04d', ++$n );
		};
		$cap_re = self::CAPTION;
		$pending_cap = null;
		$count = count( $units );
		for ( $i = 0; $i < $count; $i++ ) {
			$u = $units[ $i ];
			switch ( $u['k'] ) {
				case 'heading':
					$b = array( 'id' => $id(), 'flags' => array(), 'type' => 'heading', 'level' => min( 6, max( 1, $u['level'] ) ), 'runs' => $u['runs'] );
					if ( isset( $u['number'] ) ) {
						$b['number'] = $u['number'];
					}
					if ( $u['level'] > 6 ) {
						$this->flag( 'heading_level_clamped', 'info', __( 'Headings deeper than level 6 were shown as level 6.', 'technical-document-publisher' ) );
					}
					$blocks[] = $b;
					break;
				case 'li':
					$group = array( $u );
					while ( $i + 1 < $count && 'li' === $units[ $i + 1 ]['k'] ) {
						$nx = $units[ $i + 1 ];
						if ( $nx['ilvl'] < $u['ilvl'] || ( $nx['ilvl'] === $u['ilvl'] && ( $nx['numId'] !== $u['numId'] || $nx['ordered'] !== $u['ordered'] ) ) ) {
							break;
						}
						$group[] = $nx;
						$i++;
					}
					$blocks[] = $this->list_block( $id(), $group );
					break;
				case 'table':
					$b = array( 'id' => $id(), 'flags' => array(), 'type' => 'table', 'rows' => $u['rows'], 'header_rows' => $u['header_rows'], 'caption' => $pending_cap );
					$pending_cap = null;
					$blocks[]    = $b;
					break;
				case 'image':
					$b = array( 'id' => $id(), 'flags' => array(), 'type' => 'image', 'file' => $u['file'], 'width' => $u['width'], 'height' => $u['height'], 'alt' => $u['alt'], 'caption' => $pending_cap );
					$pending_cap = null;
					if ( null === $u['alt'] ) {
						$this->flag( 'image_alt_missing', 'warning', __( 'Image has no alternative text; add a description before publishing (accessibility).', 'technical-document-publisher' ), array( 'block' => $b['id'] ) );
					}
					$blocks[] = $b;
					break;
				default: // para, caption, title/subtitle that were not in the front matter
					$is_cap = 'caption' === $u['k'] || preg_match( $cap_re, $u['text'] );
					if ( $is_cap ) {
						$next = $units[ $i + 1 ]['k'] ?? '';
						$last = $blocks ? $blocks[ count( $blocks ) - 1 ] : null;
						$table_word = (bool) preg_match( '/^\s*(table|πίνακας)/iu', $u['text'] );
						$fig_word   = (bool) preg_match( '/^\s*(figure|fig|chart|diagram|εικόνα|σχήμα|διάγραμμα|γράφημα)/iu', $u['text'] );
						if ( 'table' === $next && ( $table_word || ( 'caption' === $u['k'] && ! $fig_word ) ) && ! ( $last && in_array( $last['type'], array( 'image', 'table' ), true ) && empty( $last['caption'] ) && ! $table_word ) ) {
							$pending_cap = $u['runs'];
							break;
						}
						if ( 'image' === $next && $fig_word && ! ( $last && in_array( $last['type'], array( 'image', 'table' ), true ) && empty( $last['caption'] ) ) ) {
							$pending_cap = $u['runs'];
							break;
						}
						if ( $last && in_array( $last['type'], array( 'image', 'table' ), true ) && empty( $last['caption'] ) ) {
							$blocks[ count( $blocks ) - 1 ]['caption'] = $u['runs'];
							break;
						}
					}
					$blocks[] = array( 'id' => $id(), 'flags' => array(), 'type' => 'paragraph', 'runs' => $u['runs'] );
			}
		}
		if ( $pending_cap ) { // caption waiting for a table/image that never came
			$blocks[] = array( 'id' => $id(), 'flags' => array(), 'type' => 'paragraph', 'runs' => $pending_cap );
		}

		/* ---- footnotes ---- */
		$all_fn = array_keys( $this->fn_dom );
		$order  = array_merge( $this->fn_order, array_values( array_diff( $all_fn, $this->fn_order ) ) );
		$fn_text = 0;
		foreach ( $order as $k => $fid ) {
			$el   = $this->fn_dom[ $fid ];
			$runs = array();
			foreach ( $el->childNodes as $p ) {
				if ( ! self::w( $p, 'p' ) ) {
					continue;
				}
				$ppr = self::child( $p, self::W, 'pPr' );
				$ps  = $ppr ? self::val( self::child( $ppr, self::W, 'pStyle' ) ) : '';
				$pr  = array();
				foreach ( $this->paragraph( $p, $ps ) as $s ) {
					if ( isset( $s['runs'] ) ) {
						$pr = array_merge( $pr, $s['runs'] );
					}
				}
				$pr = $this->trim_runs( $pr );
				if ( $pr ) {
					if ( $runs ) {
						$runs[] = array( 'text' => ' ', 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null, 'br' => true );
					}
					$runs = array_merge( $runs, $pr );
				}
			}
			$b = array( 'id' => $fid, 'type' => 'footnote', 'marker' => (string) ( $k + 1 ), 'runs' => $runs, 'flags' => array() );
			if ( ! in_array( $fid, $this->fn_order, true ) ) {
				$this->flag( 'footnote_unreferenced', 'warning', __( 'A footnote that is not referenced in the text was added at the end.', 'technical-document-publisher' ) );
			}
			$blocks[] = $b;
		}
		if ( $this->fatal ) {
			return $this->fatal;
		}
		if ( ! array_filter( $blocks, fn( $b ) => 'footnote' !== $b['type'] ) ) {
			return Package::error( 'EMPTY_DOCUMENT', __( 'The Word document has no text to import.', 'technical-document-publisher' ) );
		}
		if ( ! array_filter( $blocks, fn( $b ) => 'heading' === $b['type'] ) ) {
			$this->flag( 'no_headings_found', 'warning', __( 'No headings were found. Use the Heading styles in Word so the table of contents can be built; otherwise add headings in the editor.', 'technical-document-publisher' ) );
		}

		/* ---- completeness check: independent recount from the Word XML ---- */
		$src = 0;
		foreach ( $xp->query( '//w:t[not(ancestor::w:del) and not(ancestor::w:moveFrom) and not(ancestor::mc:Fallback)]' ) as $t ) {
			$src += $this->visible_len( $t->nodeValue );
		}
		foreach ( $this->fn_dom as $el ) {
			foreach ( $el->getElementsByTagNameNS( self::W, 't' ) as $t ) {
				$src += $this->visible_len( $t->nodeValue );
			}
		}
		$m_chars = 0;
		foreach ( $xp->query( '//m:oMath//m:t | //m:oMathPara//m:t' ) as $t ) {
			$m_chars += $this->visible_len( $t->nodeValue ); // equation text lives in m:t, not w:t, and is in the IR
		}
		$out = $moved;
		$walk = function ( $runs ) use ( &$out ) {
			foreach ( $runs as $r ) {
				if ( empty( $r['fnref'] ) && empty( $r['br'] ) ) {
					$out += $this->visible_len( $r['text'] );
				}
			}
		};
		foreach ( $blocks as $b ) {
			switch ( $b['type'] ) {
				case 'heading':
				case 'paragraph':
				case 'footnote':
					$walk( $b['runs'] );
					break;
				case 'list':
					$stack = $b['items'];
					while ( $stack ) {
						$it = array_pop( $stack );
						$walk( $it['runs'] );
						foreach ( $it['children'] as $c ) {
							$stack[] = $c;
						}
					}
					break;
				case 'table':
					foreach ( $b['rows'] as $r ) {
						foreach ( $r as $c ) {
							$walk( $c['runs'] );
						}
					}
					break;
			}
			if ( ! empty( $b['caption'] ) ) {
				$walk( $b['caption'] );
			}
		}
		foreach ( $this->removed as $r ) {
			if ( 'source_toc' === $r['kind'] ) {
				$out += $this->visible_len( $r['text'] );
			}
		}
		$out -= $this->synthetic;
		$src += $m_chars;
		$missing  = max( 0, $src - $out );
		$extra    = max( 0, $out - $src );
		$coverage = $src > 0 ? min( 1.0, max( 0.0, $out / $src ) ) : 1.0;
		if ( $coverage < self::MIN_COVERAGE ) {
			return Package::error( 'PARTIAL_RESULT', sprintf( /* translators: %s percent */ __( 'The Word reader could not account for all of the text (%s%% found), so no draft was created rather than a draft with missing content. Please report this document.', 'technical-document-publisher' ), number_format_i18n( $coverage * 100, 1 ) ) );
		}

		/* ---- language ---- */
		$all_text = '';
		foreach ( $units as $u ) {
			$all_text .= ' ' . ( $u['text'] ?? '' );
		}
		$g = preg_match_all( '/\p{Greek}/u', $all_text );
		$l = preg_match_all( '/[A-Za-z]/', $all_text );
		$tot = $g + $l;
		$gr  = $tot ? $g / $tot : 0;
		$det = $gr >= 0.5 ? 'el' : 'en';
		$mixed = $tot && $gr > 0.15 && $gr < 0.85;
		if ( $mixed ) {
			$this->flag( 'mixed_language', 'info', __( 'The document mixes Greek and Latin text. Check the language setting.', 'technical-document-publisher' ) );
		}

		/* ---- summary ---- */
		$sum = array( 'headings' => 0, 'paragraphs' => 0, 'lists' => 0, 'tables' => 0, 'images' => 0, 'footnotes' => 0 );
		foreach ( $blocks as $b ) {
			$k = array( 'heading' => 'headings', 'paragraph' => 'paragraphs', 'list' => 'lists', 'table' => 'tables', 'image' => 'images', 'footnote' => 'footnotes' )[ $b['type'] ];
			$sum[ $k ]++;
		}
		$cnt = array( 'error' => 0, 'warning' => 0, 'info' => 0 );
		foreach ( $this->flags as $f ) {
			$cnt[ $f['severity'] ]++;
		}
		$sum['flags'] = $cnt;

		return array(
			'schema_version' => '1.0',
			'generator'      => array( 'converter' => self::CONVERTER, 'engine' => 'docx', 'engine_version' => 'php-native', 'ocr' => array( 'used' => false, 'engine' => null, 'pages' => array(), 'langs' => array() ), 'seconds' => 0 ),
			'source'         => array( 'sha256' => hash_file( 'sha256', $file ), 'bytes' => filesize( $file ), 'pages' => $core['pages'], 'pdf_title' => $core['title'], 'kind' => 'docx', 'language' => $det, 'language_mixed' => (bool) $mixed, 'scanned' => false ),
			'metadata'       => $md,
			'removed'        => $this->removed,
			'flags'          => $this->flags,
			'summary'        => $sum,
			'verification'   => array( 'method' => 'docx-xml-text-count', 'source_chars' => $src, 'output_chars' => $out, 'missing_count' => $missing, 'extra_count' => $extra, 'coverage' => round( $coverage, 4 ), 'typography_lost' => new \stdClass() ),
			'blocks'         => $blocks,
		);
	}

	private function list_block( $id, array $group ) {
		$first = $group[0];
		$base  = $first['ilvl'];
		$root  = array();
		$path  = array( &$root );
		$depth = 0;
		$mixed = false;
		foreach ( $group as $it ) {
			$d = max( 0, min( $it['ilvl'] - $base, $depth + 1 ) );
			if ( $it['ordered'] !== $first['ordered'] ) {
				$mixed = true;
			}
			$path = array_slice( $path, 0, $d + 1 );
			$path[ $d ][] = array( 'runs' => $it['runs'], 'children' => array() );
			$k = count( $path[ $d ] ) - 1;
			$path[ $d + 1 ] = &$path[ $d ][ $k ]['children'];
			$depth = $d;
		}
		unset( $path );
		if ( $mixed ) {
			$this->flag( 'list_nested_type_mixed', 'info', __( 'A list mixes bullets and numbers at different levels; the nested levels use the type of the top level.', 'technical-document-publisher' ) );
		}
		return array( 'id' => $id, 'flags' => array(), 'type' => 'list', 'ordered' => (bool) $first['ordered'], 'list_type' => $first['ltype'], 'start' => max( 1, (int) $first['start'] ), 'items' => $root );
	}
}
