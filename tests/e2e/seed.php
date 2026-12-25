<?php
/** Seeds a site for the RC2 browser suite: EN (2 versions), GR, a long-heading doc, a large-table doc. Prints JSON of URLs/IDs. */
use TechDocPublisher\{Lifecycle, Jobs, Settings};
define( 'TDPUB_TESTING', true );
$F = dirname( __DIR__ ) . '/fixtures/pdf/'; $C = getenv( 'TDP_CORPUS' ) ?: '';
update_option( Settings::OPT, array_merge( (array) get_option( Settings::OPT, array() ), array( 'transport' => 'cli', 'engine' => 'native', 'python_bin' => getenv( 'TDP_PY' ) ?: 'python3', 'max_upload_mb' => 60 ), getenv( 'TDP_CPT' ) ? array( 'cpt' => getenv( 'TDP_CPT' ) ) : array() ) );
function imp( $path, $lang, $fam = '' ) {
	$t = wp_tempnam( 'x.pdf' ); copy( $path, $t ); file_put_contents( $t, "\n%s-" . wp_generate_uuid4(), FILE_APPEND );
	$id = Jobs::from_upload( array( 'name' => basename( $path ), 'tmp_name' => $t, 'size' => filesize( $t ), 'error' => 0 ), array( 'lang' => $lang, 'family_id' => $fam ) );
	if ( is_wp_error( $id ) ) { fwrite( STDERR, $id->get_error_message() . "\n" ); return null; }
	$r = Jobs::run( $id ); return (int) $r['post_id'];
}
$out = array();
$a = imp( $F . 'guidelines_en.pdf', 'en' ); $fam = Lifecycle::meta( $a, 'family_id' ); Lifecycle::set_heading_review( $a, true ); Lifecycle::publish_version( $a );
$b = imp( $F . 'guidelines_en_v2.pdf', 'en', $fam ); Lifecycle::set_heading_review( $b, true ); Lifecycle::publish_version( $b );
$g = imp( $F . 'guidelines_el.pdf', 'el' ); Lifecycle::set_heading_review( $g, true ); Lifecycle::publish_version( $g );
$out['en'] = $b; $out['en_old'] = $a; $out['el'] = $g;
if ( $C ) {
	$h = imp( $C . '/c02_deep_headings.pdf', 'en' ); Lifecycle::set_heading_review( $h, true ); Lifecycle::publish_version( $h ); $out['headings'] = $h;
	$m = imp( $C . '/c01_mixed_en_el.pdf', 'en' ); Lifecycle::set_heading_review( $m, true ); Lifecycle::publish_version( $m ); $out['mixed'] = $m;
	$tb = imp( $C . '/c04_table_multipage.pdf', 'en' ); Lifecycle::set_heading_review( $tb, true ); Lifecycle::publish_version( $tb ); $out['table'] = $tb;
}
foreach ( $out as $k => $id ) { $out[ $k ] = array( 'id' => $id, 'url' => get_permalink( $id ), 'family' => home_url( '/' . ( Settings::get( 'family_base' ) ?: 'document-family' ) . '/' . Lifecycle::meta( $id, 'family_slug' ) . '/' ) ); }
echo wp_json_encode( $out );
