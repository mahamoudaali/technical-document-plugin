<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * What kind of source document is this? The plugin accepts Word (.docx, works with no extra software) and PDF (optional converter).
 *
 * Fundamental concept: never trust a file's NAME or the browser-supplied type. Both are chosen by the sender. The first bytes of a
 * file ("magic bytes") say what it really is: PDFs start with "%PDF-", and every .docx (a ZIP archive) starts with "PK\x03\x04".
 * We check the bytes, then ask the matching reader to validate the structure, and only then accept the file.
 */
final class Source {
	const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
	const PDF_MIME  = 'application/pdf';

	/** 'pdf' | 'docx' | '' from a file name. */
	public static function kind_from_name( $name ) {
		$e = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		return 'pdf' === $e ? 'pdf' : ( 'docx' === $e ? 'docx' : '' );
	}

	/** 'pdf' | 'docx' | 'legacy_doc' | '' from the file's first bytes. */
	public static function kind_from_bytes( $path ) {
		$fh   = is_readable( $path ) ? fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
		$head = $fh ? (string) fread( $fh, 8 ) : '';
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( 0 === strpos( $head, '%PDF-' ) ) {
			return 'pdf';
		}
		if ( 0 === strpos( $head, "PK\x03\x04" ) ) {
			return 'docx';
		}
		if ( 0 === strpos( $head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" ) ) {
			return 'legacy_doc';
		}
		return '';
	}

	public static function mime( $kind ) {
		return 'docx' === $kind ? self::DOCX_MIME : self::PDF_MIME;
	}

	public static function kind_from_mime( $mime ) {
		return self::DOCX_MIME === $mime ? 'docx' : ( self::PDF_MIME === $mime ? 'pdf' : '' );
	}

	/** Mimes WordPress must allow while we sideload a source file. */
	public static function upload_mimes() {
		return array( 'pdf' => self::PDF_MIME, 'docx' => self::DOCX_MIME );
	}

	/**
	 * Validate the bytes of an uploaded/selected file. @return string|\WP_Error the kind ('pdf'|'docx')
	 * The extension must agree with the content, so a renamed file is refused rather than guessed at.
	 */
	public static function check( $path, $size, $name ) {
		$max = (int) Settings::get( 'max_upload_mb' ) * 1048576;
		if ( $size <= 0 || $size > $max ) {
			return new \WP_Error( 'tdpub_size', sprintf( /* translators: %d: MB */ __( 'The file is empty or larger than the %d MB limit.', 'technical-document-publisher' ), (int) Settings::get( 'max_upload_mb' ) ), array( 'status' => 413 ) );
		}
		$by_name = self::kind_from_name( $name );
		$by_data = self::kind_from_bytes( $path );
		if ( 'legacy_doc' === $by_data ) {
			return new \WP_Error( 'tdpub_legacy_doc', __( 'This is an old Word (.doc) file. In Word choose File ▸ Save As ▸ Word Document (.docx) and upload that.', 'technical-document-publisher' ), array( 'status' => 415 ) );
		}
		if ( '' === $by_name || '' === $by_data || $by_name !== $by_data ) {
			// Keep the historical code for anything presented as a PDF (or with no Word involvement) so existing REST clients still match.
			$code = ( 'docx' === $by_name || 'docx' === $by_data ) ? 'tdpub_not_supported' : 'tdpub_not_pdf';
			return new \WP_Error( $code, __( 'Only Word (.docx) and PDF (.pdf) files are accepted, and the file content must match its extension.', 'technical-document-publisher' ), array( 'status' => 415 ) );
		}
		if ( 'pdf' === $by_data ) {
			$ok = Jobs::basic_pdf_check( $path, $size );
			return is_wp_error( $ok ) ? $ok : 'pdf';
		}
		$ok = Docx\Reader::inspect( $path );
		if ( is_wp_error( $ok ) ) {
			$d = $ok->get_error_data();
			return new \WP_Error( 'tdpub_rejected', $ok->get_error_message(), array( 'status' => 422, 'code' => $d['code'] ?? 'NOT_DOCX' ) );
		}
		return 'docx';
	}
}
