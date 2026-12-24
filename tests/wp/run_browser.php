<?php
/**
 * Browser PDF engine, server side: wp eval-file tests/wp/run_browser.php --user=admin
 * The browser's result is untrusted input. These tests act as a hostile or broken browser and use the real REST routes,
 * database, media library and private storage. The real browser is exercised by tests/e2e/browser-pdf.cjs.
 */
use TechDocPublisher\{Jobs, Lifecycle, Settings, PdfEngine, PdfPreflight, IrSanitizer, Matcher, Health};

define( 'TDPUB_TESTING', true );
define( 'PDFS', getenv( 'TDP_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/pdf' );
$GLOBALS['R'] = array( 'pass' => 0, 'fail' => 0 );
function t( $id, $name, $ok, $detail = '' ) {
	$GLOBALS['R'][ $ok ? 'pass' : 'fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $name" . ( $ok ? '' : ' :: ' . substr( is_scalar( $detail ) ? (string) $detail : wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ), 0, 400 ) ) . "\n";
}
function opts( array $o = array() ) {
	update_option( Settings::OPT, $o + array( 'pdf_engine' => 'browser', 'max_upload_mb' => 50 ) );
	PdfEngine::forget();
	Health::forget();
}
function wipe() {
	global $wpdb;
	foreach ( get_posts( array( 'post_type' => array( 'document', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) {
		wp_delete_post( $p, true );
	}
	foreach ( array( 'jobs', 'audit', 'locks' ) as $x ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}tdpub_$x" );
	}
}
function n( $type ) {
	return count( get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) );
}
/** A fresh copy of a fixture with its own checksum: a PDF may carry a comment before its last lines. */
function pdf( $name = 'guidelines_en.pdf', $salt = '' ) {
	$raw = file_get_contents( PDFS . '/' . $name );
	$tmp = wp_tempnam( $name );
	file_put_contents( $tmp, '' === $salt ? $raw : preg_replace( '/startxref(?!.*startxref)/s', "%$salt\nstartxref", $raw ) );
	return $tmp;
}
/** Through the REST route, as the import screen does. */
function start( $path, $name = 'a.pdf' ) {
	$r = new WP_REST_Request( 'POST', '/tdpub/v1/imports' );
	$r->set_file_params( array( 'file' => array( 'name' => $name, 'tmp_name' => $path, 'size' => filesize( $path ), 'error' => 0, 'type' => 'application/pdf' ) ) );
	$r->set_body_params( array( 'family_id' => 'auto' ) ); // "find the document automatically", the default of the screen
	return rest_do_request( $r );
}
function call( $id, $op, $token, $body = null, $type = 'application/json', array $query = array() ) {
	$r = new WP_REST_Request( 'source' === $op ? 'GET' : 'POST', "/tdpub/v1/imports/$id/$op" );
	$r->set_header( 'X-TDPUB-Token', $token );
	$r->set_header( 'Content-Type', $type );
	$r->set_query_params( $query );
	if ( null !== $body ) {
		$r->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
	}
	return rest_do_request( $r );
}
function run_( $text, array $more = array() ) {
	return array( $more + array( 'text' => $text, 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null ) );
}
function ir( $title, $version = '1.0', array $md = array(), array $blocks = array(), $words = '' ) {
	return array(
		'schema_version' => '1.0', 'generator' => array( 'version' => '1.0.0' ), 'source' => array( 'pages' => 2, 'language' => 'en', 'tagged' => false ),
		'metadata' => $md + array( 'title' => array( 'text' => $title, 'page' => 1, 'confidence' => 0.9 ), 'version' => $version ? array( 'text' => $version, 'page' => 1, 'confidence' => 0.9 ) : null ),
		'blocks' => $blocks ?: array(
			array( 'type' => 'heading', 'level' => 1, 'page' => 1, 'confidence' => 1, 'runs' => run_( '1. Scope' ) ),
			array( 'type' => 'paragraph', 'page' => 1, 'confidence' => 1, 'runs' => run_( $words ?: 'Every service follows this text.' ) ),
		),
		'removed' => array(), 'flags' => array(), 'verification' => array( 'coverage' => 1 ),
	);
}
/** Whole import. @return array job */
function import_( array $ir, $salt ) {
	$j = start( pdf( 'guidelines_en.pdf', $salt ) )->get_data();
	return isset( $j['token'] ) ? call( $j['id'], 'result', $j['token'], array( 'ir' => $ir ) )->get_data() : $j;
}
function clean_( $ir, $images = array() ) {
	return IrSanitizer::clean( json_decode( is_string( $ir ) ? $ir : wp_json_encode( $ir ), true ), array( 'sha256' => str_repeat( 'a', 64 ), 'lang' => '' ), $images );
}
function with_block( array $b ) {
	return ir( 'T', '1.0', array(), array( $b ) );
}

$admin = get_current_user_id();
wipe();
opts();

/* ---------- engine choice ---------- */
t( 'ENG-1', 'explicit choice wins', 'browser' === PdfEngine::active() );
opts( array( 'pdf_engine' => 'auto', 'transport' => 'http', 'service_url' => 'https://converter.invalid' ) );
t( 'ENG-2', 'automatic keeps a configured service, even when it does not answer', 'http' === PdfEngine::active() && ! PdfEngine::status()['ok'] && PdfEngine::status()['external'], PdfEngine::status() );
opts( array( 'pdf_engine' => 'auto', 'python_bin' => '/nonexistent/python' ) );
t( 'ENG-3', 'automatic keeps a configured Python path and reports it as down', 'cli' === PdfEngine::active() && ! PdfEngine::status()['ok'] );
opts( array( 'pdf_engine' => 'auto', 'transport' => 'http', 'service_url' => '' ) );
t( 'ENG-4', 'automatic uses the browser when nothing is configured', 'browser' === PdfEngine::active() );
opts();
$c    = PdfEngine::client_config();
$urls = array_filter( $c, 'is_string' );
t( 'ENG-5', 'every converter file is on this site', $urls && ! array_filter( $urls, static fn( $u ) => 0 !== strpos( $u, plugins_url( '/' ) ) ), $urls );

/* ---------- preflight ---------- */
foreach ( array( 'encrypted.pdf' => 'PASSWORD', 'javascript.pdf' => 'ACTIVE_CONTENT', 'polyglot_script.pdf' => 'NOT_PDF', 'truncated.pdf' => 'CORRUPT_PDF', 'not_a_pdf.pdf' => 'NOT_PDF' ) as $f => $code ) {
	$r = PdfPreflight::check( PDFS . "/$f" );
	t( 'PRE-1', "$f refused with $code", is_wp_error( $r ) && $code === $r->get_error_data()['code'], $r );
}
$hidden = wp_tempnam( 'x.pdf' );
$body   = gzcompress( '1 0 << /S /J#61vaScript >>' );
file_put_contents( $hidden, "%PDF-1.7\n1 0 obj << /Type /ObjStm /Filter /FlateDecode /Length " . strlen( $body ) . " >>\nstream\n$body\nendstream\nendobj\nstartxref\n0\n%%EOF" );
$r = PdfPreflight::check( $hidden );
t( 'PRE-2', 'a script spelled with escapes inside a compressed object is found', is_wp_error( $r ) && 'ACTIVE_CONTENT' === $r->get_error_data()['code'], $r );
file_put_contents( $hidden, "%PDF-1.7\n1 0 obj << /Length 40 >>\nstream\npicture bytes /JavaScript /Encrypt /JS xx\nendstream\nendobj\nstartxref\n0\n%%EOF" );
t( 'PRE-3', 'the same letters inside picture data are not a false alarm', true === PdfPreflight::check( $hidden ) );
opts( array( 'max_pages' => 10 ) );
file_put_contents( $hidden, "%PDF-1.7\n1 0 obj << /Type /Pages /Count 11 >> endobj\n" . str_repeat( "2 0 obj << /Type /Page >> endobj\n", 11 ) . "startxref\n0\n%%EOF" );
$r = PdfPreflight::check( $hidden );
t( 'PRE-4', 'too many pages refused', is_wp_error( $r ) && 'TOO_MANY_PAGES' === $r->get_error_data()['code'], $r );
opts();
$before = array( n( 'attachment' ), n( 'document' ) );
$res    = start( pdf( 'javascript.pdf' ) );
t( 'PRE-5', 'a refused upload leaves no file and no draft', 422 === $res->get_status() && 'ACTIVE_CONTENT' === ( $res->get_data()['data']['code'] ?? '' ) && array( n( 'attachment' ), n( 'document' ) ) === $before, $res->get_data() );
t( 'PRE-6', 'the message has no path, class name or trace', ! preg_match( '#/var/|/tmp/|/home/|\.php|TechDoc#', wp_json_encode( $res->get_data(), JSON_UNESCAPED_SLASHES ) ), $res->get_data() );

/* ---------- sanitizer ---------- */
$evil = with_block( array( 'type' => 'paragraph', 'html' => '<script>1</script>', 'attrs' => array( 'onclick' => 'x' ), 'runs' => run_( '<img src=x onerror=alert(1)> <!-- wp:html --><b>x</b><!-- /wp:html -->', array( 'href' => 'javascript:alert(1)', 'class' => 'x' ) ) ) );
$out  = clean_( $evil );
t( 'SAN-1', 'unknown keys are gone, a script link is dropped, text stays text', ! is_wp_error( $out ) && ! isset( $out['blocks'][0]['html'], $out['blocks'][0]['attrs'] ) && null === $out['blocks'][0]['runs'][0]['href'] && ! isset( $out['blocks'][0]['runs'][0]['class'] ), $out );
foreach ( array( 'data:text/html,x', ' javascript:alert(1)', "java\nscript:x", '//evil.example', 'file:///etc/passwd', 'vbscript:x', array( 'x' ) ) as $bad ) {
	$out = clean_( with_block( array( 'type' => 'paragraph', 'runs' => run_( 'a', array( 'href' => $bad ) ) ) ) );
	t( 'SAN-2', 'link refused: ' . trim( wp_json_encode( $bad ), '"' ), ! is_wp_error( $out ) && null === $out['blocks'][0]['runs'][0]['href'], $out );
}
$deep = array( 'runs' => run_( 'x' ) );
for ( $i = 0; $i < 9; $i++ ) {
	$deep = array( 'runs' => run_( 'x' ), 'children' => array( $deep ) );
}
$cases = array(
	'not a list' => '"text"', 'null' => 'null', 'an unknown block type' => with_block( array( 'type' => 'html', 'runs' => array() ) ), 'a block type of the wrong kind' => with_block( array( 'type' => array( 'paragraph' ) ) ),
	'level 9' => with_block( array( 'type' => 'heading', 'level' => 9, 'runs' => run_( 'x' ) ) ), 'level as text' => with_block( array( 'type' => 'heading', 'level' => '2', 'runs' => run_( 'x' ) ) ),
	'a list nested ten deep' => with_block( array( 'type' => 'list', 'items' => array( $deep ) ) ), 'a table without rows' => with_block( array( 'type' => 'table', 'rows' => array() ) ),
	'a table 200 columns wide' => with_block( array( 'type' => 'table', 'rows' => array( array_fill( 0, 200, array( 'runs' => run_( 'x' ) ) ) ) ) ),
	'a picture that was not received' => with_block( array( 'type' => 'image', 'file' => '../../wp-config.php' ) ), 'a footnote with a hostile id' => with_block( array( 'type' => 'footnote', 'id' => '"><script>', 'runs' => array() ) ),
	'no blocks' => array( 'blocks' => array() ) + ir( 'T' ), 'another schema version' => array( 'schema_version' => '9' ) + ir( 'T' ), 'a false page count' => array( 'source' => array( 'pages' => 999999 ) ) + ir( 'T' ),
	'text that is not text' => with_block( array( 'type' => 'paragraph', 'runs' => array( array( 'text' => array( 'x' ) ) ) ) ),
);
foreach ( $cases as $name => $case ) {
	try {
		$out = clean_( $case );
	} catch ( \Throwable $e ) {
		$out = get_class( $e ) . $e->getMessage();
	}
	t( 'SAN-3', "refused: $name", is_wp_error( $out ), $out );
}
$out = clean_( array( 'flags' => array( array( 'code' => 'rotated_text', 'message' => 'Call this number now', 'page' => 1 ), array( 'code' => 'made_up', 'message' => 'x' ) ), 'source' => array( 'pages' => 2, 'sha256' => 'forged' ) ) + ir( "Ti\u{202E}tle\u{0007}" ) );
t( 'SAN-4', 'notes use our own wording; unknown notes are ignored', 1 === count( $out['flags'] ) && false === strpos( $out['flags'][0]['message'], 'Call this' ), $out['flags'] );
t( 'SAN-5', 'direction overrides and control characters are removed; the checksum is ours', 'Title' === $out['metadata']['title']['text'] && str_repeat( 'a', 64 ) === $out['source']['sha256'], $out['metadata'] );

/* ---------- token, ownership, repeated submit ---------- */
$j = start( pdf( 'guidelines_en.pdf', 'own' ) );
$d = $j->get_data();
t( 'JOB-1', 'the upload waits for the browser and returns a one-time token', 202 === $j->get_status() && 'waiting' === $d['status'] && strlen( $d['token'] ) >= 32, $d );
$row = Jobs::get( $d['id'] );
t( 'JOB-2', 'the token itself is not stored', false === strpos( wp_json_encode( $row ), $d['token'] ) );
t( 'JOB-3', 'no other answer contains it', ! isset( rest_do_request( new WP_REST_Request( 'GET', '/tdpub/v1/imports/' . $d['id'] ) )->get_data()['token'] ) );
t( 'JOB-4', 'wrong token refused', 403 === call( $d['id'], 'result', 'x', array( 'ir' => ir( 'T' ) ) )->get_status() && 403 === call( $d['id'], 'source', '' )->get_status() );
$other = username_exists( 'browser_ed' ) ?: wp_create_user( 'browser_ed', wp_generate_password(), 'browser_ed@example.org' );
( new WP_User( $other ) )->set_role( 'administrator' );
wp_set_current_user( $other );
t( 'JOB-5', 'another administrator with the right token is refused', 403 === call( $d['id'], 'result', $d['token'], array( 'ir' => ir( 'T' ) ) )->get_status() );
( new WP_User( $other ) )->set_role( 'subscriber' );
wp_set_current_user( 0 ); // otherwise WordPress keeps the old role in memory
wp_set_current_user( $other );
t( 'JOB-6', 'a user without the capability is refused', 403 === call( $d['id'], 'result', $d['token'], array( 'ir' => ir( 'T' ) ) )->get_status() && 403 === start( pdf() )->get_status() );
wp_set_current_user( 0 );
t( 'JOB-7', 'a visitor is refused', 401 === call( $d['id'], 'source', $d['token'] )->get_status() );
wp_set_current_user( $admin );
$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' );
$img = static fn( $name, $bytes ) => call( $d['id'], 'image', $d['token'], $bytes, 'image/png', array( 'name' => $name ) )->get_status();
t( 'JOB-8', 'pictures: a real PNG is accepted', 200 === $img( 'img-0001.png', $png ) );
t( 'JOB-9', 'pictures: path, extension, script, SVG and trailing data are refused', array( 422 ) === array_values( array_unique( array( $img( '../x.png', $png ), $img( 'img-0002.php', $png ), $img( 'img-0002.png', '<?php echo 1;' ), $img( 'img-0002.png', '<svg xmlns="http://www.w3.org/2000/svg"/>' ), $img( 'img-0002.png', $png . '<?php echo 1;' ) ) ) ) );
$good = ir( 'Browser test document', '1.0', array(), array_merge( ir( 'x' )['blocks'], $evil['blocks'], array( array( 'type' => 'image', 'file' => 'img-0001.png', 'alt' => '"><script>x</script>', 'page' => 1 ) ) ) );
$done = call( $d['id'], 'result', $d['token'], array( 'ir' => $good, 'sha256' => $d['sha256'] ?? '' ) );
$post = get_post( $done->get_data()['post_id'] ?? 0 );
t( 'JOB-10', 'a good result becomes a draft, never a published page', $post && 'draft' === $post->post_status && 'succeeded' === $done->get_data()['status'], $done->get_data() );
$html = $post ? $post->post_content : '';
t( 'JOB-11', 'hostile text is escaped and adds no block of its own', $html && false === stripos( $html, '<script' ) && ! preg_match( '/<[^>]+onerror/i', $html ) && false === strpos( $html, '<!-- wp:html' ) && false === stripos( $html, 'javascript:' ), $html );
t( 'JOB-12', 'only core blocks', ! array_diff( array_filter( array_column( parse_blocks( $html ), 'blockName' ) ), array( 'core/heading', 'core/paragraph', 'core/list', 'core/table', 'core/image' ) ) );
t( 'JOB-13', 'a second submit is refused and creates nothing', 409 === call( $d['id'], 'result', $d['token'], array( 'ir' => $good ) )->get_status() && 1 === n( 'document' ) );
$dup = start( pdf( 'guidelines_en.pdf', 'own' ) );
t( 'JOB-14', 'the same file again is reported as a duplicate', 409 === $dup->get_status() && 'tdpub_duplicate' === $dup->as_error()->get_error_code(), $dup->get_data() );
$atts = n( 'attachment' );
$j    = start( pdf( 'guidelines_en.pdf', 'bad' ) )->get_data();
$bad  = call( $j['id'], 'result', $j['token'], array( 'ir' => with_block( array( 'type' => 'html' ) ) ) )->get_data();
t( 'JOB-15', 'a refused result fails the import and leaves no file or draft', 'failed' === $bad['status'] && n( 'attachment' ) === $atts && 1 === n( 'document' ), $bad );
$j   = start( pdf( 'guidelines_en.pdf', 'bad' ) )->get_data();
$bad = call( $j['id'], 'result', $j['token'], array( 'ir' => ir( 'T' ), 'sha256' => str_repeat( '0', 64 ) ) )->get_data();
t( 'JOB-16', 'a result for another file is refused', 'failed' === $bad['status'] && 'SOURCE_CHANGED' === $bad['error_code'], $bad );
$j   = start( pdf( 'guidelines_en.pdf', 'bad' ) )->get_data();
$bad = call( $j['id'], 'failure', $j['token'], array( 'code' => '<b>x</b>', 'message' => 'words from the browser' ) )->get_data();
t( 'JOB-17', 'failure reports: unknown codes and browser wording are not stored', 'READ_FAILED' === $bad['error_code'] && false === strpos( wp_json_encode( $bad ), 'words from' ), $bad );
$j = start( pdf( 'guidelines_en.pdf', 'bad' ) )->get_data();
rest_do_request( new WP_REST_Request( 'POST', '/tdpub/v1/imports/' . $j['id'] . '/cancel' ) );
t( 'JOB-18', 'cancel removes the upload, and a late result is refused', 'cancelled' === Jobs::get( $j['id'] )['status'] && n( 'attachment' ) === $atts && 409 === call( $j['id'], 'result', $j['token'], array( 'ir' => ir( 'T' ) ) )->get_status() );
$j = start( pdf( 'guidelines_en.pdf', 'bad' ) )->get_data();
$GLOBALS['wpdb']->update( Jobs::t(), array( 'updated_gmt' => '2001-01-01 00:00:00' ), array( 'id' => $j['id'] ) );
Jobs::reap();
t( 'JOB-19', 'an import whose browser went away is tidied up', 'cancelled' === Jobs::get( $j['id'] )['status'] && n( 'attachment' ) === $atts );
$j = start( pdf( 'guidelines_en.pdf', 'bad' ) );
t( 'JOB-20', 'the file can be imported again after all that', 202 === $j->get_status(), $j->get_data() );
$png = null;
wipe();

/* ---------- version matching ---------- */
$A   = 'Applicants describe drainage channels, pumping stations, flood barriers, inspection schedules, maintenance contracts, emergency telephone numbers, regional coordinators, weather warnings, evacuation routes, temporary shelters, volunteer training, equipment storage, vehicle access, electrical supply, backup generators, communication channels, reporting templates, budget estimates, procurement procedures, environmental permits, archaeological surveys, neighbouring municipalities, insurance certificates, qualified engineers, concrete specifications, reinforcement drawings, hydraulic calculations.';
$B   = 'Museum visitors explore ancient pottery, marble sculptures, bronze helmets, painted ceramics, mosaic floors, wooden furniture, silver jewellery, linen garments, religious manuscripts, musical instruments, children workshops, guided evening tours, photography restrictions, wheelchair entrances, audio guides, souvenir catalogue, cafeteria opening hours, membership discounts, curator lectures, conservation laboratories, temporary exhibitions, anniversary celebrations, archive appointments, researcher applications, loan agreements, transport crates, climate control, display lighting.';
$id_ = static fn( $s ) => array( 'identifier' => array( 'text' => $s, 'page' => 1, 'confidence' => 0.9 ) );
$go  = static function ( $title, $v, $salt, $text, $md = array(), $lang = 'en' ) {
	$ir                       = ir( $title, $v, $md, array(), $text );
	$ir['source']['language'] = $lang;
	return import_( $ir, $salt );
};
$pub = static function ( $job ) {
	Lifecycle::set_heading_review( (int) $job['post_id'], true ); // a person checked the headings of this PDF
	return Lifecycle::publish_version( (int) $job['post_id'] );
};
$one = $go( 'Flood Plan', '1.2', 'v12', $A, $id_( 'F-1' ) );
$r   = $pub( $one );
t( 'VER-1', 'first edition published', ! is_wp_error( $r ) && 'publish' === get_post_status( $one['post_id'] ), $r );
$url = Lifecycle::canonical_url( $one['post_id'] );
$fam = Lifecycle::meta( $one['post_id'], 'family_id' );
$two = $go( 'FLOOD  plan', '1.3', 'v13', $A . ' Revised.', $id_( 'F-1' ) );
t( 'VER-2', 'a newer edition with a different file name is recognised', (int) Lifecycle::meta( $two['post_id'], 'base_id' ) === (int) $one['post_id'], $two );
t( 'VER-3', 'nothing is replaced before an editor publishes', false !== strpos( get_post( $one['post_id'] )->post_content, 'hydraulic' ) && '1.2' === Lifecycle::meta( $one['post_id'], 'version' ) );
$cur = static function () use ( $fam ) {
	$p = Lifecycle::current_for( $fam, 'en' );
	return array( Lifecycle::meta( $p->ID, 'version' ), Lifecycle::canonical_url( $p->ID ), count( Lifecycle::versions( $fam, 'en', 'current' ) ), wp_list_pluck( Lifecycle::history( $p->ID ), 'ID' ) );
};
$r = $pub( $two );
t( 'VER-4', 'after publishing: 1.3 is current at the same address and 1.2 is in the history', ! is_wp_error( $r ) && $cur() === array( '1.3', $url, 1, array( (int) $one['post_id'] ) ), $cur() );
$old = $go( 'Flood Plan', '1.1', 'v11', $A, $id_( 'F-1' ) );
ob_start();
TechDocPublisher\Admin::render_box( get_post( $old['post_id'] ) );
$box = ob_get_clean();
t( 'VER-5', 'the editor is told before publishing that this is an older edition', false !== strpos( $box, 'older edition will appear in version history' ) && false !== strpos( $box, '1.3' ), $box );
$r = $pub( $old );
$c = $cur();
t( 'VER-5b', 'publishing it files it under older versions; 1.3 stays current', ! empty( $r['archived'] ) && '1.3' === $c[0] && $url === $c[1] && 1 === $c[2] && 2 === count( $c[3] ), array( $r, $c ) );
$same = $go( 'Flood Plan', '1.3', 'v13b', $A . ' Same number.', $id_( 'F-1' ) );
$r    = $pub( $same );
t( 'VER-5c', 'another file with a version number that is in use is not published', is_wp_error( $r ) && '1.3' === $cur()[0], $r );
$one['post_id'] = Lifecycle::current_for( $fam, 'en' )->ID;
$x = $go( 'Flood Plan', '1.0', 'x1', $B );
t( 'VER-6', 'same title, unrelated text: separate draft with a reason', isset( $x['post_id'] ) && ! Lifecycle::meta( $x['post_id'], 'base_id' ) && in_array( (int) $one['post_id'], array_map( 'intval', (array) Lifecycle::meta( $x['post_id'], 'match_candidates' ) ), true ) && false !== strpos( Lifecycle::meta( $x['post_id'], 'review' ), 'match_review' ), $x );
$x = $go( 'Flood Plan', '1.4', 'x2', $A, $id_( 'F-2' ) );
t( 'VER-7', 'same title, another identifier: separate draft', isset( $x['post_id'] ) && ! Lifecycle::meta( $x['post_id'], 'base_id' ) );
$x = $go( 'Flood Plan', '1.4', 'x3', $A, $id_( 'F-1' ), 'el' );
t( 'VER-8', 'another language: separate draft', isset( $x['post_id'] ) && ! Lifecycle::meta( $x['post_id'], 'base_id' ) );
$x = $go( 'Plan against flooding', '1.4', 'x4', $A, $id_( 'F-1' ) );
t( 'VER-9', 'renamed, same identifier: separate until an editor confirms', isset( $x['post_id'] ) && ! Lifecycle::meta( $x['post_id'], 'base_id' ) );
$r = Matcher::attach( (int) $x['post_id'], (int) $one['post_id'] );
t( 'VER-10', 'the editor can join it', true === $r && (int) Lifecycle::meta( $x['post_id'], 'base_id' ) === (int) $one['post_id'], $r );
$x = $go( 'Flood Plan', '', 'x5', $A, $id_( 'F-1' ) );
t( 'VER-11', 'a missing version number is suggested and pointed out, and nothing changes until an editor publishes', '1.3' === $cur()[0] && '1.4' === Lifecycle::meta( $x['post_id'], 'version' ) && false !== strpos( Lifecycle::meta( $x['post_id'], 'review' ), 'version_defaulted' ), $x );
t( 'VER-12', 'accents, case, final sigma and punctuation do not matter; letters do', Matcher::key( 'Οδηγός Υλοποίησης: ΤΔΕ' ) === Matcher::key( 'ΟΔΗΓΟΣ  ΥΛΟΠΟΙΗΣΗΣ ΤΔΕ' ) && Matcher::key( 'Δελτίο Α' ) !== Matcher::key( 'Δελτίο Β' ) );

/* ---------- metadata ---------- */
$x = $go( 'Dates', '1.0', 'd1', $B, array( 'pdf' => array( 'created' => '2019-05-04' ) ) );
t( 'MET-1', 'the PDF creation date is not presented as the official date', isset( $x['post_id'] ) && false === strpos( (string) Lifecycle::meta( $x['post_id'], 'pub_date' ), '2019' ), Lifecycle::meta( $x['post_id'] ?? 0, 'pub_date' ) );
/* ---------- tables ---------- */
$cells = static fn( $n ) => array_map( static fn( $i ) => array( 'runs' => run_( "c$i" ) ), range( 1, $n ) );
$html  = ( new TechDocPublisher\BlockCompiler() )->compile( array( 'footnotes' => array(), 'blocks' => array(
	array( 'type' => 'table', 'header_rows' => 1, 'rows' => array( $cells( 2 ) ) ),
	array( 'type' => 'table', 'header_rows' => 1, 'rows' => array( $cells( 8 ), $cells( 8 ) ) ),
) ), array(), 'el' );
$html  = is_array( $html ) ? implode( "\n", array_filter( $html, 'is_string' ) ) : $html;
t( 'TAB-1', 'a table with header rows only has body rows, as the editor requires', false === strpos( $html, '<tbody></tbody>' ) && 1 === substr_count( $html, '<thead>' ), $html );
t( 'TAB-2', 'a table with many columns follows its content', 1 === substr_count( $html, '{"hasFixedLayout":false}' ) && 1 === substr_count( $html, 'has-fixed-layout' ), $html );

/* ---------- a person confirms the headings of a PDF before its first publication ---------- */
$hj = $go( 'Heading Plan', '1.0', 'hr1', $A );
$hp = (int) $hj['post_id'];
$hr = static function ( $route, array $body ) {
	$q = new WP_REST_Request( 'POST', $route );
	$q->set_header( 'content-type', 'application/json' );
	$q->set_body( wp_json_encode( $body ) );
	return rest_do_request( $q );
};
$r = $hr( "/tdpub/v1/documents/$hp/publish", array() );
t( 'HEAD-1', 'the publish button route refuses a PDF draft without confirmed headings', 409 === $r->get_status() && 'tdpub_headings' === $r->as_error()->get_error_code() && 'draft' === get_post_status( $hp ), $r->get_data() );
$r = $hr( "/tdpub/v1/documents/$hp/publish", array( 'headings_checked' => false ) );
t( 'HEAD-2', 'an unticked box does not count', 409 === $r->get_status() && 'draft' === get_post_status( $hp ), $r->get_data() );
$base = rest_get_route_for_post_type_items( Settings::cpt() );
foreach ( array( 'publish', 'future' ) as $st ) {
	$r = $hr( "$base/$hp", array( 'status' => $st, 'date' => '2031-01-01T10:00:00' ) );
	t( "HEAD-3-$st", 'the Publish button of WordPress is refused with an explanation', 409 === $r->get_status() && 'draft' === get_post_status( $hp ), $r->get_data() );
	wp_update_post( array( 'ID' => $hp, 'post_status' => $st, 'post_date' => '2031-01-01 10:00:00', 'post_date_gmt' => '2031-01-01 10:00:00', 'edit_date' => true ) );
	clean_post_cache( $hp );
	t( "HEAD-4-$st", 'quick edit, bulk edit and scheduling keep the draft', 'draft' === get_post_status( $hp ), get_post_status( $hp ) );
}
wp_update_post( array( 'ID' => $hp, 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ), 'edit_date' => true ) ); // a date in the future would schedule it below
$r = $hr( "$base/$hp", array( 'meta' => array( '_tdpub_headings_reviewed' => 1 ) ) );
t( 'HEAD-5', 'the confirmation cannot be written through the general WordPress interface', Lifecycle::needs_heading_review( $hp ), $r->get_status() );
wp_set_current_user( $other );
$r = $hr( "/tdpub/v1/documents/$hp/publish", array( 'headings_checked' => true ) );
t( 'HEAD-6', 'a person without the right to publish cannot confirm by that route', in_array( $r->get_status(), array( 401, 403 ), true ) && Lifecycle::needs_heading_review( $hp ), $r->get_status() );
wp_set_current_user( $admin );
$r   = $hr( "/tdpub/v1/documents/$hp/publish", array( 'headings_checked' => true ) );
$who = Lifecycle::meta( $hp, 'headings_reviewed' );
t( 'HEAD-7', 'with the confirmation it is published, and the person and time are recorded', 200 === $r->get_status() && 'publish' === get_post_status( $hp ) && get_current_user_id() === $who['user'] && $who['gmt'] > time() - 60, $r->get_data() );
wp_update_post( array( 'ID' => $hp, 'post_status' => 'draft' ) );
wp_update_post( array( 'ID' => $hp, 'post_status' => 'publish' ) );
clean_post_cache( $hp );
t( 'HEAD-8', 'a published document can be withdrawn and published again without a new confirmation', 'publish' === get_post_status( $hp ), get_post_status( $hp ) );
$hw = $go( 'Word Plan', '1.0', 'hr2', $B );
update_post_meta( $hw['post_id'], '_tdpub_source_type', 'docx' );
$r = $hr( "/tdpub/v1/documents/{$hw['post_id']}/publish", array() );
t( 'HEAD-9', 'a Word import needs no confirmation', 200 === $r->get_status(), $r->get_data() );
wipe();
wp_delete_user( $other );
delete_option( Settings::OPT );
PdfEngine::forget();
echo "\nRESULT pass={$GLOBALS['R']['pass']} fail={$GLOBALS['R']['fail']}\n";
if ( $GLOBALS['R']['fail'] ) {
	exit( 1 );
}
