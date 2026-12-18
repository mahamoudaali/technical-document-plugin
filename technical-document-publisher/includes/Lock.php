<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Portable mutex built on a PRIMARY KEY (works on MySQL/MariaDB and SQLite; no GET_LOCK dependency).
 * Acquire = INSERT (atomic) or take over an *expired* row with a conditional UPDATE (atomic via affected rows).
 */
final class Lock {
	public static function acquire( $key, $ttl = 60 ) {
		global $wpdb;
		$t     = $wpdb->prefix . 'tdpub_locks';
		$owner = bin2hex( random_bytes( 16 ) );
		$key   = substr( $key, 0, 120 );
		$now   = time();
		$suppress = $wpdb->suppress_errors( true );
		$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO $t (lock_key, owner, expires_at) VALUES (%s,%s,%d)", $key, $owner, $now + $ttl ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		if ( ! $ok ) {
			$ok = $wpdb->query( $wpdb->prepare( "UPDATE $t SET owner=%s, expires_at=%d WHERE lock_key=%s AND expires_at < %d", $owner, $now + $ttl, $key, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a code constant (never user input); values are bound with %s/%d placeholders.
		}
		$wpdb->suppress_errors( $suppress );
		return $ok ? $owner : false;
	}

	public static function release( $key, $owner ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}tdpub_locks WHERE lock_key=%s AND owner=%s", substr( $key, 0, 120 ), $owner ) );
	}
}
