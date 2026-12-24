<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Decides which converter reads PDF files, and describes it in plain words. The only place where this choice is made. */
final class PdfEngine {
	const BROWSER = 'browser';
	const CLI     = 'cli';
	const HTTP    = 'http';
	const SEEN    = 'tdpub_cli_seen';

	/** Limits that both the browser and the server enforce. */
	const MAX_CHARS       = 5000000;
	const MAX_IMAGES      = 60;
	const MAX_IMAGE_BYTES = 8388608;
	const MAX_IMAGE_SIDE  = 2400;
	const MAX_JSON_BYTES  = 33554432;
	const BROWSER_SECONDS = 180;

	/**
	 * Automatic keeps whatever an administrator set up on the server, even while that converter is down: switching
	 * silently would hide a fault and change how documents are read. The browser is used when nothing was set up.
	 */
	public static function active() {
		$choice = (string) Settings::get( 'pdf_engine' );
		if ( ! in_array( $choice, array( self::BROWSER, self::CLI, self::HTTP ), true ) ) {
			$choice = self::automatic();
		}
		$choice = apply_filters( 'tdpub_pdf_engine', $choice );
		return in_array( $choice, array( self::BROWSER, self::CLI, self::HTTP ), true ) ? $choice : self::BROWSER;
	}

	private static function automatic() {
		if ( 'http' === Settings::get( 'transport' ) ) {
			return '' !== trim( (string) Settings::get( 'service_url' ) ) ? self::HTTP : self::BROWSER;
		}
		if ( Settings::defaults()['python_bin'] !== Settings::get( 'python_bin' ) ) {
			return self::CLI;
		}
		if ( ! self::can_run_processes() ) {
			return self::BROWSER;
		}
		if ( get_option( self::SEEN ) ) {
			return self::CLI; // it worked here before
		}
		$known = get_transient( self::SEEN );
		if ( false === $known ) {
			$known = is_wp_error( ConverterClient::health() ) ? 'no' : 'yes';
			set_transient( self::SEEN, $known, 10 * MINUTE_IN_SECONDS );
			if ( 'yes' === $known ) {
				update_option( self::SEEN, 1, false );
			}
		}
		return 'yes' === $known ? self::CLI : self::BROWSER;
	}

	/** After a settings change the converter is looked up again. */
	public static function forget() {
		delete_transient( self::SEEN );
		delete_option( self::SEEN );
	}

	public static function can_run_processes() {
		$off = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return function_exists( 'proc_open' ) && ! in_array( 'proc_open', $off, true );
	}

	/** Which files does the browser engine need, and are they all there? */
	public static function assets() {
		$file = TDPUB_DIR . 'assets/pdf/manifest.json';
		$m    = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $m ) || empty( $m['folder'] ) || ! preg_match( '/^pdfjs-[0-9.]+$/', $m['folder'] ) ) {
			return null;
		}
		foreach ( array( 'client.js', 'converter.worker.js', $m['folder'] . '/pdf.min.js', $m['folder'] . '/pdf.worker.min.js' ) as $f ) {
			if ( ! is_readable( TDPUB_DIR . 'assets/pdf/' . $f ) ) {
				return null;
			}
		}
		return $m;
	}

	/** Settings for assets/pdf/client.js. Every URL is on this site. */
	public static function client_config() {
		$m = self::assets();
		if ( ! $m ) {
			return null;
		}
		$base = TDPUB_URL . 'assets/pdf/';
		$lib  = $base . $m['folder'] . '/';
		return array(
			'converter' => $base . 'converter.worker.js?ver=' . rawurlencode( substr( $m['files']['converter.worker.js'] ?? VERSION, 0, 12 ) ),
			'lib'       => $lib . 'pdf.min.js',
			'worker'    => $lib . 'pdf.worker.min.js',
			'cmaps'     => $lib . 'cmaps/',
			'fonts'     => $lib . 'standard_fonts/',
			'icc'       => $lib . 'iccs/',
			'wasm'      => $lib . 'wasm/',
			'limits'    => array(
				'bytes'  => (int) Settings::get( 'max_upload_mb' ) * MB_IN_BYTES,
				'pages'  => (int) Settings::get( 'max_pages' ),
				'chars'  => self::MAX_CHARS,
				'images' => self::MAX_IMAGES,
				'millis' => 1000 * min( self::BROWSER_SECONDS, (int) Settings::get( 'timeout' ) ),
			),
		);
	}

	/** @return array{engine:string,label:string,ok:bool,external:bool,detail:string} */
	public static function status() {
		$engine = self::active();
		if ( self::BROWSER === $engine ) {
			$m = self::assets();
			return array(
				'engine'   => $engine,
				'label'    => __( 'Browser (PDF.js)', 'technical-document-publisher' ),
				'ok'       => (bool) $m,
				'external' => false,
				'detail'   => $m ? sprintf( /* translators: %s: version number */ __( 'PDF.js %s, included in this plugin. The file is read on your own computer.', 'technical-document-publisher' ), $m['pdfjs'] ) : __( 'Files of the browser converter are missing. Install the plugin again.', 'technical-document-publisher' ),
			);
		}
		$h = ConverterClient::health();
		return array(
			'engine'   => $engine,
			'label'    => self::HTTP === $engine ? __( 'HTTP conversion service', 'technical-document-publisher' ) : __( 'Server (Python)', 'technical-document-publisher' ),
			'ok'       => ! is_wp_error( $h ),
			'external' => self::HTTP === $engine,
			'detail'   => is_wp_error( $h ) ? __( 'The configured converter does not answer. PDF import stays off until it does, or until an administrator chooses another engine.', 'technical-document-publisher' ) : sprintf( 'Converter %s · Docling: %s', $h['converter'] ?? '?', ! empty( $h['docling'] ) ? $h['docling'] : 'no' ),
		);
	}

	/** Plain-language text for each code the browser may report. Nothing else from the browser is ever shown as an error. */
	public static function errors() {
		return array(
			'EMPTY_FILE'          => __( 'The file is empty.', 'technical-document-publisher' ),
			'FILE_TOO_LARGE'      => __( 'The file is larger than the limit for this site.', 'technical-document-publisher' ),
			'NOT_PDF'             => __( 'This file is not a PDF, although its name says so.', 'technical-document-publisher' ),
			'PASSWORD'            => __( 'This PDF is protected by a password. Save a copy without the password and import that.', 'technical-document-publisher' ),
			'CORRUPT_PDF'         => __( 'This PDF is damaged and cannot be opened. Export it again from the original program.', 'technical-document-publisher' ),
			'READ_FAILED'         => __( 'The PDF could not be read. Try again, or export the PDF again from the original program.', 'technical-document-publisher' ),
			'TOO_MANY_PAGES'      => __( 'The PDF has more pages than this site allows.', 'technical-document-publisher' ),
			'TEXT_TOO_LONG'       => __( 'The PDF contains more text than this site allows.', 'technical-document-publisher' ),
			'TIMEOUT'             => __( 'Reading the PDF took too long. Close other tabs and try again, or split the PDF.', 'technical-document-publisher' ),
			'NO_TEXT'             => __( 'This PDF contains pictures of pages, not text. It is probably a scan. Use a PDF with selectable text, or run text recognition (OCR) on it first.', 'technical-document-publisher' ),
			'UNREADABLE_TEXT'     => __( 'The text in this PDF is stored in a way that cannot be turned into letters. Export the PDF again with standard fonts.', 'technical-document-publisher' ),
			'WORKER_MISSING'      => __( 'The PDF converter did not start. Reload the page and try again. If it happens again, ask your administrator to check the plugin files.', 'technical-document-publisher' ),
			'UNSUPPORTED_BROWSER' => __( 'This browser is too old to read PDF files. Use a current version of Firefox, Chrome, Edge or Safari.', 'technical-document-publisher' ),
			'CANCELLED'           => __( 'The import was cancelled. Nothing was saved.', 'technical-document-publisher' ),
		);
	}
}
