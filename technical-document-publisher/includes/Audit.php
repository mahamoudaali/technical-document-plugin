<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Append-only audit log (per site). Entries are never updated except to complete a started transition. */
final class Audit {
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'tdpub_audit';
	}

	public static function log( $event, $post_id = 0, $data = array(), $state = 'done', $family = '', $lang = '' ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'user_id'     => (int) get_current_user_id(),
				'event'       => substr( sanitize_key( $event ), 0, 40 ),
				'state'       => $state,
				'post_id'     => (int) $post_id,
				'family_id'   => $family,
				'lang'        => $lang,
				'data'        => wp_json_encode( $data ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public static function finish( $id, $extra = array() ) {
		global $wpdb;
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT data FROM ' . self::table() . ' WHERE id=%d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		$data = $row ? json_decode( $row['data'], true ) : array();
		$wpdb->update( self::table(), array( 'state' => 'done', 'data' => wp_json_encode( array_merge( (array) $data, $extra ) ) ), array( 'id' => (int) $id ) );
	}

	public static function pending( $family, $lang ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE state='started' AND event='lifecycle_publish' AND family_id=%s AND lang=%s ORDER BY id", $family, $lang ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
	}

	public static function recent( $limit = 50, $post_id = 0 ) {
		global $wpdb;
		$w = $post_id ? $wpdb->prepare( 'WHERE post_id=%d', $post_id ) : '';
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " $w ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
	}
}
