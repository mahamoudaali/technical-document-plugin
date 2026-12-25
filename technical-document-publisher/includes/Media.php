<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Store imported pictures and published files under randomised paths. Anyone who knows a direct media URL may retrieve
 * the file it names; unpublished SOURCE files are therefore not kept in uploads at all (see SourceVault).
 */
final class Media {
	const DIR = 'tdpub-media';

	private static $token = '';

	public static function init() {
		add_action( 'admin_post_tdpub_download', array( __CLASS__, 'download' ) );
	}

	public static function filter_upload_dir( $d ) {
		$sub          = '/' . self::DIR . '/' . self::$token;
		$d['subdir']  = $sub;
		$d['path']    = $d['basedir'] . $sub;
		$d['url']     = $d['baseurl'] . $sub;
		return $d;
	}

	/** Run $fn (which calls media_handle_sideload / wp_handle_sideload) with uploads redirected to an unguessable folder. */
	public static function in_protected_dir( callable $fn ) {
		self::$token = bin2hex( random_bytes( 16 ) );
		add_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ), 99 );
		try {
			$r = $fn();
		} finally {
			remove_filter( 'upload_dir', array( __CLASS__, 'filter_upload_dir' ), 99 );
		}
		$u    = wp_upload_dir( null, false );
		$root = $u['basedir'] . '/' . self::DIR;
		foreach ( array( $root, $root . '/' . self::$token ) as $d ) {
			self::guard( $d );
		}
		self::$token = '';
		return $r;
	}

	/** No directory listing for a folder of this plugin. */
	public static function guard( $d ) {
		if ( is_dir( $d ) ) {
			if ( ! file_exists( $d . '/index.html' ) ) {
				@file_put_contents( $d . '/index.html', '' ); // phpcs:ignore
			}
			if ( ! file_exists( $d . '/.htaccess' ) ) {
				@file_put_contents( $d . '/.htaccess', "Options -Indexes\n" ); // phpcs:ignore
			}
		}
	}

	/** Capability-checked download of a document's original source file (Word or PDF) (works for drafts; the file URL is never exposed). */
	public static function download() {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! $post_id || ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'tdpub_download_' . $post_id ) ) {
			wp_die( esc_html__( 'The link has expired.', 'technical-document-publisher' ), '', array( 'response' => 403 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'technical-document-publisher' ), '', array( 'response' => 403 ) );
		}
		$att  = (int) get_post_meta( $post_id, '_tdpub_pdf_id', true );
		$file = $att ? get_attached_file( $att ) : '';
		if ( ! $file || ! is_readable( $file ) ) {
			wp_die( esc_html__( 'The original document is not available.', 'technical-document-publisher' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: ' . ( 'docx' === get_post_meta( $post_id, '_tdpub_source_type', true ) ? Source::DOCX_MIME : Source::PDF_MIME ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( sanitize_file_name( basename( $file ) ) ) . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function download_url( $post_id ) {
		return wp_nonce_url( admin_url( 'admin-post.php?action=tdpub_download&post=' . (int) $post_id ), 'tdpub_download_' . (int) $post_id );
	}
}
