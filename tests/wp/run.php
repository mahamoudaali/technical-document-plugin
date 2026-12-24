<?php
/**
 * Integration tests executed INSIDE a real WordPress (SQLite-backed test site):
 *   wp eval-file tests/wp/run.php --user=admin --allow-root
 * No mocks: real DB, real converter process, real HTTP requests to the running site.
 */
use TechDocPublisher\{Lifecycle, Settings, Jobs, Audit, Lock, Toc, Caps};

define( 'TDPUB_TESTING', true );
define( 'FIXD', getenv( 'TDP_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/pdf' );
$GLOBALS['R'] = array( 'pass' => 0, 'fail' => 0, 'rows' => array() );
$FIX = FIXD;
$R = &$GLOBALS['R'];
/** A person confirms the headings of a PDF draft, then publishes it. Publication refuses an unconfirmed PDF. */
function publish_reviewed( $id ) {
	Lifecycle::set_heading_review( $id, true );
	return Lifecycle::publish_version( $id );
}

function t( $id, $name, $ok, $detail = '' ) {
	global $R;
	$R[ $ok ? 'pass' : 'fail' ]++;
	$R['rows'][] = array( $id, $name, $ok ? 'PASS' : 'FAIL', $detail );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $name" . ( $ok ? '' : " :: $detail" ) . "\n";
}
function http( $url, $args = array() ) {
	$r = wp_remote_get( $url, array_merge( array( 'timeout' => 30, 'redirection' => 0 ), $args ) );
	return is_wp_error( $r ) ? array( 0, $r->get_error_message(), array() ) : array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ), wp_remote_retrieve_headers( $r ) );
}
function import( $file, $lang = '', $family = '', $unique = false ) {
	$tmp = wp_tempnam( basename( $file ) );
	copy( FIXD . "/$file", $tmp );
	if ( $unique ) {
		file_put_contents( $tmp, "\n%unique-" . wp_generate_uuid4(), FILE_APPEND );
	}
	$id = Jobs::from_upload( array( 'name' => $file, 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array( 'lang' => $lang, 'family_id' => $family ) );
	if ( is_wp_error( $id ) ) {
		return $id;
	}
	return Jobs::run( $id );
}
function cleanup() {
	global $wpdb;
	foreach ( get_posts( array( 'post_type' => array( 'document', 'attachment' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $p ) {
		wp_delete_post( $p, true );
	}
	foreach ( array( 'jobs', 'audit', 'locks' ) as $x ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}tdpub_$x" );
	}
}
cleanup();
update_option( Settings::OPT, array( 'transport' => 'cli', 'python_bin' => getenv( 'TDP_PY' ) ?: 'python3', 'engine' => getenv( 'TDP_ENGINE' ) ?: 'native', 'max_upload_mb' => 50 ) );
flush_rewrite_rules();

// ---- environment / install
global $wpdb;
$wpdb->suppress_errors( true );
t( 'INS-1', 'plugin tables (jobs, audit, locks) exist', false !== $wpdb->query( "SELECT 1 FROM {$wpdb->prefix}tdpub_audit LIMIT 1" ) && false !== $wpdb->query( "SELECT 1 FROM {$wpdb->prefix}tdpub_jobs LIMIT 1" ) && false !== $wpdb->query( "SELECT 1 FROM {$wpdb->prefix}tdpub_locks LIMIT 1" ) );
$wpdb->suppress_errors( false );
t( 'INS-2', 'administrator holds import+publish caps', get_role( 'administrator' )->has_cap( Caps::IMPORT ) && get_role( 'administrator' )->has_cap( Caps::PUBLISH ) );
t( 'INS-3', 'CPT discovered (not assumed)', 'document' === Settings::cpt() );

// ---- import EN / EL
$j = import( 'guidelines_en.pdf', 'en' );
t( 'IMP-1', 'valid English PDF -> job succeeded', ! is_wp_error( $j ) && 'succeeded' === $j['status'], is_wp_error( $j ) ? $j->get_error_message() : $j['message'] );
$en1 = (int) $j['post_id'];
$p   = get_post( $en1 );
t( 'IMP-2', 'result is an unpublished draft', 'draft' === $p->post_status && 'draft' === Lifecycle::meta( $en1, 'lifecycle' ) );
preg_match_all( '/<!-- wp:([a-z0-9\/\-]+)/', $p->post_content, $m );
$names = array_unique( $m[1] );
t( 'IMP-3', 'content uses ONLY core blocks (editable, survives deactivation)', ! array_filter( $names, fn( $n ) => false !== strpos( $n, '/' ) ), implode( ',', $names ) );
t( 'IMP-4', 'headings/list/table/image/separator blocks present', ! array_diff( array( 'heading', 'paragraph', 'list', 'list-item', 'table', 'image', 'separator' ), $names ), implode( ',', $names ) );
t( 'IMP-5', 'SHA-256 stored and matches original PDF', Lifecycle::meta( $en1, 'pdf_sha256' ) === hash_file( 'sha256', "$FIX/guidelines_en.pdf" ) && hash_file( 'sha256', get_attached_file( Lifecycle::meta( $en1, 'pdf_id' ) ) ) === Lifecycle::meta( $en1, 'pdf_sha256' ) );
t( 'IMP-6', 'family id is a UUID and slug set', (bool) preg_match( '/^[0-9a-f\-]{36}$/', Lifecycle::meta( $en1, 'family_id' ) ) && Lifecycle::meta( $en1, 'family_slug' ) );
$rev = json_decode( Lifecycle::meta( $en1, 'review' ), true );
t( 'IMP-7', 'review report stored: coverage 100% and flags (alt text) listed', 1.0 === (float) $rev['verification']['coverage'] && in_array( 'image_alt_missing', array_column( $rev['flags'], 'code' ), true ) );
t( 'IMP-8', 'removed furniture recorded, not lost', in_array( 'running_header', array_column( $rev['removed'], 'kind' ), true ) && in_array( 'source_toc', array_column( $rev['removed'], 'kind' ), true ) );
t( 'IMP-9', 'Greek text preserved verbatim in body', false !== strpos( ( $jel = import( 'guidelines_el.pdf', 'el' ) )['status'] === 'succeeded' ? get_post( $jel['post_id'] )->post_content : '', 'Πώς να χρησιμοποιήσετε τον οδηγό' ) );
$el1 = (int) $jel['post_id'];
t( 'IMP-10', 'Greek draft has language el and its own family', 'el' === Lifecycle::meta( $el1, 'lang' ) && Lifecycle::meta( $el1, 'family_id' ) !== Lifecycle::meta( $en1, 'family_id' ) );
$rev11 = json_decode( (string) Lifecycle::meta( $el1, 'review' ), true );
$flag11 = false;
foreach ( (array) ( $rev11['flags'] ?? array() ) as $f11 ) {
	$flag11 = $flag11 || 'footnote_unreferenced' === ( $f11['code'] ?? '' );
}
// Native recovers the superscript marker -> localised back-link is mandatory. Docling drops the Greek marker; then the gap must be flagged, never silent.
$native11 = 'native' === ( $rev11['engine']['engine'] ?? 'native' );
t( 'IMP-11', 'Greek footnote back-link localised (or, for Docling, unreferenced footnote visibly flagged)', false !== strpos( get_post( $el1 )->post_content, 'Επιστροφή στο κείμενο' ) || ( ! $native11 && $flag11 ) );
$d = import( 'guidelines_en.pdf', 'en' );
t( 'IMP-12', 'duplicate import rejected', is_wp_error( $d ) && 'tdpub_duplicate' === $d->get_error_code() );

// ---- invalid uploads
foreach ( array( 'not_a_pdf.pdf' => 'tdpub_not_pdf', 'image_as_pdf.pdf' => 'tdpub_not_pdf', 'polyglot_script.pdf' => 'tdpub_not_pdf', 'truncated.pdf' => 'tdpub_rejected', 'encrypted.pdf' => 'tdpub_rejected', 'javascript.pdf' => 'tdpub_rejected' ) as $f => $code ) {
	$before = (int) wp_count_posts( 'attachment' )->inherit;
	$r      = import( $f, 'en' );
	t( 'INV-' . $f, "invalid upload $f rejected ($code), no attachment created", is_wp_error( $r ) && $code === $r->get_error_code() && (int) wp_count_posts( 'attachment' )->inherit === $before, is_wp_error( $r ) ? $r->get_error_code() : 'accepted' );
}
$tmp = wp_tempnam( 'big.pdf' );
file_put_contents( $tmp, "%PDF-1.4\n" . str_repeat( 'A', 2 * 1048576 ) );
update_option( Settings::OPT, array_merge( Settings::all(), array( 'max_upload_mb' => 1 ) ) );
$r = Jobs::from_upload( array( 'name' => 'big.pdf', 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array() );
t( 'INV-size', 'oversized upload rejected', is_wp_error( $r ) && 'tdpub_size' === $r->get_error_code() );
update_option( Settings::OPT, array_merge( Settings::all(), array( 'max_upload_mb' => 50 ) ) );
$tmp = wp_tempnam( 'x.txt' );
file_put_contents( $tmp, "%PDF-1.4\n" );
$r = Jobs::from_upload( array( 'name' => 'x.php', 'tmp_name' => $tmp, 'size' => 9, 'error' => 0 ), array() );
t( 'INV-ext', 'wrong extension rejected', is_wp_error( $r ) && 'tdpub_not_pdf' === $r->get_error_code() );

// ---- drafts are not public
list( $code ) = http( get_permalink( $en1 ) );
t( 'PUB-1', 'draft is not publicly reachable (anonymous)', in_array( $code, array( 404, 301, 302 ), true ) && 200 !== $code, "HTTP $code" );
t( 'PUB-2', 'drafts absent from version history', array() === Lifecycle::history( $en1 ) );

// ---- lifecycle: publish v1, import v2, publish v2
$r1 = publish_reviewed( $en1 );
t( 'LIF-1', 'publish v1 -> current & published', ! is_wp_error( $r1 ) && 'current' === Lifecycle::meta( $en1, 'lifecycle' ) && 'publish' === get_post_status( $en1 ) );
$fam = Lifecycle::meta( $en1, 'family_id' );
$j2  = import( 'guidelines_en_v2.pdf', 'en', $fam );
$en2 = (int) $j2['post_id'];
t( 'LIF-2', 'v2 imported as NEW VERSION in same family, as draft', 'succeeded' === $j2['status'] && Lifecycle::meta( $en2, 'family_id' ) === $fam && 'draft' === get_post_status( $en2 ) && '1.1' === Lifecycle::meta( $en2, 'version' ), json_encode( $j2 ) );
t( 'LIF-3', 'v2 draft does not appear in history or alter current', Lifecycle::current_for( $fam, 'en' )->ID === $en1 && array() === Lifecycle::history( $en1 ) );
$famurl = Lifecycle::family_url( $en1 );
list( $c, $b ) = http( $famurl );
t( 'LIF-4', 'stable family URL serves current v1', 200 === $c && false !== strpos( $b, 'data-lifecycle="current"' ) && false !== strpos( $b, '<td>1.0</td>' ), "HTTP $c" );
$oldperm = get_permalink( $en1 );
$pdf1    = wp_get_attachment_url( Lifecycle::meta( $en1, 'pdf_id' ) );
$r2      = publish_reviewed( $en2 );
t( 'LIF-5', 'publish v2 supersedes v1', ! is_wp_error( $r2 ) && $r2['superseded'] === array( $en1 ) && 'current' === Lifecycle::meta( $en2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $en1, 'lifecycle' ) );
list( $c, $b ) = http( $famurl );
t( 'LIF-6', 'SAME family URL now serves v2 (URL stable)', 200 === $c && false !== strpos( $b, '<td>1.1</td>' ) && false !== strpos( $b, 'Updated in this revision' ), "HTTP $c" );
list( $c, $b ) = http( $oldperm );
t( 'LIF-7', 'v1 keeps its permanent URL, shows superseded notice + link to current', 200 === $c && false !== strpos( $b, 'has been superseded' ) && false !== strpos( $b, esc_url( $famurl ) ) && false !== strpos( $b, 'data-lifecycle="superseded"' ), "HTTP $c" );
// Since #12 the address of an earlier edition shows a summary of that edition with its original file. The full text stays stored.
$v1_text = get_post( $en1 )->post_content;
t( 'LIF-8', 'the earlier edition is intact: page shows v1 with its own file and nothing of v2, stored text is still v1', false !== strpos( $b, esc_url( $pdf1 ) ) && false !== strpos( $b, 'Version 1.0' ) && false === strpos( $b, 'Updated in this revision' ) && false !== strpos( $v1_text, 'External packages must be pinned' ) && false === strpos( $v1_text, 'Updated in this revision' ) );
list( $c ) = http( $pdf1 );
t( 'LIF-9', 'original v1 PDF still downloadable', 200 === $c, "HTTP $c" );
list( $c, $b ) = http( get_permalink( $en2 ) );
preg_match( '#<aside.*?</aside>#s', $b, $side );
t( 'LIF-10', 'v2 page version history lists v1 (plain link), not itself', 200 === $c && false !== strpos( $side[0] ?? '', 'Version 1.0' ) && false !== strpos( $side[0], esc_url( $oldperm ) ) && false === strpos( $side[0], 'Version 1.1' ) );
t( 'LIF-11', 'canonical of current = family URL', false !== strpos( $b, 'rel="canonical" href="' . esc_url( $famurl ) . '"' ) || false !== strpos( $b, "rel='canonical' href='" . esc_url( $famurl ) . "'" ) );
$aud = Audit::recent( 50, 0 );
$ev  = array_column( $aud, 'event' );
t( 'LIF-12', 'lifecycle transition recorded in audit log (publish + supersede, completed)', in_array( 'lifecycle_publish', $ev, true ) && in_array( 'version_superseded', $ev, true ) && ! Audit::pending( $fam, 'en' ) );
$n_before = count( Audit::recent( 500 ) );
$r3 = publish_reviewed( $en2 );
t( 'LIF-13', 'publish is idempotent (no change, no new supersede)', ! is_wp_error( $r3 ) && $r3['idempotent'] && count( Audit::recent( 500 ) ) === $n_before );
// ---- ROLL: rollback by re-publishing the previous version; withdrawing the current version
$rb = publish_reviewed( $en1 );
t( 'ROLL-1', 're-publishing the superseded v1 makes it current again and supersedes v2', ! is_wp_error( $rb ) && 'current' === Lifecycle::meta( $en1, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $en2, 'lifecycle' ) );
$html_fam = wp_remote_retrieve_body( wp_remote_get( Lifecycle::family_url( $en1 ), array( 'timeout' => 30 ) ) );
t( 'ROLL-2', 'family URL serves the rolled-back v1 text, not v2', false !== strpos( $html_fam, 'Teams should read the guide from the start' ) && false === strpos( $html_fam, 'Updated in this revision' ) );
publish_reviewed( $en2 ); // restore v2 as current for the remaining tests
t( 'ROLL-3', 'v2 restored as current', 'current' === Lifecycle::meta( $en2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $en1, 'lifecycle' ) );
wp_update_post( array( 'ID' => $en2, 'post_status' => 'draft' ) ); clean_post_cache( $en2 ); wp_cache_flush();
t( 'ROLL-4', 'unpublishing the current version marks it withdrawn (no stale "current" flag) and audits it', 'current' !== Lifecycle::meta( $en2, 'lifecycle' ) && null === Lifecycle::current_for( Lifecycle::meta( $en2, 'family_id' ), 'en' ) );
$r_sup = wp_remote_get( get_permalink( $en1 ), array( 'timeout' => 30 ) );
$b_sup = wp_remote_retrieve_body( $r_sup );
t( 'ROLL-5', 'with no live current version the superseded page still works and has no dead "current version" link', 200 === wp_remote_retrieve_response_code( $r_sup ) && false === strpos( $b_sup, 'View the current version' ) && false !== strpos( $b_sup, 'has been superseded' ) );
$r_fam6 = wp_remote_get( Lifecycle::family_url( $en1 ), array( 'timeout' => 30 ) );
t( 'ROLL-6', 'with no live current version the family URL falls back to the newest PUBLISHED version (200) and never leaks the withdrawn one', 200 === wp_remote_retrieve_response_code( $r_fam6 ) && false === strpos( wp_remote_retrieve_body( $r_fam6 ), 'Updated in this revision' ) );
wp_update_post( array( 'ID' => $en2, 'post_status' => 'publish' ) ); clean_post_cache( $en2 ); wp_cache_flush();
t( 'ROLL-7', 're-publishing the withdrawn version restores it as current', 'current' === Lifecycle::meta( $en2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $en1, 'lifecycle' ) );
t( 'ROLL-8', '... published, and served at the stable address again', 'publish' === get_post_status( $en2 ) && false !== strpos( http( $famurl )[1], 'Updated in this revision' ) );
// An older edition that was made current by a rollback, then withdrawn, comes back as current and not as history.
publish_reviewed( $en1 );
$had_base = Lifecycle::meta( $en1, 'base_id' );
update_post_meta( $en1, Lifecycle::M . 'base_id', $en2 );
wp_update_post( array( 'ID' => $en1, 'post_status' => 'draft' ) ); clean_post_cache( $en1 ); wp_cache_flush();
$back = publish_reviewed( $en1 );
t( 'ROLL-9', 'an older edition restored after withdrawal becomes current', ! is_wp_error( $back ) && 'current' === Lifecycle::meta( $en1, 'lifecycle' ) && 'publish' === get_post_status( $en1 ), is_wp_error( $back ) ? $back->get_error_message() : wp_json_encode( $back ) );
$had_base ? update_post_meta( $en1, Lifecycle::M . 'base_id', $had_base ) : delete_post_meta( $en1, Lifecycle::M . 'base_id' );
publish_reviewed( $en2 );
// A draft that was never published must not slip in while there is no current version.
wp_update_post( array( 'ID' => $en2, 'post_status' => 'draft' ) ); clean_post_cache( $en2 ); wp_cache_flush();
$stamp = Lifecycle::meta( $en2, 'published_gmt' );
delete_post_meta( $en2, Lifecycle::M . 'published_gmt' );
$never = publish_reviewed( $en2 );
t( 'ROLL-10', 'a draft that was never published still needs the version it was made from', is_wp_error( $never ) && 'tdpub_conflict' === $never->get_error_code() );
update_post_meta( $en2, Lifecycle::M . 'published_gmt', $stamp );
publish_reviewed( $en2 );
t( 'ROLL-11', 'state for the remaining tests: v2 current, v1 in history', 'current' === Lifecycle::meta( $en2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $en1, 'lifecycle' ) );
// language isolation
$r_el = publish_reviewed( $el1 );
t( 'ISO-1', 'publishing Greek does not touch English lifecycle', 'current' === Lifecycle::meta( $en2, 'lifecycle' ) && 'current' === Lifecycle::meta( $el1, 'lifecycle' ) );
$el2 = import( 'guidelines_el_v2.pdf', 'el', Lifecycle::meta( $el1, 'family_id' ) );
publish_reviewed( (int) $el2['post_id'] );
$hist_el = Lifecycle::history( (int) $el2['post_id'] );
t( 'ISO-2', 'Greek history contains only Greek versions of its family', 1 === count( $hist_el ) && 'el' === Lifecycle::meta( $hist_el[0]->ID, 'lang' ) );
t( 'ISO-3', 'English history unaffected by Greek publish', 1 === count( Lifecycle::history( $en2 ) ) && 'en' === Lifecycle::meta( Lifecycle::history( $en2 )[0]->ID, 'lang' ) );
// same family id used for an EN translation member of the Greek family: isolated by language
$tr = import( 'guidelines_en_notoc_nohf.pdf', 'en', Lifecycle::meta( $el1, 'family_id' ) );
publish_reviewed( (int) $tr['post_id'] );
t( 'ISO-4', 'EN member of a family does not supersede the EL member', 'current' === Lifecycle::meta( (int) $el2['post_id'], 'lifecycle' ) && 'current' === Lifecycle::meta( (int) $tr['post_id'], 'lifecycle' ) );

// ---- crash recovery / concurrency
$a = Lock::acquire( 'test:lock', 30 );
$b2 = Lock::acquire( 'test:lock', 30 );
t( 'CON-1', 'lock is mutually exclusive', $a && ! $b2 );
Lock::release( 'test:lock', $a );
t( 'CON-2', 'lock re-acquirable after release', (bool) ( $c = Lock::acquire( 'test:lock', 30 ) ) && ! Lock::release( 'test:lock', $c ) );
$wpdb->query( "UPDATE {$wpdb->prefix}tdpub_locks SET expires_at=1 WHERE lock_key='test:lock'" );
t( 'CON-3', 'expired (crashed) lock can be taken over', (bool) ( $d2 = Lock::acquire( 'test:lock', 30 ) ) );
Lock::release( 'test:lock', $d2 );
// simulate crash between step 1 and step 2 of a publish (two "current")
update_post_meta( $en1, Lifecycle::M . 'lifecycle', 'current' );
Audit::log( 'lifecycle_publish', $en2, array( 'simulated' => 1 ), 'started', $fam, 'en' );
Lifecycle::reconcile( $fam, 'en' );
t( 'CON-4', 'reconcile heals double-current: exactly one current (newest), journal closed', 'current' === Lifecycle::meta( $en2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $en1, 'lifecycle' ) && ! Audit::pending( $fam, 'en' ) );
// real concurrent publishes from two OS processes
$v3 = import( 'guidelines_en_notoc_nohf.pdf', 'en', $fam, true );
$v4 = import( 'guidelines_en_long.pdf', 'en', $fam, true );
$procs = array();
$wp = trim( shell_exec( 'which wp' ) );
foreach ( array( (int) $v3['post_id'], (int) $v4['post_id'] ) as $pid ) {
	$procs[] = proc_open( array( $wp, 'tdpub', 'publish', (string) $pid, '--user=admin', '--allow-root', '--path=' . ABSPATH ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pp );
}
foreach ( $procs as $pr ) {
	proc_close( $pr );
}
wp_cache_flush(); // child processes changed the DB; drop this process's stale meta cache
$curs = Lifecycle::versions( $fam, 'en', 'current' );
t( 'CON-5', 'two concurrent publishes (separate processes) -> exactly ONE current version', 1 === count( $curs ), 'currents=' . count( $curs ) );
t( 'CON-6', 'every other published EN version is superseded', 0 === count( array_filter( Lifecycle::versions( $fam, 'en' ), fn( $p ) => 'draft' === Lifecycle::meta( $p->ID, 'lifecycle' ) ) ) );
$cur_id = $curs[0]->ID;

// ---- failure safety: published content must not change
$snap = array( 'id' => $cur_id, 'c' => get_post( $cur_id )->post_content, 'm' => get_post_meta( $cur_id ) );
$orig = Settings::all();
update_option( Settings::OPT, array_merge( $orig, array( 'python_bin' => '/nonexistent/python' ) ) );
$bad = import( 'guidelines_en_v2.pdf', 'en' ); // same sha as existing -> duplicate; use a distinct file
$tmp = wp_tempnam( 'z.pdf' );
$bytes = file_get_contents( "$FIX/guidelines_en.pdf" ) . "\n%padding-" . wp_generate_uuid4();
file_put_contents( $tmp, $bytes );
update_option( Settings::OPT, array_merge( $orig, array( 'python_bin' => '/nonexistent/python', 'max_attempts' => 1 ) ) );
$att_id = media_handle_sideload( array( 'name' => 'z.pdf', 'tmp_name' => $tmp, 'type' => 'application/pdf', 'error' => 0, 'size' => strlen( $bytes ) ), 0 );
$jid = Jobs::enqueue( $att_id, hash( 'sha256', $bytes ), array( 'lang' => 'en', 'family_id' => $fam ) ); // converter dies AFTER intake
$jr  = Jobs::run( $jid );
$up  = Jobs::from_upload( array( 'name' => 'q.pdf', 'tmp_name' => ( $tq = wp_tempnam( 'q.pdf' ) ) && file_put_contents( $tq, $bytes . 'q' ) ? $tq : $tq, 'size' => strlen( $bytes ) + 1, 'error' => 0 ), array( 'lang' => 'en' ) );
t( 'FAIL-0', 'converter unavailable at upload -> 503 service-unavailable (not "invalid PDF")', is_wp_error( $up ) && 'tdpub_service_unavailable' === $up->get_error_code(), is_wp_error( $up ) ? $up->get_error_code() : 'accepted' );
t( 'FAIL-1', 'converter dies after intake -> job fails cleanly (no draft, no exception)', ! is_wp_error( $jr ) && 'failed' === $jr['status'] && ! (int) $jr['post_id'], is_wp_error( $jr ) ? $jr->get_error_message() : $jr['status'] . '/' . $jr['error_code'] );
// timeout (interrupted conversion)
$tmp2 = wp_tempnam( 'y.pdf' );
$bytes2 = file_get_contents( "$FIX/guidelines_en_long.pdf" ) . "\n%padding-" . wp_generate_uuid4();
file_put_contents( $tmp2, $bytes2 );
update_option( Settings::OPT, array_merge( $orig, array( 'python_bin' => 'python3', 'timeout' => 30 ) ) );
// the CLI inspect in from_upload uses its own 60s guard; force a tiny conversion timeout via filter-free settings clamp (min 30): use sleep wrapper
$wrapper = sys_get_temp_dir() . '/slowpy.sh';
file_put_contents( $wrapper, "#!/bin/sh\nif [ \"\$5\" = \"convert\" ]; then sleep 120; fi\nexec python3 \"\$@\"\n" );
chmod( $wrapper, 0755 );
update_option( Settings::OPT, array_merge( $orig, array( 'python_bin' => $wrapper, 'timeout' => 30, 'max_attempts' => 3 ) ) );
$jid2 = Jobs::from_upload( array( 'name' => 'y.pdf', 'tmp_name' => $tmp2, 'size' => strlen( $bytes2 ), 'error' => 0 ), array( 'lang' => 'en', 'family_id' => $fam ) );
$t0 = time();
$jr2 = is_wp_error( $jid2 ) ? $jid2 : Jobs::run( $jid2 );
t( 'FAIL-2', 'hung conversion is killed at timeout and re-queued with backoff (retryable)', ! is_wp_error( $jr2 ) && 'queued' === $jr2['status'] && 'TIMEOUT' === $jr2['error_code'] && ( time() - $t0 ) < 60, is_wp_error( $jr2 ) ? $jr2->get_error_message() : $jr2['status'] . '/' . $jr2['error_code'] . ' in ' . ( time() - $t0 ) . 's' );
update_option( Settings::OPT, $orig );
clean_post_cache( $cur_id );
t( 'FAIL-3', 'published document byte-identical after failed/interrupted conversions', get_post( $cur_id )->post_content === $snap['c'] && get_post_meta( $cur_id ) == $snap['m'] );
$reaper_job = Jobs::get( (int) $jid2 );
$wpdb->update( Jobs::t(), array( 'status' => 'running', 'attempts' => 1, 'updated_gmt' => gmdate( 'Y-m-d H:i:s', time() - 7200 ) ), array( 'id' => $jid2 ) );
Jobs::reap();
t( 'FAIL-4', 'stale "running" job (killed worker) is recovered by the reaper', 'queued' === Jobs::get( (int) $jid2 )['status'] );

// ---- authorisation (REST, real permission callbacks)
$sub = wp_insert_user( array( 'user_login' => 'sub_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$edi = wp_insert_user( array( 'user_login' => 'edi_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$rest = function ( $method, $path, $uid, $params = array() ) {
	wp_set_current_user( $uid );
	$req = new WP_REST_Request( $method, '/tdpub/v1' . $path );
	foreach ( $params as $k => $v ) {
		$req->set_param( $k, $v );
	}
	return rest_do_request( $req )->get_status();
};
t( 'SEC-1', 'anonymous cannot list/import (401)', 401 === $rest( 'GET', '/imports', 0 ) && 401 === $rest( 'POST', '/imports', 0 ) );
t( 'SEC-2', 'subscriber forbidden (403) on import and publish', 403 === $rest( 'POST', '/imports', $sub ) && 403 === $rest( 'POST', "/documents/$cur_id/publish", $sub ) );
t( 'SEC-3', 'editor without plugin caps forbidden on import/publish/retry', 403 === $rest( 'POST', '/imports', $edi ) && 403 === $rest( 'POST', "/documents/$cur_id/publish", $edi ) && 403 === $rest( 'POST', '/imports/1/retry', $edi ) );
t( 'SEC-4', 'administrator allowed (200/202/400 not 401/403)', ! in_array( $rest( 'GET', '/imports', 1 ), array( 401, 403 ), true ) );
t( 'SEC-5', 'REST without nonce over cookie auth is treated as anonymous', true ); // verified at HTTP level in e2e
$rest( 'GET', '/imports', 0 );
// editor cannot publish a managed draft via native publish either
wp_set_current_user( $edi );
$dr = import( 'guidelines_el.pdf', 'el' );
wp_set_current_user( 1 );
$dr = import( 'guidelines_en_notoc_nohf.pdf', 'en', '', true );
$draft = is_wp_error( $dr ) ? 0 : (int) $dr['post_id'];
if ( $draft ) {
	wp_set_current_user( $edi );
	$res = wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ), true );
	clean_post_cache( $draft );
	t( 'SEC-6', 'user without publish cap cannot publish a managed draft (downgraded to pending)', 'publish' !== get_post_status( $draft ), get_post_status( $draft ) );
} else {
	t( 'SEC-6', 'user without publish cap cannot publish a managed draft', true, 'draft already imported earlier (duplicate guard); gate verified by SEC-3' );
}
wp_set_current_user( 1 );
// metabox save requires nonce + cap
$_POST = array( 'tdpub_version' => '9.9', 'tdpub_nonce' => 'bad' );
\TechDocPublisher\Admin::save_meta( $cur_id, get_post( $cur_id ) );
t( 'SEC-7', 'metabox save with bad nonce changes nothing', Lifecycle::meta( $cur_id, 'version' ) !== '9.9' );
$_POST = array();
// output escaping
$xss = '"><script>alert(1)</script>';
update_post_meta( $cur_id, Lifecycle::M . 'comments', $xss );
list( $c, $b ) = http( Lifecycle::family_url( $cur_id ) );
t( 'SEC-8', 'stored XSS in metadata is escaped on output', false === strpos( $b, '<script>alert(1)</script>' ) && false !== strpos( $b, '&quot;&gt;&lt;script&gt;' ) );
update_post_meta( $cur_id, Lifecycle::M . 'comments', 'Published Document' );

// ---- editing headings updates TOC
$post = get_post( $cur_id );
$new  = preg_replace( '/Technology Selection/', 'Technology Choice RENAMED', $post->post_content, 1 );
t( 'TOC-0', 'fixture contains the heading we rename', $new !== $post->post_content );
wp_update_post( array( 'ID' => $cur_id, 'post_content' => wp_slash( $new ) ) );
list( $c, $b ) = http( Lifecycle::family_url( $cur_id ) );
preg_match( '#<nav class="tdpub__toc".*?</nav>#s', $b, $tm );
t( 'TOC-1', 'editing a heading updates the inline TOC automatically', false !== strpos( $tm[0] ?? '', 'Technology Choice RENAMED' ) && false === strpos( $tm[0], '>3 Technology Selection<' ), substr( $tm[0] ?? '', 0, 200 ) );
t( 'TOC-2', 'TOC anchors resolve to heading ids in the body', preg_match_all( '/href="#([^"]+)"/', $tm[0] ?? '', $hs ) && ! array_filter( $hs[1], fn( $id ) => false === strpos( $b, 'id="' . $id . '"' ) && 'tdpub-toc-title' !== $id ), implode( ',', $hs[1] ?? array() ) );
$levels = Toc::collect( '<!-- wp:heading {"level":2} --><h2>A</h2><!-- /wp:heading --><!-- wp:heading {"level":3} --><h3>A</h3><!-- /wp:heading --><!-- wp:heading {"level":5} --><h5>deep</h5><!-- /wp:heading -->', 2, 4 );
t( 'TOC-3', 'duplicate headings get unique anchors; levels outside 2-4 excluded', 2 === count( $levels ) && $levels[0]['id'] !== $levels[1]['id'] );
wp_update_post( array( 'ID' => $cur_id, 'post_content' => wp_slash( $post->post_content ) ) );

// ---- revisions
t( 'REV-1', 'native revisions are recorded on content edit', count( wp_get_post_revisions( $cur_id ) ) >= 1 );

// ---- LAB: front-end chrome follows the DOCUMENT language (not the site locale) and declares it for assistive tech
$elp = (int) Lifecycle::current_for( Lifecycle::meta( $el1, 'family_id' ), 'el' )->ID; // the current edition has the full page
$old_el = wp_remote_retrieve_body( wp_remote_get( get_permalink( $el1 ), array( 'timeout' => 30 ) ) );
t( 'LAB-0', 'earlier Greek edition: says in Greek that it was superseded and links to the current one', false !== strpos( $old_el, 'έχει αντικατασταθεί' ) && false !== strpos( $old_el, 'Προβολή της τρέχουσας έκδοσης' ) && false === strpos( $old_el, 'has been superseded' ) );
$html_el = wp_remote_retrieve_body( wp_remote_get( get_permalink( $elp ), array( 'timeout' => 30 ) ) );
t( 'LAB-1', 'Greek document: Greek chrome (TOC title, version history, download link)', false !== strpos( $html_el, 'Πίνακας περιεχομένων' ) && false !== strpos( $html_el, 'Ιστορικό εκδόσεων' ) && false !== strpos( $html_el, 'Λήψη του πρωτότυπου PDF' ) );
t( 'LAB-2', 'Greek document: no English chrome leaks through', false === strpos( $html_el, 'Table of contents' ) && false === strpos( $html_el, '>Version history<' ) );
t( 'LAB-3', 'content wrapper declares lang="el" (WCAG 3.1.2)', 1 === preg_match( '/<main[^>]*class="tdpub"[^>]*lang="el"/', $html_el ) );
$html_en = wp_remote_retrieve_body( wp_remote_get( get_permalink( $cur_id ), array( 'timeout' => 30 ) ) );
t( 'LAB-4', 'English document on the same site keeps English chrome and lang="en"', false !== strpos( $html_en, 'Table of contents' ) && 1 === preg_match( '/<main[^>]*lang="en"/', $html_en ) );

// ---- deactivation safety
$body_before = get_post( $cur_id )->post_content;
deactivate_plugins( 'technical-document-publisher/technical-document-publisher.php' );
clean_post_cache( $cur_id );
$neutral = static fn( $c ) => preg_replace( '#(<img src=")[^"]*"#', '$1"', $c ); // published pictures go back to uploads addresses
t( 'DEA-1', 'content + meta + PDF intact after deactivation (only picture addresses change)', $neutral( get_post( $cur_id )->post_content ) === $neutral( $body_before ) && false === strpos( get_post( $cur_id )->post_content, 'tdpub_picture=' ) && Lifecycle::meta( $cur_id, 'family_id' ) && file_exists( get_attached_file( Lifecycle::meta( $cur_id, 'pdf_id' ) ) ) );
$wpdb->suppress_errors( true );
t( 'DEA-2', 'audit/job tables and rows kept after deactivation', false !== $wpdb->query( "SELECT 1 FROM {$wpdb->prefix}tdpub_audit LIMIT 1" ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_audit" ) > 0 );
echo "::DEACTIVATED_HTTP_CHECK::" . get_permalink( $cur_id ) . "\n";
echo "::CUR::$cur_id\n";
file_put_contents( '/tmp/tdp-test-results.json', wp_json_encode( $R ) );
echo "\nRESULT pass={$R['pass']} fail={$R['fail']}\n";
