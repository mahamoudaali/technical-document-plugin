<?php
/**
 * Plugin Name:       Technical Document Publisher
 * Description:       Converts an uploaded Word (.docx) document (or PDF with the optional converter) into an editable Gutenberg draft using the fixed reference-site Technical Document template, with versioned document lifecycle.
 * Version:           1.3.0-rc4
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Mahmoud Ali
 * Author URI:        https://github.com/mahamoudaali
 * License:           GPL-2.0-or-later
 * Text Domain:       technical-document-publisher
 * Domain Path:       /languages
 */

namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

const VERSION    = '1.3.0-rc4';
const DB_VERSION = '4'; // 4: pictures move to private storage; imported files are secured again after every update
define( 'TDPUB_FILE', __FILE__ );
define( 'TDPUB_DIR', plugin_dir_path( __FILE__ ) );
define( 'TDPUB_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( $class ) {
		if ( strpos( $class, __NAMESPACE__ . '\\' ) !== 0 ) {
			return;
		}
		$file = TDPUB_DIR . 'includes/' . str_replace( '\\', '/', substr( $class, strlen( __NAMESPACE__ ) + 1 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( Installer::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Installer::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ) );
