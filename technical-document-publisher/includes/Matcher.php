<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the published document that an imported file is a new or older edition of.
 *
 * File names are never used. A match needs the same language and a title that is the same after accents, case and
 * punctuation are ignored, and nothing that contradicts it: another identifier, another authority or unrelated text.
 * Everything less certain stays a separate draft with a note, because joining two documents by mistake would replace
 * a live page, while leaving them apart costs an editor one choice.
 */
final class Matcher {
	const SAME_TEXT = 0.4; // share of the longer words; different documents of one authority measured 0.31 to 0.36, editions 0.98 and more
	const MIN_WORDS = 40;

	/** Title or identifier reduced to what identifies it. */
	public static function key( $s ) {
		$s = mb_strtolower( (string) $s, 'UTF-8' );
		$s = strtr( $s, array( 'ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω', 'ς' => 'σ' ) );
		if ( class_exists( '\Normalizer' ) ) {
			$s = preg_replace( '/\p{Mn}+/u', '', (string) \Normalizer::normalize( $s, \Normalizer::FORM_D ) );
			$s = str_replace( 'ς', 'σ', $s );
		}
		return trim( preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s ) );
	}

	private static function words( $text ) {
		preg_match_all( '/\p{L}{5,}/u', self::key( html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), $m );
		return array_fill_keys( $m[0], true );
	}

	/** Share of words in common, or null when a text is too short to tell. */
	public static function overlap( $a, $b ) {
		$a = self::words( $a );
		$b = self::words( $b );
		$n = min( count( $a ), count( $b ) );
		return $n < self::MIN_WORDS ? null : count( array_intersect_key( $a, $b ) ) / $n;
	}

	private static function find( array $where, $user_id, array $meta = array() ) {
		$mq   = array( array( 'key' => Lifecycle::M . 'lifecycle', 'value' => 'current' ) );
		$mq   = array_merge( $mq, $meta );
		$list = get_posts( $where + array( 'post_type' => Settings::cpt(), 'post_status' => 'publish', 'numberposts' => 20, 'suppress_filters' => true, 'meta_query' => $mq ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$out  = array();
		foreach ( $list as $p ) {
			if ( Lifecycle::is_managed( $p->ID ) && user_can( $user_id, 'edit_post', $p->ID ) ) {
				$out[ $p->ID ] = $p;
			}
		}
		return $out;
	}

	/**
	 * @param array $doc title, identifier, authority, content, lang
	 * @return array{post:?\WP_Post, candidates:int[], reason:string} reason is empty for a certain match and for "nothing found"
	 */
	public static function match( array $doc, $user_id ) {
		$none = array( 'post' => null, 'candidates' => array(), 'reason' => '' );
		$key  = self::key( $doc['title'] ?? '' );
		$code = self::key( $doc['identifier'] ?? '' );
		if ( ! $user_id || ! $doc['lang'] || ( '' === $key && '' === $code ) ) {
			return $none;
		}
		$lang  = array( 'key' => Lifecycle::M . 'lang', 'value' => $doc['lang'] );
		$same  = '' === $key ? array() : self::find( array(), $user_id, array( $lang, array( 'key' => Lifecycle::M . 'title_key', 'value' => $key ) ) ) + self::find( array( 'title' => $doc['title'] ), $user_id, array( $lang ) );
		$same  = array_filter( $same, static function ( $p ) use ( $key ) {
			return Matcher::key( $p->post_title ) === $key; // the title may have been edited since the key was stored
		} );
		$coded = '' === $code ? array() : self::find( array(), $user_id, array( array( 'key' => Lifecycle::M . 'identifier_key', 'value' => $code ) ) );

		if ( count( $same ) > 1 && $code ) { // several documents share the title: the identifier may single one out
			$both = array_intersect_key( $same, $coded );
			$same = 1 === count( $both ) ? $both : $same;
		}
		if ( count( $same ) > 1 ) {
			return array( 'post' => null, 'candidates' => array_keys( $same ), 'reason' => 'several' );
		}
		if ( $same ) {
			$p     = reset( $same );
			$other = (string) Lifecycle::meta( $p->ID, 'identifier_key' );
			if ( '' !== $code && '' !== $other && $code !== $other ) {
				return array( 'post' => null, 'candidates' => array( $p->ID ), 'reason' => 'identifier' );
			}
			$a = self::key( $doc['authority'] ?? '' );
			$b = self::key( Lifecycle::meta( $p->ID, 'authority' ) );
			if ( '' !== $a && '' !== $b && $a !== $b ) {
				return array( 'post' => null, 'candidates' => array( $p->ID ), 'reason' => 'authority' );
			}
			$share = self::overlap( $doc['content'] ?? '', $p->post_content );
			if ( null !== $share && $share < self::SAME_TEXT ) {
				return array( 'post' => null, 'candidates' => array( $p->ID ), 'reason' => 'content' );
			}
			return array( 'post' => $p, 'candidates' => array( $p->ID ), 'reason' => '' );
		}
		$renamed = array_filter( $coded, static function ( $p ) use ( $doc ) {
			return Lifecycle::meta( $p->ID, 'lang' ) === $doc['lang'];
		} );
		if ( $renamed ) {
			return array( 'post' => null, 'candidates' => array_keys( $renamed ), 'reason' => 'renamed' );
		}
		return $coded ? array( 'post' => null, 'candidates' => array_keys( $coded ), 'reason' => 'language' ) : $none;
	}

	public static function explain( $reason ) {
		$t = array(
			'several'    => __( 'More than one published document has this title. Choose the right one in the document details, or leave this as a separate document.', 'technical-document-publisher' ),
			'identifier' => __( 'A published document has the same title but another identifier. Choose it in the document details if this is an edition of it.', 'technical-document-publisher' ),
			'authority'  => __( 'A published document has the same title but another issuing authority. Choose it in the document details if this is an edition of it.', 'technical-document-publisher' ),
			'content'    => __( 'A published document has the same title but very different text. Choose it in the document details if this is an edition of it.', 'technical-document-publisher' ),
			'renamed'    => __( 'A published document has the same identifier but another title. Choose it in the document details if this document was renamed.', 'technical-document-publisher' ),
			'language'   => __( 'This looks like another language edition of a published document. It stays a separate page.', 'technical-document-publisher' ),
		);
		return $t[ $reason ] ?? '';
	}

	/** Store what later imports are compared with. */
	public static function remember( $post_id, array $md ) {
		$M = Lifecycle::M;
		update_post_meta( $post_id, $M . 'title_key', self::key( get_post( $post_id )->post_title ) );
		update_post_meta( $post_id, $M . 'identifier', wp_slash( $md['identifier']['text'] ?? '' ) );
		update_post_meta( $post_id, $M . 'identifier_key', self::key( $md['identifier']['text'] ?? '' ) );
		update_post_meta( $post_id, $M . 'authority', wp_slash( $md['authority']['text'] ?? '' ) );
	}

	/** An editor decides that a separate draft belongs to a published document. @return true|\WP_Error */
	public static function attach( $draft_id, $current_id ) {
		$M = Lifecycle::M;
		if ( 'draft' !== Lifecycle::meta( $draft_id, 'lifecycle' ) || Lifecycle::meta( $draft_id, 'base_id' ) || 'current' !== Lifecycle::meta( $current_id, 'lifecycle' ) || ! Lifecycle::is_managed( $current_id ) || ! current_user_can( 'edit_post', $current_id ) || ! current_user_can( 'edit_post', $draft_id ) || Lifecycle::meta( $draft_id, 'lang' ) !== Lifecycle::meta( $current_id, 'lang' ) ) {
			return new \WP_Error( 'tdpub_family', __( 'This draft cannot be joined to that document.', 'technical-document-publisher' ) );
		}
		foreach ( array( 'family_id', 'family_slug' ) as $k ) {
			update_post_meta( $draft_id, $M . $k, Lifecycle::meta( $current_id, $k ) );
		}
		update_post_meta( $draft_id, $M . 'base_id', (int) $current_id );
		Audit::log( 'version_attached', $draft_id, array( 'to' => (int) $current_id ), 'done', Lifecycle::meta( $current_id, 'family_id' ), Lifecycle::meta( $current_id, 'lang' ) );
		return true;
	}
}
