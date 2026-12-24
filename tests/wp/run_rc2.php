<?php
/**
 * RC2 integration tests (KI-2 private storage, media protection, migration, System Health), run INSIDE real WordPress:
 *   wp eval-file tests/wp/run_rc2.php --user=admin --allow-root
 * Real DB, real filesystem, real loopback HTTP; no mocks.
 */
use TechDocPublisher\{Lifecycle, Settings, Jobs, Health, Lock, PrivateStorage, Migrator, Media, ConverterClient};

define( 'TDPUB_TESTING', true );
define( 'FIXD', getenv( 'TDP_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/pdf' );
$GLOBALS['R'] = array( 'pass' => 0, 'fail' => 0 );
/** A person confirms the headings of a PDF draft, then publishes it. Publication refuses an unconfirmed PDF. */
function publish_reviewed( $id ) {
	Lifecycle::set_heading_review( $id, true );
	return Lifecycle::publish_version( $id );
}

function t( $id, $name, $ok, $detail = '' ) {
	$GLOBALS['R'][ $ok ? 'pass' : 'fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $name" . ( $ok ? '' : " :: $detail" ) . "\n";
}
function http( $url ) {
	$r = wp_remote_get( $url, array( 'timeout' => 30, 'redirection' => 0, 'sslverify' => false, 'cookies' => array() ) );
	return is_wp_error( $r ) ? array( 0, $r->get_error_message() ) : array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) );
}
function import( $file, $lang = '' ) {
	$tmp = wp_tempnam( basename( $file ) );
	copy( FIXD . "/$file", $tmp );
	file_put_contents( $tmp, "\n%unique-" . wp_generate_uuid4(), FILE_APPEND );
	$id = Jobs::from_upload( array( 'name' => $file, 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array( 'lang' => $lang ) );
	return is_wp_error( $id ) ? $id : Jobs::run( $id );
}
function rrm( $d ) {
	if ( is_dir( $d ) ) {
		foreach ( scandir( $d ) as $f ) {
			if ( '.' !== $f && '..' !== $f ) {
				is_dir( "$d/$f" ) ? rrm( "$d/$f" ) : unlink( "$d/$f" );
			}
		}
		rmdir( $d );
	}
}
global $wpdb;
foreach ( get_posts( array( 'post_type' => array( 'document', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) {
	wp_delete_post( $p, true );
}
foreach ( array( 'jobs', 'audit', 'locks' ) as $x ) {
	$wpdb->query( "DELETE FROM {$wpdb->prefix}tdpub_$x" );
}
update_option( Settings::OPT, array( 'transport' => 'cli', 'python_bin' => getenv( 'TDP_PY' ) ?: 'python3', 'engine' => getenv( 'TDP_ENGINE' ) ?: 'native', 'max_upload_mb' => 50 ) );
$u = wp_upload_dir( null, false );

foreach ( glob( ( PrivateStorage::status()['path'] ?? '' ) . '/job-*' ) ?: array() as $d ) { rrm( $d ); }
@unlink( PrivateStorage::status()['path'] . '/ir/job-5.json' );
@unlink( PrivateStorage::status()['path'] . '/ir/job-6.json' );
// ---------- KI-2: private storage location
$st = PrivateStorage::status();
t( 'PS-1', 'private storage resolves OUTSIDE every web-served directory', $st['ok'] && ! PrivateStorage::is_web_reachable_location( $st['path'] ), wp_json_encode( $st ) );
t( 'PS-2', 'uploads, wp-content and ABSPATH are classified as web-reachable', PrivateStorage::is_web_reachable_location( $u['basedir'] . '/x' ) && PrivateStorage::is_web_reachable_location( WP_CONTENT_DIR ) && PrivateStorage::is_web_reachable_location( ABSPATH . 'a' ) );
t( 'PS-3', 'the private directory is not world-accessible (0700)', ( fileperms( $st['path'] ) & 0077 ) === 0, decoct( fileperms( $st['path'] ) & 0777 ) );

$j = import( 'guidelines_en.pdf', 'en' );
t( 'PS-4', 'import succeeds with private storage outside web root', ! is_wp_error( $j ) && 'succeeded' === $j['status'], is_wp_error( $j ) ? $j->get_error_message() : $j['message'] );
$post = (int) $j['post_id'];
$irf  = $st['path'] . '/ir/job-' . (int) $j['id'] . '.json';
t( 'PS-5', 'IR retained in private storage, not in uploads', is_file( $irf ) && ! is_dir( $u['basedir'] . '/tdpub-private' ) );
t( 'PS-6', 'no converter temp/job directories left behind', ! glob( $st['path'] . '/job-*' ) );
$leak = trim( (string) shell_exec( 'grep -rl "tdp-ir-marker\|\"schema_version\"" ' . escapeshellarg( $u['basedir'] ) . ' 2>/dev/null | head -3' ) );
t( 'PS-7', 'no IR JSON anywhere under uploads', '' === $leak, $leak );

// ---------- media protection
$pdf = (int) Lifecycle::meta( $post, 'pdf_id' );
$rel = get_post_meta( $pdf, '_wp_attached_file', true );
t( 'MED-1', 'uploaded source PDF of a draft is outside uploads and its media record is private', 0 === strpos( $rel, 'tdpub-vault/' ) && 'private' === get_post_status( $pdf ) && is_file( get_attached_file( $pdf ) ) && 0 !== strpos( get_attached_file( $pdf ), $u['basedir'] . '/tdpub-media' ), $rel );
$imgs = get_posts( array( 'post_type' => 'attachment', 'numberposts' => -1, 'post_status' => 'any', 'fields' => 'ids', 'meta_key' => '_tdpub_owned_image' ) );
t( 'MED-2', 'extracted images are in private storage under unguessable folders, not in uploads', count( $imgs ) >= 1 && ! array_filter( $imgs, static fn( $i ) => ! preg_match( '#^picture/[0-9a-f]{32}/#', get_post_meta( $i, '_tdpub_vault', true ) ) || 0 === strpos( get_attached_file( $i ), $u['basedir'] . '/tdpub-media' ) ), count( $imgs ) . ' attachments' );
$img = wp_insert_attachment( array( 'post_title' => 'dir probe', 'post_mime_type' => 'text/plain' ) );
\TechDocPublisher\Media::in_protected_dir( function () { return wp_upload_bits( 'probe.txt', null, 'x' ); } );
$dirs = glob( $u['basedir'] . '/tdpub-media/*', GLOB_ONLYDIR );
wp_delete_attachment( $img, true );
t( 'MED-3', 'media folders carry an index.html and no directory listing rule', $dirs && is_file( $u['basedir'] . '/tdpub-media/index.html' ) && is_file( $u['basedir'] . '/tdpub-media/.htaccess' ) );
t( 'MED-4', 'private folder name has 128 bits of randomness (two imports differ)', ( function () use ( $pdf ) { $k = import( 'guidelines_el.pdf', 'el' ); $mine = get_post_meta( $pdf, '_tdpub_vault', true ); return ! is_wp_error( $k ) && preg_match( '#^source/[0-9a-f]{32}/#', $mine ) && dirname( get_post_meta( (int) Lifecycle::meta( (int) $k['post_id'], 'pdf_id' ), '_tdpub_vault', true ) ) !== dirname( $mine ); } )() );
$nodl = trailingslashit( $u['baseurl'] ) . 'tdpub-media/';
list( $c ) = http( $nodl );
t( 'MED-5', 'media root URL does not list directories (no 200 body listing)', 200 !== $c || '' === http( $nodl )[1] || false === stripos( http( $nodl )[1], 'Index of' ), (string) $c );

// ---------- fail closed
add_filter( 'tdpub_private_dir', $f = function () use ( $u ) { return $u['basedir'] . '/inside-uploads'; } );
Health::forget();
$bad = PrivateStorage::status();
t( 'FC-1', 'a private dir configured inside the web root is REFUSED', ! $bad['ok'] && 'unsafe' === $bad['mode'], wp_json_encode( $bad ) );
$tmp = wp_tempnam( 'x.pdf' );
copy( FIXD . '/guidelines_en.pdf', $tmp );
file_put_contents( $tmp, "\n%fc-" . wp_generate_uuid4(), FILE_APPEND );
$n0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'" );
$r  = Jobs::from_upload( array( 'name' => 'x.pdf', 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array() );
t( 'FC-2', 'import is refused (fail closed) while storage is unsafe', is_wp_error( $r ) && in_array( $r->get_error_code(), array( 'tdpub_private_storage_unsafe', 'tdpub_unsafe_environment' ), true ), is_wp_error( $r ) ? $r->get_error_code() : 'accepted' );
t( 'FC-3', 'a refused import leaves no attachment behind', $n0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'" ) );
$rows = Health::run( false );
$ps   = array_values( array_filter( $rows, fn( $x ) => 'private_storage' === $x['id'] ) )[0];
t( 'FC-4', 'System Health reports private storage FAIL and marks it blocking', 'FAIL' === $ps['status'] && $ps['blocks'] );
t( 'FC-5', 'publishing is NOT blocked by unsafe private storage (it does not use it)', null === Health::gate( array( 'db_tables', 'db_lock', 'cpt' ) ) );
remove_filter( 'tdpub_private_dir', $f );
Health::forget();
t( 'FC-6', 'storage recovers once the configuration is fixed', PrivateStorage::ready() );

// ---------- uploads fallback needs a real HTTP probe (php -S serves everything => must NOT be accepted)
rrm( $u['basedir'] . '/inside-uploads' );

// ---------- migration of RC1 private files
$old = $u['basedir'] . '/tdpub-private';
wp_mkdir_p( "$old/ir" );
wp_mkdir_p( "$old/job-77-abcd1234/images" );
wp_mkdir_p( "$old/tmp" );
file_put_contents( "$old/.htaccess", "Require all denied\n" );
file_put_contents( "$old/index.php", "<?php\n" );
file_put_contents( "$old/ir/job-5.json", '{"secret":"unpublished text A"}' );
file_put_contents( "$old/ir/job-6.json", '{"secret":"unpublished text B"}' );
file_put_contents( "$old/job-77-abcd1234/ir.json", '{"x":1}' );
file_put_contents( "$old/job-77-abcd1234/images/p1.png", random_bytes( 2048 ) );
$sha5 = hash_file( 'sha256', "$old/ir/job-5.json" );
// simulate an INTERRUPTED earlier run: a truncated copy already sits at the destination
wp_mkdir_p( $st['path'] . '/ir' );
file_put_contents( $st['path'] . '/ir/job-6.json', '{"secret":"unpub' );
delete_option( Migrator::STATE );
t( 'MIG-1', 'RC1 private files are detected as needing migration', Migrator::needs_private_migration() );
$h0 = array_values( array_filter( Health::run( false ), fn( $x ) => 'migration' === $x['id'] ) )[0];
t( 'MIG-2', 'System Health shows a WARNING while RC1 files remain', 'WARNING' === $h0['status'], $h0['status'] );
$m = Migrator::migrate_private_files();
t( 'MIG-3', 'migration completes (status done, 4 files, 0 failed)', 'done' === $m['status'] && 4 === $m['moved'] && 0 === $m['failed'], wp_json_encode( $m ) );
t( 'MIG-4', 'content verified by sha-256 at the destination', hash_file( 'sha256', $st['path'] . '/ir/job-5.json' ) === $sha5 );
t( 'MIG-5', 'the interrupted/truncated destination copy was repaired, not trusted', '{"secret":"unpublished text B"}' === file_get_contents( $st['path'] . '/ir/job-6.json' ) );
t( 'MIG-6', 'RC1 web-reachable folder is gone', ! is_dir( $old ) );
$m2 = Migrator::migrate_private_files();
t( 'MIG-7', 'migration is idempotent (second run is a no-op)', 'done' === $m2['status'] && 0 === $m2['moved'] && 0 === $m2['failed'], wp_json_encode( $m2 ) );
t( 'MIG-8', 'migration never touches documents, attachments or tables', (bool) get_post( $post ) && (bool) get_post( $pdf ) );

// ---------- RC1 media relocation (guessable dated folders -> unguessable)
$k    = import( 'guidelines_en_v2.pdf', 'en' );
$kpost = (int) $k['post_id'];
$kc   = get_post( $kpost )->post_content;
// emulate RC1 layout: move this draft's images back into a dated folder and rewrite URLs
$dated = $u['basedir'] . '/2026/01';
wp_mkdir_p( $dated );
$moved = 0;
preg_match_all( '/wp-image-(\d+)/', $kc, $mm );
foreach ( array_unique( $mm[1] ) as $aid ) {
	$f = get_attached_file( (int) $aid );
	$meta = wp_get_attachment_metadata( (int) $aid );
	$url = wp_get_attachment_url( (int) $aid );
	copy( $f, $dated . '/' . basename( $f ) );
	unlink( $f );
	// RC1 had no private storage: forget it, as on a site upgrading from that version
	delete_post_meta( (int) $aid, '_tdpub_vault' );
	delete_post_meta( (int) $aid, '_tdpub_owned_image' );
	update_post_meta( (int) $aid, '_wp_attached_file', '2026/01/' . basename( $f ) );
	if ( is_array( $meta ) ) { $meta['file'] = '2026/01/' . basename( $f ); wp_update_attachment_metadata( (int) $aid, $meta ); }
	$kc = str_replace( esc_url( $url ), trailingslashit( $u['baseurl'] ) . '2026/01/' . basename( $f ), $kc );
	++$moved;
}
wp_update_post( wp_slash( array( 'ID' => $kpost, 'post_content' => $kc ) ) );
t( 'REL-0', 'fixture: RC1-style draft with guessable image URLs prepared', $moved >= 1 && false !== strpos( get_post( $kpost )->post_content, '/2026/01/' ), (string) $moved );
$dry = Migrator::relocate_media( true, false );
t( 'REL-1', 'dry run lists the images and changes nothing', count( $dry ) === $moved && false !== strpos( get_post( $kpost )->post_content, '/2026/01/' ) );
$done = Migrator::relocate_media( false, false );
$cont = get_post( $kpost )->post_content;
t( 'REL-2', 'apply: files moved, DB paths updated', count( array_filter( $done, fn( $r ) => $r['done'] ) ) === $moved && false === strpos( $cont, '/2026/01/' ) && false !== strpos( $cont, '/tdpub-media/' ) );
preg_match( '#(https?://[^"\s]+/tdpub-media/[0-9a-f]{32}/[^"\s]+\.png)#', $cont, $um );
list( $c200 ) = isset( $um[1] ) ? http( $um[1] ) : array( 0 );
t( 'REL-3', 'relocated image is still served from its new URL', 200 === $c200, (string) $c200 );
t( 'REL-4', 'a second apply moves nothing more (idempotent)', 0 === count( Migrator::relocate_media( false, false ) ) );
t( 'REL-5', 'the document and its content remain intact (still a draft, same blocks)', 'draft' === get_post( $kpost )->post_status && false !== strpos( $cont, '<!-- wp:' ) );

// ---------- System Health
$rep = Health::report();
$json = wp_json_encode( $rep );
$valid = array( 'PASS', 'WARNING', 'FAIL', 'UNVERIFIED' );
t( 'HLT-1', 'every check has id, group, label and a valid status', ! array_filter( $rep['checks'], fn( $c ) => ! in_array( $c['status'], $valid, true ) || ! $c['id'] || ! $c['group'] || ! $c['label'] ) );
$ids = array_column( $rep['checks'], 'id' );
foreach ( array( 'wp_version', 'php_version', 'php_ext', 'php_funcs', 'db_engine', 'db_tables', 'db_schema', 'private_storage', 'disk', 'jobs_stuck', 'cli_bin', 'engines', 'cpt', 'gutenberg', 'permalinks', 'url_collision', 'multisite', 'wpml', 'conflicts', 'runtime_memory' ) as $need ) {
	t( 'HLT-C-' . $need, "System Health includes check '$need'", in_array( $need, $ids, true ) );
}
t( 'HLT-2', 'report contains no site URL, filesystem path or admin e-mail', false === strpos( $json, parse_url( home_url(), PHP_URL_HOST ) . ':' ) && false === strpos( $json, ABSPATH ) && false === strpos( $json, get_option( 'admin_email' ) ) && false === strpos( $json, $u['basedir'] ) );
t( 'HLT-3', 'report contains no secret, nonce or document title', false === stripos( $json, 'secret":' ) && false === strpos( $json, get_the_title( $post ) ) );
$s1 = Health::scrub( 'See ' . ABSPATH . 'wp-config.php or mail admin@example.org at http://10.1.2.3:8765/x key ' . str_repeat( 'a1', 20 ) );
t( 'HLT-4', 'scrub() removes paths, e-mail, URLs, IPs and long hex strings', false === strpos( $s1, ABSPATH ) && false === strpos( $s1, 'admin@example.org' ) && false === strpos( $s1, '10.1.2.3' ) && false === strpos( $s1, 'a1a1a1a1' ), $s1 );
$opt0 = get_option( Settings::OPT );
update_option( Settings::OPT, array_merge( $opt0, array( 'cpt' => 'no_such_cpt' ) ) );
Health::forget();
$gt = Health::gate();
t( 'HLT-5', 'missing Documents CPT => FAIL that blocks import', is_wp_error( $gt ) );
$pg = Health::gate( array( 'db_tables', 'db_lock', 'cpt' ) );
t( 'HLT-6', 'missing Documents CPT also blocks publishing', is_wp_error( $pg ) );
update_option( Settings::OPT, $opt0 );
Health::forget();
$sum = Health::summary( $rep['checks'] );
t( 'HLT-7', 'summary counts add up', array_sum( $sum ) === count( $rep['checks'] ) );

// ---------- two people at once: the lock check of one request must not fail because another request is making the same check
$held = Lock::acquire( 'tdp-health-probe', 30 );
$both = array_values( array_filter( Health::run( false ), static function ( $row ) { return 'db_lock' === $row['id']; } ) );
t( 'HLT-9', 'a lock check that runs in another request at the same moment does not disable importing', $held && 'PASS' === ( $both[0]['status'] ?? '' ) && ! (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_locks WHERE lock_key LIKE 'tdp-health-probe-%'" ), wp_json_encode( $both ) );
Lock::release( 'tdp-health-probe', $held );

// ---------- auth probe against an unconfigured service never leaks and returns WP_Error
t( 'HLT-8', 'auth_probe without HTTP transport is a clean WP_Error', is_wp_error( ConverterClient::auth_probe() ) );

// ---------- I-04 (was UNVERIFIED in RC1): category / classification chosen at import time are assigned to the draft
$tx = Settings::taxonomies();
if ( ! empty( $tx['category'] ) ) {
	$ct = wp_insert_term( 'RC2 Category ' . wp_generate_password( 5, false ), $tx['category'] );
	$cl = ! empty( $tx['classification'] ) ? wp_insert_term( 'RC2 Class ' . wp_generate_password( 5, false ), $tx['classification'] ) : null;
	$tmpf = wp_tempnam( 'tax.pdf' ); copy( FIXD . '/guidelines_en.pdf', $tmpf ); file_put_contents( $tmpf, "\n%tax-" . wp_generate_uuid4(), FILE_APPEND );
	$jid = Jobs::from_upload( array( 'name' => 'tax.pdf', 'tmp_name' => $tmpf, 'size' => filesize( $tmpf ), 'error' => 0 ), array( 'lang' => 'en', 'category' => is_wp_error( $ct ) ? 0 : (int) $ct['term_id'], 'classification' => ( $cl && ! is_wp_error( $cl ) ) ? (int) $cl['term_id'] : 0 ) );
	$rj  = is_wp_error( $jid ) ? $jid : Jobs::run( $jid );
	$ok  = ! is_wp_error( $rj ) && 'succeeded' === $rj['status'];
	$got = $ok ? wp_get_object_terms( (int) $rj['post_id'], $tx['category'], array( 'fields' => 'ids' ) ) : array();
	t( 'TAX-1', 'category chosen on the import form is assigned to the generated draft', $ok && ! is_wp_error( $ct ) && in_array( (int) $ct['term_id'], array_map( 'intval', $got ), true ), $ok ? wp_json_encode( $got ) : 'import failed' );
	if ( $cl && ! is_wp_error( $cl ) ) {
		$got2 = wp_get_object_terms( (int) $rj['post_id'], $tx['classification'], array( 'fields' => 'ids' ) );
		t( 'TAX-2', 'classification chosen on the import form is assigned to the generated draft', in_array( (int) $cl['term_id'], array_map( 'intval', $got2 ), true ) );
	}
} else {
	t( 'TAX-0', 'no category taxonomy on this CPT (nothing to assign)', true );
}

// ---------- RC2 regression found by the browser suite: the family URL of a document with a NON-ASCII (Greek) slug returned 404
use TechDocPublisher\Frontend;
$g = import( 'guidelines_el.pdf', 'el' );
if ( ! is_wp_error( $g ) && 'succeeded' === $g['status'] ) {
	$gid = (int) $g['post_id'];
	publish_reviewed( $gid );
	$slug = (string) Lifecycle::meta( $gid, 'family_slug' );
	t( 'FAM-0', 'fixture: Greek document has a percent-encoded (non-ASCII) family slug', 1 === preg_match( '/%[0-9a-f]{2}/', $slug ), $slug );
	$rules = get_option( 'rewrite_rules' );
	flush_rewrite_rules( false );
	$rules = get_option( 'rewrite_rules' );
	$rule  = '';
	foreach ( (array) $rules as $re => $target ) {
		if ( false !== strpos( (string) $target, 'tdpub_family' ) ) {
			$rule = $re;
		}
	}
	$base = Settings::get( 'family_base' ) ?: 'document-family';
	t( 'FAM-1', 'rewrite rule matches the percent-encoded Greek slug', $rule && 1 === preg_match( "#$rule#", "$base/$slug/" ), $rule );
	t( 'FAM-2', 'rewrite rule matches the DECODED Greek slug too (servers differ in what they hand to WordPress)', $rule && 1 === preg_match( "#$rule#", $base . '/' . urldecode( $slug ) . '/' ) );
	$r1 = Frontend::resolve_family( array( 'tdpub_family' => $slug ) );
	$r2 = Frontend::resolve_family( array( 'tdpub_family' => urldecode( $slug ) ) );
	t( 'FAM-3', 'resolve_family finds the current Greek version from either spelling of the slug', ( $r1['p'] ?? 0 ) === $gid && ( $r2['p'] ?? 0 ) === $gid, wp_json_encode( array( $r1, $r2 ) ) );
	t( 'FAM-4', 'an unknown family slug still resolves to 404 (no catch-all behaviour)', 'error' === key( Frontend::resolve_family( array( 'tdpub_family' => 'no-such-family-xyz' ) ) ) );
} else {
	t( 'FAM-0', 'Greek fixture imports', false, is_wp_error( $g ) ? $g->get_error_message() : wp_json_encode( $g ) );
}

// ---- SUP: the superseded-version page as RC1 redesigned it (GOV.CY archive card)
// RC1 replaced the full document layout on a superseded page with an archive card: title, publication details, a
// local summary, and that edition's OWN original file. tests/wp/run.php still asserts the 1.2.0 layout here, so
// these assertions are what currently covers the behaviour: a reader who follows an old link must land on the right
// edition, in that document's language, with a way back to the current version and no newer text mixed in.
$s1 = import( 'guidelines_en.pdf', 'en' );
$s2 = is_wp_error( $s1 ) ? $s1 : null;
if ( ! is_wp_error( $s1 ) && ! empty( $s1['post_id'] ) ) {
	$old_id = (int) $s1['post_id'];
	publish_reviewed( $old_id );
	$old_url = get_permalink( $old_id );
	$old_pdf = wp_get_attachment_url( (int) Lifecycle::meta( $old_id, 'pdf_id' ) );
	$fam_url = Lifecycle::canonical_url( $old_id );
	// a second edition of the SAME family supersedes it
	$tmp2 = wp_tempnam( 'guidelines_en_v2.pdf' );
	copy( FIXD . '/guidelines_en_v2.pdf', $tmp2 );
	file_put_contents( $tmp2, "\n%unique-" . wp_generate_uuid4(), FILE_APPEND );
	$jid = Jobs::from_upload( array( 'name' => 'guidelines_en_v2.pdf', 'tmp_name' => $tmp2, 'size' => filesize( $tmp2 ), 'error' => 0 ),
		array( 'lang' => 'en', 'family_id' => Lifecycle::meta( $old_id, 'family_id' ) ) );
	$new = is_wp_error( $jid ) ? $jid : Jobs::run( $jid );
	$new_id = is_wp_error( $new ) ? 0 : (int) $new['post_id'];
	if ( $new_id ) {
		publish_reviewed( $new_id );
	}
	t( 'SUP-0', 'fixture: two published editions of one family, the newer one current',
		$new_id && 'current' === Lifecycle::meta( $new_id, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $old_id, 'lifecycle' ),
		wp_json_encode( array( Lifecycle::meta( $old_id, 'lifecycle' ), $new_id ? Lifecycle::meta( $new_id, 'lifecycle' ) : 'no draft' ) ) );
	list( $sc, $sb ) = http( $old_url );
	t( 'SUP-1', 'the superseded edition keeps its own permanent URL and is served, marked as superseded',
		200 === $sc && false !== strpos( $sb, 'data-lifecycle="superseded"' ), "HTTP $sc" );
	t( 'SUP-2', 'it offers a route back to the current version (the family URL), so an old link is never a dead end',
		false !== strpos( $sb, esc_url( $fam_url ) ) && false !== strpos( $sb, 'View the current version' ) );
	t( 'SUP-3', 'it presents THAT edition\'s own original file, not the newer edition\'s',
		$old_pdf && false !== strpos( $sb, esc_url( $old_pdf ) ) && false === strpos( $sb, 'Updated in this revision' ),
		'links own file: ' . ( $old_pdf && false !== strpos( $sb, esc_url( $old_pdf ) ) ? 'yes' : 'NO' ) );
	t( 'SUP-4', 'it states the edition it is (version number and date), so two archived editions cannot be confused',
		false !== strpos( $sb, 'Version ' . Lifecycle::meta( $old_id, 'version' ) ) );
	list( $fc, $fb ) = http( $fam_url );
	t( 'SUP-5', 'the family URL still serves the CURRENT edition, not the archived one',
		200 === $fc && false !== strpos( $fb, 'data-lifecycle="current"' ), "HTTP $fc" );
	list( $oc ) = http( $old_pdf );
	t( 'SUP-6', 'the archived edition\'s original file is still downloadable after being superseded', 200 === $oc, "HTTP $oc" );

	// the same page in Greek: an archived Greek edition must not fall back to English chrome
	$gl = import( 'guidelines_el.pdf', 'el' );
	if ( ! is_wp_error( $gl ) && ! empty( $gl['post_id'] ) ) {
		$gold = (int) $gl['post_id'];
		publish_reviewed( $gold );
		$tmp3 = wp_tempnam( 'guidelines_el_v2.pdf' );
		copy( FIXD . '/guidelines_el_v2.pdf', $tmp3 );
		file_put_contents( $tmp3, "\n%unique-" . wp_generate_uuid4(), FILE_APPEND );
		$gj = Jobs::from_upload( array( 'name' => 'guidelines_el_v2.pdf', 'tmp_name' => $tmp3, 'size' => filesize( $tmp3 ), 'error' => 0 ),
			array( 'lang' => 'el', 'family_id' => Lifecycle::meta( $gold, 'family_id' ) ) );
		$gnew = is_wp_error( $gj ) ? $gj : Jobs::run( $gj );
		if ( ! is_wp_error( $gnew ) && ! empty( $gnew['post_id'] ) ) {
			publish_reviewed( (int) $gnew['post_id'] );
		}
		list( $gc, $gb ) = http( get_permalink( $gold ) );
		t( 'SUP-7', 'an archived GREEK edition declares Greek and uses Greek chrome, with no English leaking in',
			200 === $gc && 1 === preg_match( '/<main[^>]*lang="el"/', $gb ) && false !== strpos( $gb, 'Προβολή της τρέχουσας έκδοσης' ) && false === strpos( $gb, 'View the current version' ),
			"HTTP $gc" );
	} else {
		t( 'SUP-7', 'an archived GREEK edition declares Greek and uses Greek chrome, with no English leaking in', false, is_wp_error( $gl ) ? $gl->get_error_message() : 'no draft' );
	}

	// ---- ROLL: withdrawing the current edition and putting it back
	// An editor who unpublishes the live edition must be able to restore it. RC2's conflict guard treated "this family
	// has no current version" as a reason to refuse, which made that one-way: the page stayed down and the family had
	// no current edition at all.
	wp_update_post( array( 'ID' => $new_id, 'post_status' => 'draft' ) );
	clean_post_cache( $new_id );
	wp_cache_flush();
	t( 'ROLLBACK-1', 'unpublishing the current edition leaves the family with no current version (no stale flag)',
		'current' !== Lifecycle::meta( $new_id, 'lifecycle' ) && null === Lifecycle::current_for( Lifecycle::meta( $new_id, 'family_id' ), 'en' ) );
	wp_update_post( array( 'ID' => $new_id, 'post_status' => 'publish' ) );
	clean_post_cache( $new_id );
	wp_cache_flush();
	t( 'ROLLBACK-2', 're-publishing the withdrawn edition restores it as current rather than being refused as a conflict',
		'publish' === get_post_status( $new_id ) && 'current' === Lifecycle::meta( $new_id, 'lifecycle' ),
		get_post_status( $new_id ) . '/' . Lifecycle::meta( $new_id, 'lifecycle' ) );
	list( $rc2, $rb2 ) = http( $fam_url );
	t( 'ROLLBACK-3', 'the family URL serves the restored edition again', 200 === $rc2 && false !== strpos( $rb2, 'data-lifecycle="current"' ), "HTTP $rc2" );
	// a genuine conflict must still be refused: a FRESH import whose base page is gone
	$orphan = import( 'guidelines_en_notoc_nohf.pdf', 'en' );
	if ( ! is_wp_error( $orphan ) && ! empty( $orphan['post_id'] ) ) {
		$oid = (int) $orphan['post_id'];
		update_post_meta( $oid, Lifecycle::M . 'family_id', Lifecycle::meta( $new_id, 'family_id' ) );
		update_post_meta( $oid, Lifecycle::M . 'base_id', 999999 );      // based on a page that is not the current one
		update_post_meta( $oid, Lifecycle::M . 'lifecycle', 'draft' );
		delete_post_meta( $oid, Lifecycle::M . 'published_gmt' );         // never published: not a rollback
		$res = publish_reviewed( $oid );
		t( 'ROLLBACK-4', 'a never-published draft whose base page has changed is still refused (the guard was narrowed, not removed)',
			is_wp_error( $res ) && 'tdpub_conflict' === $res->get_error_code(), is_wp_error( $res ) ? $res->get_error_code() : wp_json_encode( $res ) );
	} else {
		t( 'ROLLBACK-4', 'a never-published draft whose base page has changed is still refused (the guard was narrowed, not removed)', false, 'fixture import failed' );
	}
} else {
	t( 'SUP-0', 'fixture: two published editions of one family, the newer one current', false, is_wp_error( $s1 ) ? $s1->get_error_message() : 'no draft' );
}
unset( $s2 );

// 14. The publication table's Comments cell follows the DOCUMENT's language.
// Up to 1.3.0-rc2 the default was translated at import time and stored, so the locale active when the job
// ran was frozen into the row: a Greek document showed the English "Published Document" for ever.
$el = import( 'guidelines_el.pdf', 'el' );
if ( ! is_wp_error( $el ) && ! empty( $el['post_id'] ) ) {
	$eid = (int) $el['post_id'];
	t( 'L10N-1', 'an imported document stores no translated comment (the locale of the import is not frozen into the row)',
		'' === (string) Lifecycle::meta( $eid, 'comments' ), '"' . Lifecycle::meta( $eid, 'comments' ) . '"' );
	$pub = publish_reviewed( $eid );
	list( $lc, $lb ) = http( get_permalink( $eid ) );
	t( 'L10N-2', 'a Greek document renders the Comments default in Greek',
		200 === $lc && false !== strpos( $lb, 'Δημοσιευμένο έγγραφο' ) && false === strpos( $lb, 'Published Document' ), "HTTP $lc" );
	// an editor's own text must still win
	update_post_meta( $eid, Lifecycle::M . 'comments', 'Αναθεώρηση μετά από έλεγχο' );
	clean_post_cache( $eid );
	list( $lc2, $lb2 ) = http( get_permalink( $eid ) );
	t( 'L10N-3', "an editor's own comment is shown instead of the default",
		200 === $lc2 && false !== strpos( $lb2, 'Αναθεώρηση μετά από έλεγχο' ) && false === strpos( $lb2, 'Δημοσιευμένο έγγραφο' ), "HTTP $lc2" );
	// a row written by an older version carries the English literal: it is treated as unset, not as editor text
	update_post_meta( $eid, Lifecycle::M . 'comments', 'Published Document' );
	clean_post_cache( $eid );
	list( $lc3, $lb3 ) = http( get_permalink( $eid ) );
	t( 'L10N-4', 'a Greek row stored by an earlier version is re-rendered in Greek without a migration',
		200 === $lc3 && false !== strpos( $lb3, 'Δημοσιευμένο έγγραφο' ) && false === strpos( $lb3, 'Published Document' ), "HTTP $lc3" );
} else {
	foreach ( array( 'L10N-1', 'L10N-2', 'L10N-3', 'L10N-4' ) as $k ) {
		t( $k, 'Comments cell follows the document language', false, is_wp_error( $el ) ? $el->get_error_message() : 'no draft' );
	}
}
$en2 = import( 'guidelines_en.pdf', 'en' );
if ( ! is_wp_error( $en2 ) && ! empty( $en2['post_id'] ) ) {
	$e2 = (int) $en2['post_id'];
	publish_reviewed( $e2 );
	list( $ec, $eb ) = http( get_permalink( $e2 ) );
	t( 'L10N-5', 'an English document still renders the English default (no regression for existing sites)',
		200 === $ec && false !== strpos( $eb, 'Published Document' ), "HTTP $ec" );
} else {
	t( 'L10N-5', 'an English document still renders the English default', false, is_wp_error( $en2 ) ? $en2->get_error_message() : 'no draft' );
}

echo "\nRESULT pass={$GLOBALS['R']['pass']} fail={$GLOBALS['R']['fail']}\n";
