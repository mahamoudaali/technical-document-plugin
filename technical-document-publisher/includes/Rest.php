<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * REST API (tdpub/v1). Cookie auth + X-WP-Nonce enforced by core; every route also checks a capability.
 *
 * A capability answers "may this KIND of user do this KIND of thing"; it does not answer "may this user touch THIS
 * record". Import jobs carry the uploader's file, so the job routes also check ownership: holding tdpub_import lets
 * you import, not read or interfere with somebody else's import. Users who may edit other people's content
 * (edit_others_posts — editors and administrators) keep the full view they need for support.
 */
final class Rest {
	const NS = 'tdpub/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function can_import() {
		return Caps::can_import();
	}

	/** True when the caller may act on this job row: they queued it, or they may edit other people's content. */
	private static function owns( $job ) {
		if ( ! $job ) {
			return false;
		}
		$owner = (int) ( $job['user_id'] ?? 0 );
		return current_user_can( 'edit_others_posts' ) || ( $owner > 0 && get_current_user_id() === $owner );
	}

	/** 0 = every job (supervisory roles); otherwise restrict listings to the caller's own jobs. */
	private static function list_scope() {
		return current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id();
	}

	/** Not-found, not forbidden: a job the caller does not own must not be distinguishable from one that never existed. */
	private static function no_job() {
		return new \WP_Error( 'tdpub_nojob', 'Not found', array( 'status' => 404 ) );
	}

	public static function routes() {
		register_rest_route( self::NS, '/imports', array(
			array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'create' ), 'permission_callback' => array( __CLASS__, 'can_import' ) ),
			array( 'methods' => 'GET', 'callback' => function () { return Jobs::recent( 30, self::list_scope() ); }, 'permission_callback' => array( __CLASS__, 'can_import' ) ),
		) );
		register_rest_route( self::NS, '/imports/(?P<id>\d+)', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'job' ), 'permission_callback' => array( __CLASS__, 'can_import' ), 'args' => array( 'id' => array( 'validate_callback' => static function ( $value ) { return is_numeric( $value ); } ) ) ) );
		register_rest_route( self::NS, '/imports/(?P<id>\d+)/(?P<op>run|retry|cancel)', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'job_op' ), 'permission_callback' => array( __CLASS__, 'can_import' ) ) );
		register_rest_route( self::NS, '/documents/(?P<id>\d+)/publish', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'publish' ), 'permission_callback' => function ( $r ) {
			return Caps::can_publish( (int) $r['id'] );
		} ) );
		register_rest_route( self::NS, '/documents/(?P<id>\d+)/versions', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'versions' ), 'permission_callback' => function ( $r ) {
			return current_user_can( 'edit_post', (int) $r['id'] );
		} ) );
	}

	private static function shape( $j ) {
		if ( ! $j ) {
			return $j;
		}
		unset( $j['options'] );
		$j['edit_url'] = ! empty( $j['post_id'] ) ? get_edit_post_link( (int) $j['post_id'], 'raw' ) : '';
		if ( $j['edit_url'] && current_user_can( 'edit_post', (int) $j['post_id'] ) ) {
			$j['preview_url'] = get_preview_post_link( (int) $j['post_id'] );
		}
		return $j;
	}

	public static function create( \WP_REST_Request $r ) {
		$args = array(
			'lang' => sanitize_key( $r->get_param( 'lang' ) ), 'family_id' => sanitize_text_field( (string) $r->get_param( 'family_id' ) ),
			'category' => (int) $r->get_param( 'category' ), 'classification' => (int) $r->get_param( 'classification' ),
		);
		$files = $r->get_file_params();
		if ( ! empty( $files['file'] ) ) {
			$id = Jobs::from_upload( $files['file'], $args );
		} elseif ( $r->get_param( 'attachment_id' ) ) {
			$id = Jobs::from_attachment( (int) $r->get_param( 'attachment_id' ), $args );
		} else {
			return new \WP_Error( 'tdpub_nofile', __( 'Provide a Word (.docx) or PDF file, or a Media Library attachment.', 'technical-document-publisher' ), array( 'status' => 400 ) );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return new \WP_REST_Response( self::shape( Jobs::get( $id ) ), 202 );
	}

	public static function job( \WP_REST_Request $r ) {
		$j = Jobs::get( (int) $r['id'] );
		return self::owns( $j ) ? self::shape( $j ) : self::no_job();
	}

	public static function job_op( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		if ( ! self::owns( Jobs::get( $id ) ) ) {
			return self::no_job();
		}
		switch ( $r['op'] ) {
			case 'run':
				$out = Jobs::run( $id );
				return is_wp_error( $out ) ? $out : self::shape( $out );
			case 'retry':
				Jobs::retry( $id );
				break;
			case 'cancel':
				Jobs::cancel( $id );
				break;
		}
		return self::shape( Jobs::get( $id ) );
	}

	public static function publish( \WP_REST_Request $r ) {
		$res = Lifecycle::publish_version( (int) $r['id'] );
		return is_wp_error( $res ) ? $res : $res;
	}

	public static function versions( \WP_REST_Request $r ) {
		$id  = (int) $r['id'];
		$fam = Lifecycle::meta( $id, 'family_id' );
		$out = array();
		foreach ( Lifecycle::versions( $fam, Lifecycle::meta( $id, 'lang' ), null, array( 'post_status' => 'any' ) ) as $p ) {
			$out[] = array( 'id' => $p->ID, 'version' => Lifecycle::meta( $p->ID, 'version' ), 'lifecycle' => Lifecycle::meta( $p->ID, 'lifecycle' ), 'status' => $p->post_status );
		}
		return $out;
	}
}
