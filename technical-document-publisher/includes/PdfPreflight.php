<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a PDF on the server before a browser reads it, without rendering it and without any external program.
 * The browser's own checks help the user. These are the ones that count, because a browser can be told to skip its own.
 */
final class PdfPreflight {
	/** The same list as the Python converter: things a published office document has no use for. */
	const ACTIVE = array( 'Launch', 'JavaScript', 'JS', 'EmbeddedFile', 'RichMedia', 'XFA', 'SubmitForm', 'ImportData' );
	const MAX_INFLATED = 67108864;

	private static function err( $code ) {
		$msg = PdfEngine::errors();
		$msg['ACTIVE_CONTENT'] = __( 'This PDF contains scripts, forms or attached files and was refused. Print it to a new PDF and import that.', 'technical-document-publisher' );
		return new \WP_Error( 'tdpub_rejected', $msg[ $code ], array( 'status' => 422, 'code' => $code ) );
	}

	/** @return true|\WP_Error */
	public static function check( $path ) {
		$raw = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( '' === $raw ) {
			return self::err( 'EMPTY_FILE' );
		}
		if ( 0 !== strpos( $raw, '%PDF-' ) ) {
			return self::err( 'NOT_PDF' );
		}
		if ( false === strpos( substr( $raw, -2048 ), '%%EOF' ) || false === strpos( $raw, 'startxref' ) ) {
			return self::err( 'CORRUPT_PDF' );
		}
		// Walk over the file and set stream bodies aside: pictures and fonts can contain any bytes, "/JS" included.
		$structure = '';
		$inflated  = 0;
		$at        = 0;
		while ( preg_match( '/stream\r?\n/', $raw, $m, PREG_OFFSET_CAPTURE, $at ) ) {
			$start = $m[0][1] + strlen( $m[0][0] );
			$head  = substr( $raw, $at, $m[0][1] - $at );
			$end   = strpos( $raw, 'endstream', $start );
			if ( false === $end ) {
				return self::err( 'CORRUPT_PDF' );
			}
			$structure .= $head . "\n";
			$dict       = substr( $head, (int) strrpos( $head, ' obj' ) );
			// Object streams hold dictionaries in compressed form. Unpack them, or a script could hide in one.
			if ( preg_match( '#/ObjStm(?![A-Za-z])#', self::names( $dict ) ) ) {
				$body = substr( $raw, $start, $end - $start );
				$text = strpos( $dict, 'FlateDecode' ) ? self::inflate( $body, self::MAX_INFLATED - $inflated ) : $body;
				if ( false === $text ) {
					return self::err( 'CORRUPT_PDF' );
				}
				$inflated += strlen( $text );
				if ( $inflated >= self::MAX_INFLATED ) {
					return self::err( 'FILE_TOO_LARGE' );
				}
				$structure .= $text . "\n";
			}
			$at = $end + 9;
		}
		$structure = self::names( $structure . substr( $raw, $at ) );
		unset( $raw );
		if ( preg_match( '#/Encrypt(?![A-Za-z])#', $structure ) ) {
			return self::err( 'PASSWORD' );
		}
		if ( preg_match( '#/(' . implode( '|', self::ACTIVE ) . ')(?![A-Za-z])#', $structure ) ) {
			return self::err( 'ACTIVE_CONTENT' );
		}
		// A file saved several times keeps its old page objects, so take the lower of "pages found" and "pages announced".
		$found     = (int) preg_match_all( '#/Type\s*/Page(?![A-Za-z])#', $structure );
		$announced = preg_match_all( '#/Count\s+(\d+)#', $structure, $m ) ? max( array_map( 'intval', $m[1] ) ) : $found;
		if ( min( $found, $announced ) > (int) Settings::get( 'max_pages' ) ) {
			return self::err( 'TOO_MANY_PAGES' );
		}
		return true;
	}

	/** "/J#53" is another spelling of "/JS". */
	private static function names( $s ) {
		return preg_replace_callback( '/#([0-9A-Fa-f]{2})/', static function ( $m ) {
			$c = chr( hexdec( $m[1] ) );
			return ctype_alnum( $c ) ? $c : $m[0];
		}, $s );
	}

	private static function inflate( $body, $max ) {
		$z = inflate_init( ZLIB_ENCODING_DEFLATE );
		$out = '';
		foreach ( str_split( $body, 65536 ) as $part ) {
			$more = @inflate_add( $z, $part, ZLIB_SYNC_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( false === $more ) {
				return '' === $out ? false : $out; // trailing line break after the data
			}
			$out .= $more;
			if ( strlen( $out ) > $max ) {
				return substr( $out, 0, $max );
			}
			if ( ZLIB_STREAM_END === inflate_get_status( $z ) ) {
				break;
			}
		}
		return $out;
	}
}
