<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function boot() {
		Installer::maybe_upgrade();
		load_plugin_textdomain( 'technical-document-publisher', false, dirname( plugin_basename( TDPUB_FILE ) ) . '/languages' );
		Caps::init();
		Record::init();
		Repository::init();
		Lifecycle::init();
		Frontend::init();
		Jobs::init();
		Media::init();
		Rest::init();
		if ( is_admin() ) {
			Admin::init();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'tdpub', Cli::class );
		}
	}
}
