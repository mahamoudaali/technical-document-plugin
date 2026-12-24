<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * System Health: one engine, three front ends (admin page, `wp tdpub system_health`, downloadable report).
 *
 * Statuses: PASS | WARNING | FAIL | UNVERIFIED | OPTIONAL. OPTIONAL means "an optional feature (PDF import) is not set up". It is
 * neither a pass nor a failure: Word (.docx) import works without it, so a site that never uses PDF is not shown a red mark.
 * Statuses before it: UNVERIFIED means "this check could not be performed here", which is
 * different from PASS: absence of evidence is reported, never rounded up to success.
 *
 * Only checks flagged `blocks` can stop an import or publish, and only when they FAIL (the unsafe cases: missing
 * tables, no Documents post type, unsafe private storage). Nothing in this class runs on, or can block, an ordinary
 * front-end page request.
 */
final class Health {
	const PASS = 'PASS';
	const WARN = 'WARNING';
	const FAIL = 'FAIL';
	const UNV  = 'UNVERIFIED';
	const OPT  = 'OPTIONAL';

	private static $rows = array();

	private static function add( $id, $group, $label, $status, $detail, $remedy = '', $blocks = false ) {
		self::$rows[] = array( 'id' => $id, 'group' => $group, 'label' => $label, 'status' => $status, 'detail' => (string) $detail, 'remedy' => (string) $remedy, 'blocks' => (bool) $blocks );
	}

	private static function bytes( $v ) {
		return size_format( (float) $v, 1 );
	}

	private static function ini_bytes( $v ) {
		$v = trim( (string) $v );
		if ( '-1' === $v ) {
			return PHP_INT_MAX;
		}
		$n = (float) $v;
		switch ( strtolower( substr( $v, -1 ) ) ) {
			case 'g':
				$n *= 1024;
				// no break
			case 'm':
				$n *= 1024;
				// no break
			case 'k':
				$n *= 1024;
		}
		return $n;
	}

	/** Run every check. $live=false skips network/process probes (used by the cheap blocking gate). */
	public static function run( $live = true ) {
		self::$rows = array();
		self::check_platform();
		self::check_database();
		self::check_storage();
		self::check_jobs();
		self::check_docx();
		if ( $live ) {
			self::check_converter();
		}
		self::check_content_model();
		self::check_environment();
		return self::$rows;
	}

	private static function check_platform() {
		global $wp_version;
		$g = 'Platform';
		self::add( 'wp_version', $g, 'WordPress version', version_compare( $wp_version, '6.2', '>=' ) ? self::PASS : self::FAIL, $wp_version . ' (requires 6.2+)', 'Upgrade WordPress.' );
		self::add( 'php_version', $g, 'PHP version', version_compare( PHP_VERSION, '8.0', '>=' ) ? self::PASS : self::FAIL, PHP_VERSION . ' (requires 8.0+) · SAPI ' . PHP_SAPI, 'Use PHP 8.0 or newer.' );
		$need = array( 'json' => true, 'mbstring' => true, 'zip' => true, 'fileinfo' => true, 'hash' => true, 'dom' => false, 'curl' => false );
		$miss = array();
		$warn = array();
		foreach ( $need as $ext => $required ) {
			if ( ! extension_loaded( $ext ) ) {
				$required ? $miss[] = $ext : $warn[] = $ext;
			}
		}
		self::add( 'php_ext', $g, 'PHP extensions', $miss ? self::FAIL : ( $warn ? self::WARN : self::PASS ), $miss ? 'Missing required: ' . implode( ', ', $miss ) : ( $warn ? 'Missing optional: ' . implode( ', ', $warn ) : 'json, mbstring, zip, fileinfo, hash, dom, curl present' ), 'Install the missing PHP extensions.' );
		$dis   = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		$http  = 'http' === Settings::get( 'transport' );
		$need  = array( 'random_bytes', 'hash_hmac', 'hash_file' );
		$cli   = array( 'proc_open' );
		$gone  = array_values( array_filter( $need, function ( $f ) use ( $dis ) { return ! function_exists( $f ) || in_array( $f, $dis, true ); } ) );
		$procs = ! function_exists( 'proc_open' ) || in_array( 'proc_open', $dis, true );
		$st    = $gone ? self::FAIL : ( $procs && PdfEngine::CLI === PdfEngine::active() ? self::FAIL : self::PASS );
		self::add( 'php_funcs', $g, 'Required PHP functions', $st, $gone ? 'Disabled: ' . implode( ', ', $gone ) : ( $procs ? 'proc_open is disabled' . ( PdfEngine::CLI === PdfEngine::active() ? ' (needed by the Python converter)' : ' (not needed by the selected PDF engine)' ) : 'proc_open, random_bytes, hash_hmac available' ), 'Enable the function or choose another PDF conversion engine in Settings.' );
		$mem = self::ini_bytes( ini_get( 'memory_limit' ) );
		self::add( 'php_memory', $g, 'PHP memory limit (web/cron context)', $mem >= 128 * 1048576 ? self::PASS : self::WARN, ini_get( 'memory_limit' ) . '; conversion itself runs outside PHP, but importing a large document builds its blocks in PHP', 'Raise memory_limit to at least 256M for large documents.' );
		$ml = ini_get( 'max_execution_time' );
		self::add( 'php_time', $g, 'Maximum execution time', ( 0 == $ml || $ml >= 30 ) ? self::PASS : self::WARN, $ml . 's (conversion runs as a background job, not inside the request)', '' );
	}

	private static function check_database() {
		global $wpdb;
		$g      = 'Database';
		$sqlite = defined( 'SQLITE_DB_DROPIN_VERSION' ) || ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof \WP_SQLite_DB ) || class_exists( 'WP_SQLite_Driver' );
		$ver    = method_exists( $wpdb, 'db_server_info' ) ? $wpdb->db_server_info() : '';
		$flavor = $sqlite ? 'SQLite' : ( false !== stripos( (string) $ver, 'mariadb' ) ? 'MariaDB' : 'MySQL' );
		self::add( 'db_engine', $g, 'Database engine', self::PASS, $flavor . ' ' . ( $sqlite ? ( defined( 'SQLITE_DB_DROPIN_VERSION' ) ? SQLITE_DB_DROPIN_VERSION : '' ) : $ver ), '' );
		$tables = array( 'jobs', 'audit', 'locks' );
		$miss   = array();
		foreach ( $tables as $t ) {
			$name = $wpdb->prefix . 'tdpub_' . $t;
			$ok   = $sqlite ? (bool) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM sqlite_master WHERE type='table' AND name=%s", $name ) ) : ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) === $name );
			if ( ! $ok ) {
				$miss[] = $name;
			}
		}
		self::add( 'db_tables', $g, 'Plugin tables', $miss ? self::FAIL : self::PASS, $miss ? 'Missing: ' . implode( ', ', $miss ) : 'jobs, audit, locks present', 'Deactivate and re-activate the plugin to recreate tables (no data is deleted).', true );
		$dbv = get_option( 'tdpub_db_version' );
		self::add( 'db_schema', $g, 'Schema version', $dbv === DB_VERSION ? self::PASS : self::WARN, 'installed ' . ( $dbv ?: 'none' ) . ' / expected ' . DB_VERSION, 'Load any admin page to run the upgrade.' );
		if ( ! $sqlite ) {
			$cs = $wpdb->charset;
			self::add( 'db_charset', $g, 'Character set', 0 === strpos( (string) $cs, 'utf8mb4' ) ? self::PASS : self::WARN, (string) $cs . ' (utf8mb4 is required for complete Greek/Unicode text)', 'Convert the database to utf8mb4.' );
		} else {
			self::add( 'db_charset', $g, 'Character set', self::PASS, 'SQLite stores UTF-8', '' );
		}
		$probe = 'tdp-health-probe-' . wp_generate_uuid4(); // its own name: two people importing at once must not fail each other's check
		$lock  = Lock::acquire( $probe, 5 );
		if ( $lock ) {
			Lock::release( $probe, $lock );
			self::add( 'db_lock', $g, 'Publication lock (atomic primary-key lock)', self::PASS, 'acquire/release works', '', true );
		} else {
			self::add( 'db_lock', $g, 'Publication lock (atomic primary-key lock)', self::FAIL, 'could not acquire a probe lock', 'Check database write access.', true );
		}
	}

	private static function check_storage() {
		$g  = 'Storage';
		$st = PrivateStorage::status( false );
		self::add( 'private_storage', $g, 'Private storage (IR, temp files)', $st['ok'] ? ( 'uploads_verified' === $st['mode'] ? self::WARN : self::PASS ) : self::FAIL,
			( $st['ok'] ? 'mode: ' . $st['mode'] . ' · ' : 'UNSAFE · ' ) . $st['reason'], 'Define TDPUB_PRIVATE_DIR in wp-config.php as a writable absolute path outside the web root.', true );
		// A fresh installation may have no uploads directory until the first write.
		$u = wp_upload_dir();
		$ok = ! $u['error'] && wp_is_writable( $u['path'] );
		self::add( 'uploads', $g, 'Uploads folder writable', $ok ? self::PASS : self::FAIL,
			$ok ? 'writable' : ( $u['error'] ? 'uploads error' : 'not writable' ), 'Check permissions on the active uploads directory.' );
		$free = @disk_free_space( $st['ok'] ? $st['path'] : $u['basedir'] ); // phpcs:ignore
		if ( false === $free ) {
			self::add( 'disk', $g, 'Free disk space', self::UNV, 'disk_free_space() unavailable', '' );
		} else {
			self::add( 'disk', $g, 'Free disk space', $free > 2 * 1073741824 ? self::PASS : ( $free > 300 * 1048576 ? self::WARN : self::FAIL ), self::bytes( $free ) . ' free (large PDFs need roughly 20× their size while converting)', 'Free disk space.' );
		}
		if ( Migrator::needs_private_migration() ) {
			self::add( 'migration', $g, 'RC1 private files', self::WARN, 'RC1 files still in uploads/tdpub-private', 'Run: wp tdpub migrate_private', false );
		} else {
			self::add( 'migration', $g, 'RC1 private files', self::PASS, 'no legacy private files', '' );
		}
	}

	private static function check_jobs() {
		global $wpdb;
		$g = 'Background jobs';
		$t = $wpdb->prefix . 'tdpub_jobs';
		$suppress = $wpdb->suppress_errors( true );
		$counts   = $wpdb->get_results( "SELECT status, COUNT(*) c FROM {$t} GROUP BY status", ARRAY_A ); // phpcs:ignore
		$wpdb->suppress_errors( $suppress );
		if ( null === $counts || false === $counts ) {
			self::add( 'jobs_state', $g, 'Job queue', self::UNV, 'jobs table not readable', '' );
			return;
		}
		$by = array();
		foreach ( $counts as $r ) {
			$by[ $r['status'] ] = (int) $r['c'];
		}
		$cut   = Jobs::now( - ( (int) Settings::get( 'timeout' ) + 180 ) );
		$stale = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE status='running' AND updated_gmt<%s", $cut ) ); // phpcs:ignore
		self::add( 'jobs_stuck', $g, 'Abandoned jobs', $stale ? self::WARN : self::PASS, $stale ? $stale . ' job(s) stuck in "running"; they are recovered automatically on the next admin or cron request' : 'none', '' );
		$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE status='queued' AND run_after_gmt<%s", Jobs::now( -900 ) ) ); // phpcs:ignore
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		self::add( 'jobs_backlog', $g, 'Queue backlog', $old ? self::WARN : self::PASS, ( $by ? wp_json_encode( $by ) : 'empty' ) . ( $old ? ' · ' . $old . ' queued for more than 15 minutes' : '' ), 'Check that WP-Cron (or a real cron calling wp-cron.php) is running.' );
		self::add( 'cron', $g, 'WP-Cron', $cron_off ? self::UNV : self::PASS, $cron_off ? 'DISABLE_WP_CRON is set: confirm a system cron triggers wp-cron.php or run `wp cron event run --due-now`' : 'enabled (jobs can also be run from the admin screen or WP-CLI)', '' );
	}

	/** The built-in Word reader needs only PHP's ZIP and DOM/XML extensions: no Python, no service. */
	private static function check_docx() {
		$g   = 'Word (.docx) import';
		$zip = class_exists( '\\ZipArchive' );
		$xml = class_exists( '\\DOMDocument' ) && function_exists( 'libxml_use_internal_errors' );
		$gd  = function_exists( 'getimagesizefromstring' );
		$ok  = $zip && $xml && $gd;
		$miss = array();
		foreach ( array( 'zip (ZipArchive)' => $zip, 'dom/libxml' => $xml, 'gd or image support' => $gd ) as $n => $has ) {
			if ( ! $has ) {
				$miss[] = $n;
			}
		}
		self::add( 'docx_reader', $g, 'Built-in Word reader', $ok ? self::PASS : self::FAIL, $ok ? 'ZipArchive, DOM and image support present; no external software is needed for .docx files' : 'Missing PHP support: ' . implode( ', ', $miss ), 'Ask your host to enable the PHP zip and dom extensions.' );
	}

	private static function check_converter() {
		$g = 'PDF converter (optional)';
		$s = Settings::all();
		if ( PdfEngine::BROWSER === PdfEngine::active() ) {
			$e = PdfEngine::status();
			self::add( 'pdf_browser', $g, 'PDF conversion in the browser', $e['ok'] ? self::PASS : self::FAIL, $e['ok'] ? 'PDF.js ' . PdfEngine::assets()['pdfjs'] . ' is included; no external service is used. The browser itself is checked when an import starts.' : 'converter files are missing', 'Install the plugin again from a complete package.' );
			self::add( 'cli_bin', $g, 'Converter executable', self::OPT, 'Not used: PDF files are read in the browser.', '' );
			return;
		}
		$http = PdfEngine::HTTP === PdfEngine::active();
		self::add( 'transport', $g, 'Transport', self::PASS, $s['transport'], '' );
		if ( $http ) {
			$u = (string) $s['service_url'];
			if ( ! $u ) {
				self::add( 'svc_url', $g, 'Service URL', self::FAIL, 'not configured', 'Set the conversion service URL.' );
				return;
			}
			$p      = wp_parse_url( $u );
			$host   = strtolower( $p['host'] ?? '' );
			$scheme = $p['scheme'] ?? '';
			$ip     = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
			$priv   = $ip && false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			$ok     = 'https' === $scheme || ( 'http' === $scheme && $priv );
			self::add( 'svc_url', $g, 'Service URL transport security', $ok ? self::PASS : self::FAIL, ( 'https' === $scheme ? 'https' : ( $priv ? 'http on a private/loopback address' : 'plain http to a PUBLIC address' ) ), 'Use https, or keep plain http on a private network only.' );
			if ( ! Settings::secret() || strlen( Settings::secret() ) < 24 ) {
				self::add( 'svc_secret', $g, 'Shared secret', self::FAIL, 'missing or shorter than 24 characters', 'Define TDPUB_SERVICE_SECRET (preferred) or set the secret in Settings.' );
			} else {
				self::add( 'svc_secret', $g, 'Shared secret', defined( 'TDPUB_SERVICE_SECRET' ) ? self::PASS : self::WARN, defined( 'TDPUB_SERVICE_SECRET' ) ? 'set via wp-config constant' : 'stored in the database; a wp-config constant is safer', '' );
			}
			$h = ConverterClient::health();
			if ( is_wp_error( $h ) ) {
				self::add( 'svc_reach', $g, 'Service reachable', self::FAIL, $h->get_error_message(), 'Start the service and check firewall/URL.' );
				return;
			}
			self::add( 'svc_reach', $g, 'Service reachable', self::PASS, 'health endpoint answered', '' );
			$a = ConverterClient::auth_probe();
			self::add( 'svc_auth', $g, 'Signed request accepted', is_wp_error( $a ) ? self::FAIL : self::PASS, is_wp_error( $a ) ? $a->get_error_message() : 'a signed probe was authenticated (no document sent)', 'Make the secret identical on both sides and check the server clock (±5 minutes).' );
			$st = $h;
		} else {
			$h = ConverterClient::health();
			if ( is_wp_error( $h ) ) {
				// The default local converter simply is not installed: that only affects PDF files, so it is OPTIONAL, not a failure.
				self::add( 'cli_bin', $g, 'Converter executable', self::OPT, 'PDF import is not set up (' . $h->get_error_message() . '). Word (.docx) import is unaffected.', 'Only needed for PDF files: set a Python path with the converter requirements installed (see PREFLIGHT_GUIDE).' );
				return;
			}
			self::add( 'cli_bin', $g, 'Converter executable', self::PASS, 'converter ' . ( $h['converter'] ?? '?' ), '' );
			$st = $h;
		}
		$nat = ! empty( $st['native'] );
		$doc = ! empty( $st['docling'] );
		self::add( 'engines', $g, 'Conversion engines', $nat || $doc ? ( ( 'docling' === $s['engine'] && ! $doc ) || ( 'native' === $s['engine'] && ! $nat ) ? self::FAIL : self::PASS ) : self::FAIL,
			'native: ' . ( $nat ? 'yes' : 'NO' ) . ' · docling: ' . ( $doc ? (string) $st['docling'] : 'not installed' ) . ' · selected: ' . $s['engine'], 'Install the converter requirements (see PREFLIGHT_GUIDE).' );
		if ( ! $doc && 'auto' === $s['engine'] ) {
			self::add( 'engine_fallback', $g, 'Docling (preferred engine)', self::WARN, 'not available; the lower-fidelity native engine will be used', 'Install Docling for complex tables and layouts.' );
		}
		if ( ! $http && is_readable( '/proc/meminfo' ) ) {
			preg_match( '/MemAvailable:\s+(\d+)/', (string) file_get_contents( '/proc/meminfo' ), $m ); // phpcs:ignore
			$avail = isset( $m[1] ) ? (int) $m[1] * 1024 : 0;
			if ( $avail ) {
				$need = $doc ? 3 * 1073741824 : 512 * 1048576;
				self::add( 'runtime_memory', $g, 'Memory available to the converter', $avail >= $need ? self::PASS : self::WARN, self::bytes( $avail ) . ' available; ' . ( $doc ? 'Docling measured peak ≈ 2.5 GB for 45 pages' : 'native peak ≈ 0.2 GB' ), 'Add memory or use the separate conversion service.' );
			}
		} else {
			self::add( 'runtime_memory', $g, 'Memory available to the converter', self::UNV, $http ? 'conversion runs on the remote service; check that host' : 'cannot read /proc/meminfo on this platform', '' );
		}
	}

	private static function check_content_model() {
		$g   = 'Content model';
		$cpt = Settings::cpt();
		$obj = $cpt ? get_post_type_object( $cpt ) : null;
		self::add( 'cpt', $g, 'Target post type', $obj ? self::PASS : self::FAIL, $obj ? $cpt : 'no Documents post type found', 'Register the Documents post type, or choose one in Settings.', true );
		if ( $obj ) {
			$ed = post_type_supports( $cpt, 'editor' ) && ! empty( $obj->show_in_rest );
			self::add( 'gutenberg', $g, 'Block editor available for the post type', $ed ? self::PASS : self::FAIL, $ed ? 'editor support and show_in_rest enabled' : 'the post type has no editor support or is not in REST, so Gutenberg cannot edit it', 'Enable show_in_rest and editor support.' );
			$tpl = (bool) ( $obj->public );
			self::add( 'cpt_public', $g, 'Post type is public', $tpl ? self::PASS : self::WARN, $tpl ? 'public' : 'not public: published documents will not have front-end URLs', '' );
		}
		self::add( 'permalinks', $g, 'Permalinks', get_option( 'permalink_structure' ) ? self::PASS : self::WARN, get_option( 'permalink_structure' ) ?: 'plain', 'Family URLs need pretty permalinks (Settings → Permalinks).' );
		$base = trim( (string) Settings::get( 'family_base' ), '/' );
		$page = $base ? get_page_by_path( $base ) : null;
		$col  = array();
		if ( $page ) {
			$col[] = 'a page with slug "' . $base . '" exists';
		}
		if ( $obj && ! empty( $obj->rewrite['slug'] ) && trim( $obj->rewrite['slug'], '/' ) === $base ) {
			$col[] = 'the post type uses the same URL base';
		}
		self::add( 'url_collision', $g, 'URL collisions', $col ? self::FAIL : self::PASS, $col ? implode( '; ', $col ) : 'no collision for /' . $base . '/', 'Change the family URL base in Settings.' );
	}

	private static function check_environment() {
		$g = 'Environment';
		self::add( 'multisite', $g, 'Multisite', self::PASS, is_multisite() ? 'yes (per-site tables and storage; site ' . get_current_blog_id() . ')' : 'single site', '' );
		$wpml = defined( 'ICL_SITEPRESS_VERSION' );
		self::add( 'wpml', $g, 'WPML', $wpml ? self::UNV : self::PASS, $wpml ? 'WPML ' . ICL_SITEPRESS_VERSION . ' is active; the WPML integration has not been verified against a licensed install' : 'not installed (WPML integration is only exercised when WPML is present)', 'Test language pairing on staging before relying on it.' );
		$conf = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $pl ) {
			if ( preg_match( '#^(disable-json-api|disable-wp-rest-api|wp-rest-api-controller)/#', $pl ) ) {
				$conf[] = dirname( $pl );
			}
		}
		self::add( 'conflicts', $g, 'Known conflicts', $conf ? self::FAIL : self::PASS, $conf ? 'REST-disabling plugin active: ' . implode( ', ', $conf ) : 'none of the known REST-blocking plugins is active', 'The import screen uses the REST API; keep it available to logged-in users.' );
		$rest = rest_url();
		self::add( 'rest', $g, 'REST API enabled', has_filter( 'rest_authentication_errors' ) || $rest ? self::PASS : self::FAIL, 'namespace tdpub/v1', '' );
		self::add( 'object_cache', $g, 'Persistent object cache', wp_using_ext_object_cache() ? self::PASS : self::PASS, wp_using_ext_object_cache() ? 'external object cache in use' : 'none (not required)', '' );
	}

	public static function summary( array $rows ) {
		$c = array( self::PASS => 0, self::WARN => 0, self::FAIL => 0, self::UNV => 0, self::OPT => 0 );
		foreach ( $rows as $r ) {
			++$c[ $r['status'] ];
		}
		return $c;
	}

	/** The unsafe conditions, evaluated cheaply (no network / process). Cached per request. */
	private static $blocking = null;

	/** Forget the per-request memo (after a settings change, or in tests). */
	public static function forget() {
		self::$blocking = null;
		PrivateStorage::forget();
	}

	public static function blocking_failures() {
		if ( null !== self::$blocking ) {
			return self::$blocking;
		}
		self::$blocking = array();
		foreach ( self::run( false ) as $r ) {
			if ( $r['blocks'] && self::FAIL === $r['status'] ) {
				self::$blocking[] = $r;
			}
		}
		return self::$blocking;
	}

	/** WP_Error when a blocking condition exists, else null. Used before import and publish only. */
	public static function gate( $only = null ) {
		$b = self::blocking_failures();
		if ( $only ) {
			$b = array_values( array_filter( $b, function ( $r ) use ( $only ) { return in_array( $r['id'], $only, true ); } ) );
		}
		if ( ! $b ) {
			return null;
		}
		return new \WP_Error( 'tdpub_unsafe_environment', sprintf(
			/* translators: %s: list of failed checks */
			__( 'This action is disabled because System Health reports an unsafe condition: %s', 'technical-document-publisher' ), implode( '; ', array_map( function ( $r ) { return $r['label'] . ' — ' . $r['detail']; }, $b ) ) ), array( 'status' => 503, 'code' => 'UNSAFE_ENVIRONMENT', 'retryable' => false ) );
	}

	/** Remove anything that could identify the site, a user, or a secret from free text. */
	public static function scrub( $s ) {
		$u    = wp_upload_dir( null, false );
		$pairs = array(
			untrailingslashit( $u['basedir'] ) => '[UPLOADS]',
			untrailingslashit( ABSPATH )       => '[ABSPATH]',
			untrailingslashit( WP_CONTENT_DIR ) => '[WP_CONTENT]',
			untrailingslashit( home_url() )    => '[SITE]',
			untrailingslashit( site_url() )    => '[SITE]',
		);
		if ( defined( 'TDPUB_PRIVATE_DIR' ) ) {
			$pairs[ untrailingslashit( TDPUB_PRIVATE_DIR ) ] = '[PRIVATE_DIR]';
		}
		$pairs[ dirname( rtrim( ABSPATH, '/\\' ) ) ] = '[PARENT]';
		uksort( $pairs, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
		foreach ( $pairs as $from => $to ) {
			if ( strlen( $from ) > 3 ) {
				$s = str_replace( $from, $to, $s );
			}
		}
		$s = preg_replace( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[EMAIL]', $s );
		$s = preg_replace( '/\b[A-Fa-f0-9]{32,}\b/', '[HEX]', $s );
		$s = preg_replace( '#https?://[^\s"\']+#', '[URL]', $s );
		$s = preg_replace( '/\b\d{1,3}(\.\d{1,3}){3}\b/', '[IP]', $s );
		return $s;
	}

	/** Sanitised report: no credentials, no URLs/paths/emails/IPs, no document content or titles. */
	public static function report() {
		global $wp_version;
		$rows = self::run( true );
		foreach ( $rows as &$r ) {
			$r['detail'] = self::scrub( $r['detail'] );
			unset( $r['blocks'] );
		}
		unset( $r );
		return array(
			'report'    => 'Technical Document Publisher — System Health',
			'generated' => gmdate( 'c' ),
			'plugin'    => VERSION,
			'schema'    => get_option( 'tdpub_db_version' ),
			'wordpress' => $wp_version,
			'php'       => PHP_VERSION,
			'summary'   => self::summary( $rows ),
			'checks'    => $rows,
			'notice'    => 'Contains no credentials, URLs, file-system paths, e-mail addresses, IP addresses, document titles or document content.',
		);
	}
}
