<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Capability model. Custom caps are granted to administrators; super admins pass every check on multisite. */
final class Caps {
	const APPROVE = 'tdpub_approve';
	const IMPORT  = 'tdpub_import';
	const PUBLISH = 'tdpub_publish';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'ensure' ) );
	}

	public static function ensure() {
		if ( get_option( 'tdpub_caps' ) === VERSION ) {
			return;
		}
		self::grant();
	}

	public static function grant() {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( self::IMPORT );
			$role->add_cap( self::APPROVE );
			$role->add_cap( self::PUBLISH );
		}
		update_option( 'tdpub_caps', VERSION, false );
	}

	public static function revoke() {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( self::IMPORT );
			$role->remove_cap( self::APPROVE );
			$role->remove_cap( self::PUBLISH );
		}
		delete_option( 'tdpub_caps' );
	}

	public static function can_import() {
		return current_user_can( self::IMPORT ) && current_user_can( 'upload_files' );
	}

	public static function can_publish( $post_id = 0 ) {
		if ( ! current_user_can( self::PUBLISH ) ) {
			return false;
		}
		return $post_id ? current_user_can( 'publish_post', $post_id ) || current_user_can( 'edit_post', $post_id ) : true;
	}

	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}
}
