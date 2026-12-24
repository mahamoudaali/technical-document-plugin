<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Where an imported file lives, by publication state.
 *
 * A source file (Word or PDF) that the plugin received by upload stays in private storage (see PrivateStorage) until a
 * document that uses it is published. Publishing moves it into uploads; withdrawing, trashing or deleting that document
 * moves it back. While it is private its media record has post_status "private", so WordPress does not show it to
 * anonymous visitors, and its URL is a signed-in, capability-checked download.
 *
 * Files that a person picked from the Media Library are not touched: they were on the site before the import.
 *
 * Pictures taken from a document stay in unguessable upload folders, because the editor must display them. Their media
 * records are private until the document is published.
 */
final class SourceVault {
	const SOURCE = '_tdpub_owned_source';
	const IMAGE  = '_tdpub_owned_image';
	const VAULT  = '_tdpub_vault'; // path inside private storage; present only while the file is private
	const DONE   = 'tdpub_vault_secured';

	private static $deleted = array();

	public static function init() {
		add_filter( 'get_attached_file', array( __CLASS__, 'attached_file' ), 10, 2 );
		add_filter( 'wp_get_attachment_url', array( __CLASS__, 'attachment_url' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 20, 3 ); // after Lifecycle's gate
		add_action( 'post_updated', array( __CLASS__, 'on_updated' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'remember_deleted' ) );
		add_action( 'deleted_post', array( __CLASS__, 'after_deleted' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'delete_vaulted' ) );
		add_action( 'admin_post_tdpub_source', array( __CLASS__, 'download' ) );
	}

	/* ---------- receiving ---------- */
	/**
	 * Store an uploaded source file privately and create its media record. The file passes through WordPress's own
	 * sideload checks and filters (type test, upload scanners), with the destination set to private storage.
	 * @return int|\WP_Error attachment id
	 */
	public static function ingest( array $file, $mime ) {
		$rel = 'source/' . bin2hex( random_bytes( 16 ) );
		$dir = PrivateStorage::dir( $rel );
		if ( '' === $dir ) {
			return PrivateStorage::error();
		}
		$to = static function ( $d ) use ( $dir ) {
			$d['path']    = $dir;
			$d['basedir'] = $dir;
			$d['subdir']  = '';
			$d['url']     = '';
			$d['baseurl'] = '';
			$d['error']   = false;
			return $d;
		};
		add_filter( 'upload_dir', $to, 999 );
		try {
			$moved = wp_handle_sideload( $file, array( 'test_form' => false, 'test_type' => true ) );
		} finally {
			remove_filter( 'upload_dir', $to, 999 );
		}
		if ( ! empty( $moved['error'] ) ) {
			return new \WP_Error( 'tdpub_upload', $moved['error'], array( 'status' => 400 ) );
		}
		$name = basename( $moved['file'] );
		@chmod( $moved['file'], 0600 ); // phpcs:ignore
		$id = wp_insert_attachment( wp_slash( array(
			'post_mime_type' => $mime,
			'post_title'     => preg_replace( '/\.[^.]+$/', '', $name ),
			'post_status'    => 'private',
		) ), false, 0, true );
		if ( is_wp_error( $id ) ) {
			@unlink( $moved['file'] ); // phpcs:ignore
			return $id;
		}
		update_post_meta( $id, self::SOURCE, 1 );
		update_post_meta( $id, self::VAULT, wp_slash( $rel . '/' . $name ) );
		update_post_meta( $id, '_wp_attached_file', wp_slash( 'tdpub-vault/' . $name ) );
		return $id;
	}

	/* ---------- reading ---------- */
	public static function attached_file( $file, $id ) {
		$rel = (string) get_post_meta( $id, self::VAULT, true );
		if ( '' === $rel ) {
			return $file;
		}
		$root = PrivateStorage::dir();
		return '' === $root ? '' : $root . '/' . $rel;
	}

	public static function attachment_url( $url, $id ) {
		return get_post_meta( $id, self::VAULT, true ) ? admin_url( 'admin-post.php?action=tdpub_source&att=' . (int) $id ) : $url;
	}

	/** Signed-in download of a file that is still private. */
	public static function download() {
		$id = isset( $_GET['att'] ) ? absint( $_GET['att'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- read only, capability checked.
		if ( ! $id || ! get_post_meta( $id, self::SOURCE, true ) || ! current_user_can( 'edit_post', $id ) ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'technical-document-publisher' ), '', array( 'response' => 403 ) );
		}
		$file = get_attached_file( $id );
		if ( ! $file || ! is_readable( $file ) ) {
			wp_die( esc_html__( 'The original document is not available.', 'technical-document-publisher' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: ' . get_post_mime_type( $id ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( sanitize_file_name( basename( $file ) ) ) . '"' );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* ---------- following the document ---------- */
	public static function on_transition( $new, $old, $post ) {
		if ( $new !== $old && 'attachment' !== $post->post_type && 'revision' !== $post->post_type ) {
			self::sync_document( $post->ID );
		}
	}

	/** A password added to or removed from a published document changes who may have the file. */
	public static function on_updated( $post_id, $after, $before ) {
		if ( $after->post_password !== $before->post_password ) {
			self::sync_document( $post_id );
		}
	}

	public static function remember_deleted( $post_id ) {
		$att = (int) get_post_meta( $post_id, Lifecycle::M . 'pdf_id', true );
		if ( $att ) {
			self::$deleted[ $post_id ] = $att;
		}
	}

	public static function after_deleted( $post_id ) {
		if ( isset( self::$deleted[ $post_id ] ) ) {
			self::sync_source( self::$deleted[ $post_id ] );
			unset( self::$deleted[ $post_id ] );
		}
	}

	public static function sync_document( $post_id ) {
		if ( ! Lifecycle::is_managed( $post_id ) ) {
			return;
		}
		self::sync_source( (int) get_post_meta( $post_id, Lifecycle::M . 'pdf_id', true ) );
		$status = self::is_public( get_post( $post_id ) ) ? 'inherit' : 'private';
		foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'private' ), 'post_parent' => $post_id, 'meta_key' => self::IMAGE, 'fields' => 'ids', 'numberposts' => -1, 'suppress_filters' => true ) ) as $image ) { // phpcs:ignore WordPress.DB.SlowDBQuery
			self::set_status( $image, $status );
		}
	}

	private static function is_public( $post ) {
		return $post && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/** Put a plugin-received source file where the documents that use it require. */
	public static function sync_source( $att ) {
		global $wpdb;
		if ( ! $att || ! get_post_meta( $att, self::SOURCE, true ) ) {
			return true;
		}
		$public = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID WHERE m.meta_key=%s AND m.meta_value=%d AND p.post_status='publish' AND p.post_password='' LIMIT 1", Lifecycle::M . 'pdf_id', $att ) );
		$ok     = $public ? self::release( $att ) : self::protect( $att );
		if ( ! $ok ) {
			Audit::log( 'source_move_failed', 0, array( 'attachment' => $att, 'to' => $public ? 'public' : 'private' ), 'done' );
		}
		return $ok;
	}

	private static function set_status( $att, $status ) {
		global $wpdb;
		if ( get_post_field( 'post_status', $att, 'raw' ) !== $status ) {
			$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $att ) );
			clean_post_cache( $att );
		}
	}

	/** Copy, verify, then remove the original, so an interruption never loses the file. */
	private static function move( $from, $to ) {
		if ( ! @copy( $from, $to ) || hash_file( 'sha256', $from ) !== hash_file( 'sha256', $to ) ) { // phpcs:ignore
			@unlink( $to ); // phpcs:ignore
			return false;
		}
		if ( ! @unlink( $from ) ) { // phpcs:ignore
			@unlink( $to ); // phpcs:ignore
			return false;
		}
		return true;
	}

	/** Into private storage. */
	private static function protect( $att ) {
		self::write_status( $att, 'private' ); // hide the record first, whatever happens to the file
		if ( get_post_meta( $att, self::VAULT, true ) ) {
			return true;
		}
		$from = get_attached_file( $att );
		$rel  = 'source/' . bin2hex( random_bytes( 16 ) );
		$dir  = PrivateStorage::dir( $rel );
		if ( '' === $dir || ! $from || ! is_file( $from ) ) {
			return false;
		}
		$name = basename( $from );
		$meta = wp_get_attachment_metadata( $att );
		if ( ! self::move( $from, $dir . '/' . $name ) ) {
			return false;
		}
		@chmod( $dir . '/' . $name, 0600 ); // phpcs:ignore
		// Preview pictures that WordPress made from the first page would disclose the content; they can be regenerated.
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
			wp_delete_file( dirname( $from ) . '/' . basename( $size['file'] ) );
		}
		delete_post_meta( $att, '_wp_attachment_metadata' );
		update_post_meta( $att, self::VAULT, wp_slash( $rel . '/' . $name ) );
		update_post_meta( $att, '_wp_attached_file', wp_slash( 'tdpub-vault/' . $name ) );
		return true;
	}

	/** Into uploads, for a published document. */
	private static function release( $att ) {
		if ( ! get_post_meta( $att, self::VAULT, true ) ) {
			self::write_status( $att, 'inherit' );
			return true;
		}
		$from = get_attached_file( $att );
		$u    = wp_upload_dir( null, false );
		$sub  = Media::DIR . '/' . bin2hex( random_bytes( 16 ) );
		$dir  = $u['basedir'] . '/' . $sub;
		if ( ! $from || ! is_file( $from ) || ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		Media::guard( $dir );
		$name = basename( $from );
		if ( ! self::move( $from, $dir . '/' . $name ) ) {
			return false;
		}
		@chmod( $dir . '/' . $name, 0644 ); // phpcs:ignore
		@rmdir( dirname( $from ) ); // phpcs:ignore
		delete_post_meta( $att, self::VAULT );
		update_post_meta( $att, '_wp_attached_file', wp_slash( $sub . '/' . $name ) );
		self::write_status( $att, 'inherit' );
		return true;
	}

	private static function write_status( $att, $status ) {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_status' => $status ), array( 'ID' => $att ) );
		clean_post_cache( $att );
	}

	/** WordPress only deletes files below uploads, so a private file is removed here. */
	public static function delete_vaulted( $att ) {
		if ( get_post_meta( $att, self::VAULT, true ) ) {
			$file = get_attached_file( $att );
			if ( $file && is_file( $file ) ) {
				wp_delete_file( $file );
				@rmdir( dirname( $file ) ); // phpcs:ignore
			}
		}
	}

	/* ---------- files received before this rule existed ---------- */
	/**
	 * Apply the rule to everything the plugin put into its upload folders earlier. Safe to repeat.
	 * @return array{sources:int,images:int,failed:int}
	 */
	public static function secure_existing() {
		global $wpdb;
		$c    = array( 'sources' => 0, 'images' => 0, 'failed' => 0 );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_mime_type, p.post_parent FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id=p.ID WHERE p.post_type='attachment' AND m.meta_key='_wp_attached_file' AND m.meta_value LIKE %s", $wpdb->esc_like( Media::DIR . '/' ) . '%' ) );
		foreach ( $rows as $row ) {
			if ( '' !== Source::kind_from_mime( $row->post_mime_type ) ) {
				update_post_meta( $row->ID, self::SOURCE, 1 );
				++$c['sources'];
				if ( ! self::sync_source( (int) $row->ID ) ) {
					++$c['failed'];
				}
			} elseif ( 0 === strpos( $row->post_mime_type, 'image/' ) ) {
				update_post_meta( $row->ID, self::IMAGE, 1 );
				++$c['images'];
				self::write_status( $row->ID, $row->post_parent && self::is_public( get_post( $row->post_parent ) ) ? 'inherit' : 'private' );
			}
		}
		if ( ! $c['failed'] ) {
			update_option( self::DONE, 1, false );
		}
		if ( $rows ) {
			Audit::log( 'sources_secured', 0, $c, 'done' );
		}
		return $c;
	}
}
