<?php
namespace TechDocPublisher\Docx;

defined( 'ABSPATH' ) || exit;

/**
 * Safe access to the parts of a .docx file.
 *
 * Fundamental concept: a .docx is a ZIP archive of XML files, and an uploaded file is UNTRUSTED INPUT. Three classic attacks apply:
 *  1. ZIP bomb      - a tiny archive that expands to gigabytes. Defence: cap entry count, claimed size, compression ratio, and
 *                     (because claimed sizes can lie) cap the bytes actually READ.
 *  2. XML entities  - "billion laughs" / external entities (XXE) that read local files or call remote servers. Defence: a Word
 *                     file never needs a DTD, so any <!DOCTYPE or <!ENTITY is rejected before the parser sees it; LIBXML_NONET.
 *  3. Path tricks   - entry names such as ../../x. Defence: nothing is ever extracted to disk by name; parts are read by exact
 *                     name and images are re-written under names this plugin chooses. Odd names reject the whole file.
 */
final class Package {
	const MAX_ENTRIES   = 5000;
	const MAX_TOTAL     = 268435456; // 256 MB of uncompressed data, claimed and actually read
	const MAX_XML_PART  = 33554432;  // 32 MB per XML part
	const MAX_RATIO     = 250;       // compressed -> uncompressed, for entries larger than 1 MB
	const MAIN_TYPE     = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

	/** @var \ZipArchive */
	private $zip;
	/** @var array name => true */
	private $names = array();
	private $read_total = 0;

	public static function error( $code, $message ) {
		return new \WP_Error( 'tdpub_' . strtolower( $code ), $message, array( 'code' => $code, 'retryable' => false ) );
	}

	/** @return Package|\WP_Error */
	public static function open( $path ) {
		if ( ! class_exists( '\ZipArchive' ) ) {
			return self::error( 'ZIP_UNAVAILABLE', __( 'This server has no PHP "zip" extension, which is needed to read Word documents. Ask your host to enable it.', 'technical-document-publisher' ) );
		}
		$z = new \ZipArchive();
		$r = $z->open( $path, \ZipArchive::RDONLY );
		if ( true !== $r ) {
			return self::error( 'NOT_DOCX', __( 'The file is not a valid Word (.docx) document. It may be damaged, password-protected, or an old .doc file; save it as .docx in Word and try again.', 'technical-document-publisher' ) );
		}
		if ( $z->numFiles < 1 || $z->numFiles > self::MAX_ENTRIES ) {
			$z->close();
			return self::error( 'DOCX_UNSAFE', __( 'The document contains an unreasonable number of internal files and was rejected.', 'technical-document-publisher' ) );
		}
		// Validate with local variables and build the Package object only at the END. If a Package object existed during a
		// rejection, its destructor would close the archive a second time (PHP 8 throws on that).
		$names = array();
		$total = 0;
		for ( $i = 0; $i < $z->numFiles; $i++ ) {
			$st = $z->statIndex( $i );
			if ( ! is_array( $st ) ) {
				$z->close();
				return self::error( 'NOT_DOCX', __( 'The Word document is damaged.', 'technical-document-publisher' ) );
			}
			$n = (string) $st['name'];
			if ( '' === $n || false !== strpos( $n, "\0" ) || false !== strpos( $n, '\\' ) || '/' === $n[0] || preg_match( '#(^|/)\.\.(/|$)#', $n ) || isset( $names[ $n ] ) ) {
				$z->close();
				return self::error( 'DOCX_UNSAFE', __( 'The document contains an unsafe internal file name and was rejected.', 'technical-document-publisher' ) );
			}
			if ( ! empty( $st['encryption_method'] ) ) {
				$z->close();
				return self::error( 'ENCRYPTED', __( 'The document is password-protected. Remove the password in Word and try again.', 'technical-document-publisher' ) );
			}
			$size = (int) $st['size'];
			$comp = (int) $st['comp_size'];
			if ( $size > 1048576 && $comp > 0 && $size / $comp > self::MAX_RATIO ) {
				$z->close();
				return self::error( 'DOCX_UNSAFE', __( 'The document is compressed suspiciously well (possible "zip bomb") and was rejected.', 'technical-document-publisher' ) );
			}
			$total += $size;
			if ( $total > self::MAX_TOTAL ) {
				$z->close();
				return self::error( 'DOCX_UNSAFE', __( 'The document expands to an unreasonable size and was rejected.', 'technical-document-publisher' ) );
			}
			$names[ $n ] = true;
		}
		$p        = new self();
		$p->zip   = $z;
		$p->names = $names;
		return $p;
	}

	public function __destruct() {
		if ( $this->zip ) {
			@$this->zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}

	public function has( $name ) {
		return isset( $this->names[ $name ] );
	}

	public function names() {
		return array_keys( $this->names );
	}

	/** @return string|\WP_Error  Reads at most $max bytes; more means the entry lied about its size. */
	public function read( $name, $max ) {
		if ( ! $this->has( $name ) ) {
			return self::error( 'NOT_DOCX', __( 'The Word document is missing a required part.', 'technical-document-publisher' ) );
		}
		$fh = $this->zip->getStream( $name );
		if ( ! $fh ) {
			return self::error( 'NOT_DOCX', __( 'The Word document is damaged.', 'technical-document-publisher' ) );
		}
		$data = '';
		while ( ! feof( $fh ) ) {
			$chunk = fread( $fh, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $chunk ) {
				break;
			}
			$data .= $chunk;
			if ( strlen( $data ) > $max ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return self::error( 'DOCX_UNSAFE', __( 'A part of the document is larger than allowed and was rejected.', 'technical-document-publisher' ) );
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->read_total += strlen( $data );
		if ( $this->read_total > self::MAX_TOTAL ) {
			return self::error( 'DOCX_UNSAFE', __( 'The document expands to an unreasonable size and was rejected.', 'technical-document-publisher' ) );
		}
		return $data;
	}

	/** Parse an XML part. @return \DOMDocument|\WP_Error|null  null when the part does not exist and $optional. */
	public function xml( $name, $optional = false ) {
		if ( ! $this->has( $name ) ) {
			return $optional ? null : self::error( 'NOT_DOCX', __( 'The Word document is missing a required part.', 'technical-document-publisher' ) );
		}
		$data = $this->read( $name, self::MAX_XML_PART );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return self::parse_xml( $data );
	}

	/**
	 * Word never writes a DOCTYPE or ENTITY declaration. Their only use in a .docx is an XML attack ("XXE": make the parser read a
	 * server file or fetch a URL; "billion laughs": a tiny file that expands into gigabytes). We therefore refuse them outright
	 * instead of trying to parse them safely. @return true|\WP_Error
	 */
	public static function reject_dtd( $data ) {
		if ( preg_match( '/<!\s*(DOCTYPE|ENTITY)/i', $data ) ) {
			return self::error( 'DOCX_UNSAFE', __( 'The document contains XML declarations that Word never writes (possible attack) and was rejected.', 'technical-document-publisher' ) );
		}
		return true;
	}

	public static function parse_xml( $data ) {
		if ( 0 === strncmp( $data, "\xEF\xBB\xBF", 3 ) ) {
			$data = substr( $data, 3 );
		}
		$dtd = self::reject_dtd( $data );
		if ( is_wp_error( $dtd ) ) {
			return $dtd;
		}
		$prev = libxml_use_internal_errors( true );
		$dom  = new \DOMDocument();
		$ok   = $dom->loadXML( $data, LIBXML_NONET | LIBXML_COMPACT );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $ok || ! $dom->documentElement ) {
			return self::error( 'NOT_DOCX', __( 'The Word document contains damaged XML.', 'technical-document-publisher' ) );
		}
		return $dom;
	}

	/**
	 * Relationships of a part: id => array( 'type' => ..., 'target' => resolved part name or URL, 'external' => bool ).
	 */
	public function rels( $part ) {
		$dir  = dirname( $part );
		$name = ( '.' === $dir ? '' : $dir . '/' ) . '_rels/' . basename( $part ) . '.rels';
		$dom  = $this->xml( $name, true );
		$out  = array();
		if ( ! $dom || is_wp_error( $dom ) ) {
			return $out;
		}
		foreach ( $dom->getElementsByTagName( 'Relationship' ) as $r ) {
			$id = $r->getAttribute( 'Id' );
			$t  = $r->getAttribute( 'Target' );
			$ext = 'External' === $r->getAttribute( 'TargetMode' );
			$out[ $id ] = array(
				'type'     => basename( $r->getAttribute( 'Type' ) ),
				'target'   => $ext ? $t : self::resolve( $dir, $t ),
				'external' => $ext,
			);
		}
		return $out;
	}

	public static function resolve( $base_dir, $target ) {
		if ( '' !== $target && '/' === $target[0] ) {
			return ltrim( $target, '/' );
		}
		$parts = '.' === $base_dir || '' === $base_dir ? array() : explode( '/', $base_dir );
		foreach ( explode( '/', $target ) as $seg ) {
			if ( '..' === $seg ) {
				array_pop( $parts );
			} elseif ( '' !== $seg && '.' !== $seg ) {
				$parts[] = $seg;
			}
		}
		return implode( '/', $parts );
	}
}
