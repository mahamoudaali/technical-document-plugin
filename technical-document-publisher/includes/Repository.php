<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Repository {
	public static function init() {
		add_shortcode( 'tdpub_repository', array( __CLASS__, 'render' ) );
		add_filter( 'posts_search', array( __CLASS__, 'search' ), 20, 2 );
		add_filter( 'posts_where', array( __CLASS__, 'visibility' ), 20, 2 );
		add_filter( 'wpml_active_languages', array( __CLASS__, 'switcher' ), 30 );
	}

	public static function language() {
		$lang = apply_filters( 'wpml_current_language', null ) ?: get_locale();
		return 'el' === substr( $lang, 0, 2 ) ? 'el' : 'en';
	}

	public static function translation( $id ) {
		$lang = 'el' === Lifecycle::meta( $id, 'lang' ) ? 'en' : 'el';
		$other = Lifecycle::current_for( Lifecycle::meta( $id, 'family_id' ), $lang );
		return $other && ! $other->post_password ? Lifecycle::canonical_url( $other->ID ) : '';
	}

	public static function switcher( $items ) {
		if ( ! is_admin() && is_array( $items ) && did_action( 'wp' ) && Frontend::is_doc_page() ) {
			$id = get_queried_object_id();
			$lang = 'el' === Lifecycle::meta( $id, 'lang' ) ? 'en' : 'el';
			if ( isset( $items[ $lang ] ) ) {
				$url = self::translation( $id );
				if ( $url ) {
					$items[ $lang ]['url'] = $url;
					$items[ $lang ]['missing'] = 0;
				} else {
					unset( $items[ $lang ] );
				}
			}
		}
		return $items;
	}

	private static function active( $q ) {
		return $q->get( 'tdpub_repository' ) || ( ! is_admin() && $q->is_main_query() && ( $q->is_search() || $q->is_archive() ) );
	}

	public static function visibility( $where, $q ) {
		global $wpdb;
		if ( ! self::active( $q ) ) {
			return $where;
		}
		$lang = $q->get( 'tdpub_language' ) ?: self::language();
		return $where . $wpdb->prepare(
			" AND (
				(NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id={$wpdb->posts}.ID AND m.meta_key='_tdpub_managed') AND %d=0)
				OR ({$wpdb->posts}.post_status='publish' AND {$wpdb->posts}.post_password=''
					AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id={$wpdb->posts}.ID AND m.meta_key='_tdpub_managed' AND m.meta_value='1')
					AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id={$wpdb->posts}.ID AND m.meta_key='_tdpub_lifecycle' AND m.meta_value='current')
					AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id={$wpdb->posts}.ID AND m.meta_key='_tdpub_lang' AND m.meta_value=%s)))",
			(int) (bool) $q->get( 'tdpub_repository' ), $lang
		);
	}

	public static function search( $sql, $q ) {
		global $wpdb;
		if ( ! self::active( $q ) || ! trim( (string) $q->get( 's' ) ) ) {
			return $sql;
		}
		$taxes = Settings::taxonomies();
		$parts = array();
		foreach ( array_slice( preg_split( '/\s+/u', trim( $q->get( 's' ) ) ), 0, 12 ) as $term ) {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			$parts[] = $wpdb->prepare(
				"({$wpdb->posts}.post_title LIKE %s OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} x WHERE x.post_id={$wpdb->posts}.ID AND x.meta_key IN ('_tdpub_description','_tdpub_element','_tdpub_keywords') AND x.meta_value LIKE %s)
				OR EXISTS (SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=tt.term_id WHERE r.object_id={$wpdb->posts}.ID AND tt.taxonomy IN (%s,%s,'tdpub_type','tdpub_domain','tdpub_standard') AND t.name LIKE %s))",
				$like, $like, $taxes['category'], $taxes['classification'], $like
			);
		}
		$prefix = $q->get( 'tdpub_repository' ) || ! trim( $sql ) ? '' : "(1=1 $sql) OR ";
		return " AND ($prefix (EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id={$wpdb->posts}.ID AND m.meta_key='_tdpub_managed' AND m.meta_value='1') AND " . implode( ' AND ', $parts ) . '))';
	}

	public static function records( $lang, $args = array() ) {
		$q = new \WP_Query( array_merge( array(
			'post_type' => Settings::cpt(), 'post_status' => 'publish', 'tdpub_repository' => true,
			'tdpub_language' => $lang, 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC',
			'ep_integrate' => false, 'ignore_sticky_posts' => true,
		), $args ) );
		return $args ? $q : $q->posts;
	}

	public static function render( $attrs = array() ) {
		if ( ! Settings::cpt() ) {
			return '';
		}
		wp_enqueue_style( 'tdpub', TDPUB_URL . 'assets/css/frontend.css', array(), VERSION );
		$lang = in_array( $attrs['lang'] ?? '', array( 'el', 'en' ), true ) ? $attrs['lang'] : self::language();
		$t = static function ( $en, $el ) use ( $lang ) {
			return 'el' === $lang ? $el : $en;
		};
		$get = static function ( $key ) {
			return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only public search.
		};
		$page = max( 1, absint( $get( 'tdp_page' ) ) );
		$newest = 'date' === $get( 'tdp_sort' );
		$args = array( 'posts_per_page' => 12, 'paged' => $page, 's' => $get( 'tdp_q' ), 'tax_query' => array() );
		if ( $newest ) {
			$args['meta_key'] = '_tdpub_pub_date';
			$args['orderby'] = array( 'meta_value' => 'DESC', 'ID' => 'DESC' );
		}
		$url = get_permalink();
		ob_start();
		?>
		<section class="tdpub-library" lang="<?php echo esc_attr( $lang ); ?>">
			<form role="search" method="get" action="<?php echo esc_url( $url ); ?>">
				<?php if ( ! get_option( 'permalink_structure' ) ) : ?><input type="hidden" name="page_id" value="<?php echo (int) get_the_ID(); ?>"><?php endif; ?>
				<label><?php echo esc_html( $t( 'Search documents', 'Αναζήτηση εγγράφων' ) ); ?><input type="search" name="tdp_q" value="<?php echo esc_attr( $args['s'] ); ?>"></label>
				<?php
				foreach ( array( 'category' => Settings::taxonomies()['category'], 'type' => 'tdpub_type' ) as $key => $tax ) {
					$name = 'tdp_' . $key;
					$term = absint( $get( $name ) );
					if ( $term ) {
						$args['tax_query'][] = array( 'taxonomy' => $tax, 'terms' => array( $term ) );
					}
					echo '<label>' . esc_html( 'type' === $key ? $t( 'Document type', 'Τύπος εγγράφου' ) : $t( 'Category', 'Κατηγορία' ) );
					$options = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );
					echo '<select name="' . esc_attr( $name ) . '"><option value="0">' . esc_html( $t( 'All', 'Όλα' ) ) . '</option>';
					foreach ( is_wp_error( $options ) ? array() : $options as $option ) {
						$label = 'type' === $key ? Record::type_label( $option->name, $lang ) : $option->name;
						echo '<option value="' . (int) $option->term_id . '" ' . selected( $term, $option->term_id, false ) . '>' . esc_html( $label ) . '</option>';
					}
					echo '</select>';
					echo '</label>';
				}
				?>
				<label><?php echo esc_html( $t( 'Sort by', 'Ταξινόμηση' ) ); ?><select name="tdp_sort">
					<option value="title"><?php echo esc_html( $t( 'Title', 'Τίτλος' ) ); ?></option>
					<option value="date" <?php selected( $newest ); ?>><?php echo esc_html( $t( 'Newest first', 'Πιο πρόσφατα' ) ); ?></option>
				</select></label>
				<button type="submit" class="govcy-btn-primary"><?php echo esc_html( $t( 'Search', 'Αναζήτηση' ) ); ?></button>
				<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $t( 'Clear', 'Καθαρισμός' ) ); ?></a>
			</form>
			<?php $q = self::records( $lang, $args ); ?>
			<p role="status"><?php echo esc_html( $t( 'Results', 'Αποτελέσματα' ) . ' (' . $q->found_posts . ')' ); ?></p>
			<?php foreach ( $q->posts as $item ) : ?>
				<article>
					<h2><a href="<?php echo esc_url( Lifecycle::canonical_url( $item->ID ) ); ?>"><?php echo esc_html( $item->post_title ); ?></a></h2>
					<p><?php echo esc_html( Lifecycle::meta( $item->ID, 'description' ) ); ?></p>
					<p><?php echo esc_html( Labels::get( 'version', $lang, Lifecycle::meta( $item->ID, 'version' ) ) . ' · ' . Lifecycle::meta( $item->ID, 'pub_date' ) ); ?></p>
				</article>
			<?php endforeach; ?>
			<?php echo wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'tdp_page', '%#%', $url ), 'current' => $page, 'total' => $q->max_num_pages, 'prev_text' => $t( 'Previous', 'Προηγούμενη' ), 'next_text' => $t( 'Next', 'Επόμενη' ) ) ) ); ?>
		</section>
		<?php
		return ob_get_clean();
	}
}
