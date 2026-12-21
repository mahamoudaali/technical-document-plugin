<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Review {
	public static function error( $message ) {
		return new \WP_Error( 'tdpub_review', $message, array( 'status' => 409 ) );
	}

	public static function fingerprint( $id ) {
		$p = get_post( $id );
		$data = array( $id, $p->post_title, $p->post_content, $p->post_excerpt );
		foreach ( array( 'description', 'version', 'pub_date', 'lang', 'owner', 'keywords', 'element', 'comments', 'api_url', 'related', 'family_id', 'pdf_id' ) as $key ) {
			$data[] = Lifecycle::meta( $id, $key );
		}
		foreach ( array_merge( Settings::taxonomies(), array_keys( Record::TAX ) ) as $tax ) {
			$data[] = Record::ids( $id, $tax );
		}
		$file = get_attached_file( (int) Lifecycle::meta( $id, 'pdf_id' ) );
		$data[] = $file && is_readable( $file ) && is_file( $file ) ? hash_file( 'sha256', $file ) : '';
		return hash( 'sha256', wp_json_encode( $data ) );
	}

	public static function approved( $id ) {
		$proof = Lifecycle::meta( $id, 'approval' );
		return ! empty( $proof['authority'] ) && ! empty( $proof['date'] ) && 'approved' === ( $proof['decision'] ?? '' )
			&& ( $proof['snapshot'] ?? '' ) === self::fingerprint( $id );
	}

	public static function check( $id ) {
		$missing = Record::missing( $id );
		if ( $missing ) {
			return self::error( 'Complete and save the following fields — ' . implode( ', ', $missing ) . '.' );
		}
		return true;
	}

	public static function allowed( $id, $op ) {
		if ( ! $id || ! Lifecycle::is_managed( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return false;
		}
		if ( in_array( $op, array( 'approve', 'retire' ), true ) ) {
			return current_user_can( Caps::APPROVE );
		}
		return 'review' === $op || Caps::can_publish( $id );
	}

	public static function change( $id, $op ) {
		if ( ! self::allowed( $id, $op ) ) {
			return self::error( 'This action requires an authorised reviewer or publisher.' );
		}
		$status = get_post_status( $id );
		$state = Lifecycle::meta( $id, 'lifecycle' );
		$data = array( 'previous' => $state );
		if ( in_array( $op, array( 'review', 'approve' ), true ) ) {
			if ( ! in_array( $status, array( 'draft', 'pending' ), true ) || 'retired' === $state ) {
				return self::error( 'Only a saved draft can be submitted or approved.' );
			}
			$valid = self::check( $id );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			if ( 'approve' === $op ) {
				$data = array( 'authority' => get_current_user_id(), 'date' => current_time( 'mysql', true ), 'decision' => 'approved', 'snapshot' => self::fingerprint( $id ) );
				if ( ! Audit::log( 'external_approval', $id, $data ) ) {
					return self::error( 'Unable to record approval.' );
				}
				update_post_meta( $id, Lifecycle::M . 'approval', $data );
				$next = 'approved';
			} else {
				delete_post_meta( $id, Lifecycle::M . 'approval' );
				$next = 'review';
			}
		} elseif ( in_array( $op, array( 'archive', 'retire', 'unpublish' ), true ) && 'publish' === $status ) {
			$result = wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ), true );
			if ( is_wp_error( $result ) || 'draft' !== get_post_status( $id ) ) {
				return self::error( 'The document could not be withdrawn.' );
			}
			$next = array( 'archive' => 'archived', 'retire' => 'retired', 'unpublish' => 'unpublished' )[ $op ];
		} else {
			return self::error( 'Reload the document to check its current state.' );
		}
		update_post_meta( $id, Lifecycle::M . 'lifecycle', $next );
		Audit::log( 'record_' . $next, $id, $data );
		return array( 'state' => $next );
	}

	public static function controls( $id ) {
		$live = 'publish' === get_post_status( $id );
		$proof = Lifecycle::meta( $id, 'approval' );
		if ( $proof && ( current_user_can( Caps::APPROVE ) || Caps::can_publish( $id ) || Caps::can_manage() ) ) {
			$user = get_userdata( $proof['authority'] );
			echo '<p>' . esc_html( sprintf( 'Approved for external publication by %s (#%d), %s UTC.', $user ? $user->display_name : 'User', $proof['authority'], $proof['date'] ) ) . '</p>';
		}
		if ( ! $live ) {
			echo '<p><button class="button" type="button" id="tdp-save-review" hidden>Save and check details</button></p>';
			$missing = Record::missing( $id );
			echo '<p role="status">' . esc_html( $missing ? 'Still needed — ' . implode( ', ', $missing ) : 'Check the original and preview both desktop and mobile layouts.' ) . '</p>';
			echo '<p>Save changes first. Use these controls to submit, approve and publish this edition. Editing approved details requires fresh approval.</p>';
		}
		$actions = $live ? array( 'unpublish' => 'Unpublish', 'archive' => 'Archive', 'retire' => 'Retire' ) : array( 'review' => 'Submit for review', 'approve' => 'Approve for external publication' );
		if ( 'retired' === Lifecycle::meta( $id, 'lifecycle' ) ) {
			return;
		}
		foreach ( $actions as $op => $label ) {
			if ( ! $live && 'approved' === Lifecycle::meta( $id, 'lifecycle' ) && self::approved( $id ) ) {
				break;
			}
			if ( self::allowed( $id, $op ) ) {
				echo '<button type="button" class="button tdp-transition" data-id="' . (int) $id . '" data-op="' . esc_attr( $op ) . '">' . esc_html( $label ) . '</button> ';
			}
		}
		echo '<p role="status" id="tdp-review-result"></p>';
	}
}
