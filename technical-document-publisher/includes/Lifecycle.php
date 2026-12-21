<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Document lifecycle. A "family" (permanent UUID) groups all versions of one document; within a family, each language
 * has at most one `current` version. States (post meta _tdpub_lifecycle): draft | current | superseded.
 * Superseded versions stay post_status=publish so their permanent URLs and PDFs remain reachable.
 */
final class Lifecycle {
	const M = '_tdpub_';
	private static $busy = false;

	public static function init() {
		add_action( 'init', static function () {
			if ( Settings::cpt() ) {
				add_filter( 'rest_pre_insert_' . Settings::cpt(), array( __CLASS__, 'rest_guard' ), 10, 2 );
			}
		}, 100 );
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'gate_publish' ), 10, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
	}

	/* ---------- helpers ---------- */
	public static function uuid() {
		$d    = random_bytes( 16 );
		$d[6] = chr( ( ord( $d[6] ) & 0x0f ) | 0x40 );
		$d[8] = chr( ( ord( $d[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $d ), 4 ) );
	}

	public static function is_managed( $post_id ) {
		return (bool) get_post_meta( $post_id, self::M . 'managed', true );
	}

	public static function meta( $post_id, $k ) {
		return get_post_meta( $post_id, self::M . $k, true );
	}

	public static function language_of( $post_id ) {
		$l = apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $post_id, 'element_type' => 'post_' . get_post_type( $post_id ) ) );
		return $l ? sanitize_key( $l ) : ( self::meta( $post_id, 'lang' ) ?: 'en' );
	}

	public static function unique_slug( $title, $lang ) {
		global $wpdb;
		$base = sanitize_title( $title ) ?: 'document';
		$slug = $base;
		$n    = 1;
		while ( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value=%s", self::M . 'family_slug', $slug ) ) ) {
			$slug = $base . '-' . ( ++$n );
		}
		return $slug;
	}

	/** Retain the original public method for existing integrations. */
	public static function family_url( $post_id ) {
		return self::canonical_url( $post_id );
	}

	public static function canonical_url( $post_id ) {
		$slug = self::meta( $post_id, 'family_slug' );
		$url = $slug ? home_url( '/' . Settings::get( 'family_base' ) . '/' . $slug . '/' ) : get_permalink( $post_id );
		return apply_filters( 'wpml_permalink', $url, self::meta( $post_id, 'lang' ) );
	}

	/* ---------- queries ---------- */
	public static function versions( $family, $lang, $lifecycle = null, $args = array() ) {
		$mq = array(
			'relation' => 'AND',
			array( 'key' => self::M . 'family_id', 'value' => $family ),
			array( 'key' => self::M . 'lang', 'value' => $lang ),
		);
		if ( $lifecycle ) {
			$mq[] = array( 'key' => self::M . 'lifecycle', 'value' => $lifecycle );
		}
		$any = isset( $args['post_status'] ) && 'publish' !== $args['post_status'];
		$q = new \WP_Query( array_merge( array(
			'post_type'      => Settings::cpt() ?: 'post',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'no_found_rows'  => true,
			'meta_query'     => $mq, // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_key'       => self::M . 'published_gmt', // phpcs:ignore WordPress.DB.SlowDBQuery
			'orderby'        => 'meta_value_num',
			'order'          => 'DESC',
			'suppress_filters' => true,
		), $args, $any ? array( 'meta_key' => '', 'orderby' => 'ID' ) : array() ) ); // drafts carry no published stamp
		return $q->posts;
	}

	public static function current_for( $family, $lang ) {
		$p = self::versions( $family, $lang, 'current', array( 'posts_per_page' => 1 ) );
		return $p ? $p[0] : null;
	}

	/** A title is only a hint. Never guess between documents or across languages. */
	public static function match_title( $title, $lang, $user_id ) {
		if ( ! trim( $title ) || ! $lang || ! $user_id ) {
			return null;
		}
		$matches = get_posts( array(
			'post_type' => Settings::cpt(), 'post_status' => 'publish',
			'title' => $title, 'numberposts' => 2, 'suppress_filters' => true,
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery
				array( 'key' => self::M . 'lang', 'value' => $lang ),
				array( 'key' => self::M . 'lifecycle', 'value' => 'current' ),
			),
		) );
		if ( 1 !== count( $matches ) || $matches[0]->post_title !== $title || ! self::is_managed( $matches[0]->ID ) || ! user_can( $user_id, 'edit_post', $matches[0]->ID ) ) {
			return null;
		}
		return $matches[0];
	}

	public static function is_older( $id, $current_id ) {
		$a = self::meta( $id, 'version' );
		$b = self::meta( $current_id, 'version' );
		$number = '/^v?[0-9]+(?:\.[0-9]+)*$/i';
		return preg_match( $number, $a ) && preg_match( $number, $b ) && version_compare( ltrim( $a, 'vV' ), ltrim( $b, 'vV' ), '<' );
	}

	/** Published historical revisions. The template excludes the revision currently being viewed. */
	public static function history( $post_id ) {
		$fam  = self::meta( $post_id, 'family_id' );
		$lang = self::meta( $post_id, 'lang' );
		if ( ! $fam ) {
			return array();
		}
		return self::versions( $fam, $lang, 'superseded', array( 'posts_per_page' => -1 ) );
	}

	/* ---------- publish / supersede ---------- */
	public static function gate_publish( $data, $postarr ) {
		$id = (int) ( $postarr['ID'] ?? 0 );
		if ( ! $id || self::$busy === $id || ! self::is_managed( $id ) ) {
			return $data;
		}
		if ( 'publish' === get_post_status( $id ) ) {
			if ( 'publish' === $data['post_status'] || ( ! Caps::can_publish( $id ) && ! current_user_can( Caps::APPROVE ) ) ) {
				// Published editions are immutable. Changes belong to a new draft.
				$old = get_post( $id, ARRAY_A, 'raw' );
				return array_replace( $data, wp_slash( array_intersect_key( $old, $data ) ) );
			}
		} elseif ( in_array( $data['post_status'], array( 'publish', 'future', 'private' ), true ) ) {
			$data['post_status'] = 'pending';
		}
		return $data;
	}

	public static function rest_guard( $prepared, $request ) {
		$id = (int) $request['id'];
		if ( $id && self::is_managed( $id ) && ( 'publish' === get_post_status( $id ) || in_array( $prepared->post_status ?? '', array( 'publish', 'future', 'private' ), true ) ) ) {
			return Review::error( 'Use Document details to approve and publish. To change a live page, upload a new version.' );
		}
		return $prepared;
	}

	public static function on_transition( $new, $old, $post ) {
		if ( self::$busy === (int) $post->ID || ! self::is_managed( $post->ID ) ) {
			return;
		}
		// The CURRENT version leaves 'publish' (unpublished, trashed, scheduled back): it can no longer be current. Record it, so the
		// family has no live current version instead of a stale flag pointing at a hidden post. Rolling back = publish a superseded version again.
		if ( 'publish' === $old && 'publish' !== $new ) {
			update_post_meta( $post->ID, self::M . 'lifecycle', 'unpublished' );
			Audit::log( 'version_withdrawn', $post->ID, array( 'status' => $new ), 'done', self::meta( $post->ID, 'family_id' ), self::meta( $post->ID, 'lang' ) );
			return;
		}
		if ( 'publish' !== $new || 'publish' === $old ) {
			return;
		}
		// wp_publish_post (including legacy scheduled jobs) skips wp_insert_post_data.
		wp_update_post( array( 'ID' => $post->ID, 'post_status' => 'pending' ) );
	}

	/**
	 * Make $post_id the current version of its family+language and supersede the previous current one(s).
	 * Idempotent; serialised per family+language; crash-recoverable via the audit journal + reconcile().
	 * @return array|\WP_Error
	 */
	public static function publish_version( $post_id, $force_status = true ) {
		$gate = Health::gate( array( 'db_tables', 'db_lock', 'cpt' ) ); // publication does not use private storage
		if ( $gate ) {
			return $gate;
		}
		$post = get_post( $post_id );
		if ( ! $post || ! self::is_managed( $post_id ) ) {
			return new \WP_Error( 'tdpub_not_managed', __( 'This post is not a managed technical document.', 'technical-document-publisher' ), array( 'status' => 400 ) );
		}
		$fam  = self::meta( $post_id, 'family_id' );
		$lang = self::meta( $post_id, 'lang' );
		$key  = 'fam:' . $fam . ':' . $lang;
		$tok  = false;
		for ( $i = 0; $i < 20 && ! $tok; $i++ ) {
			$tok = Lock::acquire( $key, 60 );
			if ( ! $tok ) {
				usleep( 150000 );
			}
		}
		if ( ! $tok ) {
			return new \WP_Error( 'tdpub_busy', __( 'Another publication for this document is in progress. Try again shortly.', 'technical-document-publisher' ), array( 'status' => 409 ) );
		}
		self::$busy = (int) $post_id;
		try {
			if ( ! Caps::can_publish( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
				return Review::error( 'Publication requires a publisher.' );
			}
			if ( 'approved' !== self::meta( $post_id, 'lifecycle' ) || ! in_array( get_post_status( $post_id ), array( 'draft', 'pending' ), true ) || ! Review::approved( $post_id ) ) {
				return Review::error( 'Save the draft and obtain approval for this exact edition first.' );
			}
			$valid = Review::check( $post_id );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			self::reconcile( $fam, $lang );
			$cur = self::current_for( $fam, $lang );
			if ( $cur && (int) $cur->ID === (int) $post_id && 'publish' === get_post_status( $post_id ) ) {
				return array( 'post_id' => $post_id, 'superseded' => array(), 'idempotent' => true );
			}
			$base = (int) self::meta( $post_id, 'base_id' );
			if ( ! $base && $cur ) {
				return Review::error( 'A current edition already exists. Import against the latest edition.' );
			}
			if ( $base ) {
				$conflict = ! $cur || $base !== (int) $cur->ID;
				foreach ( self::versions( $fam, $lang, null, array( 'posts_per_page' => -1 ) ) as $other ) {
					if ( (int) $other->ID !== (int) $post_id && self::meta( $other->ID, 'version' ) === self::meta( $post_id, 'version' ) ) {
						$conflict = true;
						break;
					}
				}
				if ( $conflict ) {
					if ( 'publish' === get_post_status( $post_id ) ) {
						wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
					}
					return new \WP_Error( 'tdpub_conflict', __( 'Check the version number and the current document. This number is already in use or the page has changed since import.', 'technical-document-publisher' ), array( 'status' => 409 ) );
				}
				if ( self::is_older( $post_id, $base ) ) {
					if ( 'publish' !== get_post_status( $post_id ) ) {
						$result = wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ), true );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
					update_post_meta( $post_id, self::M . 'published_gmt', strtotime( self::meta( $post_id, 'pub_date' ) . ' UTC' ) ?: time() );
					update_post_meta( $post_id, self::M . 'superseded_by', $base );
					update_post_meta( $post_id, self::M . 'lifecycle', 'superseded' );
					Audit::log( 'version_archived', $post_id, array( 'current' => $base ), 'done', $fam, $lang );
					return array( 'post_id' => $post_id, 'superseded' => array(), 'archived' => true );
				}
			}
			$olds = array();
			foreach ( self::versions( $fam, $lang, 'current' ) as $o ) {
				if ( (int) $o->ID !== (int) $post_id ) {
					$olds[] = (int) $o->ID;
				}
			}
			$journal = Audit::log( 'lifecycle_publish', $post_id, array( 'new' => $post_id, 'supersedes' => $olds, 'version' => self::meta( $post_id, 'version' ) ), 'started', $fam, $lang );
			// Step 1: the new version becomes published + current (olds remain current for a moment; reconcile resolves a crash here).
			if ( 'publish' !== get_post_status( $post_id ) ) {
				$r = wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ), true );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
			}
			update_post_meta( $post_id, self::M . 'published_gmt', self::next_stamp( $fam, $lang ) );
			update_post_meta( $post_id, self::M . 'lifecycle', 'current' );
			delete_post_meta( $post_id, self::M . 'superseded_by' );
			// Step 2: supersede previous.
			foreach ( $olds as $oid ) {
				update_post_meta( $oid, self::M . 'lifecycle', 'superseded' );
				update_post_meta( $oid, self::M . 'superseded_by', $post_id );
				Audit::log( 'version_superseded', $oid, array( 'by' => $post_id ), 'done', $fam, $lang );
			}
			Audit::finish( $journal, array( 'completed' => true ) );
			do_action( 'tdpub_version_published', $post_id, $olds );
			return array( 'post_id' => $post_id, 'superseded' => $olds, 'idempotent' => false );
		} finally {
			self::$busy = false;
			Lock::release( $key, $tok );
		}
	}

	/** Strictly increasing ordering stamp per family+lang so same-second publishes keep a deterministic order. */
	private static function next_stamp( $fam, $lang ) {
		$max = 0;
		foreach ( self::versions( $fam, $lang ) as $p ) {
			$max = max( $max, (int) self::meta( $p->ID, 'published_gmt' ) );
		}
		return max( time(), $max + 1 );
	}

	/** Heal interrupted transitions: exactly one `current` per family+language (the newest), all older ones superseded. */
	public static function reconcile( $fam, $lang ) {
		$cur = self::versions( $fam, $lang, 'current' );
		if ( count( $cur ) > 1 ) {
			$keep = $cur[0]; // newest first
			foreach ( array_slice( $cur, 1 ) as $o ) {
				update_post_meta( $o->ID, self::M . 'lifecycle', 'superseded' );
				update_post_meta( $o->ID, self::M . 'superseded_by', $keep->ID );
				Audit::log( 'version_superseded', $o->ID, array( 'by' => $keep->ID, 'recovered' => true ), 'done', $fam, $lang );
			}
		}
		foreach ( Audit::pending( $fam, $lang ) as $j ) {
			Audit::finish( $j['id'], array( 'recovered' => true ) );
		}
	}

	public static function status_label( $post_id ) {
		$s = self::meta( $post_id, 'lifecycle' );
		if ( 'current' === $s ) {
			return __( 'Current', 'technical-document-publisher' );
		}
		if ( 'superseded' === $s ) {
			return __( 'Superseded', 'technical-document-publisher' );
		}
		if ( 'approved' === $s && ! Review::approved( $post_id ) ) {
			return 'Changed — approval needed';
		}
		return array( 'approved' => 'Approved', 'review' => 'Under review', 'retired' => 'Retired', 'archived' => 'Archived', 'unpublished' => 'Unpublished' )[ $s ] ?? __( 'Draft', 'technical-document-publisher' );
	}
}
