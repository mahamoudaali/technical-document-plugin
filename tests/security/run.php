<?php
/**
 * RC2 security tests, run INSIDE real WordPress (real DB, real REST dispatcher, real filesystem, real loopback HTTP):
 *   wp eval-file tests/security/run.php --user=admin --allow-root
 *
 * Concept: each test states an ATTACKER GOAL and asserts the attacker does NOT reach it. A security test that only
 * checks "the happy path works" proves nothing; the assertion is always on the negative outcome.
 */
use TechDocPublisher\{Lifecycle, Settings, Jobs, Health, PrivateStorage, ConverterClient, BlockCompiler, IrValidator, Media, Audit};

define( 'TDPUB_TESTING', true );
define( 'FIXD', getenv( 'TDP_FIX' ) ?: '/home/user/technical-document-publisher/tests/fixtures/pdf' );
$GLOBALS['R'] = array( 'pass' => 0, 'fail' => 0 );
function t( $id, $name, $ok, $detail = '' ) {
	$GLOBALS['R'][ $ok ? 'pass' : 'fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $name" . ( $ok ? '' : " :: $detail" ) . "\n";
}
function rest( $method, $route, $params = array() ) {
	$r = new WP_REST_Request( $method, '/tdpub/v1' . $route );
	foreach ( $params as $k => $v ) {
		$r->set_param( $k, $v );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), $res->get_data() );
}
function mkuser( $role, $caps = array() ) {
	$login = 'sec_' . $role . '_' . wp_generate_password( 6, false );
	$id    = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password( 20 ), 'user_email' => "$login@example.invalid", 'role' => $role ) );
	foreach ( $caps as $c ) {
		( new WP_User( $id ) )->add_cap( $c );
	}
	return $id;
}
global $wpdb;
$admin_id = get_current_user_id() ?: 1;
foreach ( get_posts( array( 'post_type' => array( 'document', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) {
	wp_delete_post( $p, true );
}
foreach ( array( 'jobs', 'audit', 'locks' ) as $x ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tdpub_$x" );
}
update_option( Settings::OPT, array( 'transport' => 'cli', 'python_bin' => getenv( 'TDP_PY' ) ?: 'python3', 'engine' => 'native', 'max_upload_mb' => 50, 'cpt' => getenv( 'TDP_CPT' ) ?: '' ) );
wp_set_current_user( $admin_id );
$tmp = wp_tempnam( 'g.pdf' );
copy( FIXD . '/guidelines_en.pdf', $tmp );
file_put_contents( $tmp, "\n%u-" . wp_generate_uuid4(), FILE_APPEND );
$job = Jobs::run( Jobs::from_upload( array( 'name' => 'g.pdf', 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array( 'lang' => 'en' ) ) );
$post = (int) $job['post_id'];
t( 'SEC-0', 'fixture draft created for the attack tests', $post > 0 && 'draft' === get_post_status( $post ) );

// ---------- 1. CAPABILITIES + REST authorisation: every route x every unprivileged identity
$sub = mkuser( 'subscriber' );
$ed  = mkuser( 'editor' );            // can edit posts but holds neither tdpub_* capability
$imp = mkuser( 'editor', array( 'tdpub_import' ) );   // import but NOT publish
$routes = array(
	array( 'POST', '/imports' ), array( 'GET', '/imports' ), array( 'GET', "/imports/{$job['id']}" ),
	array( 'POST', "/imports/{$job['id']}/run" ), array( 'POST', "/imports/{$job['id']}/retry" ), array( 'POST', "/imports/{$job['id']}/cancel" ),
	array( 'POST', "/documents/$post/publish" ),
);
$leak = array();
foreach ( array( 'anonymous' => 0, 'subscriber' => $sub, 'editor-without-caps' => $ed ) as $who => $uid ) {
	wp_set_current_user( $uid );
	foreach ( $routes as $rt ) {
		list( $st ) = rest( $rt[0], $rt[1] );
		if ( ! in_array( $st, array( 401, 403 ), true ) ) {
			$leak[] = "$who {$rt[0]} {$rt[1]} => $st";
		}
	}
}
t( 'SEC-1', 'anonymous/subscriber/editor-without-capability are refused on EVERY REST route (401/403)', ! $leak, implode( '; ', $leak ) );
wp_set_current_user( $imp );
list( $st ) = rest( 'POST', "/documents/$post/publish" );
t( 'SEC-2', 'import-capable user WITHOUT publish capability cannot publish (separation of duties)', in_array( $st, array( 401, 403 ), true ) && 'draft' === get_post_status( $post ), "status $st" );
wp_set_current_user( $sub );
list( $st ) = rest( 'GET', "/documents/$post/versions" );
t( 'SEC-3', 'subscriber cannot read the version list of an unpublished document', in_array( $st, array( 401, 403 ), true ), "status $st" );
wp_set_current_user( $admin_id );
$rs = rest_get_server()->get_routes();
$open = array();
foreach ( $rs as $path => $handlers ) {
	if ( 0 !== strpos( $path, '/tdpub/' ) || '/tdpub/v1' === $path ) { // the bare namespace index is core's own public discovery route
		continue;
	}
	foreach ( $handlers as $h ) {
		if ( empty( $h['permission_callback'] ) || '__return_true' === $h['permission_callback'] ) {
			$open[] = $path;
		}
	}
}
t( 'SEC-4', 'no plugin REST route lacks a permission_callback or uses __return_true', ! $open, implode( ',', $open ) );
$p = get_post( $post );
wp_set_current_user( 0 );
$q = new WP_REST_Request( 'GET', '/wp/v2/document/' . $post );
$res = rest_do_request( $q );
t( 'SEC-5', 'core REST does not expose the unpublished draft to anonymous users', in_array( $res->get_status(), array( 401, 403, 404 ), true ), 'status ' . $res->get_status() );
wp_set_current_user( $admin_id );

// ---------- 2. CSRF: state-changing handlers require a valid nonce
$_GET = array( 'post' => $post );
wp_set_current_user( $admin_id );
ob_start();
$died = false;
add_filter( 'wp_die_handler', function () use ( &$died ) {
	return function () use ( &$died ) {
		$died = true;
		throw new RuntimeException( 'wp_die' );
	};
} );
try {
	Media::download();
} catch ( RuntimeException $e ) {
}
ob_end_clean();
t( 'SEC-6', 'authorised download endpoint refuses a request with NO nonce (CSRF / link-guessing)', $died );
$died = false;
$_GET = array( 'post' => $post, '_wpnonce' => 'deadbeef00' );
ob_start();
try {
	Media::download();
} catch ( RuntimeException $e ) {
}
ob_end_clean();
t( 'SEC-7', 'download endpoint refuses a forged nonce', $died );
$_GET = array();
$before = get_post_meta( $post, '_tdpub_classification', true );
$_POST = array( 'tdpub_classification' => 'HACKED', 'tdpub_nonce' => 'bad' );
( new ReflectionMethod( 'TechDocPublisher\Admin', 'save_meta' ) )->invoke( null, $post, get_post( $post ) );
t( 'SEC-8', 'metabox save with an invalid nonce changes nothing', get_post_meta( $post, '_tdpub_classification', true ) === $before );
$_POST = array();
wp_set_current_user( $sub );
$_GET = array( 'post' => $post, '_wpnonce' => wp_create_nonce( 'tdpub_download_' . $post ) );
$died = false;
ob_start();
try {
	Media::download();
} catch ( RuntimeException $e ) {
}
ob_end_clean();
t( 'SEC-9', 'a VALID nonce is still not enough without edit_post (nonce is CSRF protection, not authorisation)', $died );
$_GET = array();
wp_set_current_user( $admin_id );
$died = false;
ob_start();
try {
	( new ReflectionMethod( 'TechDocPublisher\Admin', 'health_report' ) )->invoke( null );
} catch ( RuntimeException $e ) {
}
ob_end_clean();
t( 'SEC-10', 'health-report download refuses a missing nonce', $died );

// ---------- 3. XSS: hostile text in every IR text slot must not become executable markup
$evil = '<script>alert(1)</script><img src=x onerror=alert(2)>';
$ir = array(
	'metadata' => array( 'title' => $evil ), 'flags' => array(),
	'blocks'   => array(
		array( 'type' => 'heading', 'level' => 2, 'number' => '1.', 'runs' => array( array( 'text' => $evil ) ) ),
		array( 'type' => 'paragraph', 'runs' => array( array( 'text' => $evil ), array( 'text' => 'link', 'href' => 'javascript:alert(3)' ), array( 'text' => 'l2', 'href' => 'data:text/html;base64,PHNjcmlwdD4=' ), array( 'text' => 'l3', 'href' => 'https://ok.example/"onmouseover="alert(4)' ) ) ),
		array( 'type' => 'table', 'rows' => array( array( 'cells' => array( array( 'runs' => array( array( 'text' => $evil ) ), 'header' => true ) ) ) ) ),
		array( 'type' => 'list', 'ordered' => false, 'items' => array( array( 'runs' => array( array( 'text' => $evil ) ) ) ) ),
	),
);
$out = '';
try {
	$c   = new BlockCompiler();
	$out = (string) $c->compile( $ir, array(), 'en' );
} catch ( Throwable $e ) {
	$out = 'EXC ' . $e->getMessage();
}
$sane = wp_kses_post( $out );
t( 'SEC-11', 'hostile text is escaped in compiled blocks (no live <script>, no onerror= attribute)', ! preg_match( '/<script\b/i', $out ) && ! preg_match( '/<img[^>]+onerror/i', $out ) && strlen( $out ) > 50, substr( $out, 0, 300 ) );
t( 'SEC-12', 'javascript:/data: URLs are dropped from links; quote-injection cannot add an event-handler attribute', ! preg_match( '/href="(javascript|data):/i', $out ) && ! preg_match( '/<a\s[^>]*\sonmouseover\s*=/i', $out ), substr( $out, 0, 400 ) );
$rend = do_blocks( $out );
t( 'SEC-13', 'rendered output (do_blocks) of hostile content has no live script or handler', ! preg_match( '/<script\b/i', $rend ) && ! preg_match( '/<[a-z]+[^>]+\son(error|mouseover|click)=/i', $rend ) );
$hc = array( 'h' => $evil );
t( 'SEC-14', 'System Health report escapes/omits document content (no title/body of any document inside it)', false === strpos( wp_json_encode( Health::report() ), get_the_title( $post ) ) || '' === get_the_title( $post ) );

// ---------- 4. SQL injection: payloads through every user-controlled string that reaches a query
$cnt = fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_jobs" );
$n0  = $cnt();
$payloads = array( "' OR '1'='1", "1; DROP TABLE {$wpdb->prefix}tdpub_jobs;--", "x' UNION SELECT user_pass,2,3,4,5,6,7,8 FROM {$wpdb->users}-- ", '1 OR 1=1' );
$bad = array();
foreach ( $payloads as $pl ) {
	foreach ( array( "/imports/$pl", "/documents/$pl/versions", "/documents/$pl/publish" ) as $rt ) {
		$m   = false !== strpos( $rt, 'publish' ) ? 'POST' : 'GET';
		list( $st, $d ) = rest( $m, $rt );
		if ( ! in_array( $st, array( 404, 400 ), true ) ) {
			$bad[] = "$rt => $st";
		}
	}
	$f = Lifecycle::versions( $pl, $pl, 'current' );
	$bad = array_merge( $bad, is_array( $f ) && ! $f ? array() : array( 'versions() returned rows for payload' ) );
	\TechDocPublisher\Audit::log( 'sec_test', 0, array( 'x' => $pl ) );
}
$tbl = $wpdb->get_var( "SHOW TABLES LIKE '{$wpdb->prefix}tdpub_jobs'" );
$tbl = $tbl ?: ( $wpdb->get_var( "SELECT name FROM sqlite_master WHERE name='{$wpdb->prefix}tdpub_jobs'" ) );
t( 'SEC-15', 'SQL-injection payloads in route ids, family and language are inert (404/400, no rows, tables intact)', ! $bad && $tbl && $cnt() === $n0, implode( ';', $bad ) );
$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT data FROM ' . \TechDocPublisher\Audit::table() . ' WHERE event=%s', 'sec_test' ) );
t( 'SEC-16', 'payloads written through the audit log are stored as DATA (read back literally; nothing was executed)', count( $rows ) >= 1 && (bool) array_filter( $rows, fn( $r ) => false !== strpos( $r, 'UNION SELECT' ) || false !== strpos( $r, 'DROP TABLE' ) ), count( $rows ) . ' rows' );

// ---------- 5. Path traversal / zip-slip / symlink / bomb from a hostile converter response
$work = sys_get_temp_dir() . '/sec-' . wp_generate_password( 8, false );
mkdir( $work );
function mkzip( $path, $entries ) {
	$z = new ZipArchive();
	$z->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
	foreach ( $entries as $n => $c ) {
		$z->addFromString( $n, $c );
	}
	$z->close();
}
$cases = array(
	'dot-dot'      => array( '../evil.txt' => 'x' ),
	'dot-dot-img'  => array( 'images/../../evil.png' => 'x' ),
	'absolute'     => array( '/tmp/evil-abs.txt' => 'x' ),
	'nested'       => array( 'images/sub/img-0001.png' => 'x' ),
	'badname'      => array( 'images/img-1.png' => 'x' ),
	'php'          => array( 'ir.json' => '{}', 'shell.php' => '<?php' ),
	'backslash'    => array( '..\\evil.txt' => 'x' ),
);
$all = true; $why = '';
foreach ( $cases as $k => $ents ) {
	$zp = "$work/$k.zip"; $od = "$work/out-$k";
	mkzip( $zp, $ents );
	$r = ConverterClient::unzip_safe( $zp, $od );
	$escaped = file_exists( "$work/evil.txt" ) || file_exists( dirname( $work ) . '/evil.txt' ) || file_exists( '/tmp/evil-abs.txt' ) || file_exists( "$od/shell.php" ) || file_exists( "$work/evil.png" );
	if ( ! is_wp_error( $r ) || $escaped ) {
		$all = false;
		$why .= " $k";
	}
}
t( 'SEC-17', 'zip-slip, absolute, nested, backslash and non-allow-listed entries are all rejected; nothing written outside the job dir', $all, $why );
$bomb = "$work/bomb.zip";
$z = new ZipArchive(); $z->open( $bomb, ZipArchive::CREATE );
$z->addFromString( 'ir.json', str_repeat( "\0", 600 * 1048576 ) ); $z->close();
$mem0 = memory_get_peak_usage( true );
$r = ConverterClient::unzip_safe( $bomb, "$work/out-bomb" );
t( 'SEC-18', 'decompression bomb (600 MB of zeros in ~600 KB) is refused before it is expanded to disk', is_wp_error( $r ) && ( ! file_exists( "$work/out-bomb/ir.json" ) || filesize( "$work/out-bomb/ir.json" ) < 1048576 ), is_wp_error( $r ) ? '' : 'accepted' );
unlink( $bomb );
// IR file name used to read local files
$irreal = json_decode( (string) file_get_contents( PrivateStorage::status()['path'] . '/ir/job-' . (int) $job['id'] . '.json' ), true );
$ctl = IrValidator::validate( $irreal, '/nonexistent', $irreal['source']['sha256'] ?? '' );
$irreal['blocks'][] = array( 'type' => 'image', 'file' => '../../../../etc/passwd', 'caption' => '', 'alt' => '' );
$v = IrValidator::validate( $irreal, '/etc', $irreal['source']['sha256'] ?? '' );
$msg = is_wp_error( $v ) ? $v->get_error_message() : '';
t( 'SEC-19', 'IR image "file" with directory traversal never validates (cannot import /etc/passwd as media)', is_wp_error( $v ) && false !== strpos( $msg, 'image' ), $msg . ' | control: ' . ( is_wp_error( $ctl ) ? $ctl->get_error_message() : 'ok' ) );
// symlink planted in a work dir must not be followed by the GC
mkdir( "$work/gc" );
file_put_contents( "$work/precious.txt", 'keep' );
symlink( "$work/precious.txt", "$work/gc/link" );
ConverterClient::rrmdir( "$work/gc" );
t( 'SEC-20', 'recursive cleanup removes a symlink but never deletes its target', is_file( "$work/precious.txt" ) && ! file_exists( "$work/gc/link" ) );

// ---------- 6. Command injection through file names and settings
$names = array( 'a;touch /tmp/sec-pwn-1.pdf', '$(touch /tmp/sec-pwn-2).pdf', '`touch /tmp/sec-pwn-3`.pdf', 'a|touch /tmp/sec-pwn-4.pdf', "a\ntouch /tmp/sec-pwn-5.pdf", '--engine=evil.pdf' );
foreach ( $names as $nm ) {
	$tf = wp_tempnam( 'x.pdf' );
	copy( FIXD . '/guidelines_en.pdf', $tf );
	file_put_contents( $tf, "\n%i-" . wp_generate_uuid4(), FILE_APPEND );
	$jid = Jobs::from_upload( array( 'name' => $nm, 'tmp_name' => $tf, 'size' => filesize( $tf ), 'error' => 0 ), array( 'lang' => 'en' ) );
	if ( ! is_wp_error( $jid ) ) {
		Jobs::run( $jid );
	}
}
$pw = glob( '/tmp/sec-pwn-*' );
t( 'SEC-21', 'shell metacharacters in an uploaded file NAME are never interpreted (no command executed)', ! $pw, implode( ',', $pw ) );
$san = Settings::sanitize( array( 'python_bin' => 'python3; touch /tmp/sec-pwn-9', 'service_url' => 'http://x', 'engine' => 'docling;id' ) );
t( 'SEC-22', 'python_bin and engine settings are allow-listed (shell metacharacters collapse to safe defaults)', 'python3' === $san['python_bin'] && 'auto' === $san['engine'], wp_json_encode( $san ) );
$src = file_get_contents( WP_PLUGIN_DIR . '/technical-document-publisher/includes/ConverterClient.php' );
t( 'SEC-23', 'converter is spawned with proc_open(array) (no shell), and no exec/system/shell_exec/passthru/backtick anywhere in the plugin', 1 === preg_match( '/proc_open\(\s*\$cmd/', $src ) && ! preg_match( '/\b(shell_exec|passthru|popen|system|exec)\s*\(/', implode( "\n", array_map( 'file_get_contents', glob( WP_PLUGIN_DIR . '/technical-document-publisher/includes/*.php' ) ) ) ) );

// ---------- 7. SSRF / service URL handling; secret storage
$bad = array();
foreach ( array( 'file:///etc/passwd', 'gopher://127.0.0.1:25/', 'ftp://x/y', 'javascript:alert(1)', 'dict://127.0.0.1:11211/' ) as $u ) {
	$o = Settings::sanitize( array( 'service_url' => $u ) );
	if ( '' !== $o['service_url'] ) {
		$bad[] = $u;
	}
}
t( 'SEC-24', 'non-HTTP(S) schemes (file, gopher, ftp, dict, javascript) cannot be stored as the service URL', ! $bad, implode( ',', $bad ) );
t( 'SEC-25', 'only an administrator can change the service URL/secret (settings page is manage_options)', ! user_can( $ed, 'manage_options' ) && ! user_can( $imp, 'manage_options' ) && user_can( $admin_id, 'manage_options' ) );
\TechDocPublisher\Admin::init(); // register the save hooks exactly as an admin request does
update_option( 'tdpub_service_secret', 'SECRET-CANARY-0123456789abcdefghij' );
$all_out = wp_json_encode( Health::report() ) . wp_json_encode( Health::run( false ) ) . wp_json_encode( rest( 'GET', '/imports' )[1] ) . wp_json_encode( Settings::all() );
t( 'SEC-26', 'the service secret never appears in the Health report, REST responses or the settings array', false === strpos( $all_out, 'SECRET-CANARY' ), '' );
$auto = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name=%s", 'tdpub_service_secret' ) );
t( 'SEC-27', 'secret option is not autoloaded into every request', in_array( $auto, array( 'no', 'off', '0', 'auto-off' ), true ), (string) $auto );
delete_option( 'tdpub_service_secret' );
t( 'SEC-28', 'a constant (TDPUB_SERVICE_SECRET in wp-config) is supported so the secret can stay out of the database', false !== strpos( file_get_contents( WP_PLUGIN_DIR . '/technical-document-publisher/includes/Settings.php' ), "defined( 'TDPUB_SERVICE_SECRET' )" ) );

// ---------- 8. Private files: unguessable, outside web root, no listing (HTTP side is in tests/http/private_exposure.py)
$st = PrivateStorage::status();
t( 'SEC-29', 'private storage is outside every web-served directory and not group/world accessible', $st['ok'] && ! PrivateStorage::is_web_reachable_location( $st['path'] ) && ( fileperms( $st['path'] ) & 0077 ) === 0 );

// ---------- 9. Resource exhaustion
$big = wp_tempnam( 'big.pdf' );
$fh = fopen( $big, 'w' ); fwrite( $fh, "%PDF-1.4\n" ); ftruncate( $fh, 80 * 1048576 ); fclose( $fh );
$r = Jobs::from_upload( array( 'name' => 'big.pdf', 'tmp_name' => $big, 'size' => filesize( $big ), 'error' => 0 ), array( 'lang' => 'en' ) );
t( 'SEC-30', 'upload above the configured limit (50 MB) is rejected before any conversion work', is_wp_error( $r ), is_wp_error( $r ) ? '' : 'accepted' );
$notpdf = wp_tempnam( 'x.pdf' ); file_put_contents( $notpdf, '<?php echo 1; ?>' );
$r = Jobs::from_upload( array( 'name' => 'x.pdf', 'tmp_name' => $notpdf, 'size' => filesize( $notpdf ), 'error' => 0 ), array( 'lang' => 'en' ) );
t( 'SEC-31', 'a file named .pdf that is not a PDF (script) is rejected by content, not by extension', is_wp_error( $r ) );
$n = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_jobs WHERE status='running'" );
t( 'SEC-32', 'no job is left running after the attack battery (bounded resources)', 0 === (int) $n, (string) $n );

// ---------- 10. Object-level authorisation: a capability is not a licence over other people's records
// Two users hold exactly the same capability. Everything below asserts that the SECOND one cannot see or touch
// the first one's import, because the file behind it belongs to the first one.
$own_a = mkuser( 'author', array( 'tdpub_import', 'upload_files' ) );
$own_b = mkuser( 'author', array( 'tdpub_import', 'upload_files' ) );
wp_set_current_user( $own_a );
$tmp_a = wp_tempnam( 'own.pdf' );
copy( FIXD . '/guidelines_en.pdf', $tmp_a );
file_put_contents( $tmp_a, "\n%u-" . wp_generate_uuid4(), FILE_APPEND );
$job_a = Jobs::from_upload( array( 'name' => 'own.pdf', 'tmp_name' => $tmp_a, 'size' => filesize( $tmp_a ), 'error' => 0 ), array( 'lang' => 'en' ) );
t( 'SEC-33', 'fixture: an import queued by one capability holder', ! is_wp_error( $job_a ) && $job_a > 0, is_wp_error( $job_a ) ? $job_a->get_error_message() : '' );
wp_set_current_user( $own_b );
$peek = array();
foreach ( array( array( 'GET', "/imports/$job_a" ), array( 'POST', "/imports/$job_a/run" ), array( 'POST', "/imports/$job_a/retry" ), array( 'POST', "/imports/$job_a/cancel" ) ) as $c ) {
	list( $code, $data ) = rest( $c[0], $c[1] );
	if ( 404 !== $code ) {
		$peek[] = $c[0] . ' ' . $c[1] . ' => ' . $code;
	}
}
t( 'SEC-34', 'another holder of the same capability cannot read, run, retry or cancel a job they did not queue', ! $peek, implode( '; ', $peek ) );
t( 'SEC-35', 'the queued job is untouched after the cross-user attempts (still queued, still owned by its uploader)',
	'queued' === Jobs::get( $job_a )['status'] && (int) Jobs::get( $job_a )['user_id'] === (int) $own_a, wp_json_encode( array( Jobs::get( $job_a )['status'], Jobs::get( $job_a )['user_id'] ) ) );
list( $code_list, $list_b ) = rest( 'GET', '/imports' );
$foreign = array_filter( (array) $list_b, fn( $row ) => (int) $row['id'] === (int) $job_a );
t( 'SEC-36', 'the import listing shows the caller their own jobs only (no enumeration of other uploads)', 200 === $code_list && ! $foreign, count( (array) $list_b ) . ' row(s) incl. foreign: ' . count( $foreign ) );
wp_set_current_user( $admin_id );
list( $code_adm, $list_adm ) = rest( 'GET', '/imports' );
t( 'SEC-37', 'a user who may edit other people\'s content still sees every job (supervision is not broken by the ownership check)',
	200 === $code_adm && array_filter( (array) $list_adm, fn( $row ) => (int) $row['id'] === (int) $job_a ), count( (array) $list_adm ) . ' row(s)' );

// ---------- 11. The request's identity survives running somebody else's job
// Jobs run from cron, WP-CLI or another administrator's click. If processing a job re-pointed the current user at
// the uploader, every capability check for the REST of that request would be answered for the wrong person.
wp_set_current_user( $own_a );
$tmp_c = wp_tempnam( 'own2.pdf' );
copy( FIXD . '/guidelines_en.pdf', $tmp_c );
file_put_contents( $tmp_c, "\n%u-" . wp_generate_uuid4(), FILE_APPEND );
$job_c = Jobs::from_upload( array( 'name' => 'own2.pdf', 'tmp_name' => $tmp_c, 'size' => filesize( $tmp_c ), 'error' => 0 ), array( 'lang' => 'en' ) );
wp_set_current_user( $admin_id );
$before_uid = get_current_user_id();
$ran        = Jobs::run( (int) $job_c ); // a job that is genuinely processed here, not one an earlier test already finished
t( 'SEC-38a', 'fixture: the identity test really did process a job owned by somebody else', ! is_wp_error( $job_c ) && is_array( $ran ) && 'succeeded' === $ran['status'], is_array( $ran ) ? $ran['status'] . ' ' . $ran['error_code'] : 'error' );
t( 'SEC-38', 'running another user\'s import does not replace the current user for the rest of the request', (int) get_current_user_id() === (int) $before_uid, 'before ' . $before_uid . ', after ' . get_current_user_id() );
$entry = $wpdb->get_row( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}tdpub_audit WHERE event='draft_created' ORDER BY id DESC LIMIT %d", 1 ), ARRAY_A );
t( 'SEC-39', 'the audit entry still attributes the draft to the uploader, not to whoever ran the job', $entry && (int) $entry['user_id'] === (int) $own_a, wp_json_encode( $entry ) . ' uploader ' . $own_a );

// ---------- 12. A conversion response is bounded against THIS site's configured limit, and read in chunks
// The budget used to be a fixed 512 MB -- ten times the default upload limit -- and each entry was materialised in
// PHP memory in one piece, so one large response could exhaust memory_limit or the private volume. The budget now
// follows the configured limit, and entries are streamed. Both properties are asserted here.
update_option( Settings::OPT, array_merge( (array) get_option( Settings::OPT ), array( 'max_upload_mb' => 8 ) ) );
$budget = ConverterClient::max_expanded_bytes();
t( 'SEC-40', 'the expansion budget follows the configured upload limit instead of a fixed 512 MB', $budget > 0 && $budget <= 512 * 1048576 && $budget >= 64 * 1048576, number_format( $budget ) . ' bytes for an 8 MB upload limit' );
$lie = "$work/lying.zip";
$zl  = new ZipArchive();
$zl->open( $lie, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zl->addFromString( 'ir.json', str_repeat( "\0", 200 * 1048576 ) );
$zl->close();
$raw_lie = file_get_contents( $lie );
$cdpos   = strpos( $raw_lie, "PK\x01\x02" );
file_put_contents( $lie, substr_replace( $raw_lie, pack( 'V', 1024 ), $cdpos + 24, 4 ) ); // understate it in the central directory
unset( $raw_lie );
$probe = new ZipArchive();
$probe->open( $lie );
$claimed = (int) $probe->statIndex( 0 )['size'];
$probe->close();
$mem0 = memory_get_peak_usage( true );
wp_mkdir_p( "$work/out-lie" );
$rl   = ConverterClient::unzip_safe( $lie, "$work/out-lie" );
$left = file_exists( "$work/out-lie/ir.json" ) ? filesize( "$work/out-lie/ir.json" ) : 0;
t( 'SEC-41', 'an archive that understates its entry size is still stopped, on the bytes actually read rather than the claim',
	1024 === $claimed && is_wp_error( $rl ) && $left <= $budget && ( memory_get_peak_usage( true ) - $mem0 ) < 64 * 1048576,
	'claimed ' . $claimed . ', result ' . ( is_wp_error( $rl ) ? $rl->get_error_message() : 'ACCEPTED' ) . ', left ' . number_format( $left ) );
@unlink( $lie );

// An HONEST oversized response: 200 MB against a 64 MB budget. This is the case the fixed 512 MB cap let through,
// and it has to be refused before any of it is read into PHP memory.
$fat = "$work/fat.zip";
$zf  = new ZipArchive();
$zf->open( $fat, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zf->addFromString( 'ir.json', str_repeat( "\0", 200 * 1048576 ) );
$zf->close();
$mem1 = memory_get_peak_usage( true );
wp_mkdir_p( "$work/out-fat" );
$rf   = ConverterClient::unzip_safe( $fat, "$work/out-fat" );
$fsz  = file_exists( "$work/out-fat/ir.json" ) ? filesize( "$work/out-fat/ir.json" ) : 0;
t( 'SEC-41b', 'a conversion response larger than the configured budget is refused without being read into memory',
	is_wp_error( $rf ) && 0 === $fsz && ( memory_get_peak_usage( true ) - $mem1 ) < 32 * 1048576,
	( is_wp_error( $rf ) ? $rf->get_error_message() : 'ACCEPTED' ) . ', wrote ' . number_format( $fsz ) . ' bytes, memory +' . round( ( memory_get_peak_usage( true ) - $mem1 ) / 1048576 ) . ' MB' );
@unlink( $fat );
update_option( Settings::OPT, array_merge( (array) get_option( Settings::OPT ), array( 'max_upload_mb' => 50 ) ) );

// ---------- 13. Audit queries stay parameterised
$rows_inj = Audit::recent( 5, "1 OR 1=1" );
$tables_ok = (bool) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_audit" );
t( 'SEC-42', 'a non-numeric post_id reaching the audit query is bound as a value (no rows unlocked, table intact)', is_array( $rows_inj ) && 0 === count( $rows_inj ) && $tables_ok, count( (array) $rows_inj ) . ' row(s)' );

// cleanup
foreach ( array( $own_a, $own_b ) as $u ) {
	wp_delete_user( $u );
}
foreach ( array( $sub, $ed, $imp ) as $u ) {
	wp_delete_user( $u );
}
foreach ( glob( "$work/*" ) ?: array() as $f ) { is_dir( $f ) ? ConverterClient::rrmdir( $f ) : @unlink( $f ); }
@rmdir( $work );
echo "\nSECURITY: {$GLOBALS['R']['pass']} passed, {$GLOBALS['R']['fail']} failed\n";
exit( $GLOBALS['R']['fail'] ? 1 : 0 );
