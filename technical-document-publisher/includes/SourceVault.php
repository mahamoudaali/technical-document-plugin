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
 * A picture taken from a document also lives in private storage, for as long as the plugin is active. Its address never
 * changes: home_url( '/?tdpub_picture=<random>' ). Every request is checked, so a visitor gets the picture only while a
 * published document shows it, and withdrawing that document takes effect at once. Deactivating the plugin puts the
 * pictures of published documents back into uploads (see release_pictures), so those pages keep working.
 */
final class SourceVault {
	const SOURCE = '_tdpub_owned_source';
	const IMAGE  = '_tdpub_owned_image';
	const VAULT  = '_tdpub_vault'; // path inside private storage; present only while the file is there
	const TOKEN  = '_tdpub_token'; // the random part of a picture's address
	const QUERY  = 'tdpub_picture';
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
		add_action( 'init', array( __CLASS__, 'serve_picture' ), 99 ); // after post types exist
	}

	/* ---------- receiving ---------- */
	/**
	 * Store an uploaded source file, or a picture taken from it, privately and create its media record. The file passes through WordPress's own
	 * sideload checks and filters (type test, upload scanners), with the destination set to private storage.
	 * @return int|\WP_Error attachment id
	 */
	public static function ingest( array $file, $mime, $kind = self::SOURCE ) {
		$rel = ( self::IMAGE === $kind ? 'picture/' : 'source/' ) . bin2hex( random_bytes( 16 ) );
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
		update_post_meta( $id, $kind, 1 );
		self::record_vault( $id, $rel, $name );
		if ( self::IMAGE === $kind ) {
			self::token( $id );
		}
		return $id;
	}

	private static function record_vault( $id, $rel, $name ) {
		update_post_meta( $id, self::VAULT, wp_slash( $rel . '/' . $name ) );
		update_post_meta( $id, '_wp_attached_file', wp_slash( 'tdpub-vault/' . $name ) );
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
		if ( ! get_post_meta( $id, self::VAULT, true ) ) {
			return $url;
		}
		return get_post_meta( $id, self::IMAGE, true ) ? self::picture_url( $id ) : admin_url( 'admin-post.php?action=tdpub_source&att=' . (int) $id );
	}

	/* ---------- pictures ---------- */
	private static function token( $id ) {
		$t = (string) get_post_meta( $id, self::TOKEN, true );
		if ( '' === $t ) {
			$t = bin2hex( random_bytes( 16 ) );
			update_post_meta( $id, self::TOKEN, $t );
		}
		return $t;
	}

	public static function picture_url( $id ) {
		return home_url( '/?' . self::QUERY . '=' . self::token( $id ) );
	}

	/**
	 * May the person asking see this picture? Yes if they may edit it, or if a post that shows it is one they may read.
	 * Only a managed document, or a post whose author may edit the picture, can show it to others: otherwise anyone who
	 * learned an address could publish it by pasting it into a post of their own.
	 */
	public static function can_view_picture( $att ) {
		global $wpdb;
		if ( current_user_can( 'edit_post', $att ) ) {
			return true;
		}
		$token = (string) get_post_meta( $att, self::TOKEN, true );
		if ( '' === $token ) {
			return false;
		}
		$parent = get_post( wp_get_post_parent_id( $att ) );
		if ( $parent && self::shows( $parent, $att, $token ) ) {
			return true;
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','attachment') AND post_content LIKE %s UNION SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_thumbnail_id' AND meta_value=%d",
			'%' . $wpdb->esc_like( self::QUERY . '=' . $token ) . '%',
			$att
		) );
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post && self::shows( $post, $att, $token ) ) {
				return true;
			}
		}
		return false;
	}

	private static function shows( $post, $att, $token ) {
		if ( false === strpos( $post->post_content, self::QUERY . '=' . $token ) && (int) get_post_thumbnail_id( $post ) !== (int) $att ) {
			return false;
		}
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return true;
		}
		if ( ! Lifecycle::is_managed( $post->ID ) && ! user_can( (int) $post->post_author, 'edit_post', $att ) ) {
			return false;
		}
		if ( 'publish' === $post->post_status ) {
			return is_post_type_viewable( $post->post_type ) && ! post_password_required( $post );
		}
		return 'private' === $post->post_status && current_user_can( 'read_post', $post->ID );
	}

	/** Whether someone who is not signed in may see it. */
	private static function picture_is_public( $att ) {
		$user = get_current_user_id();
		wp_set_current_user( 0 );
		$public = self::can_view_picture( $att );
		wp_set_current_user( $user );
		return $public;
	}

	public static function serve_picture() {
		if ( ! isset( $_GET[ self::QUERY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- read only, access checked.
			return;
		}
		$token = sanitize_key( wp_unslash( $_GET[ self::QUERY ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$ids   = preg_match( '/^[0-9a-f]{32}$/', $token ) ? get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'private' ), 'meta_key' => self::TOKEN, 'meta_value' => $token, 'fields' => 'ids', 'numberposts' => 1, 'suppress_filters' => true ) ) : array(); // phpcs:ignore WordPress.DB.SlowDBQuery
		$att   = $ids ? (int) $ids[0] : 0;
		$file  = $att && self::can_view_picture( $att ) ? get_attached_file( $att ) : '';
		$mime  = $att ? (string) get_post_mime_type( $att ) : '';
		if ( ! $file || 0 !== strpos( $mime, 'image/' ) || ! is_readable( $file ) ) {
			status_header( 404 ); // the same answer for "no such picture" and "not for you"
			nocache_headers();
			exit;
		}
		if ( self::picture_is_public( $att ) ) {
			header( 'Cache-Control: public, max-age=300' );
		} else {
			nocache_headers();
		}
		status_header( 200 );
		header( 'Content-Type: ' . $mime );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'" );
		header( 'Content-Length: ' . filesize( $file ) );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** Move a picture that an earlier version left in uploads, and point every post at its new address. */
	private static function vault_picture( $att ) {
		if ( get_post_meta( $att, self::VAULT, true ) ) {
			return true;
		}
		$from = get_attached_file( $att );
		$rel  = 'picture/' . bin2hex( random_bytes( 16 ) );
		$dir  = PrivateStorage::dir( $rel );
		if ( '' === $dir || ! $from || ! is_file( $from ) ) {
			return false;
		}
		$old  = (string) get_post_meta( $att, '_wp_attached_file', true );
		$name = basename( $from );
		$meta = wp_get_attachment_metadata( $att );
		if ( ! self::move( $from, $dir . '/' . $name ) ) {
			return false;
		}
		@chmod( $dir . '/' . $name, 0600 ); // phpcs:ignore
		self::delete_copies( $from, $meta );
		delete_post_meta( $att, '_wp_attachment_metadata' );
		self::record_vault( $att, $rel, $name );
		// The folder holds this picture only, so any address inside it (whatever size) means this picture.
		if ( preg_match( '#^' . preg_quote( Media::DIR, '#' ) . '/[0-9a-f]{32}/#', $old, $m ) ) {
			self::rewrite( $m[0], '#[^"\'\s<>()]*/' . preg_quote( $m[0], '#' ) . '[^"\'\s<>()?\#,]+#', self::picture_url( $att ) );
		}
		return true;
	}

	/** Resized copies that WordPress made beside a file. */
	private static function delete_copies( $from, $meta ) {
		$names = array_column( (array) ( $meta['sizes'] ?? array() ), 'file' );
		if ( ! empty( $meta['original_image'] ) ) {
			$names[] = $meta['original_image'];
		}
		foreach ( $names as $n ) {
			wp_delete_file( dirname( $from ) . '/' . basename( $n ) );
		}
	}

	/**
	 * Change a picture's address in every post and revision. Only the address changes, so a heading confirmation or a
	 * schedule approval that held before still holds.
	 */
	private static function rewrite( $needle, $pattern, $url ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE post_content LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' ) );
		foreach ( $rows as $row ) {
			$new = preg_replace_callback( $pattern, static function () use ( $url ) {
				return $url;
			}, $row->post_content );
			if ( null === $new || $new === $row->post_content ) {
				continue;
			}
			$before = Lifecycle::content_signature( $row->ID, null, $row->post_content );
			$after  = Lifecycle::content_signature( $row->ID, null, $new );
			$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => $row->ID ) );
			clean_post_cache( (int) $row->ID );
			foreach ( array( 'headings_reviewed', 'approval' ) as $key ) {
				$record = Lifecycle::meta( $row->ID, $key );
				if ( is_array( $record ) && ( $record['sig'] ?? '' ) === $before ) {
					$record['sig'] = $after;
					update_post_meta( $row->ID, Lifecycle::M . $key, $record );
				}
			}
		}
	}

	/**
	 * Before the plugin is switched off: put pictures that anonymous visitors may see back into uploads, so published
	 * pages keep them. Pictures of unpublished documents stay private. Activation moves them back (secure_existing).
	 * @return array{released:int,failed:int}
	 */
	public static function release_pictures() {
		$c   = array( 'released' => 0, 'failed' => 0 );
		$ids = get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'private' ), 'meta_key' => self::IMAGE, 'fields' => 'ids', 'numberposts' => -1, 'suppress_filters' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $ids as $att ) {
			if ( ! get_post_meta( $att, self::VAULT, true ) || ! self::picture_is_public( $att ) ) {
				continue;
			}
			$token = self::token( $att );
			$from  = get_attached_file( $att );
			if ( ! self::release( $att ) ) {
				++$c['failed'];
				continue;
			}
			$url = wp_get_attachment_url( $att );
			self::rewrite( self::QUERY . '=' . $token, '#[^"\'\s<>()]*\?' . self::QUERY . '=' . $token . '#', $url );
			++$c['released'];
		}
		if ( $c['released'] || $c['failed'] ) {
			Audit::log( 'pictures_released', 0, $c, 'done' );
		}
		delete_option( self::DONE );
		return $c;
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
				if ( ! self::vault_picture( (int) $row->ID ) ) {
					++$c['failed'];
				}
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
