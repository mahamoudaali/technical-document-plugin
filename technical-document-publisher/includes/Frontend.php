<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Frontend {
	private static $via_family = false;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rewrites' ) );
		add_filter( 'query_vars', function ( $v ) {
			$v[] = 'tdpub_family';
			return $v;
		} );
		add_filter( 'request', array( __CLASS__, 'resolve_family' ) );
		add_filter( 'redirect_canonical', function ( $r ) {
			return self::$via_family ? false : $r;
		} );
		add_filter( 'template_include', array( __CLASS__, 'template' ), 99 );
		add_filter( 'get_canonical_url', array( __CLASS__, 'canonical' ), 10, 2 );
		add_filter( 'pre_get_document_title', array( __CLASS__, 'title' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function rewrites() {
		add_rewrite_rule( '^' . preg_quote( Settings::get( 'family_base' ), '#' ) . '/([^/]+)/?$', 'index.php?tdpub_family=$matches[1]', 'top' );
	}

	/** Stable authoritative URL: /document-family/<slug>/ always renders the *current* version. */
	public static function resolve_family( $qv ) {
		if ( empty( $qv['tdpub_family'] ) ) {
			return $qv;
		}
		global $wpdb;
		$slug = sanitize_title( $qv['tdpub_family'] );
		$pid  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key=%s AND meta_value=%s LIMIT 1", Lifecycle::M . 'family_slug', $slug ) );
		$post = null;
		if ( $pid ) {
			$fam  = Lifecycle::meta( $pid, 'family_id' );
			$lang = Lifecycle::meta( $pid, 'lang' );
			$post = Lifecycle::current_for( $fam, $lang );
			if ( ! $post ) { // no current version (e.g. interrupted): newest published version, never a draft
				$all  = Lifecycle::versions( $fam, $lang, null, array( 'posts_per_page' => 1 ) );
				$post = $all ? $all[0] : null;
			}
		}
		if ( ! $post ) {
			return array( 'error' => '404' );
		}
		self::$via_family = true;
		return array( 'post_type' => $post->post_type, 'p' => $post->ID );
	}

	public static function is_doc_page() {
		return is_singular() && Settings::cpt() && is_singular( Settings::cpt() ) && Lifecycle::is_managed( get_queried_object_id() );
	}

	public static function template( $tpl ) {
		if ( self::is_doc_page() ) {
			return TDPUB_DIR . 'templates/single-technical-document.php';
		}
		return $tpl;
	}

	public static function canonical( $url, $post ) {
		if ( $post && Lifecycle::is_managed( $post->ID ) && 'current' === Lifecycle::meta( $post->ID, 'lifecycle' ) ) {
			return Lifecycle::canonical_url( $post->ID );
		}
		return $url;
	}

	public static function title( $t ) {
		return $t;
	}

	public static function assets() {
		if ( self::is_doc_page() ) {
			wp_enqueue_style( 'tdpub', TDPUB_URL . 'assets/css/frontend.css', array(), VERSION );
		}
	}

	/* ---------- view model ---------- */
	/**
	 * The publication table's Comments cell. An editor's own text wins; otherwise a default in the
	 * DOCUMENT's language is supplied here rather than stored, because a stored translation is fixed to
	 * whatever locale was active when the import ran. Imports up to 1.3.0-rc2 did store the English
	 * default, so that exact string is treated as "not set" and re-rendered in the document's language;
	 * for an English document this changes nothing.
	 */
	private static function comments( $id, $lang ) {
		$c = (string) Lifecycle::meta( $id, 'comments' );
		if ( '' === $c || 'Published Document' === $c ) {
			return Labels::get( 'comments_default', $lang );
		}
		return $c;
	}

	public static function view( $post ) {
		$id   = $post->ID;
		$tx   = Settings::taxonomies();
		$term = function ( $taxonomy ) use ( $id ) {
			if ( ! $taxonomy ) {
				return null;
			}
			$t = get_the_terms( $id, $taxonomy );
			return ( $t && ! is_wp_error( $t ) ) ? $t[0] : null;
		};
		$cat = $term( $tx['category'] );
		$cls = $term( $tx['classification'] );
		$ts  = strtotime( Lifecycle::meta( $id, 'pub_date' ) . ' 00:00:00 UTC' );
		$pdf = (int) Lifecycle::meta( $id, 'pdf_id' );
		$cptobj = get_post_type_object( $post->post_type );
		$lifecycle = Lifecycle::meta( $id, 'lifecycle' ) ?: 'draft';
		$current_url = '';
		if ( 'superseded' === $lifecycle ) {
			$cur_post    = Lifecycle::current_for( Lifecycle::meta( $id, 'family_id' ), Lifecycle::meta( $id, 'lang' ) );
			$current_url = $cur_post ? Lifecycle::canonical_url( $id ) : ''; // never link to a family URL that has no live current version
		}
		$lang_of_view = (string) Lifecycle::meta( $id, 'lang' );
		$hist = array();
		foreach ( Lifecycle::history( $id ) as $h ) {
			if ( (int) $h->ID === (int) $id ) {
				continue; // a historical page does not link to itself
			}
			$hts = strtotime( Lifecycle::meta( $h->ID, 'pub_date' ) . ' 00:00:00 UTC' );
			$hist[] = array(
				'url'   => get_permalink( $h ),
				/* translators: 1: version number, 2: date */
				'label' => Labels::get( 'hist_item', $lang_of_view, Lifecycle::meta( $h->ID, 'version' ), $hts ? gmdate( 'd/m/Y', $hts ) : '' ),
			);
		}
		return array(
			'title'       => get_the_title( $post ),
			'date_short'  => $ts ? gmdate( 'd/m/y', $ts ) : '',
			'date_long'   => $ts ? gmdate( 'd/m/Y', $ts ) : '',
			'category'    => $cat,
			'class'       => $cls,
			'description' => Lifecycle::meta( $id, 'description' ),
			'version'     => Lifecycle::meta( $id, 'version' ),
			'comments'    => self::comments( $id, $lang_of_view ),
			'pdf_url'     => $pdf ? wp_get_attachment_url( $pdf ) : '', // historical key name: the original source file (Word or PDF)
			'src_type'    => 'docx' === Lifecycle::meta( $id, 'source_type' ) ? 'docx' : 'pdf',
			'pdf_size'    => $pdf && ( $f = get_attached_file( $pdf ) ) && file_exists( $f ) ? size_format( filesize( $f ), 1 ) : '',
			'lifecycle'   => $lifecycle,
			'current_url' => $current_url,
			'history'     => $hist,
			'crumb2'      => $cat ? array( get_term_link( $cat ), $cat->name ) : array( $cptobj && $cptobj->has_archive ? get_post_type_archive_link( $post->post_type ) : '', Settings::get( 'archive_label' ) ?: ( $cptobj ? $cptobj->labels->name : '' ) ),
			'toc'         => Toc::render( $post->post_content, (int) Settings::get( 'toc_min' ), (int) Settings::get( 'toc_max' ), Lifecycle::meta( $post->ID, 'lang' ) ),
			'lang'        => (string) Lifecycle::meta( $post->ID, 'lang' ),
			'body'        => self::scrollable_tables( apply_filters( 'the_content', Toc::add_anchors( $post->post_content ) ), Lifecycle::meta( $post->ID, 'lang' ) ),
		);
	}

	/** A wide table scrolls inside its own frame, which therefore needs a name and a place in the tab order. */
	private static function scrollable_tables( $html, $lang ) {
		$p = new \WP_HTML_Tag_Processor( $html );
		while ( $p->next_tag( array( 'tag_name' => 'figure', 'class_name' => 'wp-block-table' ) ) ) {
			$p->set_bookmark( 'frame' );
			if ( $p->next_tag( 'table' ) && ! preg_match( '/\bhas-fixed-layout\b/', (string) $p->get_attribute( 'class' ) ) ) {
				$p->seek( 'frame' );
				$p->add_class( 'tdpub__wide' );
				$p->set_attribute( 'tabindex', '0' );
				$p->set_attribute( 'role', 'region' );
				$p->set_attribute( 'aria-label', 'el' === $lang ? 'Πίνακας με οριζόντια κύλιση' : 'Table, scrolls sideways' );
			}
		}
		return $p->get_updated_html();
	}
}
