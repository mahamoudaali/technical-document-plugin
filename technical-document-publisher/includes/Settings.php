<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Settings {
	const OPT = 'tdpub_settings';

	public static function defaults() {
		return array(
			'cpt'             => '',
			'tax_category'    => '',
			'tax_class'       => '',
			'pdf_engine'      => 'auto',
			'transport'       => 'cli',
			'python_bin'      => 'python3',
			'service_url'     => '',
			'engine'          => 'auto',
			'max_upload_mb'   => 50,
			'max_pages'       => 300,
			'timeout'         => 600,
			'max_attempts'    => 3,
			'toc_min'         => 2,
			'toc_max'         => 4,
			'family_base'     => 'document-family',
			'archive_label'   => '',
		);
	}

	public static function all() {
		$o = get_option( self::OPT, array() );
		return array_merge( self::defaults(), is_array( $o ) ? $o : array() );
	}

	public static function get( $k ) {
		$a = self::all();
		return $a[ $k ] ?? null;
	}

	public static function secret() {
		if ( defined( 'TDPUB_SERVICE_SECRET' ) ) {
			return (string) TDPUB_SERVICE_SECRET;
		}
		return (string) get_option( 'tdpub_service_secret', '' );
	}

	public static function sanitize( $in ) {
		$d   = self::defaults();
		$out = array();
		$out['cpt']          = sanitize_key( $in['cpt'] ?? '' );
		$out['tax_category'] = sanitize_key( $in['tax_category'] ?? '' );
		$out['tax_class']    = sanitize_key( $in['tax_class'] ?? '' );
		$out['transport']    = in_array( $in['transport'] ?? '', array( 'cli', 'http' ), true ) ? $in['transport'] : 'cli';
		$out['pdf_engine']   = in_array( $in['pdf_engine'] ?? '', array( 'browser', 'cli', 'http' ), true ) ? $in['pdf_engine'] : 'auto';
		if ( in_array( $out['pdf_engine'], array( 'cli', 'http' ), true ) ) {
			$out['transport'] = $out['pdf_engine'];
		}
		PdfEngine::forget();
		$out['python_bin']   = preg_match( '#^[A-Za-z0-9_./\-]{1,200}$#', $in['python_bin'] ?? '' ) ? $in['python_bin'] : 'python3';
		$url                 = esc_url_raw( $in['service_url'] ?? '', array( 'http', 'https' ) );
		$out['service_url']  = $url;
		$out['engine']       = in_array( $in['engine'] ?? '', array( 'auto', 'docling', 'native' ), true ) ? $in['engine'] : 'auto';
		$out['max_upload_mb'] = max( 1, min( 200, (int) ( $in['max_upload_mb'] ?? $d['max_upload_mb'] ) ) );
		$out['max_pages']     = max( 1, min( 1000, (int) ( $in['max_pages'] ?? $d['max_pages'] ) ) );
		$out['timeout']       = max( 30, min( 3600, (int) ( $in['timeout'] ?? $d['timeout'] ) ) );
		$out['max_attempts']  = max( 1, min( 5, (int) ( $in['max_attempts'] ?? $d['max_attempts'] ) ) );
		$out['toc_min']       = max( 1, min( 6, (int) ( $in['toc_min'] ?? 2 ) ) );
		$out['toc_max']       = max( $out['toc_min'], min( 6, (int) ( $in['toc_max'] ?? 4 ) ) );
		$out['family_base']   = sanitize_title( $in['family_base'] ?? 'document-family' ) ?: 'document-family';
		$out['archive_label'] = sanitize_text_field( $in['archive_label'] ?? '' );
		if ( $out['family_base'] !== ( self::all()['family_base'] ?? '' ) ) {
			update_option( 'tdpub_flush', 1 );
		}
		return $out;
	}

	/** Post type of the existing Documents repository. Discovered, never assumed: setting > filter > well-known candidates. */
	public static function cpt() {
		static $cache = array();
		$set = (string) self::get( 'cpt' );
		$key = $set . '|' . get_current_blog_id();
		$f   = apply_filters( 'tdpub_cpt', $set );
		if ( $f && post_type_exists( $f ) ) {
			return $f;
		}
		foreach ( array( 'document', 'documents', 'tdp_document', 'tdp-document' ) as $c ) {
			if ( post_type_exists( $c ) && ! $set ) {
				return $c;
			}
		}
		return '';
	}

	public static function taxonomies() {
		$cpt = self::cpt();
		$tx  = $cpt ? get_object_taxonomies( $cpt, 'names' ) : array();
		$tx  = array_values( array_diff( $tx, array( 'post_format', 'translation_priority' ) ) );
		$cat = self::get( 'tax_category' );
		$cls = self::get( 'tax_class' );
		return array(
			'category'       => ( $cat && taxonomy_exists( $cat ) ) ? $cat : ( $tx[0] ?? '' ),
			'classification' => ( $cls && taxonomy_exists( $cls ) ) ? $cls : ( $tx[1] ?? '' ),
		);
	}
}
