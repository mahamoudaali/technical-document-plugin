<?php
use TechDocPublisher\{Lifecycle, Settings, Jobs, Health, PrivateStorage};
if ( ! defined( 'TDPUB_TESTING' ) ) { define( 'TDPUB_TESTING', true ); }
function fi_import( $f, $lang = 'en', $fam = '', $uniq = true ) { $t = wp_tempnam( 'x.pdf' ); copy( dirname( __DIR__ ) . '/fixtures/pdf/' . $f, $t ); if ( $uniq ) { file_put_contents( $t, "\n%u" . wp_generate_uuid4(), FILE_APPEND ); } $id = Jobs::from_upload( array( 'name' => $f, 'tmp_name' => $t, 'size' => filesize( $t ), 'error' => 0 ), array( 'lang' => $lang, 'family_id' => $fam ) ); return is_wp_error( $id ) ? array( 'enqueue_error' => $id->get_error_code(), 'msg' => $id->get_error_message() ) : array( 'job' => $id ); }
/** A person confirms the headings of a PDF draft; publication requires it. */
function publish_reviewed( $id ) { Lifecycle::set_heading_review( $id, true ); return Lifecycle::publish_version( $id ); }
function fi_job( $id ) { global $wpdb; return $wpdb->get_row( $wpdb->prepare( 'SELECT id,status,attempts,error_code,message,post_id FROM ' . Jobs::t() . ' WHERE id=%d', $id ), ARRAY_A ); }
function fi_state() {
	global $wpdb; $o = array( 'docs' => array(), 'jobs' => array() );
	foreach ( get_posts( array( 'post_type' => Settings::cpt(), 'post_status' => 'any', 'numberposts' => -1, 'orderby' => 'ID' ) ) as $p ) {
		$o['docs'][] = array( 'id' => $p->ID, 'status' => $p->post_status, 'lc' => Lifecycle::meta( $p->ID, 'lifecycle' ), 'fam' => Lifecycle::meta( $p->ID, 'family_id' ), 'lang' => Lifecycle::meta( $p->ID, 'lang' ), 'sha' => sha1( $p->post_content ) );
	}
	$o['jobs'] = $wpdb->get_results( 'SELECT id,status,attempts,error_code FROM ' . Jobs::t() . ' ORDER BY id', ARRAY_A );
	$o['leftover_dirs'] = count( glob( ( PrivateStorage::status()['path'] ?? '/nonexistent' ) . '/job-*' ) ?: array() );
	$o['current_per_family'] = array(); foreach ( $o['docs'] as $d ) { if ( 'current' === $d['lc'] ) { $k = $d['fam'] . '/' . $d['lang']; $o['current_per_family'][ $k ] = ( $o['current_per_family'][ $k ] ?? 0 ) + 1; } }
	return $o;
}
