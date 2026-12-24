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
		foreach ( array( 'image', 'result', 'failure' ) as $op ) { // conversion results from the browser that uploaded the file
			register_rest_route( self::NS, '/imports/(?P<id>\d+)/' . $op, array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'browser_' . $op ), 'permission_callback' => array( __CLASS__, 'can_import' ) ) );
		}
		register_rest_route( self::NS, '/imports/(?P<id>\d+)/source', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'source' ), 'permission_callback' => array( __CLASS__, 'can_import' ) ) );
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
		$job = self::shape( Jobs::get( $id ) );
		if ( Jobs::token_for( $id ) ) {
			$job['token'] = Jobs::token_for( $id );
		}
		return new \WP_REST_Response( $job, 202 );
	}

	/** The token travels in a header, so it does not end up in server logs like a URL does. */
	private static function waiting( \WP_REST_Request $r ) {
		return Jobs::open_waiting( (int) $r['id'], (string) $r->get_header( 'X-TDPUB-Token' ) );
	}

	public static function browser_image( \WP_REST_Request $r ) {
		$job = self::waiting( $r );
		$ok  = is_wp_error( $job ) ? $job : Jobs::add_image( $job, $r->get_param( 'name' ), $r->get_body() );
		return is_wp_error( $ok ) ? $ok : array( 'ok' => true );
	}

	public static function browser_result( \WP_REST_Request $r ) {
		$job = self::waiting( $r );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( strlen( $r->get_body() ) > PdfEngine::MAX_JSON_BYTES ) {
			return self::shape( Jobs::browser_failed( $job, 'TEXT_TOO_LONG' ) );
		}
		$in  = $r->get_json_params();
		$sha = $in['sha256'] ?? '';
		$out = Jobs::complete( $job, $in['ir'] ?? null, is_string( $sha ) ? $sha : 'invalid' );
		return is_wp_error( $out ) ? $out : self::shape( $out );
	}

	public static function browser_failure( \WP_REST_Request $r ) {
		$job = self::waiting( $r );
		return is_wp_error( $job ) ? $job : self::shape( Jobs::browser_failed( $job, (string) $r->get_param( 'code' ) ) );
	}

	/** The PDF of a waiting import, for files chosen from the Media Library. Same checks as the result itself. */
	public static function source( \WP_REST_Request $r ) {
		$job  = self::waiting( $r );
		$file = is_wp_error( $job ) ? '' : get_attached_file( (int) $job['attachment_id'] );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( ! $file || ! is_readable( $file ) ) {
			return new \WP_Error( 'tdpub_missing', __( 'The file is missing from the uploads folder.', 'technical-document-publisher' ), array( 'status' => 404 ) );
		}
		add_filter( 'rest_pre_serve_request', static function ( $served, $response, $request ) use ( $r, $file ) {
			if ( $request !== $r ) {
				return $served;
			}
			header( 'Content-Type: application/pdf' );
			header( 'Content-Disposition: attachment' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'Content-Length: ' . filesize( $file ) );
			readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return true;
		}, 10, 3 );
		$res = new \WP_REST_Response( null, 200 );
		$res->header( 'Cache-Control', 'no-store, private' );
		return $res;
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
				$job = Jobs::get( $id );
				if ( 'waiting' === $job['status'] && (int) $job['user_id'] !== get_current_user_id() && ! Caps::can_manage() ) {
					return new \WP_Error( 'tdpub_forbidden', __( 'Only the person who started this import can cancel it.', 'technical-document-publisher' ), array( 'status' => 403 ) );
				}
				Jobs::cancel( $id );
				break;
		}
		return self::shape( Jobs::get( $id ) );
	}

	public static function publish( \WP_REST_Request $r ) {
		$id = (int) $r['id'];
		if ( true === $r->get_param( 'headings_checked' ) ) {
			Lifecycle::set_heading_review( $id, true, (int) $r->get_param( 'headings_epoch' ) );
		}
		if ( Lifecycle::needs_heading_review( $id ) ) {
			return Lifecycle::heading_review_error();
		}
		return Lifecycle::publish_version( $id );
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
