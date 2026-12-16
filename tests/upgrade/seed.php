<?php
/** Seeds an RC1 site with realistic data using only the RC1 public API. */
use TechDocPublisher\{Lifecycle, Jobs};
define( 'TDPUB_TESTING', true );
function imp( $f, $lang, $fam = '' ) { $t = wp_tempnam( 'x.pdf' ); copy( "/home/user/technical-document-publisher/tests/fixtures/pdf/$f", $t ); $id = Jobs::from_upload( array( 'name' => $f, 'tmp_name' => $t, 'size' => filesize( $t ), 'error' => 0 ), array( 'lang' => $lang, 'family_id' => $fam ) ); if ( is_wp_error( $id ) ) { fwrite( STDERR, $id->get_error_message() ); exit( 1 ); } return Jobs::run( $id ); }
$a = imp( 'guidelines_en.pdf', 'en' ); $fam = Lifecycle::meta( (int) $a['post_id'], 'family_id' );
Lifecycle::publish_version( (int) $a['post_id'] );
$b = imp( 'guidelines_en_v2.pdf', 'en', $fam ); Lifecycle::publish_version( (int) $b['post_id'] );
$c = imp( 'guidelines_en_long.pdf', 'en' );          // unpublished draft with images + IR
$d = imp( 'guidelines_el.pdf', 'el' );               // unpublished Greek draft
Lifecycle::publish_version( (int) $d['post_id'] ); // Greek current
echo 'seeded';
