<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Import job queue. Conversion only ever runs from cron / admin REST / WP-CLI, never on a public request. */
final class Jobs {
	const HOOK = 'tdpub_process_job';

	/** How long an upload may wait for its browser before it is cleared away. */
	const WAIT_SECONDS = 3600;

	/** Tokens of jobs created in this request. Only the hash is stored. */
	private static $tokens = array();

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'process' ) );
	}

	public static function t() {
		global $wpdb;
		return $wpdb->prefix . 'tdpub_jobs';
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id=%d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
	}

	/** @param int $user_id 0 = every job; otherwise only the jobs that user queued. */
	public static function recent( $n = 20, $user_id = 0 ) {
		global $wpdb;
		$cols = 'SELECT id,status,attempts,attachment_id,lang,post_id,error_code,message,created_gmt,updated_gmt FROM ' . self::t();
		$sql  = $user_id
			? $wpdb->prepare( $cols . ' WHERE user_id=%d ORDER BY id DESC LIMIT %d', (int) $user_id, $n ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
			: $wpdb->prepare( $cols . ' ORDER BY id DESC LIMIT %d', $n ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function now( $offset = 0 ) {
		return gmdate( 'Y-m-d H:i:s', time() + $offset );
	}

	/* ---------- intake ---------- */
	public static function basic_pdf_check( $path, $size ) {
		$max = (int) Settings::get( 'max_upload_mb' ) * 1048576;
		if ( $size <= 0 || $size > $max ) {
			return new \WP_Error( 'tdpub_size', sprintf( /* translators: %d: MB */ __( 'The file is empty or larger than the %d MB limit.', 'technical-document-publisher' ), (int) Settings::get( 'max_upload_mb' ) ), array( 'status' => 413 ) );
		}
		$fh   = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$head = $fh ? fread( $fh, 8 ) : '';
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore
		}
		$mime = function_exists( 'finfo_open' ) ? ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $path ) : 'application/pdf';
		if ( 0 !== strpos( $head, '%PDF-' ) || 'application/pdf' !== $mime ) {
			return new \WP_Error( 'tdpub_not_pdf', __( 'The file is not a PDF.', 'technical-document-publisher' ), array( 'status' => 415 ) );
		}
		return true;
	}

	/**
	 * Atomic duplicate guard. "Check for a duplicate, then insert" is a race: three simultaneous uploads of the same
	 * PDF all pass the check before any has inserted. A primary-key lock keyed on the file hash turns it into
	 * check-and-insert under mutual exclusion; the losers get the normal 'duplicate' error.
	 */
	private static function with_import_lock( $sha, callable $fn ) {
		$key = 'import:' . $sha;
		$tok = Lock::acquire( $key, 300 );
		if ( ! $tok ) {
			return new \WP_Error( 'tdpub_duplicate', __( 'This file is already being imported.', 'technical-document-publisher' ), array( 'status' => 409 ) );
		}
		try {
			return $fn();
		} finally {
			Lock::release( $key, $tok );
		}
	}

	public static function from_upload( array $file, array $args ) {
		$sha = ! empty( $file['tmp_name'] ) && is_readable( $file['tmp_name'] ) ? hash_file( 'sha256', $file['tmp_name'] ) : '';
		if ( ! $sha ) {
			return self::do_from_upload( $file, $args );
		}
		return self::with_import_lock( $sha, function () use ( $file, $args ) {
			return self::do_from_upload( $file, $args );
		} );
	}

	private static function do_from_upload( array $file, array $args ) {
		$gate = Health::gate();
		if ( $gate ) {
			return $gate;
		}
		if ( ! PrivateStorage::ready() ) {
			return PrivateStorage::error();
		}
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) && ! defined( 'TDPUB_TESTING' ) ) {
			return new \WP_Error( 'tdpub_upload', __( 'The upload failed.', 'technical-document-publisher' ), array( 'status' => 400 ) );
		}
		$kind = Source::check( $file['tmp_name'], (int) $file['size'], $file['name'] );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		$sha = hash_file( 'sha256', $file['tmp_name'] );
		$dup = self::duplicate( $sha, $args['lang'] ?? '' );
		if ( is_wp_error( $dup ) ) {
			return $dup;
		}
		if ( 'pdf' === $kind ) { // Word files are read by the built-in reader (no external service)
			$ok = self::check_pdf( $file['tmp_name'] );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		add_filter( 'upload_mimes', array( Source::class, 'upload_mimes' ), 99 );
		$id = Media::in_protected_dir( function () use ( $file, $kind ) {
			return media_handle_sideload( array( 'name' => sanitize_file_name( $file['name'] ), 'tmp_name' => $file['tmp_name'], 'type' => Source::mime( $kind ), 'error' => 0, 'size' => $file['size'] ), 0, null, array( 'test_form' => false, 'test_type' => true ) );
		} );
		remove_filter( 'upload_mimes', array( Source::class, 'upload_mimes' ), 99 );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$job = self::enqueue( $id, $sha, array( 'uploaded' => true, 'kind' => $kind ) + $args );
		if ( is_wp_error( $job ) ) {
			wp_delete_attachment( $id, true ); // no import, no file left behind
		}
		return $job;
	}

	/** Structural checks before a PDF is accepted: in PHP for the browser engine, in the Python converter otherwise. */
	private static function check_pdf( $path ) {
		if ( PdfEngine::BROWSER === PdfEngine::active() ) {
			if ( ! PdfEngine::assets() ) {
				return new \WP_Error( 'tdpub_service_unavailable', PdfEngine::status()['detail'], array( 'status' => 503, 'code' => 'WORKER_MISSING' ) );
			}
			return PdfPreflight::check( $path );
		}
		$ins = ConverterClient::inspect( $path );
		return is_wp_error( $ins ) ? self::inspect_error( $ins ) : true;
	}

	/** PDF-validity codes reject the file (422); infrastructure problems report the service as unavailable (503). */
	private static function inspect_error( \WP_Error $e ) {
		$d    = $e->get_error_data();
		$code = $d['code'] ?? '';
		if ( in_array( $code, array( 'SPAWN_FAILED', 'INTERNAL_ERROR', 'PROC_DISABLED', 'TIMEOUT' ), true ) ) {
			// Word files never reach this point; only PDF import needs the optional converter, so say so plainly.
			$msg = __( 'PDF import needs the optional PDF converter, which is not available right now. Word (.docx) files work without it.', 'technical-document-publisher' ) . ' (' . $e->get_error_message() . ')';
			return new \WP_Error( 'tdpub_service_unavailable', $msg, array( 'status' => 503, 'code' => $code ) );
		}
		return new \WP_Error( 'tdpub_rejected', $e->get_error_message(), array( 'status' => 422, 'code' => $code ) );
	}

	/** Kept for backward compatibility; Source::upload_mimes() is used now. */
	public static function only_pdf() {
		return array( 'pdf' => 'application/pdf' );
	}

	public static function from_attachment( $id, array $args ) {
		$path = get_attached_file( (int) $id );
		$sha  = $path && is_readable( $path ) ? hash_file( 'sha256', $path ) : '';
		if ( ! $sha ) {
			return self::do_from_attachment( $id, $args );
		}
		return self::with_import_lock( $sha, function () use ( $id, $args ) {
			return self::do_from_attachment( $id, $args );
		} );
	}

	private static function do_from_attachment( $id, array $args ) {
		$gate = Health::gate();
		if ( $gate ) {
			return $gate;
		}
		if ( ! PrivateStorage::ready() ) {
			return PrivateStorage::error();
		}
		$id = (int) $id;
		if ( 'attachment' !== get_post_type( $id ) || '' === Source::kind_from_mime( get_post_mime_type( $id ) ) ) {
			return new \WP_Error( 'tdpub_not_pdf', __( 'That Media Library item is not a Word (.docx) or PDF file.', 'technical-document-publisher' ), array( 'status' => 415 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'tdpub_forbidden', __( 'You may not use that file.', 'technical-document-publisher' ), array( 'status' => 403 ) );
		}
		$path = get_attached_file( $id );
		if ( ! $path || ! is_readable( $path ) ) {
			return new \WP_Error( 'tdpub_missing', __( 'The file is missing from the uploads folder.', 'technical-document-publisher' ), array( 'status' => 404 ) );
		}
		$kind = Source::check( $path, filesize( $path ), $path );
		if ( is_wp_error( $kind ) ) {
			return $kind;
		}
		$sha = hash_file( 'sha256', $path );
		$dup = self::duplicate( $sha, $args['lang'] ?? '' );
		if ( is_wp_error( $dup ) ) {
			return $dup;
		}
		if ( 'pdf' === $kind ) {
			$ok = self::check_pdf( $path );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
		}
		return self::enqueue( $id, $sha, array( 'kind' => $kind, 'uploaded' => false ) + $args );
	}

	/** Duplicate protection: same bytes already queued/running, or already imported for the same language. */
	public static function duplicate( $sha, $lang ) {
		global $wpdb;
		if ( apply_filters( 'tdpub_allow_duplicate_import', false, $sha, $lang ) ) {
			return true;
		}
		// The same person starting again after closing the tab replaces the unfinished import instead of being locked out.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t() . " WHERE sha256=%s AND status='waiting' AND user_id=%d", $sha, get_current_user_id() ) ) as $old ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is a code constant.
			self::cancel( (int) $old );
		}
		$job = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM ' . self::t() . " WHERE sha256=%s AND status IN ('queued','running','waiting') LIMIT 1", $sha ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		if ( $job ) {
			return new \WP_Error( 'tdpub_duplicate', sprintf( /* translators: %d job id */ __( 'This file is already being imported (job #%d).', 'technical-document-publisher' ), $job['id'] ), array( 'status' => 409 ) );
		}
		$ids = get_posts( array( 'post_type' => Settings::cpt() ?: 'post', 'post_status' => array( 'draft', 'pending', 'publish', 'future', 'private' ), 'posts_per_page' => 1, 'fields' => 'ids', 'meta_query' => array( array( 'key' => Lifecycle::M . 'pdf_sha256', 'value' => $sha ) ), 'suppress_filters' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $ids && ( ! $lang || Lifecycle::meta( $ids[0], 'lang' ) === $lang ) ) {
			return new \WP_Error( 'tdpub_duplicate', sprintf( /* translators: %d post id */ __( 'This exact file was already imported (document #%d).', 'technical-document-publisher' ), $ids[0] ), array( 'status' => 409, 'post_id' => $ids[0] ) );
		}
		return true;
	}

	public static function enqueue( $attachment_id, $sha, array $args ) {
		global $wpdb;
		$lang = in_array( $args['lang'] ?? '', array( 'en', 'el' ), true ) || preg_match( '/^[a-z]{2,3}(-[a-z]{2})?$/', $args['lang'] ?? '' ) ? $args['lang'] : '';
		$fam  = '';
		$auto = 'auto' === ( $args['family_id'] ?? '' );
		if ( ! $auto && ! empty( $args['family_id'] ) ) {
			$fam = sanitize_text_field( $args['family_id'] );
			if ( ! preg_match( '/^[0-9a-f\-]{36}$/', $fam ) || ! get_posts( array( 'post_type' => Settings::cpt() ?: 'post', 'post_status' => 'any', 'posts_per_page' => 1, 'fields' => 'ids', 'meta_key' => Lifecycle::M . 'family_id', 'meta_value' => $fam ) ) ) { // phpcs:ignore
				return new \WP_Error( 'tdpub_family', __( 'The selected document family does not exist.', 'technical-document-publisher' ), array( 'status' => 400 ) );
			}
		}
		$browser = 'pdf' === ( $args['kind'] ?? '' ) && PdfEngine::BROWSER === PdfEngine::active();
		$token   = $browser ? bin2hex( random_bytes( 32 ) ) : '';
		$wpdb->insert( self::t(), array(
			'status' => $browser ? 'waiting' : 'queued', 'attachment_id' => (int) $attachment_id, 'sha256' => $sha, 'lang' => $lang, 'family_id' => $fam,
			'user_id' => get_current_user_id(), 'options' => wp_json_encode( array( 'auto_match' => $auto, 'category' => (int) ( $args['category'] ?? 0 ), 'classification' => (int) ( $args['classification'] ?? 0 ), 'uploaded' => ! empty( $args['uploaded'] ), 'token' => $browser ? hash( 'sha256', $token ) : '' ) ),
			'created_gmt' => self::now(), 'updated_gmt' => self::now(), 'run_after_gmt' => self::now(),
		) );
		$id = (int) $wpdb->insert_id;
		Audit::log( 'import_queued', 0, array( 'job' => $id, 'sha256' => $sha, 'attachment' => $attachment_id ), 'done', $fam, $lang );
		if ( $browser ) {
			self::$tokens[ $id ] = $token;
			return $id; // nothing for cron to do: the browser that uploaded the file reads it and sends the result
		}
		if ( ! wp_next_scheduled( self::HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time(), self::HOOK, array( $id ) );
		}
		return $id;
	}

	/* ---------- execution ---------- */
	public static function claim( $id ) {
		global $wpdb;
		self::reap();
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status='running', attempts=attempts+1, updated_gmt=%s WHERE id=%d AND status='queued' AND run_after_gmt<=%s", self::now(), $id, self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		return (bool) $n;
	}

	/** Jobs stuck in 'running' (worker killed) are re-queued or failed; the published site is never involved. */
	public static function reap() {
		global $wpdb;
		ConverterClient::gc_work_dirs( max( self::WAIT_SECONDS, (int) Settings::get( 'timeout' ) + 300 ) );
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t() . " WHERE status='waiting' AND updated_gmt<%s LIMIT 50", self::now( -self::WAIT_SECONDS ) ) ) as $old ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is a code constant.
			self::cancel( (int) $old );
		}
		$cut = self::now( - ( (int) Settings::get( 'timeout' ) + 180 ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status='queued', message='Recovered after an interrupted run', updated_gmt=%s WHERE status='running' AND updated_gmt<%s AND attempts<%d", self::now(), $cut, (int) Settings::get( 'max_attempts' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status='failed', error_code='INTERRUPTED', message='The conversion was interrupted too many times.', updated_gmt=%s WHERE status='running' AND updated_gmt<%s", self::now(), $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
	}

	public static function process( $id ) {
		return self::run( (int) $id );
	}

	/** @return array|\WP_Error final job row */
	public static function run( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( ! $job ) {
			return new \WP_Error( 'tdpub_nojob', 'No such job', array( 'status' => 404 ) );
		}
		if ( ! self::claim( $id ) ) {
			return self::get( $id ); // already running/finished: idempotent
		}
		$job  = self::get( $id );
		$file = get_attached_file( (int) $job['attachment_id'] );
		$res  = null;
		if ( ! $file || ! is_readable( $file ) || hash_file( 'sha256', $file ) !== $job['sha256'] ) {
			return self::fail( $job, 'SOURCE_CHANGED', __( 'The source file is missing or changed since it was queued.', 'technical-document-publisher' ), false );
		}
		$kind = Source::kind_from_bytes( $file );
		$r    = 'docx' === $kind ? Docx\Reader::convert( $file, $job['lang'], $id ) : ConverterClient::convert( $file, $job['lang'], $id );
		if ( is_wp_error( $r ) ) {
			$d = $r->get_error_data();
			return self::fail( $job, $d['code'] ?? 'FAILED', $r->get_error_message(), ! empty( $d['retryable'] ) );
		}
		return self::finish( $job, $r['dir'] );
	}

	/** The common last step for every engine: validate the result, create the draft, tidy up. */
	private static function finish( array $job, $dir ) {
		global $wpdb;
		$id = (int) $job['id'];
		$r  = array( 'dir' => $dir );
		$ir = IrValidator::load( $r['dir'], $job['sha256'] );
		if ( is_wp_error( $ir ) ) {
			ConverterClient::rrmdir( $r['dir'] );
			return self::fail( $job, 'BAD_IR', $ir->get_error_message(), false );
		}
		if ( ! $job['lang'] ) {
			$job['lang'] = $ir['source']['language'] ?? 'en';
			$wpdb->update( self::t(), array( 'lang' => $job['lang'] ), array( 'id' => $id ) );
		}
		$post_id = Importer::create_draft( $ir, $r['dir'], $job );
		// keep the structured IR with source-page references for troubleshooting (private folder)
		if ( ! is_wp_error( $post_id ) ) {
			$irdir = ConverterClient::work_dir( 'ir' );
			if ( '' !== $irdir ) {
				@copy( $r['dir'] . '/ir.json', $irdir . '/job-' . (int) $id . '.json' ); // phpcs:ignore
			}
		}
		ConverterClient::rrmdir( $r['dir'] );
		if ( is_wp_error( $post_id ) ) {
			return self::fail( $job, 'DRAFT_FAILED', $post_id->get_error_message(), false );
		}
		$wpdb->update( self::t(), array( 'status' => 'succeeded', 'post_id' => $post_id, 'error_code' => '', 'message' => '', 'report' => wp_json_encode( array( 'summary' => $ir['summary'] ?? array(), 'coverage' => $ir['verification']['coverage'] ?? null ) ), 'updated_gmt' => self::now() ), array( 'id' => $id ) );
		return self::get( $id );
	}

	private static function fail( $job, $code, $msg, $retryable ) {
		global $wpdb;
		$attempts = (int) $job['attempts'];
		if ( $retryable && $attempts < (int) Settings::get( 'max_attempts' ) ) {
			$wpdb->update( self::t(), array( 'status' => 'queued', 'error_code' => $code, 'message' => $msg, 'updated_gmt' => self::now(), 'run_after_gmt' => self::now( 60 * ( 2 ** $attempts ) ) ), array( 'id' => $job['id'] ) );
			wp_schedule_single_event( time() + 60 * ( 2 ** $attempts ), self::HOOK, array( (int) $job['id'] ) );
		} else {
			$wpdb->update( self::t(), array( 'status' => 'failed', 'error_code' => $code, 'message' => $msg, 'updated_gmt' => self::now() ), array( 'id' => $job['id'] ) );
			Audit::log( 'import_failed', 0, array( 'job' => (int) $job['id'], 'code' => $code ), 'done', $job['family_id'], $job['lang'] );
			if ( self::is_browser_job( $job ) ) {
				self::discard( $job );
			}
		}
		return self::get( $job['id'] );
	}

	/* ---------- results from the browser ---------- */
	public static function is_browser_job( $job ) {
		$o = json_decode( (string) $job['options'], true );
		return ! empty( $o['token'] );
	}

	/** The secret for a job created in this request. It is sent once, to the browser that uploaded the file. */
	public static function token_for( $id ) {
		return self::$tokens[ $id ] ?? '';
	}

	/** @return array|\WP_Error the waiting job, when this user holds its token */
	public static function open_waiting( $id, $token ) {
		$job = self::get( $id );
		$o   = $job ? json_decode( (string) $job['options'], true ) : array();
		// One answer for "no such job", "not yours" and "wrong token", so job numbers cannot be probed.
		if ( ! $job || (int) $job['user_id'] !== get_current_user_id() || empty( $o['token'] ) || ! is_string( $token ) || ! hash_equals( $o['token'], hash( 'sha256', $token ) ) ) {
			return new \WP_Error( 'tdpub_forbidden', __( 'This import does not belong to you, or it has ended. Start again.', 'technical-document-publisher' ), array( 'status' => 403 ) );
		}
		if ( 'waiting' !== $job['status'] ) {
			return new \WP_Error( 'tdpub_ended', __( 'This import has already ended.', 'technical-document-publisher' ), array( 'status' => 409 ) );
		}
		return $job;
	}

	private static function browser_dir( $id ) {
		return ConverterClient::work_dir( 'job-' . (int) $id . '-browser' );
	}

	/** One picture. Checked by its bytes; the browser's file name and type are ignored. @return true|\WP_Error */
	public static function add_image( array $job, $name, $bytes ) {
		$bad = new \WP_Error( 'tdpub_image', __( 'A picture in the PDF could not be stored.', 'technical-document-publisher' ), array( 'status' => 422 ) );
		if ( ! is_string( $name ) || ! preg_match( '/^img-\d{4}\.png$/', $name ) || ! is_string( $bytes ) || '' === $bytes || strlen( $bytes ) > PdfEngine::MAX_IMAGE_BYTES ) {
			return $bad;
		}
		$size = @getimagesizefromstring( $bytes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a warning here means "not an image".
		if ( ! $size || IMAGETYPE_PNG !== $size[2] || max( $size[0], $size[1] ) > PdfEngine::MAX_IMAGE_SIDE || "\x49\x45\x4E\x44\xAE\x42\x60\x82" !== substr( $bytes, -8 ) ) {
			return $bad;
		}
		$dir = self::browser_dir( $job['id'] );
		if ( '' === $dir || ! wp_mkdir_p( $dir . '/images' ) || count( (array) glob( $dir . '/images/*' ) ) >= PdfEngine::MAX_IMAGES ) {
			return $bad;
		}
		return false === file_put_contents( $dir . '/images/' . $name, $bytes ) ? $bad : true; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Accept the text and structure a browser read from the PDF. @return array|\WP_Error final job row */
	public static function complete( array $job, $result, $sha ) {
		global $wpdb;
		$id = (int) $job['id'];
		// The step waiting -> running succeeds for one request only, so a repeated submit cannot create two drafts.
		if ( ! $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status='running', attempts=attempts+1, updated_gmt=%s WHERE id=%d AND status='waiting'", self::now(), $id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is a code constant.
			return new \WP_Error( 'tdpub_ended', __( 'This import has already ended.', 'technical-document-publisher' ), array( 'status' => 409 ) );
		}
		$job  = self::get( $id );
		$file = get_attached_file( (int) $job['attachment_id'] );
		if ( ! $file || ! is_readable( $file ) || hash_file( 'sha256', $file ) !== $job['sha256'] || ( '' !== (string) $sha && ! hash_equals( $job['sha256'], (string) $sha ) ) ) {
			return self::fail( $job, 'SOURCE_CHANGED', __( 'The source file is missing or changed since it was queued.', 'technical-document-publisher' ), false );
		}
		$dir = self::browser_dir( $id );
		if ( '' === $dir || ! wp_mkdir_p( $dir . '/images' ) ) {
			return self::fail( $job, 'STORAGE', __( 'The server could not store the result.', 'technical-document-publisher' ), false );
		}
		$ir = IrSanitizer::clean( $result, $job, array_map( 'basename', (array) glob( $dir . '/images/*.png' ) ) );
		if ( is_wp_error( $ir ) ) {
			return self::fail( $job, 'BAD_RESULT', __( 'The result from the browser was refused because it is incomplete or not in the expected form. Try again.', 'technical-document-publisher' ), false );
		}
		file_put_contents( $dir . '/ir.json', wp_json_encode( $ir ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return self::finish( $job, $dir );
	}

	/** The browser could not read the file. Only known codes are accepted, and the words come from this site. */
	public static function browser_failed( array $job, $code ) {
		$known = PdfEngine::errors();
		$code  = isset( $known[ $code ] ) ? $code : 'READ_FAILED';
		if ( 'CANCELLED' === $code ) {
			self::cancel( (int) $job['id'] );
			return self::get( $job['id'] );
		}
		return self::fail( $job, $code, $known[ $code ], false );
	}

	/** Remove the received pictures and, when the file was uploaded for this import only, the file as well. */
	private static function discard( array $job ) {
		$dir = self::browser_dir( $job['id'] );
		if ( '' !== $dir ) {
			ConverterClient::rrmdir( $dir );
		}
		$o  = json_decode( (string) $job['options'], true );
		$at = (int) $job['attachment_id'];
		if ( ! empty( $o['uploaded'] ) && $at && ! wp_get_post_parent_id( $at ) && 'attachment' === get_post_type( $at ) ) {
			wp_delete_attachment( $at, true );
		}
	}

	public static function retry( $id ) {
		global $wpdb;
		$job = self::get( $id );
		if ( $job && self::is_browser_job( $job ) ) {
			return false; // the browser starts again with the file; there is nothing the server could repeat
		}
		$n = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status='queued', attempts=0, run_after_gmt=%s, updated_gmt=%s WHERE id=%d AND status IN ('failed','cancelled')", self::now(), self::now(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		return (bool) $n;
	}

	public static function cancel( $id ) {
		global $wpdb;
		$job = self::get( $id );
		$ok  = (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . " SET status='cancelled', updated_gmt=%s WHERE id=%d AND status IN ('queued','waiting')", self::now(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		if ( $ok && 'waiting' === $job['status'] ) {
			self::discard( $job );
		}
		return $ok;
	}
}
