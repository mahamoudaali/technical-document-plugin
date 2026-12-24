<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Talks to the PDF conversion service over a local process (cli) or a signed HTTP call (http). Never runs on public requests. */
final class ConverterClient {
	/** Private working directory OUTSIDE the web root (see PrivateStorage). Returns '' when no safe location exists. */
	public static function work_dir( $sub = '' ) {
		return PrivateStorage::dir( $sub );
	}

	private static function err( $code, $msg, $retry = false ) {
		return new \WP_Error( 'tdpub_' . strtolower( $code ), $msg, array( 'code' => $code, 'retryable' => $retry ) );
	}

	private static function converter_dir() {
		return apply_filters( 'tdpub_converter_dir', TDPUB_DIR . 'converter' );
	}

	/** Run a command without a shell, with a wall-clock timeout. Returns [exit, stdout, stderr] or WP_Error on timeout. */
	private static function run( array $cmd, $timeout, $cwd = null ) {
		if ( ! function_exists( 'proc_open' ) ) {
			return self::err( 'PROC_DISABLED', __( 'proc_open is disabled on this server; use the HTTP conversion service instead.', 'technical-document-publisher' ) );
		}
		$tmp = self::work_dir( 'tmp' );
		if ( '' === $tmp ) {
			return self::err( 'PRIVATE_STORAGE_UNSAFE', PrivateStorage::error()->get_error_message() );
		}
		$env = array( 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'PYTHONPATH' => self::converter_dir(), 'HOME' => $tmp, 'TMPDIR' => $tmp, 'LANG' => 'C.UTF-8' );
		foreach ( array( 'HF_HOME', 'DOCLING_ARTIFACTS_PATH', 'HF_HUB_OFFLINE', 'TESSDATA_PREFIX' ) as $k ) {
			if ( getenv( $k ) !== false ) {
				$env[ $k ] = getenv( $k );
			}
		}
		$cmd[0] = self::resolve_binary( $cmd[0], $env['PATH'] );
		$proc   = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $cwd, $env ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- intentional: argv ARRAY (no shell), fixed binary path, bounded by timeout; see SECURITY.md.
		if ( ! is_resource( $proc ) ) {
			return self::err( 'SPAWN_FAILED', __( 'The conversion process could not be started.', 'technical-document-publisher' ), true );
		}
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$out = '';
		$errs = '';
		$start = time();
		while ( true ) {
			$st = proc_get_status( $proc );
			$out  .= stream_get_contents( $pipes[1] );
			$errs .= stream_get_contents( $pipes[2] );
			if ( ! $st['running'] ) {
				break;
			}
			if ( time() - $start > $timeout ) {
				proc_terminate( $proc, 15 );
				usleep( 500000 );
				$st = proc_get_status( $proc );
				if ( $st['running'] ) {
					proc_terminate( $proc, 9 );
				}
				proc_close( $proc );
				return self::err( 'TIMEOUT', __( 'The conversion timed out.', 'technical-document-publisher' ), true );
			}
			usleep( 100000 );
		}
		$out  .= stream_get_contents( $pipes[1] );
		$errs .= stream_get_contents( $pipes[2] );
		$exit  = $st['exitcode'];
		proc_close( $proc );
		return array( $exit, substr( $out, -200000 ), substr( $errs, -4000 ) );
	}

	/**
	 * Resolve a bare command name to an absolute path using the SAME PATH the child will see.
	 * Why: proc_open() with an argv array locates the program via the *parent's* PATH, but the interpreter then
	 * derives its prefix/standard library from the *child's* PATH. Under PHP-FPM (clear_env) the two differ, so
	 * "python3" could start one installation while believing it is another, and fail with
	 * "No module named 'resource'". An absolute path removes the ambiguity. (Found by the web-server-context test.)
	 */
	public static function resolve_binary( $bin, $path ) {
		if ( false !== strpos( $bin, '/' ) ) {
			return $bin;
		}
		foreach ( explode( ':', $path ) as $d ) {
			$f = rtrim( $d, '/' ) . '/' . $bin;
			if ( '' !== $d && is_file( $f ) && is_executable( $f ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				return $f;
			}
		}
		return $bin;
	}

	private static function parse_status( $out ) {
		$lines = array_filter( array_map( 'trim', explode( "\n", $out ) ) );
		$last  = end( $lines );
		$j     = $last ? json_decode( $last, true ) : null;
		return is_array( $j ) ? $j : null;
	}

	/** Fast static preflight (CLI transport only). Returns array on success, WP_Error when the file must be rejected. */
	public static function inspect( $file ) {
		if ( 'cli' !== Settings::get( 'transport' ) ) {
			return array( 'ok' => true, 'skipped' => true );
		}
		$r = self::run( array( Settings::get( 'python_bin' ), '-s', '-B', '-m', 'tdp_convert.cli', 'inspect', '--input', $file,
			'--max-pages', (string) Settings::get( 'max_pages' ), '--max-bytes', (string) ( Settings::get( 'max_upload_mb' ) * 1048576 ) ), 60 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$j = self::parse_status( $r[1] );
		if ( ! $j ) {
			return self::err( 'INTERNAL_ERROR', __( 'The PDF checker is not available. Check the conversion service settings.', 'technical-document-publisher' ), true );
		}
		if ( empty( $j['ok'] ) ) {
			return self::err( $j['code'] ?? 'REJECTED', $j['message'] ?? __( 'The PDF was rejected.', 'technical-document-publisher' ) );
		}
		return $j;
	}

	/** Convert. Returns array( 'dir' => path-with-ir.json ) or WP_Error( data: code, retryable ). */
	public static function convert( $file, $lang, $job_id ) {
		if ( ! PrivateStorage::ready() ) {
			return self::err( 'PRIVATE_STORAGE_UNSAFE', PrivateStorage::error()->get_error_message() );
		}
		$out = self::work_dir( 'job-' . (int) $job_id . '-' . substr( bin2hex( random_bytes( 4 ) ), 0, 8 ) );
		$s   = Settings::all();
		$lng = in_array( $lang, array( 'en', 'el' ), true ) ? $lang : 'auto';
		if ( 'http' === $s['transport'] ) {
			$r = self::http( $file, $out, $lng, $s );
		} else {
			$r = self::cli( $file, $out, $lng, $s );
		}
		if ( is_wp_error( $r ) ) {
			self::rrmdir( $out );
			return $r;
		}
		return array( 'dir' => $out );
	}

	private static function cli( $file, $out, $lng, $s ) {
		$r = self::run( array( $s['python_bin'], '-s', '-B', '-m', 'tdp_convert.cli', 'convert', '--input', $file, '--output-dir', $out,
			'--language', $lng, '--engine', $s['engine'], '--ocr', 'off', '--max-pages', (string) $s['max_pages'],
			'--max-bytes', (string) ( $s['max_upload_mb'] * 1048576 ) ), (int) $s['timeout'] );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$j = self::parse_status( $r[1] );
		if ( ! $j ) {
			return self::err( 'INTERNAL_ERROR', sprintf( /* translators: %s: error excerpt */ __( 'The converter produced no result (exit %1$s). %2$s', 'technical-document-publisher' ), $r[0], wp_strip_all_tags( substr( $r[2], -300 ) ) ), true );
		}
		if ( empty( $j['ok'] ) ) {
			return self::err( $j['code'] ?? 'FAILED', $j['message'] ?? 'Conversion failed', ! empty( $j['retryable'] ) );
		}
		return true;
	}

	private static function http( $file, $out, $lng, $s ) {
		$secret = Settings::secret();
		if ( ! $s['service_url'] || strlen( $secret ) < 24 ) {
			return self::err( 'NOT_CONFIGURED', __( 'The conversion service URL or secret is not configured.', 'technical-document-publisher' ) );
		}
		$body = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$ts   = (string) time();
		$nonce = bin2hex( random_bytes( 12 ) );
		$sig  = hash_hmac( 'sha256', $ts . '.' . $nonce . '.' . hash( 'sha256', $body ), $secret );
		$tmpz = $out . '/resp.zip';
		$resp = wp_remote_post( trailingslashit( $s['service_url'] ) . 'v1/convert', array(
			'timeout' => (int) $s['timeout'], 'body' => $body, 'stream' => true, 'filename' => $tmpz,
			'headers' => array( 'X-TDP-Timestamp' => $ts, 'X-TDP-Nonce' => $nonce, 'X-TDP-Signature' => $sig, 'X-TDP-Language' => $lng, 'X-TDP-Engine' => $s['engine'], 'X-TDP-OCR' => 'off', 'Content-Type' => 'application/pdf' ),
			'reject_unsafe_urls' => false,
		) );
		if ( is_wp_error( $resp ) ) {
			return self::err( 'SERVICE_UNREACHABLE', $resp->get_error_message(), true );
		}
		$code = wp_remote_retrieve_response_code( $resp );
		if ( 200 !== $code ) {
			$j = json_decode( (string) file_get_contents( $tmpz ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			@unlink( $tmpz ); // phpcs:ignore
			return self::err( $j['code'] ?? 'HTTP_' . $code, $j['message'] ?? 'Conversion service error', ! empty( $j['retryable'] ) || $code >= 500 );
		}
		return self::unzip_safe( $tmpz, $out );
	}

	/**
	 * Expansion budget for a conversion response: generous against the source document, bounded against the host.
	 * Derived from the configured upload limit so raising or lowering that limit moves this with it.
	 */
	public static function max_expanded_bytes() {
		$mb = (int) Settings::get( 'max_upload_mb' );
		return (int) max( 64 * 1048576, min( 512 * 1048576, $mb * 8 * 1048576 ) );
	}

	/**
	 * Extract only ir.json and images/img-NNNN.png; reject anything else (zip-slip, oversized).
	 *
	 * The entry's declared size is a claim by the sender, so it is used only as a cheap early rejection. The budget
	 * that matters is enforced on the bytes actually read, streamed in chunks, so an archive that understates its
	 * sizes cannot expand past the limit and never has to be held in memory whole.
	 */
	public static function unzip_safe( $zip, $out ) {
		$z = new \ZipArchive();
		if ( true !== $z->open( $zip ) ) {
			return self::err( 'BAD_RESPONSE', __( 'The conversion service returned an invalid archive.', 'technical-document-publisher' ), true );
		}
		wp_mkdir_p( $out . '/images' );
		$budget    = self::max_expanded_bytes();
		$declared  = 0;
		$extracted = 0;
		for ( $i = 0; $i < $z->numFiles; $i++ ) {
			$st        = $z->statIndex( $i );
			$n         = $st['name'];
			$declared += (int) $st['size'];
			if ( ! preg_match( '#^(ir\.json|images/img-\d{4}\.png)$#', $n ) || $declared > $budget ) {
				$z->close();
				return self::err( 'BAD_RESPONSE', __( 'The conversion service returned unexpected files.', 'technical-document-publisher' ) );
			}
			$written = self::copy_entry( $z, $i, $out . '/' . $n, $budget - $extracted );
			if ( is_wp_error( $written ) ) {
				$z->close();
				@unlink( $out . '/' . $n ); // phpcs:ignore
				return $written;
			}
			$extracted += $written;
		}
		$z->close();
		@unlink( $zip ); // phpcs:ignore
		return true;
	}

	/** Stream one archive entry to disk, stopping as soon as it exceeds $allowance. @return int|\WP_Error bytes written */
	private static function copy_entry( \ZipArchive $z, $index, $dest, $allowance ) {
		$in = $z->getStream( $z->getNameIndex( $index ) );
		if ( ! $in ) {
			return self::err( 'BAD_RESPONSE', __( 'The conversion service returned an unreadable archive.', 'technical-document-publisher' ), true );
		}
		$fh = fopen( $dest, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return self::err( 'INTERNAL_ERROR', __( 'The conversion result could not be written to disk.', 'technical-document-publisher' ), true );
		}
		$written = 0;
		while ( ! feof( $in ) ) {
			$chunk = fread( $in, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( '' === $chunk || false === $chunk ) {
				break;
			}
			$written += strlen( $chunk );
			if ( $written > $allowance || false === fwrite( $fh, $chunk ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return self::err( 'BAD_RESPONSE', __( 'The conversion service returned more data than allowed.', 'technical-document-publisher' ) );
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $written;
	}

	/** Remove converter job directories and temp files abandoned by a killed process (older than $max_age seconds). */
	public static function gc_work_dirs( $max_age ) {
		$root = PrivateStorage::status()['ok'] ? PrivateStorage::status()['path'] : '';
		if ( '' === $root ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) glob( $root . '/job-*', GLOB_ONLYDIR ) as $d ) {
			if ( filemtime( $d ) < time() - $max_age ) {
				self::rrmdir( $d );
				++$n;
			}
		}
		foreach ( (array) glob( $root . '/tmp/*' ) as $f ) {
			if ( is_file( $f ) && filemtime( $f ) < time() - $max_age ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
		return $n;
	}

	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) as $f ) {
			if ( '.' === $f || '..' === $f ) {
				continue;
			}
			$p = $dir . '/' . $f;
			is_dir( $p ) ? self::rrmdir( $p ) : @unlink( $p ); // phpcs:ignore
		}
		@rmdir( $dir ); // phpcs:ignore
	}

	public static function health() {
		$s = Settings::all();
		if ( 'http' === $s['transport'] ) {
			$r = wp_remote_get( trailingslashit( $s['service_url'] ) . 'v1/health', array( 'timeout' => 8 ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$j = json_decode( wp_remote_retrieve_body( $r ), true );
			return $j['status'] ?? new \WP_Error( 'tdpub_health', 'Bad health response' );
		}
		$r = self::run( array( $s['python_bin'], '-s', '-B', '-m', 'tdp_convert.cli', 'status' ), 30 );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$j = self::parse_status( $r[1] );
		return $j ?: new \WP_Error( 'tdpub_health', __( 'Converter did not respond. Check the Python path and installed requirements.', 'technical-document-publisher' ) );
	}

	/**
	 * Prove that signing works WITHOUT sending a document: POST 16 bytes that are not a PDF, correctly signed.
	 * 422 (rejected as not-a-PDF) means the signature was accepted; 401 means it was not.
	 * @return true|\WP_Error
	 */
	public static function auth_probe() {
		$s      = Settings::all();
		$secret = Settings::secret();
		if ( 'http' !== $s['transport'] || ! $s['service_url'] || strlen( $secret ) < 24 ) {
			return new \WP_Error( 'tdpub_auth', __( 'Service URL or secret not configured.', 'technical-document-publisher' ) );
		}
		$body  = 'TDP-AUTH-PROBE';
		$ts    = (string) time();
		$nonce = bin2hex( random_bytes( 12 ) );
		$sig   = hash_hmac( 'sha256', $ts . '.' . $nonce . '.' . hash( 'sha256', $body ), $secret );
		$r     = wp_remote_post( trailingslashit( $s['service_url'] ) . 'v1/convert', array( 'timeout' => 15, 'body' => $body, 'reject_unsafe_urls' => false,
			'headers' => array( 'X-TDP-Timestamp' => $ts, 'X-TDP-Nonce' => $nonce, 'X-TDP-Signature' => $sig, 'X-TDP-Language' => 'auto', 'X-TDP-Engine' => 'native', 'X-TDP-OCR' => 'off' ) ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 401 === $code ) {
			return new \WP_Error( 'tdpub_auth', __( 'The service rejected the signature (HTTP 401).', 'technical-document-publisher' ) );
		}
		return in_array( $code, array( 400, 422, 500 ), true ) ? true : new \WP_Error( 'tdpub_auth', sprintf( /* translators: %d: HTTP status */ __( 'Unexpected HTTP %d from the service.', 'technical-document-publisher' ), $code ) );
	}
}
