<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/** Turns a validated IR into an UNPUBLISHED draft. Never modifies any existing document. */
final class Importer {
	/** Compare extracted structures with the saved draft, before editorial changes. */
	private static function reconcile( array $blocks, $compiled, $saved ) {
		$source = array_fill_keys( array( 'heading', 'paragraph', 'list', 'table', 'image', 'footnote', 'cell', 'link' ), 0 );
		$draft  = $source;
		foreach ( $blocks as $block ) {
			$type = $block['type'];
			if ( isset( $source[ $type ] ) ) {
				++$source[ $type ];
			}
			foreach ( $block['rows'] ?? array() as $row ) {
				$source['cell'] += count( $row );
			}
		}
		array_walk_recursive( $blocks, static function ( $value, $key ) use ( &$source ) {
			if ( 'href' === $key && ! empty( $value ) ) {
				++$source['link'];
			}
		} );
		foreach ( parse_blocks( $saved ) as $block ) {
			$type = substr( (string) $block['blockName'], 5 );
			if ( 'paragraph' === $type && str_starts_with( $block['attrs']['anchor'] ?? '', 'fn-' ) ) {
				$type = 'footnote';
			}
			if ( isset( $draft[ $type ] ) ) {
				++$draft[ $type ];
			}
		}
		$draft['cell'] = preg_match_all( '/<t[hd]\\b/i', $saved );
		$draft['link'] = preg_match_all( '/<a\\s+href="(?!#)/i', $saved );
		$normalise = static function ( $html ) {
			return preg_replace( '/\\s+/u', ' ', trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		};
		return array(
			'extracted' => $source,
			'saved'     => $draft,
			'text_ok'   => $normalise( $compiled ) === $normalise( $saved ),
		);
	}

	public static function create_draft( array $ir, $dir, array $job ) {
		$cpt = Settings::cpt();
		if ( ! $cpt ) {
			return new \WP_Error( 'tdpub_no_cpt', __( 'No Documents post type is configured.', 'technical-document-publisher' ) );
		}
		$opts   = json_decode( $job['options'] ?: '{}', true ) ?: array();
		$lang   = $job['lang'] ?: ( $ir['source']['language'] ?? 'en' );
		$att_id = (int) $job['attachment_id'];
		$flags  = $ir['flags'];
		$kind   = $ir['source']['kind'] ?? 'pdf'; // 'docx' when read by the built-in Word reader; Word files have no page numbers
		$page   = 'docx' === $kind ? null : 1;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// images first (attachments are only linked once the draft exists)
		$images = array();
		$made   = array();
		foreach ( $ir['blocks'] as $b ) {
			if ( 'image' !== $b['type'] ) {
				continue;
			}
			$src = $dir . '/images/' . $b['file'];
			$tmp = wp_tempnam( $b['file'] );
			copy( $src, $tmp );
			$mime = array( 'png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp' )[ strtolower( pathinfo( $b['file'], PATHINFO_EXTENSION ) ) ] ?? 'image/png';
			$id = Media::in_protected_dir( function () use ( $job, $b, $tmp, $src, $mime ) {
				return media_handle_sideload( array( 'name' => 'tdp-' . $job['id'] . '-' . $b['file'], 'tmp_name' => $tmp, 'type' => $mime, 'error' => 0, 'size' => filesize( $src ) ), 0 );
			} );
			if ( is_wp_error( $id ) ) {
				@unlink( $tmp ); // phpcs:ignore
				foreach ( $made as $m ) {
					wp_delete_attachment( $m, true );
				}
				return $id;
			}
			$made[]                = $id;
			$images[ $b['file'] ] = array( 'id' => $id, 'url' => wp_get_attachment_url( $id ) );
		}

		$compiler = new BlockCompiler();
		$content  = $compiler->compile( $ir, $images, $lang );
		$md       = $ir['metadata'];
		$title    = $md['title']['text'] ?? '';
		if ( '' === $title ) {
			$title = get_the_title( $att_id ) ?: __( 'Untitled technical document', 'technical-document-publisher' );
			$flags[] = array( 'code' => 'title_missing', 'severity' => 'warning', 'page' => $page, 'message' => __( 'No title was found; the file name was used. Set the title before publishing.', 'technical-document-publisher' ) );
		}
		$current = null;
		if ( ! empty( $opts['auto_match'] ) ) {
			$match   = Matcher::match( array( 'title' => $md['title']['text'] ?? '', 'identifier' => $md['identifier']['text'] ?? '', 'authority' => $md['authority']['text'] ?? '', 'content' => $content, 'lang' => $lang ), (int) $job['user_id'] );
			$current = $match['post'];
			if ( $match['reason'] ) {
				$flags[] = array( 'code' => 'match_review', 'severity' => 'language' === $match['reason'] ? 'info' : 'warning', 'page' => $page, 'message' => Matcher::explain( $match['reason'] ) );
			}
			if ( $current ) {
				$job['family_id'] = Lifecycle::meta( $current->ID, 'family_id' );
			}
		} elseif ( $job['family_id'] ) {
			$current = Lifecycle::current_for( $job['family_id'], $lang );
		}
		$family = $job['family_id'] ?: Lifecycle::uuid();
		$slug   = '';
		if ( $job['family_id'] ) {
			$sibs = Lifecycle::versions( $family, $lang, null, array( 'posts_per_page' => 1, 'post_status' => 'any' ) );
			$slug = $sibs ? Lifecycle::meta( $sibs[0]->ID, 'family_slug' ) : '';
		}
		$slug    = $slug ?: Lifecycle::unique_slug( $title, $lang );
		$version = $md['version']['text'] ?? '';
		if ( '' === $version ) {
			$previous = $current ? Lifecycle::meta( $current->ID, 'version' ) : '';
			$version = preg_match( '/^v?[0-9]+(?:\.[0-9]+)*$/i', $previous ) ? preg_replace_callback( '/[0-9]+$/', static function ( $m ) {
				return (string) ( (int) $m[0] + 1 );
			}, $previous ) : '1.0';
			$flags[] = array( 'code' => 'version_defaulted', 'severity' => 'warning', 'page' => $page, 'message' => __( 'Check the suggested version number before publishing. The file did not specify one.', 'technical-document-publisher' ) );
		}
		if ( $current ) {
			$live    = Lifecycle::meta( $current->ID, 'version' );
			$older   = Lifecycle::older_number( $version, $live );
			$flags[] = array(
				'code'     => $older ? 'older_version' : 'new_version',
				'severity' => $older ? 'warning' : 'info',
				'page'     => $page,
				'message'  => sprintf(
					$older
						/* translators: 1: title, 2: version of this file, 3: published version */
						? __( 'This is an older edition of «%1$s». If you publish it, version %2$s is added to the earlier versions and version %3$s stays the current one.', 'technical-document-publisher' )
						/* translators: 1: title, 2: version of this file, 3: published version */
						: __( 'This is an edition of «%1$s». If you publish it, version %2$s becomes the current one at the same address and version %3$s moves to the earlier versions.', 'technical-document-publisher' ),
					$current->post_title,
					$version,
					$live
				),
			);
		}
		$date = self::parse_date( $md['date']['text'] ?? '' );
		if ( ! $date ) {
			// Not today's date and not the date inside the PDF file: neither says when the document was officially issued.
			$flags[] = array( 'code' => 'date_missing', 'severity' => 'warning', 'page' => $page, 'message' => __( 'No official publication date was found in the document. Enter it in the document details, or leave it empty.', 'technical-document-publisher' ) );
		}
		if ( $job['family_id'] ) {
			foreach ( Lifecycle::versions( $family, $lang, null, array( 'post_status' => 'any' ) ) as $v ) {
				if ( Lifecycle::meta( $v->ID, 'version' ) === $version ) {
					$flags[] = array( 'code' => 'version_exists', 'severity' => 'warning', 'page' => $page, 'message' => sprintf( /* translators: %s version */ __( 'Version %s already exists in this document family. Change the version number.', 'technical-document-publisher' ), $version ) );
					break;
				}
			}
		}
		$post_id = wp_insert_post( wp_slash( array(
			'post_type'    => $cpt,
			'post_status'  => 'draft',
			'post_title'   => $title,
			'post_content' => $content,
			'post_author'  => (int) $job['user_id'],
		) ), true );
		if ( is_wp_error( $post_id ) ) {
			foreach ( $made as $m ) {
				wp_delete_attachment( $m, true );
			}
			return $post_id;
		}
		foreach ( $made as $m ) {
			wp_update_post( array( 'ID' => $m, 'post_parent' => $post_id ) );
		}
		$report = self::reconcile( $ir['blocks'], $content, get_post_field( 'post_content', $post_id, 'raw' ) );
		if ( $report['extracted'] !== $report['saved'] || ! $report['text_ok'] ) {
			$flags[] = array(
				'code'     => 'draft_mismatch',
				'severity' => 'warning',
				'page'     => null,
				'message'  => __( 'Check the saved draft against the original before publishing. The structure or text changed during import.', 'technical-document-publisher' ),
			);
		}
		$M = Lifecycle::M;
		update_post_meta( $post_id, $M . 'managed', 1 );
		if ( $current ) {
			update_post_meta( $post_id, $M . 'base_id', $current->ID );
		}
		update_post_meta( $post_id, $M . 'family_id', $family );
		update_post_meta( $post_id, $M . 'family_slug', $slug );
		update_post_meta( $post_id, $M . 'lang', $lang );
		update_post_meta( $post_id, $M . 'version', $version );
		update_post_meta( $post_id, $M . 'pub_date', $date );
		update_post_meta( $post_id, $M . 'comments', __( 'Published Document', 'technical-document-publisher' ) );
		update_post_meta( $post_id, $M . 'description', $md['description']['text'] ?? '' );
		update_post_meta( $post_id, $M . 'lifecycle', 'draft' );
		Matcher::remember( $post_id, $md );
		update_post_meta( $post_id, $M . 'file_dates', array( 'created' => $md['pdf']['created'] ?? '', 'modified' => $md['pdf']['modified'] ?? '' ) );
		update_post_meta( $post_id, $M . 'match_candidates', isset( $match ) && ! $current && 'language' !== $match['reason'] ? $match['candidates'] : array() );
		update_post_meta( $post_id, $M . 'source_type', 'docx' === $kind ? 'docx' : 'pdf' );
		update_post_meta( $post_id, $M . 'pdf_id', $att_id ); // historical key name: holds the attachment id of the source file (Word or PDF)
		update_post_meta( $post_id, $M . 'pdf_sha256', $job['sha256'] );
		update_post_meta( $post_id, $M . 'job_id', (int) $job['id'] );
		update_post_meta( $post_id, $M . 'review', wp_slash( wp_json_encode( array(
			'reconciliation' => $report,
			'summary' => $ir['summary'] ?? array(), 'flags' => $flags, 'verification' => $ir['verification'] ?? array(),
			'removed' => array_map( function ( $r ) { return array( 'kind' => $r['kind'], 'text' => mb_substr( $r['text'], 0, 200 ), 'pages' => $r['pages'], 'reason' => $r['reason'] ?? '' ); }, $ir['removed'] ),
			'engine'  => $ir['generator'] ?? array(),
		) ) ) );
		foreach ( array( 'category' => $opts['category'] ?? 0, 'classification' => $opts['classification'] ?? 0 ) as $which => $term_id ) {
			$tax = Settings::taxonomies()[ $which ];
			if ( $tax && ! $term_id && $current ) {
				$ids = wp_get_object_terms( $current->ID, $tax, array( 'fields' => 'ids' ) );
				if ( ! is_wp_error( $ids ) ) {
					wp_set_object_terms( $post_id, $ids, $tax );
				}
			} elseif ( $tax && $term_id ) {
				wp_set_object_terms( $post_id, array( (int) $term_id ), $tax );
			}
		}
		if ( $att_id && 'attachment' === get_post_type( $att_id ) && ! wp_get_post_parent_id( $att_id ) ) {
			wp_update_post( array( 'ID' => $att_id, 'post_parent' => $post_id ) );
		}
		do_action( 'wpml_set_element_language_details', array( 'element_id' => $post_id, 'element_type' => 'post_' . $cpt, 'trid' => false, 'language_code' => $lang, 'source_language_code' => null ) );
		wp_set_current_user( (int) $job['user_id'] ?: get_current_user_id() );
		Audit::log( 'draft_created', $post_id, array( 'job' => (int) $job['id'], 'sha256' => $job['sha256'], 'engine' => $ir['generator']['engine'] ?? '', 'coverage' => $ir['verification']['coverage'] ?? null ), 'done', $family, $lang );
		return $post_id;
	}

	public static function parse_date( $s ) {
		$s = trim( $s );
		if ( preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $s, $m ) ) {
			return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $s : '';
		}
		// "5 Μαρτίου 2024", "1η Ιουνίου 2023", "5 March 2024": the month is recognised by the start of its name.
		if ( preg_match( '/^(\d{1,2})(?:η|ης|st|nd|rd|th)?\s+(?:of\s+)?(\p{L}{3,})\.?,?\s+(\d{4})$/u', $s, $m ) ) {
			$name = Matcher::key( $m[2] );
			foreach ( array( array( 'ιαν', 'jan' ), array( 'φεβ', 'φλεβ', 'feb' ), array( 'μαρ', 'mar' ), array( 'απρ', 'apr' ), array( 'μαι', 'may' ), array( 'ιουν', 'jun' ), array( 'ιουλ', 'jul' ), array( 'αυγ', 'aug' ), array( 'σεπ', 'sep' ), array( 'οκτ', 'oct' ), array( 'νοε', 'νοεμ', 'nov' ), array( 'δεκ', 'dec' ) ) as $i => $starts ) {
				foreach ( $starts as $start ) {
					if ( 0 === strpos( $name, $start ) ) {
						return checkdate( $i + 1, (int) $m[1], (int) $m[3] ) ? sprintf( '%04d-%02d-%02d', $m[3], $i + 1, $m[1] ) : '';
					}
				}
			}
		}
		if ( ! preg_match( '#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$#', trim( $s ), $m ) ) {
			return '';
		}
		$y = (int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3];
		return checkdate( (int) $m[2], (int) $m[1], $y ) ? sprintf( '%04d-%02d-%02d', $y, $m[2], $m[1] ) : '';
	}
}
