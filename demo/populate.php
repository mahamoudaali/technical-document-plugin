<?php
/**
 * Fills a site with the invented documents in demo/files: six documents, two editions each.
 * Every file takes the plugin's normal route: checks, import job, validation, matching, draft, publication. For PDF files the
 * answer of the browser converter was recorded beforehand (demo/record-results.mjs) and is validated like a live answer.
 *
 * Playground: demo/blueprint.json. Elsewhere, on an empty test site only: wp eval-file demo/populate.php --user=admin
 */
use TechDocPublisher\{Jobs, Lifecycle, Media, PdfEngine, Settings};

if ( ! defined( 'ABSPATH' ) ) {
	require '/wordpress/wp-load.php';
	wp_set_current_user( 1 );
}
require_once ABSPATH . 'wp-admin/includes/image.php';
if ( ! Settings::cpt() || PdfEngine::BROWSER !== PdfEngine::active() ) {
	throw new RuntimeException( 'The demonstration needs a Documents post type and the browser PDF engine.' );
}
$make = static function ( $file ) {
	$pdf = str_ends_with( $file, '.pdf' );
	$up  = Media::in_protected_dir( static fn() => wp_upload_bits( basename( $file ), null, file_get_contents( $file ) ) );
	if ( ! empty( $up['error'] ) ) {
		throw new RuntimeException( $up['error'] );
	}
	$id  = wp_insert_attachment( array( 'post_title' => basename( $file ), 'post_status' => 'inherit', 'post_mime_type' => $pdf ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ), $up['file'], 0, true );
	$job = is_wp_error( $id ) ? $id : Jobs::from_attachment( $id, array( 'family_id' => 'auto' ) );
	if ( ! is_wp_error( $job ) && $pdf ) {
		$open = Jobs::open_waiting( $job, Jobs::token_for( $job ) );
		$end  = is_wp_error( $open ) ? $open : Jobs::complete( $open, json_decode( file_get_contents( __DIR__ . '/results/' . basename( $file, '.pdf' ) . '.json' ), true ), hash_file( 'sha256', $file ) );
	} else {
		$end = is_wp_error( $job ) ? $job : Jobs::run( $job );
	}
	if ( is_wp_error( $end ) || 'succeeded' !== $end['status'] ) {
		throw new RuntimeException( basename( $file ) . ': ' . ( is_wp_error( $end ) ? $end->get_error_message() : $end['error_code'] . ' ' . $end['message'] ) );
	}
	return (int) $end['post_id'];
};
$current = $items = $ids = array();
foreach ( json_decode( file_get_contents( __DIR__ . '/content.json' ), true )['documents'] as $doc ) {
	foreach ( array( 'old', 'new' ) as $age ) {
		$post = $make( __DIR__ . "/files/{$doc['id']}-{$doc[ $age ][0]}.{$doc['format']}" );
		if ( Lifecycle::meta( $post, 'version' ) !== $doc[ $age ][0] || get_the_title( $post ) !== $doc['title'] ) {
			throw new RuntimeException( "{$doc['id']}: unexpected title or version" );
		}
		Lifecycle::set_heading_review( $post, true ); // the invented PDF drafts have been checked; publication requires it
		$ok = Lifecycle::publish_version( $post );
		if ( is_wp_error( $ok ) ) {
			throw new RuntimeException( $doc['id'] . ': ' . $ok->get_error_message() );
		}
		$ids[] = $post;
	}
	$history = Lifecycle::history( $post );
	if ( 'current' !== Lifecycle::meta( $post, 'lifecycle' ) || 'superseded' !== Lifecycle::meta( $ids[ count( $ids ) - 2 ], 'lifecycle' ) || ! $history ) {
		throw new RuntimeException( $doc['id'] . ': the two editions were not joined' );
	}
	$current[] = Lifecycle::canonical_url( $post );
	$items[]   = '<!-- wp:list-item --><li><a href="' . esc_url( Lifecycle::canonical_url( $post ) ) . '">' . esc_html( $doc['title'] ) . '</a> (' . esc_html( strtoupper( $doc['format'] ) . ', ' . $doc['new'][0] . ', ' . $doc['old'][0] ) . ')</li><!-- /wp:list-item -->';
}
$front = wp_insert_post( array(
	'post_type'    => 'page',
	'post_status'  => 'publish',
	'post_title'   => 'Document demonstration',
	'post_content' => wp_slash( '<!-- wp:paragraph --><p>Every document here is invented. Each one was imported twice, as an earlier and a newer edition, through the import screen\'s own route. The page of a document shows the newer edition, its contents, the earlier edition and the original file.</p><!-- /wp:paragraph --><!-- wp:list --><ul class="wp-block-list">' . implode( '', $items ) . '</ul><!-- /wp:list --><!-- wp:paragraph --><p>To try a file of your own, open <a href="' . esc_url( admin_url( 'edit.php?post_type=' . Settings::cpt() . '&page=tdpub-import' ) ) . '">Documents, Import document</a>.</p><!-- /wp:paragraph -->' ),
) );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $front );
update_option( 'blogname', 'Document demonstration (invented content)' );
echo count( $current ) . " current documents, " . ( count( $ids ) - count( $current ) ) . " earlier editions\n" . implode( "\n", $current ) . "\n";
