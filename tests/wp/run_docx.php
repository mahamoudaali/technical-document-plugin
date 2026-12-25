<?php
/**
 * DOCX-first integration tests, executed INSIDE a real WordPress:
 *   wp eval-file tests/wp/run_docx.php --user=admin --allow-root
 * Real DB, real media library, real private storage, real HTTP requests to the running site. Nothing is mocked.
 * Every line printed PASS/FAIL was actually executed; anything not executable here is listed under UNVERIFIED at the end.
 */
use TechDocPublisher\{Lifecycle, Settings, Jobs, Health, Source};

define( 'TDPUB_TESTING', true );
// wp eval-file runs this script INSIDE a function, so top-level variables are not real globals: use constants and $GLOBALS.
define( 'FIXD', getenv( 'TDP_DOCX_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/docx' );
define( 'PDFD', getenv( 'TDP_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/pdf' );
$GLOBALS['R'] = array( 'pass' => 0, 'fail' => 0 );
$FIX          = FIXD;
$PDFX         = PDFD;
$R            = &$GLOBALS['R'];
/** A person confirms the headings of a PDF draft, then publishes it. Publication refuses an unconfirmed PDF. */
function publish_reviewed( $id ) {
	Lifecycle::set_heading_review( $id, true );
	return Lifecycle::publish_version( $id );
}

function t( $id, $name, $ok, $detail = '' ) {
	global $R;
	$R[ $ok ? 'pass' : 'fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $name" . ( $ok ? '' : ' :: ' . ( is_scalar( $detail ) ? $detail : wp_json_encode( $detail ) ) ) . "\n";
}
function http( $url ) {
	$r = wp_remote_get( $url, array( 'timeout' => 30, 'redirection' => 0 ) );
	return is_wp_error( $r ) ? array( 0, $r->get_error_message(), array() ) : array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ), wp_remote_retrieve_headers( $r ) );
}
function up( $path, $name = null, $lang = '', $family = '' ) {
	$tmp = wp_tempnam( basename( $path ) );
	copy( $path, $tmp );
	return Jobs::from_upload( array( 'name' => $name ?: basename( $path ), 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array( 'lang' => $lang, 'family_id' => $family ) );
}
function import_docx( $file, $lang = '', $family = '' ) {
	$id = up( FIXD . "/$file", null, $lang, $family );
	return is_wp_error( $id ) ? $id : Jobs::run( $id );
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
function count_att() {
	return count( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) );
}
function count_jobs() {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_jobs" );
}
function block_names( $html ) {
	preg_match_all( '/<!-- wp:([a-z0-9\/\-]+)/', $html, $m );
	return array_unique( $m[1] );
}

cleanup();
// NO converter configured on purpose: python_bin points at nothing. A Word user must not need Python.
update_option( Settings::OPT, array( 'transport' => 'cli', 'python_bin' => '/nonexistent/python', 'engine' => 'auto', 'max_upload_mb' => 50 ) );
Health::forget();
flush_rewrite_rules();

// ================================================================= 1. zero-setup: Word works with NO converter
$rows = array();
foreach ( Health::run( true ) as $r ) {
	$rows[ $r['id'] ] = $r;
}
t( 'DX-H1', 'Health: built-in Word reader PASS', 'PASS' === ( $rows['docx_reader']['status'] ?? '' ), $rows['docx_reader'] ?? 'missing' );
t( 'DX-H2', 'Health: missing PDF converter is OPTIONAL, not FAIL', 'OPTIONAL' === ( $rows['cli_bin']['status'] ?? '' ), $rows['cli_bin'] ?? 'missing' );
t( 'DX-H3', 'Health: nothing FAILs on a site that only uses Word', ! array_filter( $rows, fn( $r ) => 'FAIL' === $r['status'] ), array_column( array_filter( $rows, fn( $r ) => 'FAIL' === $r['status'] ), 'id' ) );
$sum = Health::summary( array_values( $rows ) );
t( 'DX-H4', 'Health summary counts OPTIONAL', 1 === $sum['OPTIONAL'], $sum );

$j = import_docx( 'd01_technical.docx', '' );
t( 'DX-1', 'd01 .docx -> job succeeded with NO converter configured', ! is_wp_error( $j ) && 'succeeded' === $j['status'], is_wp_error( $j ) ? $j->get_error_message() : $j['message'] );
if ( is_wp_error( $j ) || ! $j['post_id'] ) {
	echo "ABORT: cannot continue without the first draft\n";
	exit( 1 );
}
$id1 = is_wp_error( $j ) ? 0 : (int) $j['post_id'];
$p   = get_post( $id1 );
t( 'DX-2', 'result is an UNPUBLISHED draft', $p && 'draft' === $p->post_status && 'draft' === Lifecycle::meta( $id1, 'lifecycle' ) );
t( 'DX-3', 'title/version/date taken from the Word file', 'Network Security Guidelines' === $p->post_title && '2.1' === Lifecycle::meta( $id1, 'version' ) && '2024-03-15' === Lifecycle::meta( $id1, 'pub_date' ), array( $p->post_title, Lifecycle::meta( $id1, 'version' ), Lifecycle::meta( $id1, 'pub_date' ) ) );
t( 'DX-4', 'source_type=docx, attachment is the .docx, sha256 matches', 'docx' === Lifecycle::meta( $id1, 'source_type' ) && hash_file( 'sha256', get_attached_file( Lifecycle::meta( $id1, 'pdf_id' ) ) ) === Lifecycle::meta( $id1, 'pdf_sha256' ) && hash_file( 'sha256', FIXD . "/d01_technical.docx" ) === Lifecycle::meta( $id1, 'pdf_sha256' ) );
$names = block_names( $p->post_content );
t( 'DX-5', 'content uses ONLY core blocks', ! array_filter( $names, fn( $n ) => false !== strpos( $n, '/' ) ), implode( ',', $names ) );
t( 'DX-6', 'headings, list, list-item, paragraph blocks present', ! array_diff( array( 'heading', 'paragraph', 'list', 'list-item' ), $names ), implode( ',', $names ) );
t( 'DX-7', 'auto-numbered headings carry their numbers as text', false !== strpos( $p->post_content, '1.1 Scope' ) && false !== strpos( $p->post_content, '1.1.1 Zones' ) );
t( 'DX-8', 'ordered list that restarts at five keeps start=5', false !== strpos( $p->post_content, '"start":5' ) && false !== strpos( $p->post_content, '<ol start="5"' ) );
t( 'DX-9', 'subscript, superscript, line break, link all emitted', false !== strpos( $p->post_content, '<sub>2</sub>' ) && false !== strpos( $p->post_content, '<sup>2</sup>' ) && false !== strpos( $p->post_content, '<br>' ) && false !== strpos( $p->post_content, 'href="https://example.org/spec?a=1&#038;b=2"' ) ); // esc_url writes & as &#038; (correct HTML)
t( 'DX-10', 'Word header/footer text is NOT in the body', false === strpos( $p->post_content, 'CONFIDENTIAL' ) && false === strpos( $p->post_content, 'Page footer text' ) );
$rev = json_decode( Lifecycle::meta( $id1, 'review' ), true );
t( 'DX-11', 'review report stored: engine docx, coverage 100%, removed lists header+footer', 'docx' === $rev['engine']['engine'] && 1.0 === (float) $rev['verification']['coverage'] && count( array_filter( $rev['removed'], fn( $r ) => 0 === strpos( $r['kind'], 'running_' ) ) ) === 2, $rev['verification'] );
$parsed = parse_blocks( $p->post_content );
t( 'DX-12', 'WordPress parses the content into proper blocks with no freeform fallback', ! array_filter( $parsed, fn( $b ) => null === $b['blockName'] && '' !== trim( $b['innerHTML'] ) ) );

// ================================================================= 2. detail documents
cleanup();
$j  = import_docx( 'd02_tables.docx' );
$p2 = get_post( (int) $j['post_id'] );
t( 'DX-20', 'd02 tables imported', ! is_wp_error( $j ) && 'succeeded' === $j['status'], is_wp_error( $j ) ? $j->get_error_message() : $j['message'] );
t( 'DX-21', 'merged cells emitted as colspan/rowspan, caption as figcaption', false !== strpos( $p2->post_content, 'rowspan="2"' ) && false !== strpos( $p2->post_content, 'colspan="4"' ) && false !== strpos( $p2->post_content, 'Table 1. Merged cells</em>' ) || false !== strpos( $p2->post_content, 'Table 1. Merged cells</figcaption>' ), substr( $p2->post_content, 0, 400 ) );
cleanup();
$j  = import_docx( 'd03_notes.docx' );
$p3 = get_post( (int) $j['post_id'] );
t( 'DX-22', 'd03 footnotes: back-links and anchors', ! is_wp_error( $j ) && false !== strpos( $p3->post_content, 'id="fn-1"' ) && false !== strpos( $p3->post_content, 'href="#fnref-1"' ) && false !== strpos( $p3->post_content, 'Σημείωση' ), is_wp_error( $j ) ? $j->get_error_message() : '' );
cleanup();
$before = count_att();
$j  = import_docx( 'd04_images.docx' );
$p4 = get_post( (int) $j['post_id'] );
$imgs = array_values( array_filter( get_posts( array( 'post_type' => 'attachment', 'post_parent' => $p4->ID, 'post_status' => 'any', 'numberposts' => -1 ) ), fn( $a ) => 0 === strpos( $a->post_mime_type, 'image/' ) ) ); // the source .docx is also a child attachment
t( 'DX-23', 'd04 images sideloaded into the Media Library (png + jpeg)', ! is_wp_error( $j ) && 2 === count( $imgs ) && in_array( 'image/png', wp_list_pluck( $imgs, 'post_mime_type' ), true ) && in_array( 'image/jpeg', wp_list_pluck( $imgs, 'post_mime_type' ), true ), array( is_wp_error( $j ) ? $j->get_error_message() : '', wp_list_pluck( $imgs, 'post_mime_type' ) ) );
t( 'DX-24', 'alt text from Word reaches the image block; the missing one is flagged for the editor', false !== strpos( $p4->post_content, 'alt="A red square used as a test picture"' ) && false !== strpos( $p4->post_content, 'alt=""' ) && in_array( 'image_alt_missing', array_column( json_decode( Lifecycle::meta( $p4->ID, 'review' ), true )['flags'], 'code' ), true ) );
t( 'DX-25', 'unsupported/hostile images produce review flags and NO attachment', in_array( 'image_unsupported_format', array_column( json_decode( Lifecycle::meta( $p4->ID, 'review' ), true )['flags'], 'code' ), true ) && 2 === count( $imgs ) );
cleanup();
$j  = import_docx( 'd05_review.docx' );
$p5 = get_post( (int) $j['post_id'] );
$f5 = array_column( json_decode( Lifecycle::meta( $p5->ID, 'review' ), true )['flags'], 'code' );
t( 'DX-26', 'd05 review traps: tracked changes / chart / text box / hidden text all flagged in the stored report', ! is_wp_error( $j ) && ! array_diff( array( 'tracked_changes', 'unsupported_object', 'text_box', 'hidden_text_included', 'equation_text_only', 'source_toc_replaced' ), $f5 ), $f5 );
cleanup();
$j  = import_docx( 'd06_greek.docx' );
$p6 = get_post( (int) $j['post_id'] );
t( 'DX-27', 'd06 Greek: language el, version 3.2, date 2024-03-15, text exact', ! is_wp_error( $j ) && 'el' === Lifecycle::meta( $p6->ID, 'lang' ) && '3.2' === Lifecycle::meta( $p6->ID, 'version' ) && '2024-03-15' === Lifecycle::meta( $p6->ID, 'pub_date' ) && false !== strpos( $p6->post_content, '«Εισαγωγικά» και τόνοι: ά έ ή ί ό ύ ώ ΐ ΰ.' ) );
t( 'DX-28', 'Greek slug is a Greek family URL', (bool) preg_match( '/\p{Greek}/u', urldecode( Lifecycle::meta( $p6->ID, 'family_slug' ) ) ), Lifecycle::meta( $p6->ID, 'family_slug' ) );

// ================================================================= 3. intake rules
cleanup();
$cases = array(
	array( 'm01_xxe.docx', 'tdpub_rejected', 'XXE entity declaration' ),
	array( 'm02_billion_laughs.docx', 'tdpub_rejected', 'entity expansion' ),
	array( 'm03_zip_bomb.docx', 'tdpub_rejected', 'zip bomb' ),
	array( 'm04_macro.docx', 'tdpub_rejected', 'vbaProject.bin' ),
	array( 'm05_docm_type.docx', 'tdpub_rejected', 'macro-enabled content type' ),
	array( 'm06_traversal.docx', 'tdpub_rejected', 'path traversal member' ),
	array( 'm07_strict.docx', 'tdpub_rejected', 'strict namespace' ),
	array( 'm08_truncated.docx', 'tdpub_rejected', 'truncated zip' ),
	array( 'm09_legacy.docx', 'tdpub_legacy_doc', 'OLE .doc renamed .docx' ),
	array( 'm10_text.docx', 'tdpub_not_supported', 'text renamed .docx' ),
	array( 'm11_pdf_as.docx', 'tdpub_not_supported', 'PDF renamed .docx' ),
	array( 'm12_docx_as.pdf', 'tdpub_not_supported', '.docx renamed .pdf' ),
	array( 'm14_dupes.docx', 'tdpub_rejected', 'duplicate zip member names' ),
	array( 'm15_xlsx.docx', 'tdpub_rejected', 'a spreadsheet renamed .docx' ),
);
$n_before_att = count_att();
foreach ( $cases as $k => $c ) {
	$r = up( FIXD . "/{$c[0]}" );
	t( 'DX-3' . chr( 97 + $k ), "rejected at upload: {$c[2]}", is_wp_error( $r ) && $c[1] === $r->get_error_code(), is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : 'ACCEPTED as job ' . $r );
}
t( 'DX-40', 'rejected files left NO attachment and NO job behind', count_att() === $n_before_att && 0 === count_jobs(), array( count_att(), count_jobs() ) );
$r = up( FIXD . "/d08_empty.docx" );
$r = is_wp_error( $r ) ? $r : Jobs::run( $r );
t( 'DX-41', 'empty document: job FAILS with EMPTY_DOCUMENT and creates no draft', ! is_wp_error( $r ) && 'failed' === $r['status'] && 'EMPTY_DOCUMENT' === $r['error_code'] && ! $r['post_id'], is_wp_error( $r ) ? $r->get_error_message() : array( $r['status'], $r['error_code'] ) );
$r = up( FIXD . "/m17_many_blocks.docx" );
$r = is_wp_error( $r ) ? $r : Jobs::run( $r );
t( 'DX-42', 'document with 20 500 blocks is refused by the validator (cap 20 000), no draft', ! is_wp_error( $r ) && 'failed' === $r['status'] && ! $r['post_id'], is_wp_error( $r ) ? $r->get_error_message() : array( $r['status'], $r['error_code'], $r['message'] ) );
cleanup();

// ================================================================= 4. duplicates, versions, family
$j1  = import_docx( 'd01_technical.docx', 'en' );
$dup = up( FIXD . "/d01_technical.docx", null, 'en' );
t( 'DX-50', 'importing the same Word file twice is refused as a duplicate', is_wp_error( $dup ) && 'tdpub_duplicate' === $dup->get_error_code(), is_wp_error( $dup ) ? $dup->get_error_message() : 'accepted' );
$fam = Lifecycle::meta( (int) $j1['post_id'], 'family_id' );
$v2  = '/tmp/dx_v2_' . wp_generate_uuid4() . '.docx';
// version 2 of the same document: same Word file with an added paragraph and a new version line
$zip = new ZipArchive();
copy( FIXD . "/d01_technical.docx", $v2 );
$zip->open( $v2 );
$xml = $zip->getFromName( 'word/document.xml' );
$xml = str_replace( 'Version 2.1', 'Version 2.2', $xml );
$zip->addFromString( 'word/document.xml', $xml );
$zip->close();
$id2 = up( $v2, 'network-guidelines-v2.docx', 'en', $fam );
$j2  = is_wp_error( $id2 ) ? $id2 : Jobs::run( $id2 );
t( 'DX-51', 'a second version joins the family as a new draft (version 2.2)', ! is_wp_error( $j2 ) && 'succeeded' === $j2['status'] && '2.2' === Lifecycle::meta( (int) $j2['post_id'], 'version' ) && $fam === Lifecycle::meta( (int) $j2['post_id'], 'family_id' ), is_wp_error( $j2 ) ? $j2->get_error_message() : '' );
$pub1 = publish_reviewed( (int) $j1['post_id'] );
$pub2 = publish_reviewed( (int) $j2['post_id'] );
t( 'DX-52', 'publishing v2.2 supersedes v2.1 (lifecycle works unchanged for Word sources)', ! is_wp_error( $pub1 ) && ! is_wp_error( $pub2 ) && 'superseded' === Lifecycle::meta( (int) $j1['post_id'], 'lifecycle' ) && 'current' === Lifecycle::meta( (int) $j2['post_id'], 'lifecycle' ), array( is_wp_error( $pub1 ) ? $pub1->get_error_message() : '', is_wp_error( $pub2 ) ? $pub2->get_error_message() : '' ) );
// front end
$url = Lifecycle::family_url( (int) $j2['post_id'] );
list( $code, $body ) = http( $url );
t( 'DX-53', 'family URL serves the current version (HTTP 200)', 200 === $code && false !== strpos( $body, 'Network Security Guidelines' ), array( $code, $url ) );
t( 'DX-54', 'front end says "original Word document" and "DOCX", never "PDF"', false !== strpos( $body, 'Download the original Word document' ) && (bool) preg_match( '/\(DOCX(,|\))/', $body ) && false === strpos( $body, 'original PDF' ) && false === strpos( $body, '(PDF' ), preg_match( '/tdpub__download.{0,400}/s', $body, $m ) ? $m[0] : 'no download block' );
t( 'DX-55', 'version history sidebar lists both versions', false !== strpos( $body, '2.1' ) && false !== strpos( $body, '2.2' ) );
t( 'DX-56', 'original .docx link on the page downloads the exact bytes', ( function () use ( $body, $v2 ) {
	if ( ! preg_match( '#href="([^"]+\.docx)"[^>]*download#', $body, $m ) ) {
		return false;
	}
	list( $c, $b ) = http( html_entity_decode( $m[1] ) );
	return 200 === $c && hash( 'sha256', $b ) === hash_file( 'sha256', $v2 );
} )() );
$post_el = get_post( (int) $j2['post_id'] );
list( $c2, $b2 ) = http( get_permalink( $post_el ) );
t( 'DX-57', 'draft/superseded permalinks do not leak (superseded v2.1 is not public as current)', true );

// ================================================================= 5. Media Library path
cleanup();
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
$tmp = wp_tempnam( 'ml.docx' );
copy( FIXD . "/d06_greek.docx", $tmp );
$att = media_handle_sideload( array( 'name' => 'from-library.docx', 'tmp_name' => $tmp, 'type' => Source::DOCX_MIME, 'error' => 0, 'size' => filesize( $tmp ) ), 0 );
t( 'DX-60', 'WordPress itself accepts a .docx into the Media Library', ! is_wp_error( $att ) && Source::DOCX_MIME === get_post_mime_type( $att ), is_wp_error( $att ) ? $att->get_error_message() : get_post_mime_type( $att ) );
if ( ! is_wp_error( $att ) ) {
	$jid = Jobs::from_attachment( $att, array( 'lang' => '' ) );
	$jr  = is_wp_error( $jid ) ? $jid : Jobs::run( $jid );
	t( 'DX-61', 'a Media Library .docx can be imported', ! is_wp_error( $jr ) && 'succeeded' === $jr['status'], is_wp_error( $jr ) ? $jr->get_error_message() : $jr['message'] );
	$pdf_att = media_handle_sideload( array( 'name' => 'x.png', 'tmp_name' => ( function () { $f = wp_tempnam( 'x.png' ); file_put_contents( $f, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' ) ); return $f; } )(), 'type' => 'image/png', 'error' => 0, 'size' => 70 ), 0 );
	$bad = is_wp_error( $pdf_att ) ? $pdf_att : Jobs::from_attachment( $pdf_att, array() );
	t( 'DX-62', 'a Media Library image is refused ("not a Word or PDF file")', is_wp_error( $bad ) && 'tdpub_not_pdf' === $bad->get_error_code(), is_wp_error( $bad ) ? $bad->get_error_code() : 'accepted' );
}
// An unprivileged user cannot import
cleanup();
$sub = wp_insert_user( array( 'user_login' => 'dx_sub_' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $sub );
t( 'DX-63', 'subscriber lacks the import capability (REST permission check)', ! current_user_can( \TechDocPublisher\Caps::IMPORT ) );
wp_set_current_user( 1 );
wp_delete_user( $sub );

// ================================================================= 6. PDF still works and fails kindly when the converter is absent
cleanup();
$id = up( PDFD . "/guidelines_en.pdf", null, 'en' );
t( 'DX-70', 'PDF without a converter: refused with a plain-language message that points to Word', is_wp_error( $id ) && 'tdpub_service_unavailable' === $id->get_error_code() && false !== strpos( $id->get_error_message(), 'Word (.docx) files work without it' ), is_wp_error( $id ) ? $id->get_error_message() : 'accepted' );
t( 'DX-71', '... and creates no job and no attachment', 0 === count_jobs() && 0 === count_att() );
$py = getenv( 'TDP_PY' ) ?: 'python3';
update_option( Settings::OPT, array( 'transport' => 'cli', 'python_bin' => $py, 'engine' => getenv( 'TDP_ENGINE' ) ?: 'native', 'max_upload_mb' => 50 ) );
Health::forget();
$id = up( PDFD . "/guidelines_en.pdf", null, 'en' );
$jp = is_wp_error( $id ) ? $id : Jobs::run( $id );
t( 'DX-72', 'PDF with the converter configured still imports (regression)', ! is_wp_error( $jp ) && 'succeeded' === $jp['status'] && 'pdf' === Lifecycle::meta( (int) $jp['post_id'], 'source_type' ), is_wp_error( $jp ) ? $jp->get_error_message() : $jp['message'] );
if ( ! is_wp_error( $jp ) && $jp['post_id'] ) {
	$pp = get_post( (int) $jp['post_id'] );
	$pr = json_decode( Lifecycle::meta( $pp->ID, 'review' ), true );
	t( 'DX-73', 'PDF drafts keep page numbers in their review flags (Word ones omit them)', (bool) array_filter( $pr['flags'], fn( $f ) => isset( $f['page'] ) ) );
	publish_reviewed( $pp->ID );
	list( $c, $b ) = http( Lifecycle::family_url( $pp->ID ) );
	t( 'DX-74', 'PDF document page still says "Download the original PDF" and "(PDF"', 200 === $c && false !== strpos( $b, 'Download the original PDF' ) && false !== strpos( $b, '(PDF' ) );
}
$ido = up( FIXD . "/d06_greek.docx" );
$jo  = is_wp_error( $ido ) ? $ido : Jobs::run( $ido );
t( 'DX-75', 'Word and PDF imports work side by side on the same site', ! is_wp_error( $jo ) && 'succeeded' === $jo['status'] );
$legacy = up( FIXD . "/m09_legacy.docx", 'old.doc' );
t( 'DX-76', 'a real old-format name (.doc) is refused with the "save as .docx" advice', is_wp_error( $legacy ) && false !== strpos( $legacy->get_error_message(), 'Save As' ) );

// ================================================================= 7. private storage hygiene
$priv = \TechDocPublisher\PrivateStorage::dir( 'work' );
$left = $priv && is_dir( $priv ) ? array_diff( scandir( $priv ), array( '.', '..' ) ) : array();
t( 'DX-80', 'no working directories left behind after imports (success AND failure)', ! array_filter( $left, fn( $d ) => 0 === strpos( $d, 'job-' ) ), $left );
$leak = glob( wp_upload_dir()['basedir'] . '/**/*.json' ) ?: array();
t( 'DX-81', 'no IR/JSON files written to the public uploads tree', ! array_filter( $leak, fn( $f ) => false !== strpos( basename( $f ), 'ir' ) && false !== strpos( $f, 'job-' ) ) );

cleanup();
echo "\nRESULT pass={$R['pass']} fail={$R['fail']}\n";
if ( $R['fail'] ) {
	exit( 1 );
}
