<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Rebuilds a conversion result that came from a browser. Nothing is passed through: every value in the returned array
 * was created here from a known key, a checked type and a limited length. The format is docs/IR_SCHEMA.md.
 *
 * The browser sends text and structure, never HTML and never block markup. BlockCompiler writes the markup and escapes.
 */
final class IrSanitizer {
	const MAX_RUNS  = 200000;
	const MAX_CELLS = 100000;
	const MAX_COLS  = 100;
	const MAX_DEPTH = 6;
	const MAX_FLAGS = 500;

	private $chars  = 0;
	private $runs   = 0;
	private $cells  = 0;
	private $pages  = 1;
	private $notes  = array();
	private $images = array();

	/**
	 * @param mixed    $in     decoded JSON
	 * @param array    $job    job row: checksum, language
	 * @param string[] $images names of the pictures that were received and checked for this job
	 * @return array|\WP_Error
	 */
	public static function clean( $in, array $job, array $images ) {
		try {
			return ( new self() )->build( $in, $job, $images );
		} catch ( \UnexpectedValueException $e ) {
			return new \WP_Error( 'tdpub_ir', $e->getMessage(), array( 'status' => 422, 'code' => 'BAD_RESULT' ) );
		}
	}

	private static function no( $why ) {
		throw new \UnexpectedValueException( 'Conversion result refused: ' . $why ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed English text for logs and tests, escaped where shown.
	}

	private static function arr( $v, $what ) {
		if ( ! is_array( $v ) ) {
			self::no( $what . ' is not a list' );
		}
		return $v;
	}

	private function text( $v, $max = 100000 ) {
		if ( null === $v ) {
			return '';
		}
		if ( ! is_string( $v ) || ! preg_match( '//u', $v ) ) {
			self::no( 'text is not valid UTF-8' );
		}
		// Control characters have no meaning in a page. Direction overrides can make text read differently from what it says.
		$v = preg_replace( '/[\x{0}-\x{8}\x{B}\x{C}\x{E}-\x{1F}\x{7F}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{FFFE}\x{FFFF}]/u', '', $v );
		if ( mb_strlen( $v ) > $max ) {
			self::no( 'a text is too long' );
		}
		$this->chars += mb_strlen( $v );
		if ( $this->chars > 2 * PdfEngine::MAX_CHARS ) {
			self::no( 'too much text' );
		}
		return $v;
	}

	private function page( $v ) {
		return is_int( $v ) && $v >= 1 && $v <= $this->pages ? $v : 1;
	}

	private static function ratio( $v ) {
		return is_int( $v ) || is_float( $v ) ? max( 0.0, min( 1.0, (float) $v ) ) : 0.0;
	}

	private static function href( $v ) {
		if ( ! is_string( $v ) || strlen( $v ) > 2048 || ! preg_match( '#^(https?://|mailto:|tel:)[^\s<>"\x00-\x1F]+$#iu', $v ) ) {
			return null;
		}
		return esc_url_raw( $v, array( 'http', 'https', 'mailto', 'tel' ) ) ?: null;
	}

	private function runs( $in ) {
		$out = array();
		foreach ( self::arr( $in ?? array(), 'runs' ) as $r ) {
			$r = self::arr( $r, 'run' );
			if ( ++$this->runs > self::MAX_RUNS ) {
				self::no( 'too many text runs' );
			}
			if ( ! empty( $r['br'] ) ) {
				$out[] = array( 'br' => true );
				continue;
			}
			$run = array( 'text' => $this->text( $r['text'] ?? '' ), 'href' => self::href( $r['href'] ?? null ) );
			foreach ( array( 'bold', 'italic', 'sup', 'sub' ) as $k ) {
				$run[ $k ] = true === ( $r[ $k ] ?? false );
			}
			if ( is_string( $r['fnref'] ?? null ) && isset( $this->notes[ $r['fnref'] ] ) ) {
				$run['fnref'] = $r['fnref'];
			}
			$out[] = $run;
		}
		return $out;
	}

	private function items( $in, $depth = 1 ) {
		if ( $depth > self::MAX_DEPTH ) {
			self::no( 'a list is nested too deeply' );
		}
		$out = array();
		foreach ( self::arr( $in, 'items' ) as $i ) {
			$i     = self::arr( $i, 'item' );
			$out[] = array( 'runs' => $this->runs( $i['runs'] ?? array() ), 'children' => empty( $i['children'] ) ? array() : $this->items( $i['children'], $depth + 1 ) );
			if ( ++$this->cells > self::MAX_CELLS ) {
				self::no( 'too many items' );
			}
		}
		return $out;
	}

	private function table( array $b ) {
		$rows = array();
		foreach ( self::arr( $b['rows'] ?? null, 'rows' ) as $row ) {
			$cells = array();
			$width = 0;
			foreach ( self::arr( $row, 'row' ) as $c ) {
				$c       = self::arr( $c, 'cell' );
				$cs      = max( 1, min( self::MAX_COLS, (int) ( is_int( $c['colspan'] ?? 1 ) ? $c['colspan'] ?? 1 : 1 ) ) );
				$rs      = max( 1, min( 1000, (int) ( is_int( $c['rowspan'] ?? 1 ) ? $c['rowspan'] ?? 1 : 1 ) ) );
				$width  += $cs;
				$cells[] = array( 'runs' => $this->runs( $c['runs'] ?? array() ), 'colspan' => $cs, 'rowspan' => $rs );
				if ( ++$this->cells > self::MAX_CELLS || $width > self::MAX_COLS ) {
					self::no( 'a table is too large' );
				}
			}
			$rows[] = $cells;
		}
		if ( ! $rows ) {
			self::no( 'a table has no rows' );
		}
		return array( 'rows' => $rows, 'header_rows' => max( 0, min( count( $rows ), is_int( $b['header_rows'] ?? 0 ) ? $b['header_rows'] ?? 0 : 0 ) ), 'caption' => empty( $b['caption'] ) ? null : $this->runs( $b['caption'] ) );
	}

	private function block( $b, $n ) {
		$b    = self::arr( $b, 'block' );
		$type = $b['type'] ?? '';
		$out  = array( 'id' => sprintf( 'b%05d', $n ), 'type' => $type, 'page' => $this->page( $b['page'] ?? 1 ), 'confidence' => self::ratio( $b['confidence'] ?? 0 ) );
		switch ( $type ) {
			case 'heading':
				$level = $b['level'] ?? 0;
				if ( ! is_int( $level ) || $level < 1 || $level > 5 ) {
					self::no( 'a heading level is out of range' );
				}
				return $out + array( 'level' => $level, 'runs' => $this->runs( $b['runs'] ?? array() ) );
			case 'paragraph':
				return $out + array( 'runs' => $this->runs( $b['runs'] ?? array() ) );
			case 'list':
				return $out + array(
					'ordered'   => true === ( $b['ordered'] ?? false ),
					'list_type' => in_array( $b['list_type'] ?? '1', array( '1', 'a', 'A', 'i', 'I' ), true ) ? $b['list_type'] ?? '1' : '1',
					'start'     => max( 1, min( 100000, is_int( $b['start'] ?? 1 ) ? $b['start'] ?? 1 : 1 ) ),
					'items'     => $this->items( $b['items'] ?? null ),
				);
			case 'table':
				return $out + $this->table( $b );
			case 'image':
				if ( ! in_array( $b['file'] ?? null, $this->images, true ) ) {
					self::no( 'a picture was not received' );
				}
				return $out + array( 'file' => $b['file'], 'alt' => $this->text( $b['alt'] ?? '', 1000 ), 'caption' => empty( $b['caption'] ) ? null : $this->runs( $b['caption'] ) );
			case 'footnote':
				$out['id'] = $b['id'];
				return $out + array( 'marker' => $this->text( $b['marker'] ?? '', 20 ), 'runs' => $this->runs( $b['runs'] ?? array() ) );
		}
		self::no( 'unknown block type' );
	}

	/** {text, page, confidence, source} or null */
	private function field( $v, $max, $pattern = null ) {
		if ( ! is_array( $v ) ) {
			return null;
		}
		$t = trim( preg_replace( '/\s+/u', ' ', $this->text( $v['text'] ?? '', $max ) ) );
		if ( '' === $t || ( $pattern && ! preg_match( $pattern, $t ) ) ) {
			return null;
		}
		return array( 'text' => $t, 'page' => $this->page( $v['page'] ?? 1 ), 'confidence' => self::ratio( $v['confidence'] ?? 0 ), 'source' => sanitize_key( is_string( $v['source'] ?? '' ) ? $v['source'] ?? '' : '' ) );
	}

	private function build( $in, array $job, array $images ) {
		$in = self::arr( $in, 'result' );
		if ( '1.0' !== ( $in['schema_version'] ?? '' ) ) {
			self::no( 'unsupported schema version' );
		}
		$source      = self::arr( $in['source'] ?? null, 'source' );
		$this->pages = $source['pages'] ?? 0;
		if ( ! is_int( $this->pages ) || $this->pages < 1 || $this->pages > (int) Settings::get( 'max_pages' ) ) {
			self::no( 'page count is out of range' );
		}
		$this->images = $images;
		$blocks       = self::arr( $in['blocks'] ?? null, 'blocks' );
		if ( ! $blocks ) {
			self::no( 'there is no content' );
		}
		if ( count( $blocks ) > IrValidator::MAX_BLOCKS ) {
			self::no( 'too many blocks' );
		}
		foreach ( $blocks as $b ) {
			if ( is_array( $b ) && 'footnote' === ( $b['type'] ?? '' ) ) {
				if ( ! is_string( $b['id'] ?? null ) || ! preg_match( '/^[a-z0-9]{1,20}$/', $b['id'] ) || isset( $this->notes[ $b['id'] ] ) ) {
					self::no( 'a footnote has no usable id' );
				}
				$this->notes[ $b['id'] ] = true;
			}
		}
		$clean   = array();
		$summary = array_fill_keys( array( 'headings', 'paragraphs', 'lists', 'tables', 'images', 'footnotes' ), 0 );
		foreach ( array_values( $blocks ) as $n => $b ) {
			$b       = $this->block( $b, $n + 1 );
			$clean[] = $b;
			++$summary[ $b['type'] . 's' ];
		}
		$md   = self::arr( $in['metadata'] ?? null, 'metadata' );
		$pdf  = is_array( $md['pdf'] ?? null ) ? $md['pdf'] : array();
		$day  = static function ( $v ) {
			return is_string( $v ) && preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $v, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : null;
		};
		$lang = is_string( $source['language'] ?? null ) && preg_match( '/^[a-z]{2}$/', $source['language'] ) ? $source['language'] : 'en';

		$removed = array();
		foreach ( array_slice( is_array( $in['removed'] ?? null ) ? $in['removed'] : array(), 0, self::MAX_FLAGS ) as $r ) {
			$r         = self::arr( $r, 'removed' );
			$pages     = array_slice( array_filter( is_array( $r['pages'] ?? null ) ? $r['pages'] : array(), 'is_int' ), 0, 1000 );
			$removed[] = array( 'kind' => sanitize_key( is_string( $r['kind'] ?? '' ) ? $r['kind'] ?? '' : '' ), 'text' => mb_substr( $this->text( $r['text'] ?? '' ), 0, 2000 ), 'pages' => array_map( array( $this, 'page' ), $pages ) );
		}
		$flags = array();
		foreach ( array_slice( is_array( $in['flags'] ?? null ) ? $in['flags'] : array(), 0, self::MAX_FLAGS ) as $f ) {
			$f    = self::arr( $f, 'flag' );
			$text = self::flag_text( is_string( $f['code'] ?? null ) ? $f['code'] : '' );
			if ( null === $text ) {
				continue;
			}
			$detail  = mb_substr( trim( preg_replace( '/\s+/u', ' ', $this->text( $f['detail'] ?? '', 1000 ) ) ), 0, 120 );
			$flags[] = array( 'code' => $f['code'], 'severity' => $text[0], 'page' => $this->page( $f['page'] ?? 1 ), 'message' => $text[1] . ( '' === $detail ? '' : ' («' . $detail . '»)' ) );
		}
		return array(
			'schema_version' => '1.0',
			'generator'      => array( 'engine' => 'browser-pdfjs', 'name' => 'tdp-browser-converter', 'version' => preg_match( '/^[0-9.]{1,20}$/', (string) ( is_string( $in['generator']['version'] ?? null ) ? $in['generator']['version'] : '' ) ) ? $in['generator']['version'] : '' ),
			'source'         => array( 'kind' => 'pdf', 'language' => $lang, 'mixed_language' => true === ( $source['mixed_language'] ?? false ), 'pages' => $this->pages, 'tagged' => true === ( $source['tagged'] ?? false ), 'sha256' => $job['sha256'] ),
			'metadata'       => array(
				'title'       => $this->field( $md['title'] ?? null, 500 ),
				'subtitle'    => $this->field( $md['subtitle'] ?? null, 1000 ),
				'description' => $this->field( $md['description'] ?? null, 5000 ),
				'version'     => $this->field( $md['version'] ?? null, 20, '/^[0-9A-Za-z.\-]{1,20}$/' ),
				'date'        => $this->field( $md['date'] ?? null, 40 ),
				'identifier'  => $this->field( $md['identifier'] ?? null, 100 ),
				'authority'   => $this->field( $md['authority'] ?? null, 300 ),
				'pdf'         => array( 'title' => mb_substr( $this->text( $pdf['title'] ?? '' ), 0, 500 ), 'author' => mb_substr( $this->text( $pdf['author'] ?? '' ), 0, 300 ), 'created' => $day( $pdf['created'] ?? null ), 'modified' => $day( $pdf['modified'] ?? null ) ),
			),
			'blocks'         => $clean,
			'removed'        => $removed,
			'flags'          => $flags,
			'summary'        => array( 'pages' => $this->pages ) + $summary,
			'verification'   => array( 'method' => 'pdfjs-characters', 'coverage' => self::ratio( $in['verification']['coverage'] ?? 0 ) ),
		);
	}

	/** Only these notes exist. The wording is ours, so a browser cannot put words into the review screen. */
	private static function flag_text( $code ) {
		static $t = null;
		if ( null === $t ) {
			$t = array(
				'page_without_text'       => array( 'error', __( 'This page is a picture without selectable text. Its content is NOT in the draft. Add it by hand, or run OCR on the PDF first.', 'technical-document-publisher' ) ),
				'partial_text'            => array( 'error', __( 'Some of the text could not be placed in the draft. Compare it with the original before publishing.', 'technical-document-publisher' ) ),
				'source_toc_replaced'     => array( 'info', __( 'The table of contents printed in the PDF was not copied. The page builds its own.', 'technical-document-publisher' ) ),
				'title_from_metadata'     => array( 'warning', __( 'No title was found on the first page. The title in the file properties was used. Check it.', 'technical-document-publisher' ) ),
				'footnote_unreferenced'   => array( 'warning', __( 'The place in the text that refers to a footnote was not found.', 'technical-document-publisher' ) ),
				'hyphenation_joined'      => array( 'info', __( 'A hyphen at the end of a line was kept. Check for a word that was split by the layout.', 'technical-document-publisher' ) ),
				'images_not_copied'       => array( 'warning', __( 'Some pictures could not be copied. Add them from the original PDF if they matter.', 'technical-document-publisher' ) ),
				'table_header_unknown'    => array( 'warning', __( 'No header row was recognised in a table on this page. Set one in the editor if the first row contains column titles.', 'technical-document-publisher' ) ),
				'table_not_reconstructed' => array( 'warning', __( 'A table on this page could not be rebuilt reliably. Its text was kept as paragraphs. Compare it with the original PDF.', 'technical-document-publisher' ) ),
				'image_alt_missing'       => array( 'warning', __( 'A picture has no text alternative. Describe it before publishing.', 'technical-document-publisher' ) ),
				'no_headings_found'       => array( 'warning', __( 'No headings were found, so the table of contents will be empty.', 'technical-document-publisher' ) ),
				'heading_level_inferred'  => array( 'warning', __( 'The level of a heading was inferred from its appearance. Check the hierarchy.', 'technical-document-publisher' ) ),
				'heading_level_skipped'   => array( 'warning', __( 'A heading skips a level.', 'technical-document-publisher' ) ),
				'heading_uncertain'       => array( 'warning', __( 'This text was treated as a heading. Confirm it.', 'technical-document-publisher' ) ),
				'numbering_gap'           => array( 'info', __( 'The numbering of the headings jumps. It was kept as in the original.', 'technical-document-publisher' ) ),
				'rotated_text'            => array( 'warning', __( 'Some text on this page is rotated. It was kept, but its position may be wrong.', 'technical-document-publisher' ) ),
				'columns_detected'        => array( 'info', __( 'This page has more than one column. Check the reading order.', 'technical-document-publisher' ) ),
			);
		}
		return $t[ $code ] ?? null;
	}
}
