<?php
/**
 * Publication controls and confidentiality of files: wp eval-file tests/wp/run_remediation.php --user=admin
 * Needs WP_URL to reach the same site over HTTP, because "can an anonymous visitor get it" is asked of the web server.
 */
use TechDocPublisher\{Jobs, Lifecycle, Settings, PdfEngine, Health, Caps, PrivateStorage, SourceVault, Media};

define( 'TDPUB_TESTING', true );
define( 'PDFS', getenv( 'TDP_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/pdf' );
global $SITE;
$SITE = rtrim( getenv( 'WP_URL' ) ?: home_url(), '/' );
$GLOBALS['R'] = array( 'pass' => 0, 'fail' => 0 );
function t( $id, $name, $ok, $detail = '' ) {
	$GLOBALS['R'][ $ok ? 'pass' : 'fail' ]++;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $name" . ( $ok ? '' : ' :: ' . substr( is_scalar( $detail ) ? (string) $detail : wp_json_encode( $detail ), 0, 400 ) ) . "\n";
}

/* ---------- helpers ---------- */
function start_( $salt ) {
	$raw = file_get_contents( PDFS . '/guidelines_en.pdf' );
	$tmp = wp_tempnam( 'a.pdf' );
	file_put_contents( $tmp, preg_replace( '/startxref(?!.*startxref)/s', "%$salt\nstartxref", $raw ) );
	$r = new WP_REST_Request( 'POST', '/tdpub/v1/imports' );
	$r->set_file_params( array( 'file' => array( 'name' => "secret-$salt.pdf", 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0, 'type' => 'application/pdf' ) ) );
	$r->set_body_params( array( 'family_id' => 'auto' ) );
	return rest_do_request( $r )->get_data();
}
function call_( $job, $op, $body, $type = 'application/json', array $query = array() ) {
	$r = new WP_REST_Request( 'POST', "/tdpub/v1/imports/{$job['id']}/$op" );
	$r->set_header( 'X-TDPUB-Token', $job['token'] );
	$r->set_header( 'Content-Type', $type );
	$r->set_query_params( $query );
	$r->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );
	return rest_do_request( $r );
}
/** A whole browser import with one picture. @return array{0:int,1:int,2:int} post, source attachment, picture attachment */
function draft_( $title ) {
	static $n = 0;
	++$n;
	$job = start_( "d$n" );
	$im  = imagecreatetruecolor( 20 + $n, 20 );
	ob_start();
	imagepng( $im );
	call_( $job, 'image', ob_get_clean(), 'image/png', array( 'name' => 'img-0001.png' ) );
	$run = static fn( $s ) => array( array( 'text' => $s, 'bold' => false, 'italic' => false, 'sup' => false, 'href' => null ) );
	$out = call_( $job, 'result', array( 'ir' => array(
		'schema_version' => '1.0', 'generator' => array( 'version' => '1.0.0' ), 'source' => array( 'pages' => 1, 'language' => 'en', 'tagged' => false ),
		'metadata' => array( 'title' => array( 'text' => $title, 'page' => 1, 'confidence' => 0.9 ), 'version' => array( 'text' => '1.0', 'page' => 1, 'confidence' => 0.9 ) ),
		'blocks' => array(
			array( 'type' => 'heading', 'level' => 1, 'page' => 1, 'confidence' => 1, 'runs' => $run( '1. Scope' ) ),
			array( 'type' => 'paragraph', 'page' => 1, 'confidence' => 1, 'runs' => $run( "Text of $title." ) ),
			array( 'type' => 'image', 'file' => 'img-0001.png', 'alt' => 'plan', 'page' => 1 ),
		),
		'removed' => array(), 'flags' => array(), 'verification' => array( 'coverage' => 1 ),
	) ) )->get_data();
	$post = (int) ( $out['post_id'] ?? 0 );
	if ( ! $post ) {
		throw new RuntimeException( 'import failed: ' . wp_json_encode( $out ) );
	}
	$image = get_posts( array( 'post_type' => 'attachment', 'post_parent' => $post, 'post_status' => 'any', 'post_mime_type' => 'image', 'fields' => 'ids' ) );
	return array( $post, (int) Lifecycle::meta( $post, 'pdf_id' ), (int) ( $image[0] ?? 0 ) );
}
function anon( $url ) {
	$r = wp_remote_get( $url, array( 'timeout' => 20, 'redirection' => 0, 'cookies' => array() ) );
	return is_wp_error( $r ) ? array( 0, $r->get_error_message() ) : array( (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) );
}
/** What an anonymous visitor's media list holds. @return int[] ids */
function listed() {
	global $SITE;
	list( $code, $body ) = anon( "$SITE/?rest_route=/wp/v2/media&per_page=100" );
	$items = json_decode( $body, true );
	if ( 200 !== $code || ! is_array( $items ) ) {
		throw new RuntimeException( "media list: HTTP $code " . substr( $body, 0, 300 ) );
	}
	return array_map( 'intval', array_column( $items, 'id' ) );
}
function item( $att ) {
	global $SITE;
	return anon( "$SITE/?rest_route=/wp/v2/media/$att" )[0];
}
/** Every file below uploads whose bytes are this file. */
function copies_in_uploads( $sha ) {
	$u     = wp_upload_dir( null, false );
	$found = array();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $u['basedir'], FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		if ( $f->isFile() && false === strpos( $f->getPathname(), '/tdpub-private/' ) && hash_file( 'sha256', $f->getPathname() ) === $sha ) {
			$found[] = $f->getPathname();
		}
	}
	return $found;
}
function public_url( $att ) {
	global $SITE;
	return $SITE . wp_make_link_relative( wp_get_attachment_url( $att ) );
}
function status_( $id ) {
	clean_post_cache( $id );
	return get_post_field( 'post_status', $id, 'raw' ); // get_post_status() reports an attachment's parent instead
}
function private_( $att ) {
	$sha = (string) hash_file( 'sha256', (string) get_attached_file( $att ) );
	return 'private' === status_( $att ) && get_post_meta( $att, SourceVault::VAULT, true ) && ! copies_in_uploads( $sha ) && ! in_array( $att, listed(), true ) && in_array( item( $att ), array( 401, 403, 404 ), true );
}
/** The scheduled time arrives, as WordPress cron does it: no user. */
function cron_publishes( $id ) {
	global $wpdb;
	$user = get_current_user_id();
	$wpdb->update( $wpdb->posts, array( 'post_date' => '2020-01-01 00:00:00', 'post_date_gmt' => '2020-01-01 00:00:00' ), array( 'ID' => $id ) );
	clean_post_cache( $id );
	wp_set_current_user( 0 );
	add_filter( 'wp_doing_cron', '__return_true' );
	do_action( 'publish_future_post', $id );
	remove_filter( 'wp_doing_cron', '__return_true' );
	wp_set_current_user( $user );
	clean_post_cache( $id );
}
function later() {
	return array( 'post_status' => 'future', 'post_date' => '2031-01-01 10:00:00', 'post_date_gmt' => '2031-01-01 10:00:00', 'edit_date' => true );
}
function edit_( $id, array $fields ) {
	$r = wp_update_post( wp_slash( array( 'ID' => $id ) + $fields ), true );
	clean_post_cache( $id );
	return $r;
}
function rest_( $route, array $body ) {
	$q = new WP_REST_Request( 'POST', $route );
	$q->set_header( 'content-type', 'application/json' );
	$q->set_body( wp_json_encode( $body ) );
	return rest_do_request( $q );
}

/* ---------- set up ---------- */
global $wpdb;
$admin = get_current_user_id();
update_option( Settings::OPT, array( 'pdf_engine' => 'browser', 'max_upload_mb' => 50 ) );
PdfEngine::forget();
Health::forget();
$pass   = wp_generate_password( 24, false );
$editor = wp_insert_user( array( 'user_login' => 'ed_' . wp_generate_password( 6, false ), 'user_pass' => $pass, 'role' => 'editor', 'user_email' => wp_generate_password( 6, false ) . '@example.test' ) );
$base   = rest_get_route_for_post_type_items( Settings::cpt() );

/* ---------- F-01: publishing and scheduling need the plugin's publish right ---------- */
list( $v1 ) = draft_( 'Harbour Rules' );
Lifecycle::set_heading_review( $v1, true );
Lifecycle::publish_version( $v1 );
list( $v2 ) = draft_( 'Harbour Rules' );
Lifecycle::set_heading_review( $v2, true ); // checked, so only the right to publish is in question
edit_( $v2, array( 'post_title' => 'Harbour Rules' ) );
update_post_meta( $v2, '_tdpub_version', '2.0' );
$held = static function () use ( $v1, $v2 ) {
	return ! in_array( status_( $v2 ), array( 'publish', 'future' ), true ) && 'current' === Lifecycle::meta( $v1, 'lifecycle' ) && 'draft' === Lifecycle::meta( $v2, 'lifecycle' );
};
wp_set_current_user( $editor );
t( 'F01-0', 'fixture: the second user may publish posts but not managed documents', current_user_can( 'publish_posts' ) && ! Caps::can_publish() );
edit_( $v2, array( 'post_status' => 'publish' ) );
t( 'F01-1', 'quick edit / wp_update_post: publish refused', $held(), status_( $v2 ) );
edit_( $v2, later() );
t( 'F01-2', 'quick edit / wp_update_post: scheduling refused', $held(), status_( $v2 ) );
rest_( "$base/$v2", array( 'status' => 'future', 'date' => '2031-01-01T10:00:00' ) );
t( 'F01-3', 'block editor (REST): scheduling refused', $held(), status_( $v2 ) );
rest_( "$base/$v2", array( 'status' => 'publish' ) );
t( 'F01-4', 'block editor (REST): publish refused', $held(), status_( $v2 ) );
require_once ABSPATH . WPINC . '/class-IXR.php';
foreach ( array( 'future', 'publish' ) as $st ) {
	$content = array( 'post_status' => $st );
	if ( 'future' === $st ) {
		$content['post_date'] = new IXR_Date( '20310101T10:00:00' );
	}
	$xml = new IXR_Request( 'wp.editPost', array( 1, get_userdata( $editor )->user_login, $pass, $v2, $content ) );
	$res = wp_remote_post( "$SITE/xmlrpc.php", array( 'body' => $xml->getXml(), 'headers' => array( 'Content-Type' => 'text/xml' ), 'timeout' => 20 ) );
	t( "F01-5-$st", "XML-RPC: $st refused (request accepted by the server)", ! is_wp_error( $res ) && false === strpos( wp_remote_retrieve_body( $res ), '<fault>' ) && $held(), array( status_( $v2 ), is_wp_error( $res ) ? '' : substr( wp_remote_retrieve_body( $res ), 0, 200 ) ) );
}
t( 'F01-6', 'calling the plugin\'s publication method directly is refused', is_wp_error( Lifecycle::publish_version( $v2 ) ) && $held() );
wp_publish_post( $v2 );
t( 'F01-7', 'wp_publish_post() by that user is undone', $held(), status_( $v2 ) );
wp_set_current_user( $admin );
$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $v2 ) ); // a schedule that no publisher approved, e.g. made before this fix
cron_publishes( $v2 );
t( 'F01-8', 'a schedule without a publisher\'s approval does not publish when its time comes', 'pending' === status_( $v2 ) && $held(), status_( $v2 ) );
edit_( $v2, later() );
t( 'F01-9', 'a publisher can schedule', 'future' === status_( $v2 ) && Lifecycle::meta( $v2, 'approval' ) );
wp_set_current_user( $editor );
edit_( $v2, array( 'post_content' => get_post_field( 'post_content', $v2, 'raw' ) . '<!-- wp:paragraph --><p>Added.</p><!-- /wp:paragraph -->' ) );
t( 'F01-10', 'a change to a scheduled version by someone without the right takes it off the schedule', in_array( status_( $v2 ), array( 'pending', 'draft' ), true ) && $held(), status_( $v2 ) );
wp_set_current_user( $admin );
Lifecycle::set_heading_review( $v2, true );
edit_( $v2, later() );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_content=CONCAT(post_content,'<!-- wp:paragraph --><p>Slipped in.</p><!-- /wp:paragraph -->') WHERE ID=%d", $v2 ) );
cron_publishes( $v2 );
t( 'F01-11', 'text changed after approval, by whatever means: the schedule does not publish', $held(), status_( $v2 ) );
Lifecycle::set_heading_review( $v2, true );
edit_( $v2, later() );
get_userdata( $admin )->add_cap( Caps::PUBLISH, false );
cron_publishes( $v2 );
t( 'F01-12', 'an approver who has since lost the right no longer counts', $held(), status_( $v2 ) );
get_userdata( $admin )->remove_cap( Caps::PUBLISH );
wp_set_current_user( 0 );
wp_set_current_user( $admin ); // reload the rights
edit_( $v2, later() );
cron_publishes( $v2 );
t( 'F01-13', 'an approved schedule publishes and supersedes the previous version', 'publish' === status_( $v2 ) && 'current' === Lifecycle::meta( $v2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $v1, 'lifecycle' ), array( status_( $v2 ), Lifecycle::meta( $v2, 'lifecycle' ) ) );

list( $v3 ) = draft_( 'Harbour Rules' );
Lifecycle::set_heading_review( $v3, true );
update_post_meta( $v3, '_tdpub_version', '3.0' );
rest_( "$base/$v3", array( 'status' => 'future', 'date' => '2031-01-01T10:00:00' ) );
$scheduled = 'future' === status_( $v3 );
cron_publishes( $v3 );
t( 'F01-14', 'a schedule made by a publisher in the block editor (REST) publishes on time', $scheduled && 'publish' === status_( $v3 ) && 'current' === Lifecycle::meta( $v3, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $v2, 'lifecycle' ), array( $scheduled, status_( $v3 ) ) );

/* ---------- F-03: the headings confirmation holds on every route ---------- */
list( $h ) = draft_( 'Quarry Guidance' );
wp_publish_post( $h );
t( 'F03-1', 'wp_publish_post() on an unchecked PDF is undone', 'draft' === status_( $h ) && 'draft' === Lifecycle::meta( $h, 'lifecycle' ), status_( $h ) );
$r = Lifecycle::publish_version( $h );
t( 'F03-2', 'the publication method refuses it', is_wp_error( $r ) && 'tdpub_headings' === $r->get_error_code() && 'draft' === status_( $h ) );
edit_( $h, later() );
t( 'F03-3', 'it cannot be scheduled', 'draft' === status_( $h ), status_( $h ) );
$wpdb->update( $wpdb->posts, array( 'post_status' => 'future' ), array( 'ID' => $h ) );
cron_publishes( $h );
t( 'F03-4', 'a schedule that exists anyway does not publish it', 'draft' === status_( $h ), status_( $h ) );

/* ---------- F-04: the confirmation belongs to the text that was checked ---------- */
$text = get_post_field( 'post_content', $h, 'raw' );
Lifecycle::set_heading_review( $h, true );
edit_( $h, array( 'post_content' => str_replace( "\n", "\r\n\r\n", $text ) ) );
t( 'F04-1', 'line endings and spacing do not cancel it', ! Lifecycle::needs_heading_review( $h ) );
edit_( $h, array( 'post_content' => str_replace( '1. Scope', '1. Something else', $text ) ) );
t( 'F04-2', 'changing a heading cancels it', Lifecycle::needs_heading_review( $h ) && ! Lifecycle::meta( $h, 'headings_reviewed' ) && 1 === Lifecycle::heading_epoch( $h ) );
$r = rest_( "/tdpub/v1/documents/$h/publish", array( 'headings_checked' => true, 'headings_epoch' => 0 ) );
t( 'F04-3', 'a screen opened before the change cannot confirm it again', 409 === $r->get_status() && 'draft' === status_( $h ), $r->get_status() );
Lifecycle::set_heading_review( $h, true, Lifecycle::heading_epoch( $h ) );
t( 'F04-4', 'a reloaded screen can', ! Lifecycle::needs_heading_review( $h ) );
edit_( $h, array( 'post_title' => 'Quarry Guidance, revised' ) );
t( 'F04-5', 'changing the title cancels it', Lifecycle::needs_heading_review( $h ) );
Lifecycle::set_heading_review( $h, true );
rest_( "$base/$h", array( 'content' => $text . '<!-- wp:heading --><h2 class="wp-block-heading">Unchecked</h2><!-- /wp:heading -->', 'status' => 'publish' ) );
t( 'F04-6', 'changing and publishing in one request is refused', 'publish' !== status_( $h ), status_( $h ) );
Lifecycle::set_heading_review( $h, true );
$_POST = array( 'tdpub_nonce' => wp_create_nonce( 'tdpub_save_' . $h ), 'tdpub_headings_shown' => '1', 'tdpub_headings' => '1', 'tdpub_headings_epoch' => (string) Lifecycle::heading_epoch( $h ) );
edit_( $h, array( 'post_content' => $text . '<!-- wp:paragraph --><p>Typed with the box still ticked.</p><!-- /wp:paragraph -->' ) );
$_POST = array();
t( 'F04-7', 'classic editor: a box that was already ticked does not carry over to new text', Lifecycle::needs_heading_review( $h ) );
Lifecycle::set_heading_review( $h, true );
Lifecycle::publish_version( $h );
edit_( $h, array( 'post_status' => 'draft' ) );
edit_( $h, array( 'post_status' => 'publish' ) );
t( 'F04-8', 'withdraw and restore without changes needs no new confirmation', 'publish' === status_( $h ) );
edit_( $h, array( 'post_status' => 'draft' ) );
edit_( $h, array( 'post_content' => $text ) );
edit_( $h, array( 'post_status' => 'publish' ) );
t( 'F04-9', 'withdraw, change and restore needs one', 'draft' === status_( $h ), status_( $h ) );

$h2 = draft_( 'Dated Draft' )[0];
Lifecycle::set_heading_review( $h2, true );
edit_( $h2, later() );
edit_( $h2, array( 'post_status' => 'draft' ) );
$r = Lifecycle::publish_version( $h2 );
t( 'PUB-1', '"publish now" on a draft that still has a later date publishes it, and only then is it current', ! is_wp_error( $r ) && 'publish' === status_( $h2 ) && 'current' === Lifecycle::meta( $h2, 'lifecycle' ), array( status_( $h2 ), $r ) );

/* ---------- F-02: private source files, from upload to deletion ---------- */
$job = start_( 'w1' );
$att = (int) Jobs::get( (int) $job['id'] )['attachment_id'];
t( 'F02-1', 'waiting import: not listed, not readable, no copy under uploads', private_( $att ) );
list( $code, $body ) = anon( $SITE . '/?attachment_id=' . $att );
t( 'F02-2', 'no attachment page', false === strpos( $body, 'secret-w1' ), $code );
list( $code, $body ) = anon( public_url( $att ) );
t( 'F02-3', 'its URL gives an anonymous visitor nothing', 0 !== strpos( $body, '%PDF' ), $code );
$path = get_attached_file( $att );
t( 'F02-4', 'the file is in private storage', 0 === strpos( $path, PrivateStorage::dir() . '/' ) && is_file( $path ) );
call_( $job, 'failure', array(), 'application/json', array( 'code' => 'CANCELLED' ) );
t( 'F02-5', 'cancelled import: not listed, not readable', ! in_array( $att, listed(), true ) && ! copies_in_uploads( Jobs::get( (int) $job['id'] )['sha256'] ) );
$job = start_( 'w2' );
$att = (int) Jobs::get( (int) $job['id'] )['attachment_id'];
$path = get_attached_file( $att );
call_( $job, 'failure', array(), 'application/json', array( 'code' => 'READ_FAILED' ) );
t( 'F02-6', 'failed import: record and private file are both gone', ! get_post( $att ) && ! is_file( $path ) );

list( $p, $att, $img ) = draft_( 'Reservoir Plan' );
$sha = hash_file( 'sha256', get_attached_file( $att ) );
t( 'F02-7', 'draft: source private', private_( $att ) );
t( 'F02-8', 'draft: picture not listed', $img && 'private' === status_( $img ) && ! in_array( $img, listed(), true ) );
Lifecycle::set_heading_review( $p, true );
edit_( $p, later() );
t( 'F02-9', 'scheduled: source still private', private_( $att ) );
edit_( $p, array( 'post_status' => 'private' ) );
t( 'F02-10', 'private document: source private', private_( $att ) );
edit_( $p, array( 'post_status' => 'draft' ) );
Lifecycle::publish_version( $p );
$url = public_url( $att );
list( $code, $body ) = anon( $url );
t( 'F02-11', 'published: the original downloads, byte for byte', 200 === $code && hash( 'sha256', $body ) === $sha && 'inherit' === status_( $att ) && 'inherit' === status_( $img ), array( $code, $url ) );
list( $code, $body ) = anon( $SITE . wp_make_link_relative( Lifecycle::family_url( $p ) ) );
t( 'F02-12', 'published: the document page links to that file', 200 === $code && false !== strpos( $body, wp_make_link_relative( wp_get_attachment_url( $att ) ) ), $code );
edit_( $p, array( 'post_password' => 'x' ) );
t( 'F02-13', 'password-protected: source private again', private_( $att ) );
edit_( $p, array( 'post_password' => '' ) );
$url = public_url( $att );
edit_( $p, array( 'post_status' => 'draft' ) );
t( 'F02-14', 'withdrawn: source private, old address dead', private_( $att ) && 200 !== anon( $url )[0] && 'private' === status_( $img ) );
edit_( $p, array( 'post_status' => 'publish' ) );
wp_trash_post( $p );
t( 'F02-15', 'trashed: source private', private_( $att ) );
wp_untrash_post( $p );
t( 'F02-16', 'restored from the trash: still private', private_( $att ) );
edit_( $p, array( 'post_status' => 'publish' ) );
wp_delete_post( $p, true );
t( 'F02-17', 'published document deleted outright: source private', private_( $att ) );
$path = get_attached_file( $att );
wp_delete_attachment( $att, true );
t( 'F02-18', 'deleting the media record deletes the private file', ! is_file( $path ) );
list( $p, $att, $img ) = draft_( 'Ferry Timetable' );
wp_delete_post( $p, true );
t( 'F02-19', 'draft deleted for good: neither source nor picture is listed', private_( $att ) && ! in_array( $img, listed(), true ) && 'private' === status_( $img ) );

/* files stored by an earlier build: in uploads, listed */
$u   = wp_upload_dir( null, false );
$sub = Media::DIR . '/' . bin2hex( random_bytes( 16 ) );
wp_mkdir_p( $u['basedir'] . "/$sub" );
file_put_contents( $u['basedir'] . "/$sub/old.pdf", "%PDF-1.7\nearlier build\n%%EOF" );
file_put_contents( $u['basedir'] . "/$sub/old-pdf.jpg", 'preview of page one' );
$old = wp_insert_attachment( array( 'post_title' => 'old', 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ), $u['basedir'] . "/$sub/old.pdf" );
wp_update_attachment_metadata( $old, array( 'sizes' => array( 'thumbnail' => array( 'file' => 'old-pdf.jpg' ) ) ) );
$url = public_url( $old );
t( 'F02-20', 'fixture: a file from an earlier build is listed and readable', in_array( $old, listed(), true ) && 200 === anon( $url )[0] );
delete_option( SourceVault::DONE );
$c = SourceVault::secure_existing();
t( 'F02-21', 'the upgrade step makes it private and removes its preview picture', private_( $old ) && 200 !== anon( $url )[0] && ! file_exists( $u['basedir'] . "/$sub/old-pdf.jpg" ) && 0 === $c['failed'] && get_option( SourceVault::DONE ), $c );
$own = wp_upload_bits( 'library.pdf', null, "%PDF-1.7\nchosen by a person\n%%EOF" );
$lib = wp_insert_attachment( array( 'post_title' => 'library', 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ), $own['file'] );
SourceVault::secure_existing();
t( 'F02-22', 'a file a person put in the Media Library is left alone', is_file( $own['file'] ) && 'inherit' === status_( $lib ) );

/* ---------- pictures: private until a published document shows them ---------- */
$src_of = static function ( $id ) {
	clean_post_cache( $id );
	preg_match( '/<img src="([^"]+)"/', get_post_field( 'post_content', $id, 'raw' ), $m );
	return html_entity_decode( $m[1] ?? '' );
};
$png      = static fn( $u ) => 200 === anon( $u )[0] && "\x89PNG" === substr( anon( $u )[1], 0, 4 );
$gone     = static fn( $u ) => 404 === anon( $u )[0] && false === strpos( anon( $u )[1], 'PNG' );
$as_user  = static function ( $user, $url ) {
	$jar = array( new WP_Http_Cookie( array( 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie( $user, time() + 600, 'logged_in' ) ) ) );
	return (int) wp_remote_retrieve_response_code( wp_remote_get( $url, array( 'cookies' => $jar, 'redirection' => 0 ) ) );
};
list( $p, , $img ) = draft_( 'Signal Manual' );
$pic  = $src_of( $p );
$file = get_attached_file( $img );
$sha  = hash_file( 'sha256', $file );
t( 'IMG-1', 'a draft picture is in private storage with no copy under uploads', 0 === strpos( $file, PrivateStorage::dir() . '/' ) && ! copies_in_uploads( $sha ) && false !== strpos( $pic, '?tdpub_picture=' ), array( $file, $pic ) );
t( 'IMG-2', 'its address gives an anonymous visitor nothing', $gone( $pic ), anon( $pic )[0] );
t( 'IMG-3', 'a signed-in editor sees it; a subscriber does not', 200 === $as_user( $admin, $pic ) && 200 === $as_user( $editor, $pic ) && 404 === $as_user( wp_insert_user( array( 'user_login' => 'sub_' . wp_generate_password( 6, false ), 'user_pass' => $pass, 'role' => 'subscriber' ) ), $pic ) );
$writer = wp_insert_user( array( 'user_login' => 'au_' . wp_generate_password( 6, false ), 'user_pass' => $pass, 'role' => 'author' ) );
$paste  = wp_insert_post( wp_slash( array( 'post_title' => 'paste', 'post_status' => 'publish', 'post_author' => $writer, 'post_content' => "<img src=\"$pic\">" ) ) );
t( 'IMG-4', 'pasting the address into someone else\'s published post does not open it', $gone( $pic ) );
wp_delete_post( $paste, true );
Lifecycle::set_heading_review( $p, true );
edit_( $p, later() );
t( 'IMG-5', 'scheduled: still closed', $gone( $pic ) );
Lifecycle::publish_version( $p );
t( 'IMG-6', 'published: anonymous visitors get it, from the same address', $png( $pic ) && $pic === $src_of( $p ) );
$page = anon( $SITE . wp_make_link_relative( Lifecycle::family_url( $p ) ) )[1];
t( 'IMG-7', 'published: the document page shows that address', false !== strpos( $page, substr( $pic, strpos( $pic, '?' ) ) ) );
edit_( $p, array( 'post_password' => 'x' ) );
t( 'IMG-8', 'password-protected: closed without the password', $gone( $pic ) );
edit_( $p, array( 'post_password' => '' ) );
edit_( $p, array( 'post_status' => 'draft' ) );
t( 'IMG-9', 'withdrawn: closed at once', $gone( $pic ) );
edit_( $p, array( 'post_status' => 'publish' ) );
wp_trash_post( $p );
t( 'IMG-10', 'trashed: closed', $gone( $pic ) );
wp_untrash_post( $p );
$path = get_attached_file( $img );
wp_delete_attachment( $img, true );
t( 'IMG-11', 'deleting the picture deletes the private file', ! is_file( $path ) );

/* a picture stored by an earlier build, and switching the plugin off and on */
$u    = wp_upload_dir( null, false );
$sub  = Media::DIR . '/' . bin2hex( random_bytes( 16 ) );
$earlier = static function ( $status ) use ( &$sub, $u ) {
	$sub = Media::DIR . '/' . bin2hex( random_bytes( 16 ) );
	wp_mkdir_p( $u['basedir'] . "/$sub" );
	$im = imagecreatetruecolor( 9, 9 );
	imagepng( $im, $u['basedir'] . "/$sub/fig.png" );
	imagepng( $im, $u['basedir'] . "/$sub/fig-150x150.png" );
	$att = wp_insert_attachment( array( 'post_title' => 'fig', 'post_status' => 'inherit', 'post_mime_type' => 'image/png' ), $u['basedir'] . "/$sub/fig.png" );
	wp_update_attachment_metadata( $att, array( 'sizes' => array( 'thumbnail' => array( 'file' => 'fig-150x150.png' ) ) ) );
	$url  = $u['baseurl'] . "/$sub/fig.png";
	$post = wp_insert_post( wp_slash( array( 'post_type' => Settings::cpt(), 'post_title' => 'Earlier', 'post_status' => $status, 'post_content' => "<!-- wp:image {\"id\":$att} --><figure class=\"wp-block-image\"><img src=\"$url\" class=\"wp-image-$att\"/></figure><!-- /wp:image -->" ) ) );
	wp_update_post( array( 'ID' => $att, 'post_parent' => $post ) );
	return array( $post, $att, $url );
};
list( $open, $oa, $ou ) = $earlier( 'publish' );
list( $shut, $sa, $su ) = $earlier( 'draft' );
update_post_meta( $shut, '_tdpub_headings_reviewed', array( 'user' => $admin, 'gmt' => time(), 'sig' => Lifecycle::content_signature( $shut ) ) );
delete_option( SourceVault::DONE );
$c = SourceVault::secure_existing();
t( 'UPG-1', 'upgrade moves earlier pictures to private storage and removes resized copies', 0 === $c['failed'] && $gone( $su ) && ! glob( $u['basedir'] . "/$sub/*.png" ) && get_post_meta( $oa, SourceVault::VAULT, true ), $c );
t( 'UPG-2', 'posts point at the new address; the published one still shows its picture', $png( $src_of( $open ) ) && $gone( $src_of( $shut ) ) && false !== strpos( $src_of( $shut ), 'tdpub_picture=' ), array( $src_of( $open ), $src_of( $shut ) ) );
$rec = Lifecycle::meta( $shut, 'headings_reviewed' );
t( 'UPG-3', 'a confirmation that held before the upgrade still holds', $rec['sig'] === Lifecycle::content_signature( $shut ) );
SourceVault::release_pictures();
$direct = $src_of( $open );
t( 'DEA-1', 'switching off: a published picture is an ordinary file again and the post links it', false !== strpos( $direct, '/tdpub-media/' ) && $png( $direct ), $direct );
t( 'DEA-2', 'switching off: a draft picture stays private', get_post_meta( $sa, SourceVault::VAULT, true ) && false !== strpos( $src_of( $shut ), 'tdpub_picture=' ) );
SourceVault::secure_existing();
t( 'DEA-3', 'switching on again restores the protected address', $png( $src_of( $open ) ) && false !== strpos( $src_of( $open ), 'tdpub_picture=' ) && 200 !== anon( $direct )[0] );

/* the RC1 relocation command must not bring private files back into uploads */
list( $p, $att, $img ) = draft_( 'Relocation Check' );
$sha = hash_file( 'sha256', get_attached_file( $att ) );
TechDocPublisher\Migrator::relocate_media( false, true );
t( 'REL-P1', 'relocate_media --include-pdfs leaves a private original where it is', ! copies_in_uploads( $sha ) && is_readable( get_attached_file( $att ) ) && is_readable( get_attached_file( $img ) ) );

/* the command line can publish a checked draft */
list( $p ) = draft_( 'Command Line' );
WP_CLI::runcommand( "tdpub publish $p --headings-checked --user=admin", array( 'launch' => true, 'return' => true, 'exit_error' => false ) );
t( 'CLI-1', 'wp tdpub publish <id> accepts the id and publishes', 'publish' === status_( $p ), status_( $p ) );

/* ---------- F-06: the committed Playground links install one fixed, reviewed commit ---------- */
$refs = array();
foreach ( array( 'blueprint.json', 'demo/blueprint.json', 'tests/playground/blueprint.json' ) as $f ) {
	$json = json_decode( file_get_contents( dirname( __DIR__, 2 ) . "/$f" ), true );
	$walk = static function ( $node ) use ( &$walk, &$refs ) {
		if ( ! is_array( $node ) ) {
			return;
		}
		if ( 'git:directory' === ( $node['resource'] ?? '' ) ) {
			$refs[] = ( $node['refType'] ?? '' ) . ':' . ( $node['ref'] ?? '' );
		}
		array_map( $walk, $node );
	};
	$walk( $json );
}
t( 'F06-1', 'every source in the committed blueprints is the same full commit id', 6 === count( $refs ) && 1 === count( array_unique( $refs ) ) && preg_match( '/^commit:[0-9a-f]{40}$/', $refs[0] ), $refs );

echo "\nRESULT pass={$GLOBALS['R']['pass']} fail={$GLOBALS['R']['fail']}\n";
if ( $GLOBALS['R']['fail'] ) {
	exit( 1 );
}
