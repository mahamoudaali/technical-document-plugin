<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Editorial fields are private. Only approved public metadata is used for discovery. */
final class Record {
	const TAX = array( 'tdpub_type' => 'Document type', 'tdpub_domain' => 'Architecture domain', 'tdpub_standard' => 'Standards family' );
	const TYPES = array( 'Policy', 'Standard', 'Principle', 'Guideline', 'Template', 'Checklist', 'Reference Architecture', 'Architecture Statement', 'Architecture Decision Record', 'Horizontal Component', 'Government Platform', 'Shared Service', 'Asset', 'API Reference' );

	public static function type_label( $name, $lang ) {
		$labels = array_combine( self::TYPES, array(
			'Πολιτική', 'Πρότυπο', 'Αρχή', 'Κατευθυντήρια γραμμή', 'Υπόδειγμα', 'Κατάλογος ελέγχου',
			'Αρχιτεκτονική αναφοράς', 'Δήλωση αρχιτεκτονικής', 'Καταγραφή αρχιτεκτονικής απόφασης',
			'Οριζόντιο στοιχείο', 'Κυβερνητική πλατφόρμα', 'Κοινόχρηστη υπηρεσία', 'Πόρος', 'Αναφορά API',
		) );
		return 'el' === $lang ? ( $labels[ $name ] ?? $name ) : $name;
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 99 );
	}

	public static function register() {
		$cpt = Settings::cpt();
		if ( ! $cpt ) {
			return;
		}
		$taxes = self::TAX;
		if ( ! Settings::taxonomies()['category'] ) {
			$taxes['tdpub_category'] = 'Document category';
		}
		foreach ( $taxes as $tax => $label ) {
			register_taxonomy( $tax, $cpt, array(
				'label' => $label, 'public' => false, 'show_ui' => true, 'hierarchical' => true,
				'meta_box_cb' => false, 'rewrite' => false, 'show_in_quick_edit' => false,
				'capabilities' => array( 'manage_terms' => 'manage_options', 'edit_terms' => 'manage_options', 'delete_terms' => 'manage_options', 'assign_terms' => 'edit_posts' ),
			) );
		}
		if ( is_admin() && Caps::can_manage() && ! get_option( 'tdpub_types_seeded' ) ) {
			foreach ( self::TYPES as $name ) {
				if ( ! term_exists( $name, 'tdpub_type' ) ) {
					wp_insert_term( $name, 'tdpub_type' );
				}
			}
			update_option( 'tdpub_types_seeded', 1 );
		}
	}

	public static function ids( $id, $tax ) {
		$ids = $tax ? wp_get_object_terms( $id, $tax, array( 'fields' => 'ids' ) ) : array();
		return is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}

	public static function inherit( $id, $base ) {
		foreach ( array_keys( self::TAX ) as $tax ) {
			wp_set_object_terms( $id, self::ids( $base, $tax ), $tax );
		}
		foreach ( array( 'owner', 'keywords', 'element', 'api_url', 'related' ) as $key ) {
			update_post_meta( $id, Lifecycle::M . $key, wp_slash( Lifecycle::meta( $base, $key ) ) );
		}
	}

	public static function fields( $id ) {
		$taxes = self::TAX;
		if ( 'tdpub_category' === Settings::taxonomies()['category'] ) {
			$taxes = array( 'tdpub_category' => 'Category' ) + $taxes;
		}
		echo '<h3>Classification and ownership</h3>';
		foreach ( $taxes as $tax => $label ) {
			if ( in_array( $tax, array( 'tdpub_domain', 'tdpub_standard' ), true ) && ! wp_count_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) ) {
				continue;
			}
			echo '<p><label>' . esc_html( $label ) . ' ';
			wp_dropdown_categories( array(
				'taxonomy' => $tax, 'name' => $tax, 'hide_empty' => false, 'hierarchical' => true,
				'show_option_none' => '—', 'option_none_value' => 0, 'selected' => self::ids( $id, $tax )[0] ?? 0,
			) );
			echo '</label></p>';
		}
		foreach ( array( 'owner' => 'Content owner', 'keywords' => 'Keywords, separated by commas', 'element' => 'Element or subcategory, if applicable', 'api_url' => 'Approved API documentation URL, if applicable' ) as $key => $label ) {
			echo '<p><label>' . esc_html( $label ) . '<input class="widefat" type="' . ( 'api_url' === $key ? 'url' : 'text' ) . '" name="tdpub_' . esc_attr( $key ) . '" value="' . esc_attr( Lifecycle::meta( $id, $key ) ) . '"></label></p>';
		}
		echo '<details><summary>Related records (editorial references)</summary><label>Find a current document <input type="search" id="tdp-find"></label><p>';
		$selected = (array) Lifecycle::meta( $id, 'related' );
		foreach ( Repository::records( Lifecycle::meta( $id, 'lang' ) ) as $item ) {
			$family = Lifecycle::meta( $item->ID, 'family_id' );
			if ( Lifecycle::meta( $id, 'family_id' ) !== $family ) {
				echo '<label class="tdp-choice" style="display:block"><input type="checkbox" name="tdpub_related[]" value="' . esc_attr( $family ) . '" ' . checked( in_array( $family, $selected, true ), true, false ) . '> ' . esc_html( $item->post_title ) . '</label>';
			}
		}
		echo '</p></details>';
	}

	/** Called only after the metabox nonce and edit permission are checked. */
	public static function save( $id, $data ) {
		foreach ( array( 'owner', 'keywords', 'element', 'api_url' ) as $key ) {
			$value = sanitize_text_field( $data[ 'tdpub_' . $key ] ?? '' );
			update_post_meta( $id, Lifecycle::M . $key, wp_slash( $value ) );
		}
		$related = array_filter( array_map( 'sanitize_text_field', (array) ( $data['tdpub_related'] ?? array() ) ) );
		update_post_meta( $id, Lifecycle::M . 'related', array_values( $related ) );
		foreach ( array_merge( array_keys( self::TAX ), array( 'tdpub_category' ) ) as $tax ) {
			if ( isset( $data[ $tax ] ) && taxonomy_exists( $tax ) ) {
				$term = absint( $data[ $tax ] );
				wp_set_object_terms( $id, $term ? array( $term ) : array(), $tax );
			}
		}
	}

	public static function missing( $id ) {
		$post = get_post( $id );
		$missing = array();
		if ( ! trim( $post->post_title ) ) {
			$missing[] = 'title';
		}
		foreach ( array( 'description', 'owner', 'keywords', 'family_id' ) as $key ) {
			if ( ! trim( (string) Lifecycle::meta( $id, $key ), " ,\t\r\n" ) ) {
				$missing[] = $key;
			}
		}
		if ( ! preg_match( '/^[0-9A-Za-z.\-]{1,20}$/D', Lifecycle::meta( $id, 'version' ) ) ) {
			$missing[] = 'version';
		}
		$date = Lifecycle::meta( $id, 'pub_date' );
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $d ) || ! checkdate( $d[2], $d[3], $d[1] ) ) {
			$missing[] = 'publication date';
		}
		if ( ! in_array( Lifecycle::meta( $id, 'lang' ), array( 'en', 'el' ), true ) || Lifecycle::language_of( $id ) !== Lifecycle::meta( $id, 'lang' ) ) {
			$missing[] = 'Greek or English language mapping';
		}
		if ( ! self::ids( $id, Settings::taxonomies()['category'] ) ) {
			$missing[] = 'category';
		}
		$types = self::ids( $id, 'tdpub_type' );
		if ( 1 !== count( $types ) ) {
			$missing[] = 'document type';
		}
		if ( apply_filters( 'tdpub_requires_element', false, $id ) && ! trim( Lifecycle::meta( $id, 'element' ) ) ) {
			$missing[] = 'element';
		}
		$url = Lifecycle::meta( $id, 'api_url' );
		if ( ( $url || has_term( 'api-reference', 'tdpub_type', $id ) ) && ( ! wp_http_validate_url( $url ) || 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			$missing[] = 'valid HTTPS documentation link';
		}
		$file = get_attached_file( (int) Lifecycle::meta( $id, 'pdf_id' ) );
		if ( ! $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			$missing[] = 'original file';
		}
		return $missing;
	}
}
