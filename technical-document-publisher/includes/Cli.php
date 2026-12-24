<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** wp tdpub <command> — operations without a browser. Runs with the CLI user's own capabilities (use --user=). */
final class Cli {
	/**
	 * Import a Word (.docx) or PDF file into an unpublished draft.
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
	 *
	 * <post_id>
	 * : The draft to publish.
	 *
	 * [--headings-checked]
	 * : Confirm that a person compared the headings of a PDF import with the original.
	 */
	public function publish( $args, $assoc = array() ) {
		if ( ! Caps::can_publish() ) {
			\WP_CLI::error( 'Run with --user=<administrator>.' );
		}
		$id = (int) $args[0];
		if ( ! empty( $assoc['headings-checked'] ) ) {
			Lifecycle::set_heading_review( $id, true );
		}
		$r = Lifecycle::needs_heading_review( $id ) ? Lifecycle::heading_review_error() : Lifecycle::publish_version( $id );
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

	/**
	 * Full System Health check (same engine as the admin page).
	 *
	 * ## OPTIONS
	 * [--format=<format>]
	 * : table (default) or json
	 * [--report=<file>]
	 * : Write the sanitised report (JSON) to this file.
	 *
	 * Exit status: 0 = no FAIL, 1 = at least one FAIL. WARNING and UNVERIFIED do not fail the command.
	 */
	public function system_health( $args, $assoc ) {
		$rep = Health::report();
		if ( ! empty( $assoc['report'] ) ) {
			file_put_contents( $assoc['report'], wp_json_encode( $rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( 'json' === ( $assoc['format'] ?? 'table' ) ) {
			\WP_CLI::log( wp_json_encode( $rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
		} else {
			\WP_CLI\Utils\format_items( 'table', array_map( function ( $r ) { return array( 'group' => $r['group'], 'check' => $r['label'], 'status' => $r['status'], 'detail' => mb_substr( $r['detail'], 0, 110 ) ); }, $rep['checks'] ), array( 'group', 'check', 'status', 'detail' ) );
			\WP_CLI::log( 'PASS ' . $rep['summary']['PASS'] . ' · WARNING ' . $rep['summary']['WARNING'] . ' · FAIL ' . $rep['summary']['FAIL'] . ' · UNVERIFIED ' . $rep['summary']['UNVERIFIED'] . ' · OPTIONAL ' . $rep['summary']['OPTIONAL'] );
		}
		if ( $rep['summary']['FAIL'] ) {
			\WP_CLI::halt( 1 );
		}
	}

	/** Move RC1 private files (uploads/tdpub-private) to the RC2 private storage. Safe to re-run. */
	public function migrate_private() {
		$r = Migrator::migrate_private_files();
		\WP_CLI::log( wp_json_encode( $r ) );
		'done' === $r['status'] ? \WP_CLI::success( $r['detail'] ) : \WP_CLI::error( $r['status'] . ': ' . $r['detail'] );
	}

	/**
	 * Move images (and with --include-pdfs, source PDFs) of UNPUBLISHED documents to unguessable folders.
	 *
	 * ## OPTIONS
	 * [--apply]
	 * : Perform the move. Without it only a dry run is shown.
	 * [--include-pdfs]
	 */
	public function relocate_media( $args, $assoc ) {
		$rows = Migrator::relocate_media( empty( $assoc['apply'] ), ! empty( $assoc['include-pdfs'] ) );
		\WP_CLI::log( wp_json_encode( $rows ) );
		\WP_CLI::success( count( $rows ) . ' attachment(s) ' . ( empty( $assoc['apply'] ) ? 'would be moved (dry run)' : 'processed' ) );
	}
}
