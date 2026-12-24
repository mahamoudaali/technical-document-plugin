<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * RC1 -> RC2 data migrations. Principles: additive and resumable. Every step copies, VERIFIES (sha-256), and only then
 * removes the source, so an interrupted run leaves a consistent state and the next run simply continues.
 * Nothing here deletes documents, versions, attachments' database rows, tables or settings.
 */
final class Migrator {
	const STATE = 'tdpub_migration';

	private static function old_dir() {
		$u = wp_upload_dir( null, false );
		return $u['basedir'] . '/tdpub-private';
	}

	public static function state() {
		$s = get_option( self::STATE );
		return is_array( $s ) ? $s : array( 'private_files' => 'pending' );
	}

	private static function set( array $patch ) {
		update_option( self::STATE, array_merge( self::state(), $patch ), false );
	}

	/** Cheap check used by System Health and the upgrade hook. */
	public static function needs_private_migration() {
		$old = self::old_dir();
		return is_dir( $old ) && ( self::state()['private_files'] ?? '' ) !== 'done_empty' && self::has_data( $old );
	}

	private static function has_data( $dir ) {
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( ! in_array( $f, array( '.', '..', '.htaccess', 'index.php', 'web.config' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function move_file( $from, $to ) {
		if ( file_exists( $to ) && hash_file( 'sha256', $to ) === hash_file( 'sha256', $from ) ) {
			return @unlink( $from ); // phpcs:ignore
		}
		wp_mkdir_p( dirname( $to ) );
		if ( ! @copy( $from, $to ) ) { // phpcs:ignore
			return false;
		}
		@chmod( $to, 0600 ); // phpcs:ignore
		if ( hash_file( 'sha256', $to ) !== hash_file( 'sha256', $from ) ) {
			@unlink( $to ); // phpcs:ignore
			return false;
		}
		return @unlink( $from ); // phpcs:ignore
	}

	private static function move_tree( $from, $to, array &$c ) {
		foreach ( (array) scandir( $from ) as $f ) {
			if ( '.' === $f || '..' === $f || in_array( $f, array( '.htaccess', 'index.php', 'web.config' ), true ) && $from === self::old_dir() ) {
				continue;
			}
			$a = $from . '/' . $f;
			$b = $to . '/' . $f;
			if ( is_link( $a ) ) {
				@unlink( $a ); // phpcs:ignore
				continue;
			}
			if ( is_dir( $a ) ) {
				self::move_tree( $a, $b, $c );
				@rmdir( $a ); // phpcs:ignore
			} elseif ( self::move_file( $a, $b ) ) {
				++$c['moved'];
			} else {
				++$c['failed'];
			}
		}
	}

	/**
	 * Move RC1 private files (uploads/tdpub-private) to the RC2 private location.
	 * @return array{status:string,moved:int,failed:int,detail:string}
	 */
	public static function migrate_private_files() {
		$old = self::old_dir();
		$c   = array( 'status' => 'done', 'moved' => 0, 'failed' => 0, 'detail' => '' );
		if ( ! is_dir( $old ) ) {
			self::set( array( 'private_files' => 'done_empty' ) );
			$c['detail'] = 'nothing to migrate';
			return $c;
		}
		$st = PrivateStorage::status();
		if ( ! $st['ok'] ) {
			$c['status'] = 'blocked';
			$c['detail'] = $st['reason'];
			self::set( array( 'private_files' => 'blocked', 'private_detail' => $st['reason'] ) );
			return $c;
		}
		if ( realpath( $st['path'] ) === realpath( $old ) ) {
			$c['detail'] = 'RC2 storage is the RC1 folder (probe-verified); files stay in place';
			self::set( array( 'private_files' => 'done_inplace' ) );
			return $c;
		}
		self::set( array( 'private_files' => 'running', 'started' => time() ) );
		self::move_tree( $old, $st['path'], $c );
		if ( 0 === $c['failed'] && ! self::has_data( $old ) ) {
			foreach ( array( '.htaccess', 'index.php', 'web.config' ) as $g ) {
				@unlink( $old . '/' . $g ); // phpcs:ignore
			}
			@rmdir( $old ); // phpcs:ignore
			$c['detail'] = 'migrated; RC1 folder removed';
			self::set( array( 'private_files' => 'done', 'moved' => $c['moved'], 'finished' => time() ) );
		} else {
			$c['status'] = 'partial';
			$c['detail'] = $c['failed'] . ' file(s) could not be moved; run again after fixing permissions. The RC1 folder is kept.';
			self::set( array( 'private_files' => 'partial', 'moved' => $c['moved'], 'failed' => $c['failed'] ) );
		}
		Audit::log( 'private_files_migrated', 0, $c, 'done' );
		return $c;
	}

	/**
	 * Relocate attachments of UNPUBLISHED documents from guessable /uploads/Y/m/ paths to unguessable folders
	 * (RC1 stored them in the ordinary dated folders). Images extracted by the plugin are always moved; source PDFs
	 * only with $include_pdfs, because a PDF picked from the Media Library may be used elsewhere on the site.
	 * @return array rows of what was (or would be) moved
	 */
	public static function relocate_media( $dry_run = true, $include_pdfs = false ) {
		$u     = wp_upload_dir( null, false );
		$cpt   = Settings::cpt();
		$out   = array();
		$posts = get_posts( array( 'post_type' => $cpt, 'post_status' => array( 'draft', 'pending', 'future', 'private' ), 'numberposts' => -1, 'meta_key' => '_tdpub_lifecycle', 'suppress_filters' => true ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $posts as $p ) {
			$ids = array();
			if ( preg_match_all( '/wp-image-(\d+)/', $p->post_content, $m ) ) {
				$ids = array_map( 'intval', $m[1] );
			}
			if ( $include_pdfs && (int) get_post_meta( $p->ID, '_tdpub_pdf_id', true ) ) {
				$ids[] = (int) get_post_meta( $p->ID, '_tdpub_pdf_id', true );
			}
			$content = $p->post_content;
			foreach ( array_unique( $ids ) as $aid ) {
				$file = get_attached_file( $aid );
				// A file in private storage must never be "relocated" into uploads.
				if ( get_post_meta( $aid, SourceVault::VAULT, true ) || ! $file || ! is_file( $file ) || false !== strpos( $file, '/' . Media::DIR . '/' ) ) {
					continue;
				}
				$meta   = wp_get_attachment_metadata( $aid );
				$olddir = dirname( $file );
				$token  = bin2hex( random_bytes( 16 ) );
				$newdir = $u['basedir'] . '/' . Media::DIR . '/' . $token;
				$names  = array( basename( $file ) );
				if ( ! empty( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $sz ) {
						$names[] = $sz['file'];
					}
				}
				if ( ! empty( $meta['original_image'] ) ) {
					$names[] = $meta['original_image'];
				}
				$row = array( 'attachment' => $aid, 'post' => $p->ID, 'from' => str_replace( $u['basedir'], '', $olddir ), 'to' => '/' . Media::DIR . '/' . $token, 'files' => count( array_unique( $names ) ), 'done' => false );
				if ( ! $dry_run ) {
					wp_mkdir_p( $newdir );
					@file_put_contents( $newdir . '/index.html', '' ); // phpcs:ignore
					$ok = true;
					foreach ( array_unique( $names ) as $n ) {
						if ( is_file( $olddir . '/' . $n ) && ! self::move_file_public( $olddir . '/' . $n, $newdir . '/' . $n ) ) {
							$ok = false;
						}
					}
					if ( $ok ) {
						$rel = ltrim( $row['to'], '/' ) . '/' . basename( $file );
						update_post_meta( $aid, '_wp_attached_file', $rel );
						if ( is_array( $meta ) ) {
							$meta['file'] = $rel;
							wp_update_attachment_metadata( $aid, $meta );
						}
						$oldurl  = trailingslashit( $u['baseurl'] ) . ltrim( $row['from'], '/' ) . '/';
						$newurl  = trailingslashit( $u['baseurl'] ) . ltrim( $row['to'], '/' ) . '/';
						$content = str_replace( $oldurl, $newurl, $content );
						$row['done'] = true;
						Audit::log( 'media_relocated', $p->ID, array( 'attachment' => $aid, 'to' => $row['to'] ), 'done' );
					}
				}
				$out[] = $row;
			}
			if ( ! $dry_run && $content !== $p->post_content ) {
				wp_update_post( wp_slash( array( 'ID' => $p->ID, 'post_content' => $content ) ) );
			}
		}
		if ( ! $dry_run && $out ) {
			delete_option( SourceVault::DONE ); // the next administrator, cron or WP-CLI request moves them into private storage
		}
		return $out;
	}

	private static function move_file_public( $from, $to ) {
		if ( ! @copy( $from, $to ) ) { // phpcs:ignore
			return false;
		}
		if ( hash_file( 'sha256', $from ) !== hash_file( 'sha256', $to ) ) {
			@unlink( $to ); // phpcs:ignore
			return false;
		}
		return @unlink( $from ); // phpcs:ignore
	}

	/** Files an RC1 install may still serve from guessable URLs: unpublished documents' extracted images / PDFs. */
	public static function count_exposed_media() {
		$n = 0;
		foreach ( self::relocate_media( true, true ) as $r ) {
			++$n;
		}
		return $n;
	}
}
