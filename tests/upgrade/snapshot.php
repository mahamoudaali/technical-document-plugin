<?php
/** Emits a deterministic JSON snapshot of everything the PBI says must survive: documents, versions, URLs, PDFs, family IDs, bodies. */
global $wpdb;
$rows = array();
foreach ( get_posts( array( 'post_type' => 'document', 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) as $p ) {
	$m   = fn( $k ) => get_post_meta( $p->ID, '_tdpub_' . $k, true );
	$pdf = (int) $m( 'pdf_id' ); $file = $pdf ? get_attached_file( $pdf ) : '';
	$row = array( 'id' => $p->ID, 'status' => $p->post_status, 'lifecycle' => $m( 'lifecycle' ), 'family' => $m( 'family_id' ), 'lang' => $m( 'lang' ), 'version' => $m( 'version' ),
		'slug' => $p->post_name, 'content_sha' => sha1( $p->post_content ), 'pdf_sha_meta' => $m( 'pdf_sha256' ), 'pdf_sha_file' => $file && is_file( $file ) ? hash_file( 'sha256', $file ) : 'MISSING', 'permalink' => str_replace( home_url(), '', get_permalink( $p ) ) );
	if ( 'publish' === $p->post_status ) {
		$r = wp_remote_get( get_permalink( $p ), array( 'timeout' => 60, 'cookies' => array() ) );
		$b = is_wp_error( $r ) ? '' : wp_remote_retrieve_body( $r );
		$row['http'] = is_wp_error( $r ) ? 0 : wp_remote_retrieve_response_code( $r );
		// Concept: compare the markup the PLUGIN owns (the .tdpub element), not the whole page. The surrounding theme chrome
		// (site header / footer) is the theme's output and RC2 intentionally fixes how block themes render it (see CHANGELOG), so
		// hashing it would turn a deliberate fix into a false "document changed" alarm.
		$own = '';
		if ( $b ) {
			$dom = new DOMDocument();
			libxml_use_internal_errors( true );
			$dom->loadHTML( '<?xml encoding="utf-8"?>' . $b );
			libxml_clear_errors();
			foreach ( ( new DOMXPath( $dom ) )->query( '//*[contains(concat(" ", normalize-space(@class), " "), " tdpub ")]' ) as $n ) {
				$own .= $dom->saveHTML( $n );
			}
		}
		$row['own_markup_found'] = '' !== $own;
		$row['body_sha'] = sha1( preg_replace( '/(ver=|nonce[^"]*")[^"&\s]*/', '', '' !== $own ? $own : $b ) );
	}
	$rows[] = $row;
}
$fam = array();
foreach ( $rows as $r ) { if ( 'current' === $r['lifecycle'] ) { $fam[ $r['family'] . '/' . $r['lang'] ] = $r['id']; } }
$u = wp_upload_dir( null, false );
echo wp_json_encode( array( 'docs' => $rows, 'current' => $fam,
	'audit' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_audit" ), 'jobs' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}tdpub_jobs" ),
	'ir_files' => count( array_merge( glob( $u['basedir'] . '/tdpub-private/ir/*.json' ) ?: array(), class_exists( 'TechDocPublisher\\PrivateStorage' ) && TechDocPublisher\PrivateStorage::status()['ok'] ? ( glob( TechDocPublisher\PrivateStorage::status()['path'] . '/ir/*.json' ) ?: array() ) : array() ) ) ), JSON_UNESCAPED_SLASHES );
