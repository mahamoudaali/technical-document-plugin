<?php
/**
 * Runs TechDocPublisher\Docx\Reader outside WordPress (with the handful of WP functions it uses stubbed) and prints JSON.
 * usage: php harness.php <file.docx> <out_dir>
 * This isolates the READER's logic; the full WordPress path (upload, storage, draft, front end) is tested by tests/wp/run_docx.php.
 */
define( 'ABSPATH', '/stub/' );
class WP_Error { public $c, $m, $d; function __construct( $c = '', $m = '', $d = null ) { $this->c = $c; $this->m = $m; $this->d = $d; } function get_error_message() { return $this->m; } function get_error_code() { return $this->c; } function get_error_data() { return $this->d; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function __( $s ) { return $s; }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( $n, $d ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
spl_autoload_register( function ( $c ) { if ( 0 === strpos( $c, 'TechDocPublisher\\' ) ) { $f = dirname( __DIR__, 2 ) . '/technical-document-publisher/includes/' . str_replace( '\\', '/', substr( $c, 17 ) ) . '.php'; if ( is_file( $f ) ) { require $f; } } } );
[ , $file, $out ] = $argv;
@mkdir( $out . '/images', 0777, true );
$t0  = microtime( true );
$ins = TechDocPublisher\Docx\Reader::inspect( $file );
if ( is_wp_error( $ins ) ) { echo json_encode( array( 'stage' => 'inspect', 'code' => ( $ins->d['code'] ?? '' ), 'message' => $ins->m ) ); exit( 0 ); }
$m = new ReflectionMethod( 'TechDocPublisher\Docx\Reader', 'build' ); $m->setAccessible( true );
$r = $m->invoke( new TechDocPublisher\Docx\Reader(), $file, $out, '' );
if ( is_wp_error( $r ) ) { echo json_encode( array( 'stage' => 'build', 'code' => ( $r->d['code'] ?? '' ), 'message' => $r->m ) ); exit( 0 ); }
$ir = json_decode( file_get_contents( $out . '/ir.json' ), true );
$ir['_seconds'] = round( microtime( true ) - $t0, 3 ); $ir['_peak_mb'] = round( memory_get_peak_usage( true ) / 1048576, 1 );
echo json_encode( array( 'stage' => 'ok', 'ir' => $ir ) );
