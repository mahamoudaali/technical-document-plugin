<?php
// TEST HELPER (never shipped). Runs inside the REAL web-server PHP (FPM) context. Guarded by a one-time token file.
$tok = getenv( 'TDP_TEST_TOKEN_FILE' ) ?: __DIR__ . '/.webctx-token';
if ( ! is_file( $tok ) || ! hash_equals( trim( file_get_contents( $tok ) ), (string) ( $_GET['t'] ?? '' ) ) ) { http_response_code( 403 ); exit( 'no' ); }
define( 'TDPUB_TESTING', true );
require __DIR__ . '/wp-load.php';
use TechDocPublisher\{PrivateStorage, Health, Jobs};
header( 'Content-Type: application/json' );
$a = $_GET['a'] ?? 'status';
if ( 'fallback' === $a ) { // force the "default dir unusable" situation so the uploads fallback + HTTP probe decide
	add_filter( 'tdpub_default_private_dir', function () { return '/proc/tdp-nope/x'; } );
	delete_option( PrivateStorage::PROBE_OPT );
	Health::forget();
}
if ( 'status' === $a || 'fallback' === $a ) {
	echo wp_json_encode( array( 'sapi' => PHP_SAPI, 'status' => PrivateStorage::status( true ) ) ); exit;
}
if ( 'import' === $a ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	wp_set_current_user( 1 );
	if ( ! empty( $_GET['fb'] ) ) { add_filter( 'tdpub_default_private_dir', function () { return '/proc/tdp-nope/x'; } ); Health::forget(); }
	$src = $_GET['f']; $tmp = wp_tempnam( 'x.pdf' ); copy( $src, $tmp ); file_put_contents( $tmp, "\n%u-" . wp_generate_uuid4(), FILE_APPEND );
	$id = Jobs::from_upload( array( 'name' => 'web.pdf', 'tmp_name' => $tmp, 'size' => filesize( $tmp ), 'error' => 0 ), array( 'lang' => 'en' ) );
	if ( is_wp_error( $id ) ) { echo wp_json_encode( array( 'sapi' => PHP_SAPI, 'error' => $id->get_error_code(), 'msg' => $id->get_error_message() ) ); exit; }
	$j = Jobs::run( $id );
	echo wp_json_encode( array( 'sapi' => PHP_SAPI, 'status' => $j['status'], 'post' => (int) $j['post_id'], 'err' => $j['error_code'], 'pdf' => (int) get_post_meta( (int) $j['post_id'], '_tdpub_pdf_id', true ) ) ); exit;
}
if ( 'health' === $a ) { wp_set_current_user( 1 ); $r = Health::report(); echo wp_json_encode( array( 'sapi' => PHP_SAPI, 'summary' => $r['summary'], 'fails' => array_values( array_map( fn( $c ) => $c['id'], array_filter( $r['checks'], fn( $c ) => 'FAIL' === $c['status'] ) ) ) ) ); exit; }

if ( 'diag' === $a ) { echo wp_json_encode( array( 'disabled' => ini_get( 'disable_functions' ), 'inspect' => ( function () { $r = new ReflectionMethod( 'TechDocPublisher\\ConverterClient', 'inspect' ); $x = TechDocPublisher\ConverterClient::inspect( $_GET['f'] ); return is_wp_error( $x ) ? array( $x->get_error_code(), $x->get_error_message(), $x->get_error_data() ) : $x; } )(), 'health' => TechDocPublisher\ConverterClient::health() ) ); }
if ( 'raw' === $a ) { $tmp = TechDocPublisher\ConverterClient::work_dir( 'tmp' ); $p = proc_open( array( 'python3', '-s', '-B', '-m', 'tdp_convert.cli', 'status' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pp, null, array( 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'PYTHONPATH' => TDPUB_DIR . 'converter', 'HOME' => $tmp, 'TMPDIR' => $tmp, 'LANG' => 'C.UTF-8' ) ); echo wp_json_encode( array( 'tmp' => $tmp, 'out' => stream_get_contents( $pp[1] ), 'err' => substr( stream_get_contents( $pp[2] ), -600 ), 'settings' => TechDocPublisher\Settings::all()['transport'] . '/' . TechDocPublisher\Settings::all()['python_bin'] ) ); }
if ( 'py' === $a ) { $p = proc_open( array( 'python3', '-c', 'import sys,os;print(sys.executable,sys.prefix,sys.path,os.getcwd())' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pp, null, array( 'PATH' => '/usr/local/bin:/usr/bin:/bin' ) ); echo wp_json_encode( array( stream_get_contents( $pp[1] ), stream_get_contents( $pp[2] ) ) ); }
if ( 'raw2' === $a ) { $out = array(); $base = array( 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'PYTHONPATH' => TDPUB_DIR . 'converter', 'HOME' => '/tmp', 'LANG' => 'C.UTF-8' );
 foreach ( array( 'full' => array(), 'noPYTHONPATH' => array( 'PYTHONPATH' ), 'noHOME' => array( 'HOME' ) ) as $k => $drop ) { $e = array_diff_key( $base, array_flip( $drop ) ); $p = proc_open( array( 'python3', '-s', '-B', '-c', 'import resource,sys;print(sys.path[:3])' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pp, null, $e ); $out[ $k ] = array( stream_get_contents( $pp[1] ), substr( stream_get_contents( $pp[2] ), -120 ) ); }
 echo wp_json_encode( $out ); }
if ( 'raw3' === $a ) { $out = array(); foreach ( array( 'resource', 'math', 'zlib', 'select' ) as $m ) { $p = proc_open( array( 'python3', '-c', "import $m,sys;print(getattr($m,'__file__',None))" ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pp, null, array( 'PATH' => '/usr/local/bin:/usr/bin:/bin' ) ); $out[ $m ] = array( trim( stream_get_contents( $pp[1] ) ), substr( stream_get_contents( $pp[2] ), -80 ) ); } $out['ls'] = @scandir( '/usr/local/lib/python3.13/lib-dynload' ) ? 'listable' : 'NOT listable'; $out['open_basedir'] = ini_get( 'open_basedir' ); echo wp_json_encode( $out ); }
