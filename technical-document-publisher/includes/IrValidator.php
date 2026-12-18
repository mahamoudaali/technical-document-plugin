<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Defensive validation of the converter's JSON before anything is written to the database. */
final class IrValidator {
	const MAX_BLOCKS = 20000;

	public static function load( $dir, $expected_sha ) {
		$f = $dir . '/ir.json';
		if ( ! is_readable( $f ) || filesize( $f ) > 64 * 1048576 ) {
			return new \WP_Error( 'tdpub_ir', __( 'The conversion result is missing or too large.', 'technical-document-publisher' ) );
		}
		$ir = json_decode( (string) file_get_contents( $f ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $ir ) ) {
			return new \WP_Error( 'tdpub_ir', __( 'The conversion result is not valid JSON.', 'technical-document-publisher' ) );
		}
		$ok = self::validate( $ir, $dir, $expected_sha );
		return true === $ok ? $ir : $ok;
	}

	public static function validate( $ir, $dir, $sha ) {
		$bad = function ( $m ) {
			return new \WP_Error( 'tdpub_ir', 'IR invalid: ' . $m );
		};
		if ( ( $ir['schema_version'] ?? '' ) !== '1.0' ) {
			return $bad( 'unsupported schema version' );
		}
		foreach ( array( 'source', 'metadata', 'blocks', 'removed', 'flags', 'generator' ) as $k ) {
			if ( ! isset( $ir[ $k ] ) || ! is_array( $ir[ $k ] ) ) {
				return $bad( "missing $k" );
			}
		}
		if ( $sha && ( $ir['source']['sha256'] ?? '' ) !== $sha ) {
			return $bad( 'source checksum does not match the uploaded file' );
		}
		if ( count( $ir['blocks'] ) > self::MAX_BLOCKS ) {
			return $bad( 'too many blocks' );
		}
		$types = array( 'heading', 'paragraph', 'list', 'table', 'image', 'footnote' );
		foreach ( $ir['blocks'] as $b ) {
			if ( ! is_array( $b ) || ! in_array( $b['type'] ?? '', $types, true ) ) {
				return $bad( 'unknown block type' );
			}
			if ( 'image' === $b['type'] && ( ! preg_match( '/^img-\d{4}\.(png|jpg|gif|webp)$/', $b['file'] ?? '' ) || ! is_readable( $dir . '/images/' . $b['file'] ) ) ) {
				return $bad( 'image file missing or badly named' );
			}
		}
		return true;
	}
}
