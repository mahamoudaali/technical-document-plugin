<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Private working storage for everything that must never be web-readable: the structured IR (full text of
 * unpublished documents), converter temp/output directories and troubleshooting files.
 *
 * Fundamental concept: a web server only serves files that live under its document root, and only when no rule
 * forbids them. ".htaccess" is a *rule*, honoured by Apache alone; nginx, Caddy and IIS ignore it. The only
 * protection that works on every server is *location*: put the files where the server has no URL for them.
 *
 * Resolution order
 *   1. constant TDPUB_PRIVATE_DIR (absolute path) or filter `tdpub_private_dir`
 *   2. "<parent of ABSPATH>/tdpub-private/site-<id>-<hash>"  (outside the document root)
 *   3. the uploads folder, ONLY if a real loopback HTTP probe proves the web server denies it
 * Otherwise the plugin FAILS CLOSED: imports are refused with PRIVATE_STORAGE_UNSAFE and System Health reports FAIL.
 */
final class PrivateStorage {
	const PROBE_OPT = 'tdpub_storage_probe';

	/** @var array|null per-request memo of status() */
	private static $memo = null;

	public static function forget() {
		self::$memo = null;
	}

	private static function norm( $p ) {
		$r = realpath( $p );
		return rtrim( str_replace( '\\', '/', $r ? $r : $p ), '/' );
	}

	/** True when $path is the same as, or below, $root. */
	private static function under( $path, $root ) {
		$path = self::norm( $path );
		$root = self::norm( $root );
		return '' !== $root && ( $path === $root || 0 === strpos( $path . '/', $root . '/' ) );
	}

	/** Directories a web server may map to URLs. */
	public static function web_roots() {
		$u     = wp_upload_dir( null, false );
		$roots = array( ABSPATH, WP_CONTENT_DIR, $u['basedir'] );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$roots[] = wp_unslash( $_SERVER['DOCUMENT_ROOT'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		return array_filter( $roots );
	}

	public static function is_web_reachable_location( $path ) {
		foreach ( self::web_roots() as $r ) {
			if ( self::under( $path, $r ) ) {
				return true;
			}
		}
		return false;
	}

	private static function site_key() {
		return 'site-' . get_current_blog_id() . '-' . substr( hash( 'sha256', (string) get_option( 'siteurl' ) . ABSPATH ), 0, 8 );
	}

	private static function candidate() {
		if ( defined( 'TDPUB_PRIVATE_DIR' ) && TDPUB_PRIVATE_DIR ) {
			return array( rtrim( (string) TDPUB_PRIVATE_DIR, '/\\' ), 'configured' );
		}
		$f = apply_filters( 'tdpub_private_dir', '' );
		if ( $f ) {
			return array( rtrim( (string) $f, '/\\' ), 'configured' );
		}
		return array( apply_filters( 'tdpub_default_private_dir', dirname( rtrim( ABSPATH, '/\\' ) ) . '/tdpub-private/' . self::site_key() ), 'outside_webroot' );
	}

	private static function ensure_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			if ( ! @mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				return false;
			}
		}
		return is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Defence in depth inside a web-reachable folder. NEVER relied upon for protection (only a probe can prove it). */
	public static function write_guards( $dir ) {
		$files = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n<IfModule mod_autoindex.c>\nOptions -Indexes\n</IfModule>\n",
			'web.config' => '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>',
			'index.php'  => "<?php // Silence is golden.\n",
		);
		foreach ( $files as $n => $c ) {
			if ( ! file_exists( $dir . '/' . $n ) ) {
				@file_put_contents( $dir . '/' . $n, $c ); // phpcs:ignore
			}
		}
	}

	/**
	 * Loopback probe: write a canary into $dir, ask the web server for it WITHOUT credentials, and require a refusal.
	 * Returns array( verified(bool), http(int|string), detail ).
	 */
	private static function probe_uploads( $dir ) {
		$u = wp_upload_dir( null, false );
		if ( ! self::under( $dir, $u['basedir'] ) ) {
			return array( false, 'n/a', 'not under uploads' );
		}
		$rel    = ltrim( substr( self::norm( $dir ), strlen( self::norm( $u['basedir'] ) ) ), '/' );
		$token  = bin2hex( random_bytes( 8 ) );
		$canary = $dir . '/canary-' . $token . '.txt';
		if ( false === @file_put_contents( $canary, 'tdpub-canary-' . $token ) ) { // phpcs:ignore
			return array( false, 'n/a', 'cannot write canary' );
		}
		$url = trailingslashit( $u['baseurl'] ) . $rel . '/canary-' . $token . '.txt';
		$r   = wp_remote_get( $url, array( 'timeout' => 8, 'redirection' => 0, 'sslverify' => apply_filters( 'https_local_ssl_verify', false ), 'cookies' => array(), 'reject_unsafe_urls' => false ) );
		@unlink( $canary ); // phpcs:ignore
		if ( is_wp_error( $r ) ) {
			return array( false, 'error', $r->get_error_message() ); // cannot verify => not verified => fail closed
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		$body = (string) wp_remote_retrieve_body( $r );
		if ( false !== strpos( $body, 'tdpub-canary-' . $token ) ) {
			return array( false, $code, 'canary was readable over HTTP' );
		}
		return array( in_array( $code, array( 401, 403, 404 ), true ), $code, 'denied' );
	}

	/**
	 * @return array{ok:bool,mode:string,path:string,reason:string,probe:array|null}
	 */
	public static function status( $force_probe = false ) {
		if ( null !== self::$memo && ! $force_probe ) {
			return self::$memo;
		}
		list( $path, $mode ) = self::candidate();
		$res = array( 'ok' => false, 'mode' => 'unsafe', 'path' => $path, 'reason' => '', 'probe' => null );

		if ( ! self::is_web_reachable_location( $path ) ) {
			if ( self::ensure_dir( $path ) ) {
				$res['ok']     = true;
				$res['mode']   = $mode;
				$res['reason'] = 'outside every web-served directory';
				return self::$memo = $res;
			}
			$res['reason'] = 'the directory is outside the web root but cannot be created or written';
		} elseif ( 'configured' === $mode ) {
			$res['reason'] = 'TDPUB_PRIVATE_DIR / tdpub_private_dir points inside a web-served directory';
		}

		// Fall back to uploads only when a real HTTP probe proves denial.
		$u    = wp_upload_dir( null, false );
		$alt  = trailingslashit( $u['basedir'] ) . 'tdpub-private';
		if ( 'configured' !== $mode && self::ensure_dir( $alt ) ) {
			self::write_guards( $alt );
			$cache = get_option( self::PROBE_OPT );
			$fresh = is_array( $cache ) && ( time() - (int) ( $cache['t'] ?? 0 ) < DAY_IN_SECONDS ) && ( $cache['k'] ?? '' ) === md5( $alt . get_option( 'siteurl' ) );
			if ( ! $fresh || $force_probe ) {
				list( $ok, $http, $detail ) = self::probe_uploads( $alt );
				$cache = array( 't' => time(), 'k' => md5( $alt . get_option( 'siteurl' ) ), 'ok' => $ok, 'http' => $http, 'detail' => $detail );
				update_option( self::PROBE_OPT, $cache, false );
			}
			$res['probe'] = $cache;
			if ( ! empty( $cache['ok'] ) ) {
				$res['ok']     = true;
				$res['mode']   = 'uploads_verified';
				$res['path']   = $alt;
				$res['reason'] = 'inside uploads, but an HTTP probe confirmed the web server denies it (HTTP ' . $cache['http'] . ')';
				return self::$memo = $res;
			}
			$res['reason'] .= ( $res['reason'] ? '; ' : '' ) . 'uploads fallback not verified (' . ( $cache['detail'] ?? '' ) . ', HTTP ' . ( $cache['http'] ?? '?' ) . ')';
		}
		$res['reason'] = ( $res['reason'] ?: 'no safe private location available' ) . '. Define TDPUB_PRIVATE_DIR as a writable absolute path OUTSIDE the web root.';
		return self::$memo = $res;
	}

	public static function ready() {
		return (bool) self::status()['ok'];
	}

	public static function error() {
		return new \WP_Error( 'tdpub_private_storage_unsafe', sprintf(
			/* translators: %s: reason */
			__( 'Imports are disabled because a safe private storage location is not available: %s', 'technical-document-publisher' ), self::status()['reason'] ), array( 'status' => 503, 'code' => 'PRIVATE_STORAGE_UNSAFE', 'retryable' => false ) );
	}

	/** Absolute path of a private sub-directory (created 0700). Returns '' when storage is unsafe. */
	public static function dir( $sub = '' ) {
		$s = self::status();
		if ( ! $s['ok'] ) {
			return '';
		}
		$sub = trim( str_replace( array( '..', '\\' ), '', (string) $sub ), '/' );
		$d   = $sub ? $s['path'] . '/' . $sub : $s['path'];
		return self::ensure_dir( $d ) ? $d : '';
	}
}
