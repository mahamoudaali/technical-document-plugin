<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** wp tdpub <command> — operations without a browser. Runs with the CLI user's own capabilities (use --user=). */
final class Cli {
	/**
	 * Import a PDF into an unpublished draft.
	 *
	 * ## OPTIONS
	 * <file>
	 * [--lang=<lang>]
	 * [--family=<uuid>]
	 */
	public function import( $args, $assoc ) {
		if ( ! Caps::can_import() ) {
			\WP_CLI::error( 'Run with --user=<administrator>.' );
		}
		if ( ! defined( 'TDPUB_TESTING' ) ) {
			define( 'TDPUB_TESTING', true ); // CLI files are not HTTP uploads
		}
		$f  = realpath( $args[0] );
		$id = Jobs::from_upload( array( 'name' => basename( $f ), 'tmp_name' => $this->copy( $f ), 'size' => filesize( $f ), 'error' => 0 ), array( 'lang' => $assoc['lang'] ?? '', 'family_id' => $assoc['family'] ?? '' ) );
		if ( is_wp_error( $id ) ) {
			\WP_CLI::error( $id->get_error_code() . ': ' . $id->get_error_message() );
		}
		$j = Jobs::run( $id );
		\WP_CLI::log( wp_json_encode( array( 'job' => $id, 'status' => $j['status'], 'post_id' => $j['post_id'], 'error' => $j['error_code'] ) ) );
		if ( 'succeeded' !== $j['status'] ) {
			\WP_CLI::error( $j['error_code'] . ' ' . $j['message'] );
		}
		\WP_CLI::success( 'Draft #' . $j['post_id'] );
	}

	private function copy( $f ) {
		$t = wp_tempnam( basename( $f ) );
		copy( $f, $t );
		return $t;
	}

	/**
	 * Publish a draft as the current version (supersedes the previous one).
	 *
	 * ## OPTIONS
	 * <post_id>
	 */
	public function publish( $args ) {
		if ( ! Caps::can_publish() ) {
			\WP_CLI::error( 'Run with --user=<administrator>.' );
		}
		$r = Lifecycle::publish_version( (int) $args[0] );
		is_wp_error( $r ) ? \WP_CLI::error( $r->get_error_message() ) : \WP_CLI::success( wp_json_encode( $r ) );
	}

	/** Process all queued jobs now. */
	public function run_jobs() {
		foreach ( Jobs::recent( 50 ) as $j ) {
			if ( 'queued' === $j['status'] ) {
				$r = Jobs::run( (int) $j['id'] );
				\WP_CLI::log( '#' . $j['id'] . ' ' . $r['status'] );
			}
		}
	}

	/** Check the conversion service. */
	public function health() {
		$h = ConverterClient::health();
		is_wp_error( $h ) ? \WP_CLI::error( $h->get_error_message() ) : \WP_CLI::log( wp_json_encode( $h ) );
	}
}
