<?php
/**
 * Uninstall. By default this removes NOTHING that holds content: documents, versions, PDFs, audit log and tables are kept.
 * Define TDPUB_REMOVE_ALL_DATA as true in wp-config.php before deleting the plugin to also drop options and tables
 * (posts and attachments are never deleted by this plugin).
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
if ( defined( 'TDPUB_REMOVE_ALL_DATA' ) && TDPUB_REMOVE_ALL_DATA ) {
	global $wpdb;
	$sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
	foreach ( $sites as $id ) {
		if ( is_multisite() ) {
			switch_to_blog( $id );
		}
		foreach ( array( 'jobs', 'audit', 'locks' ) as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tdpub_{$t}" ); // phpcs:ignore
		}
		foreach ( array( 'tdpub_settings', 'tdpub_service_secret', 'tdpub_db_version', 'tdpub_caps', 'tdpub_flush', 'tdpub_cli_seen' ) as $o ) {
			delete_option( $o );
		}
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( 'tdpub_import' );
			$role->remove_cap( 'tdpub_publish' );
		}
		if ( is_multisite() ) {
			restore_current_blog();
		}
	}
}
