<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Installer {
	public static function activate( $network_wide = false ) {
		if ( version_compare( PHP_VERSION, '8.0', '<' ) ) {
			deactivate_plugins( plugin_basename( TDPUB_FILE ) );
			wp_die( esc_html__( 'Technical Document Publisher requires PHP 8.0 or newer.', 'technical-document-publisher' ) );
		}
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $id ) {
				switch_to_blog( $id );
				self::install_site();
				restore_current_blog();
			}
		} else {
			self::install_site();
		}
	}

	/** Deactivation is non-destructive: no content, meta, tables or files are touched. */
	public static function deactivate() {
		if ( PrivateStorage::ready() ) {
			SourceVault::release_pictures(); // published pages keep their pictures while the plugin is off
		}
		flush_rewrite_rules( false );
	}

	public static function install_site() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'tdpub_';
		dbDelta( "CREATE TABLE {$p}jobs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			status varchar(20) NOT NULL DEFAULT 'queued',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sha256 char(64) NOT NULL DEFAULT '',
			lang varchar(10) NOT NULL DEFAULT '',
			family_id varchar(36) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			error_code varchar(40) NOT NULL DEFAULT '',
			message text NULL,
			report longtext NULL,
			options longtext NULL,
			created_gmt datetime NOT NULL,
			updated_gmt datetime NOT NULL,
			run_after_gmt datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY sha256 (sha256)
		) $c;" );
		dbDelta( "CREATE TABLE {$p}audit (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_gmt datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			event varchar(40) NOT NULL,
			state varchar(12) NOT NULL DEFAULT 'done',
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			family_id varchar(36) NOT NULL DEFAULT '',
			lang varchar(10) NOT NULL DEFAULT '',
			data longtext NULL,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY family (family_id,lang),
			KEY state (state)
		) $c;" );
		dbDelta( "CREATE TABLE {$p}locks (
			lock_key varchar(120) NOT NULL,
			owner char(32) NOT NULL,
			expires_at bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (lock_key)
		) $c;" );
		update_option( 'tdpub_db_version', DB_VERSION, false );
		delete_option( SourceVault::DONE );
		update_option( 'tdpub_flush', 1, false );
		Caps::grant();
	}

	public static function maybe_upgrade() {
		if ( get_option( 'tdpub_db_version' ) !== DB_VERSION ) {
			self::install_site(); // additive (dbDelta); also covers sites created after network activation
		}
		// File migration is resumable and never runs on ordinary front-end page loads.
		if ( ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) && Migrator::needs_private_migration() ) {
			Migrator::migrate_private_files();
		}
		if ( ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) && ! get_option( SourceVault::DONE ) && PrivateStorage::ready() ) {
			SourceVault::secure_existing();
		}
		if ( get_option( 'tdpub_flush' ) ) {
			add_action( 'init', array( __CLASS__, 'flush' ), 99 );
		}
	}

	public static function flush() {
		flush_rewrite_rules( false );
		delete_option( 'tdpub_flush' );
	}
}
