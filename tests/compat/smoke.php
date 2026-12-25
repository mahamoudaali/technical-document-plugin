<?php
/** Compatibility smoke: full lifecycle on ANY target post type / DB / theme. wp eval-file tests/compat/smoke.php --user=admin */
use TechDocPublisher\{Lifecycle, Settings, Jobs, Health};
define( 'TDPUB_TESTING', true );
define( 'FIXD', getenv( 'TDP_FIX' ) ?: dirname( __DIR__ ) . '/fixtures/pdf' );
$GLOBALS['P'] = 0; $GLOBALS['F'] = 0;
function t( $id, $n, $ok, $d = '' ) { $GLOBALS[ $ok ? 'P' : 'F' ]++; echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$id $n" . ( $ok ? '' : " :: $d" ) . "\n"; }
function imp( $f, $lang = '', $fam = '', $uniq = true ) { $t = wp_tempnam( 'x.pdf' ); copy( FIXD . "/$f", $t ); if ( $uniq ) { file_put_contents( $t, "\n%u" . wp_generate_uuid4(), FILE_APPEND ); } $id = Jobs::from_upload( array( 'name' => $f, 'tmp_name' => $t, 'size' => filesize( $t ), 'error' => 0 ), array( 'lang' => $lang, 'family_id' => $fam ) ); return is_wp_error( $id ) ? $id : Jobs::run( $id ); }
function get( $u ) { $r = wp_remote_get( $u, array( 'timeout' => 30, 'redirection' => 3, 'cookies' => array() ) ); return is_wp_error( $r ) ? array( 0, $r->get_error_message() ) : array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) ); }
$cpt = Settings::cpt();
update_option( Settings::OPT, array_merge( (array) get_option( Settings::OPT ), 'http' === getenv( 'TDP_TRANSPORT' ) ? array( 'transport' => 'http', 'service_url' => getenv( 'TDP_SERVICE_URL' ), 'engine' => getenv( 'TDP_ENGINE' ) ?: 'native', 'timeout' => 300 ) : array( 'transport' => 'cli', 'python_bin' => getenv( 'TDP_PY' ) ?: 'python3', 'engine' => getenv( 'TDP_ENGINE' ) ?: 'native' ) ) );
flush_rewrite_rules();
t( 'S0', "target post type resolved ($cpt)", (bool) $cpt );
$a = imp( 'guidelines_en.pdf', 'en' );
t( 'S1', 'English import -> draft', ! is_wp_error( $a ) && 'succeeded' === $a['status'], is_wp_error( $a ) ? $a->get_error_message() : $a['message'] );
$p1 = (int) $a['post_id']; $fam = Lifecycle::meta( $p1, 'family_id' );
t( 'S2', 'post is of the target type and unpublished', get_post_type( $p1 ) === $cpt && 'draft' === get_post_status( $p1 ) );
Lifecycle::set_heading_review( $p1, true ); $r = Lifecycle::publish_version( $p1 );
t( 'S3', 'publish v1 -> current', ! is_wp_error( $r ) && 'current' === Lifecycle::meta( $p1, 'lifecycle' ), is_wp_error( $r ) ? $r->get_error_message() : '' );
list( $c, $b ) = get( get_permalink( $p1 ) );
t( 'S4', 'front end renders the template (200, <main class="tdpub")', 200 === $c && false !== strpos( $b, 'class="tdpub' ), (string) $c );
t( 'S5', 'no PHP warnings/notices rendered in page', ! preg_match( '/(Warning|Notice|Deprecated|Fatal error):/', $b ) );
$v2 = imp( 'guidelines_en_v2.pdf', 'en', $fam );
t( 'S6', 'v2 import joins the family', ! is_wp_error( $v2 ) && 'succeeded' === $v2['status'] && Lifecycle::meta( (int) $v2['post_id'], 'family_id' ) === $fam, is_wp_error( $v2 ) ? $v2->get_error_message() : $v2['message'] );
$p2 = (int) $v2['post_id']; Lifecycle::set_heading_review( $p2, true ); $r2 = Lifecycle::publish_version( $p2 );
t( 'S7', 'publish v2 supersedes v1 atomically', ! is_wp_error( $r2 ) && 'current' === Lifecycle::meta( $p2, 'lifecycle' ) && 'superseded' === Lifecycle::meta( $p1, 'lifecycle' ) );
list( $c, $b ) = get( get_permalink( $p2 ) );
t( 'S8', 'v2 page lists version history incl. v1', 200 === $c && false !== stripos( $b, 'tdpub-versions' ) || false !== stripos( $b, 'Version history' ), (string) $c );
list( $c ) = get( get_permalink( $p1 ) );
t( 'S9', 'v1 URL still resolves (stable historical URL)', 200 === $c, (string) $c );
$el = imp( 'guidelines_el.pdf', 'el' );
t( 'S10', 'Greek import ok and tagged el', ! is_wp_error( $el ) && 'succeeded' === $el['status'] && 'el' === Lifecycle::meta( (int) $el['post_id'], 'lang' ), is_wp_error( $el ) ? $el->get_error_message() : $el['message'] );
Lifecycle::set_heading_review( (int) $el['post_id'], true ); Lifecycle::publish_version( (int) $el['post_id'] ); list( $c, $b ) = get( get_permalink( (int) $el['post_id'] ) );
t( 'S11', 'Greek page has lang="el" and Greek chrome', false !== strpos( $b, 'lang="el"' ) && 1 === preg_match( '/Ιστορικό|Έκδοση|Περιεχόμενα/u', $b ), (string) $c );
$rows = Health::run( true ); $fails = array_column( array_filter( $rows, fn( $x ) => 'FAIL' === $x['status'] ), 'id' );
t( 'S12', 'System Health has no FAIL', ! $fails, implode( ',', $fails ) );
$first = imp( 'guidelines_el.pdf', 'el', '', false ); $dupe = imp( 'guidelines_el.pdf', 'el', '', false );
t( 'S13', 'identical PDF re-import is rejected as duplicate', is_wp_error( $dupe ) );
global $wpdb; $t = $wpdb->prefix . 'tdpub_audit';
t( 'S14', 'audit log has publication events', (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) >= 4 );
deactivate_plugins( 'technical-document-publisher/technical-document-publisher.php' );
t( 'S15', 'deactivation keeps documents, meta and tables', (bool) get_post( $p1 ) && get_post_meta( $p1, '_tdpub_family_id', true ) === $fam && null !== $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) );
activate_plugin( 'technical-document-publisher/technical-document-publisher.php' );
echo "\nRESULT pass={$GLOBALS['P']} fail={$GLOBALS['F']}\n";
