<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end labels follow the DOCUMENT's language, not the site locale.
 * (gettext picks one language per request from the site/user locale; a bilingual site publishes Greek and English documents side by side,
 * so each page must choose its own chrome.) en and el are built in; other languages fall back to gettext, and the
 * `tdpub_labels` filter lets a site add or override any language without editing the plugin.
 */
final class Labels {
	private static function table() {
		return apply_filters( 'tdpub_labels', array(
			'en' => array(
				'breadcrumb'  => 'Breadcrumb',
				'superseded'  => 'This version of the document has been superseded.',
				'view_current' => 'View the current version',
				'version'     => 'Version %s',
				'pub_details' => 'Publication details',
				'col_version' => 'Version',
				'col_date'    => 'Date',
				'col_comments' => 'Comments',
				'comments_default' => 'Published Document',
				'download'    => 'Download the original PDF',
				'download_docx' => 'Download the original Word document',
				'history'     => 'Version history',
				'no_history'  => 'There are no previous versions of this document.',
				'toc'         => 'Table of contents',
				'hist_item'   => 'Version %1$s (%2$s)',
			),
			'el' => array(
				'breadcrumb'  => 'Διαδρομή πλοήγησης',
				'superseded'  => 'Αυτή η έκδοση του εγγράφου έχει αντικατασταθεί.',
				'view_current' => 'Προβολή της τρέχουσας έκδοσης',
				'version'     => 'Έκδοση %s',
				'pub_details' => 'Στοιχεία δημοσίευσης',
				'col_version' => 'Έκδοση',
				'col_date'    => 'Ημερομηνία',
				'col_comments' => 'Σχόλια',
				'comments_default' => 'Δημοσιευμένο έγγραφο',
				'download'    => 'Λήψη του πρωτότυπου PDF',
				'download_docx' => 'Λήψη του πρωτότυπου εγγράφου Word',
				'history'     => 'Ιστορικό εκδόσεων',
				'no_history'  => 'Δεν υπάρχουν προηγούμενες εκδόσεις αυτού του εγγράφου.',
				'toc'         => 'Πίνακας περιεχομένων',
				'hist_item'   => 'Έκδοση %1$s (%2$s)',
			),
		) );
	}

	/** @param string $key label key; extra args are sprintf() arguments. */
	public static function get( $key, $lang, ...$args ) {
		$t   = self::table();
		$lang = strtolower( substr( (string) $lang, 0, 2 ) );
		$s   = $t[ $lang ][ $key ] ?? $t['en'][ $key ] ?? $key;
		if ( ! isset( $t[ $lang ] ) ) {
			$s = __( $s, 'technical-document-publisher' ); // phpcs:ignore WordPress.WP.I18n -- English source strings, translated by the site locale
		}
		return $args ? vsprintf( $s, $args ) : $s;
	}
}
