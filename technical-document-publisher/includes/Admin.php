<?php
namespace TechDocPublisher;

defined( 'ABSPATH' ) || exit;

final class Admin {
	public static function init() {
		foreach ( array( 'post_row_actions', 'page_row_actions' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'version_action' ), 10, 2 );
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'add_option_tdpub_service_secret', array( __CLASS__, 'secret_no_autoload' ) );
		add_action( 'update_option_tdpub_service_secret', array( __CLASS__, 'secret_no_autoload' ) );
		add_action( 'admin_post_tdpub_health_report', array( __CLASS__, 'health_report' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'display_post_states', function ( $s, $p ) {
			if ( Lifecycle::is_managed( $p->ID ) ) {
				$s['tdpub'] = Lifecycle::status_label( $p->ID );
			}
			return $s;
		}, 10, 2 );
	}

	public static function menu() {
		$cpt = Settings::cpt();
		if ( $cpt ) {
			add_submenu_page( 'edit.php?post_type=' . $cpt, __( 'Import document', 'technical-document-publisher' ), __( 'Import document', 'technical-document-publisher' ), Caps::IMPORT, 'tdpub-import', array( __CLASS__, 'import_page' ) );
		}
		add_submenu_page( 'options-general.php', __( 'Technical Documents — System Health', 'technical-document-publisher' ), __( 'Tech Docs Health', 'technical-document-publisher' ), 'manage_options', 'tdpub-health', array( __CLASS__, 'health_page' ) );
		add_options_page( __( 'Technical Document Publisher', 'technical-document-publisher' ), __( 'Technical Documents', 'technical-document-publisher' ), 'manage_options', 'tdpub-settings', array( __CLASS__, 'settings_page' ) );
	}

	public static function health_report() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tdpub_health_report' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'technical-document-publisher' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="tdpub-health-' . gmdate( 'Ymd-His' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( Health::report(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function health_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'technical-document-publisher' ), '', array( 'response' => 403 ) );
		}
		$rows = Health::run( true );
		$sum  = Health::summary( $rows );
		$cls  = array( 'PASS' => 'notice-success', 'WARNING' => 'notice-warning', 'FAIL' => 'notice-error', 'UNVERIFIED' => 'notice-info', 'OPTIONAL' => 'notice-info' );
		echo '<div class="wrap"><h1>' . esc_html__( 'Technical Documents — System Health', 'technical-document-publisher' ) . '</h1>';
		echo '<p role="status">' . esc_html( sprintf( 'PASS %d · WARNING %d · FAIL %d · UNVERIFIED %d · OPTIONAL %d', $sum['PASS'], $sum['WARNING'], $sum['FAIL'], $sum['UNVERIFIED'], $sum['OPTIONAL'] ) ) . '</p>';
		echo '<p>' . esc_html__( 'FAIL on a checkpoint marked "blocks" disables importing/publishing only; the public site is never affected. UNVERIFIED means the check could not be performed here — it is not a pass. OPTIONAL means a feature you may not need (PDF import) is not set up; Word import still works.', 'technical-document-publisher' ) . '</p>';
		echo '<table class="widefat striped tdp-health"><caption class="screen-reader-text">' . esc_html__( 'System Health checks', 'technical-document-publisher' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Area', 'technical-document-publisher' ) . '</th><th scope="col">' . esc_html__( 'Check', 'technical-document-publisher' ) . '</th><th scope="col">' . esc_html__( 'Status', 'technical-document-publisher' ) . '</th><th scope="col">' . esc_html__( 'Detail', 'technical-document-publisher' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr data-check="' . esc_attr( $r['id'] ) . '"><td>' . esc_html( $r['group'] ) . '</td><td>' . esc_html( $r['label'] ) . ( $r['blocks'] ? ' <em>(' . esc_html__( 'blocks import/publish when FAIL', 'technical-document-publisher' ) . ')</em>' : '' ) . '</td><td><strong class="tdp-status-' . esc_attr( strtolower( $r['status'] ) ) . '">' . esc_html( $r['status'] ) . '</strong></td><td>' . esc_html( $r['detail'] ) . ( $r['remedy'] && 'PASS' !== $r['status'] ? '<br><small>' . esc_html( $r['remedy'] ) . '</small>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput
		}
		echo '</tbody></table>';
		echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tdpub_health_report' ), 'tdpub_health_report' ) ) . '">' . esc_html__( 'Download sanitised report (JSON)', 'technical-document-publisher' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'The report contains no credentials, URLs, file paths, e-mail or IP addresses, titles or document content.', 'technical-document-publisher' ) . '</p></div>';
		unset( $cls );
	}

	public static function notices() {
		if ( ! Settings::cpt() && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Technical Document Publisher: no Documents post type was detected. Choose it under Settings → Technical Documents.', 'technical-document-publisher' ) . '</p></div>';
		}
	}

	public static function assets( $hook ) {
		if ( false !== strpos( (string) $hook, 'tdpub' ) || in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_style( 'tdpub-admin', TDPUB_URL . 'assets/css/admin.css', array(), VERSION );
			wp_enqueue_media();
			// The PDF reader is loaded on the import screen only. PDF.js itself is fetched when an import starts.
			$pdf = false !== strpos( (string) $hook, 'tdpub-import' ) && PdfEngine::BROWSER === PdfEngine::active() ? PdfEngine::client_config() : null;
			if ( $pdf ) {
				wp_enqueue_script( 'tdpub-pdf', TDPUB_URL . 'assets/pdf/client.js', array(), substr( PdfEngine::assets()['files']['client.js'] ?? VERSION, 0, 12 ), true );
			}
			wp_enqueue_script( 'tdpub-admin', TDPUB_URL . 'assets/js/admin.js', $pdf ? array( 'tdpub-pdf' ) : array(), VERSION, true );
			wp_localize_script( 'tdpub-admin', 'TDPUB', array(
				'pdf' => $pdf,
				'refresh' => esc_url_raw( admin_url( 'admin-ajax.php?action=rest-nonce' ) ),
				'maxBytes' => min( wp_max_upload_size(), (int) Settings::get( 'max_upload_mb' ) * MB_IN_BYTES ),
				'rest' => esc_url_raw( rest_url( Rest::NS ) ), 'nonce' => wp_create_nonce( 'wp_rest' ),
				'i18n' => array( 'unsaved' => __( 'You have changes that are not saved. Save the draft first, then publish.', 'technical-document-publisher' ), 'headings' => __( 'First compare the headings with the original and tick the confirmation above.', 'technical-document-publisher' ), 'expired' => __( 'Your session has ended. Sign in again and reload this page.', 'technical-document-publisher' ), 'unexpected' => __( 'The server gave an unexpected answer. Check the list of recent imports before trying again.', 'technical-document-publisher' ), 'one' => __( 'Choose one file at a time.', 'technical-document-publisher' ), 'type' => __( 'Choose a Word (.docx) or PDF (.pdf) file.', 'technical-document-publisher' ), 'size' => __( 'The file is empty or larger than the upload limit.', 'technical-document-publisher' ), 'first' => __( 'Choose a Word or PDF file first.', 'technical-document-publisher' ), 'preview' => __( 'Preview', 'technical-document-publisher' ), 'cancelled' => __( 'The import was cancelled. Nothing was saved.', 'technical-document-publisher' ), 'slow' => __( 'This is taking longer than expected. Check the list of recent imports later.', 'technical-document-publisher' ), 'validating' => __( 'Validating document…', 'technical-document-publisher' ), 'reading' => __( 'Reading document…', 'technical-document-publisher' ), 'extracting' => __( 'Extracting text…', 'technical-document-publisher' ), 'sections' => __( 'Identifying sections…', 'technical-document-publisher' ), 'preparing' => __( 'Preparing publication…', 'technical-document-publisher' ), 'checking' => __( 'Checking previous versions and creating draft…', 'technical-document-publisher' ), 'unsupported' => PdfEngine::errors()['UNSUPPORTED_BROWSER'], 'queued' => __( 'Queued…', 'technical-document-publisher' ), 'running' => __( 'Converting…', 'technical-document-publisher' ), 'succeeded' => __( 'Ready for review. A draft was created.', 'technical-document-publisher' ), 'failed' => __( 'Failed', 'technical-document-publisher' ), 'open' => __( 'Open draft for review', 'technical-document-publisher' ), 'pick' => __( 'Choose a Word or PDF file from the Media Library', 'technical-document-publisher' ), 'saveFirst' => __( 'Save your draft and reload this page to confirm the new version number.', 'technical-document-publisher' ), 'publishing' => __( 'Publishing…', 'technical-document-publisher' ), 'published' => __( 'Published.', 'technical-document-publisher' ), 'confirm' => __( 'Publish the saved version? Lower version numbers go into history. A newer version replaces the current page.', 'technical-document-publisher' ) ),
			) );
		}
	}

	/* ---------- settings ---------- */
	public static function register_settings() {
		register_setting( 'tdpub', Settings::OPT, array( 'sanitize_callback' => array( Settings::class, 'sanitize' ) ) );
		register_setting( 'tdpub', 'tdpub_service_secret', array( 'sanitize_callback' => function ( $v ) {
			$v = trim( (string) $v );
			return '' === $v ? get_option( 'tdpub_service_secret', '' ) : $v;
		} ) );
	}

	/** Keep the converter secret out of the shared autoload cache. */
	public static function secret_no_autoload() {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( 'tdpub_service_secret', false );
		} else {
			global $wpdb;
			$wpdb->update( $wpdb->options, array( 'autoload' => 'no' ), array( 'option_name' => 'tdpub_service_secret' ) );
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	public static function settings_page() {
		if ( ! Caps::can_manage() ) {
			wp_die( esc_html__( 'Not allowed.', 'technical-document-publisher' ), 403 );
		}
		$s = Settings::all();
		$f = function ( $k, $label, $type = 'text', $help = '' ) use ( $s ) {
			printf( '<tr><th scope="row"><label for="f-%1$s">%2$s</label></th><td><input id="f-%1$s" type="%3$s" name="%4$s[%1$s]" value="%5$s" class="regular-text">%6$s</td></tr>', esc_attr( $k ), esc_html( $label ), esc_attr( $type ), esc_attr( Settings::OPT ), esc_attr( $s[ $k ] ), $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ); // phpcs:ignore
		};
		$pdf = PdfEngine::status();
		echo '<div class="wrap"><h1>' . esc_html__( 'Technical Document Publisher', 'technical-document-publisher' ) . '</h1>';
		echo '<h2>' . esc_html__( 'Word (.docx) import', 'technical-document-publisher' ) . '</h2><p>' . esc_html__( 'Ready. Word files are read directly by WordPress and need no extra software.', 'technical-document-publisher' ) . '</p>';
		echo '<h2 id="tdp-pdf-heading">' . esc_html__( 'PDF conversion', 'technical-document-publisher' ) . '</h2><table class="widefat striped" id="tdp-pdf-status" aria-labelledby="tdp-pdf-heading"><tbody>';
		foreach ( array(
			__( 'Status', 'technical-document-publisher' ) => $pdf['ok'] ? __( 'Available', 'technical-document-publisher' ) : __( 'Not available', 'technical-document-publisher' ),
			__( 'Engine', 'technical-document-publisher' ) => $pdf['label'],
			__( 'External service required', 'technical-document-publisher' ) => $pdf['external'] ? __( 'Yes', 'technical-document-publisher' ) : __( 'No', 'technical-document-publisher' ),
			__( 'Details', 'technical-document-publisher' ) => $pdf['detail'],
		) as $name => $value ) {
			echo '<tr><th scope="row">' . esc_html( $name ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table><form method="post" action="options.php">';
		settings_fields( 'tdpub' );
		echo '<table class="form-table" role="presentation">';
		$f( 'cpt', __( 'Documents post type slug', 'technical-document-publisher' ), 'text', sprintf( /* translators: %s: slug */ __( 'Detected: %s. Leave blank to auto-detect.', 'technical-document-publisher' ), Settings::cpt() ?: '—' ) );
		$f( 'tax_category', __( 'Category taxonomy', 'technical-document-publisher' ), 'text', __( 'Shown after the date. Blank = first taxonomy of the post type.', 'technical-document-publisher' ) );
		$f( 'tax_class', __( 'Classification taxonomy', 'technical-document-publisher' ), 'text', __( 'Blank = second taxonomy of the post type.', 'technical-document-publisher' ) );
		echo '<tr><th scope="row"><label for="f-pdf_engine">' . esc_html__( 'PDF conversion engine', 'technical-document-publisher' ) . '</label></th><td><select id="f-pdf_engine" aria-describedby="f-pdf_engine-help" name="' . esc_attr( Settings::OPT ) . '[pdf_engine]">';
		foreach ( array(
			'auto'    => __( 'Automatic', 'technical-document-publisher' ),
			'browser' => __( 'Browser (PDF.js)', 'technical-document-publisher' ),
			'cli'     => __( 'Server (Python)', 'technical-document-publisher' ),
			'http'    => __( 'HTTP conversion service', 'technical-document-publisher' ),
		) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['pdf_engine'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select><p class="description" id="f-pdf_engine-help">' . esc_html__( 'Automatic keeps a server converter that is already set up and uses the browser where none is, for example in WordPress Playground. Documents leave this site only with the HTTP conversion service.', 'technical-document-publisher' ) . '</p><input type="hidden" name="' . esc_attr( Settings::OPT ) . '[transport]" value="' . esc_attr( $s['transport'] ) . '"></td></tr>';
		$f( 'python_bin', __( 'Python binary (CLI)', 'technical-document-publisher' ), 'text', __( 'Absolute path to the interpreter that has the converter requirements installed.', 'technical-document-publisher' ) );
		$f( 'service_url', __( 'Service URL (HTTP)', 'technical-document-publisher' ), 'url' );
		echo '<tr><th scope="row"><label for="f-secret">' . esc_html__( 'Service shared secret (HTTP)', 'technical-document-publisher' ) . '</label></th><td><input id="f-secret" type="password" name="tdpub_service_secret" value="" autocomplete="new-password" class="regular-text"><p class="description">' . esc_html( Settings::secret() ? __( 'A secret is stored. Leave blank to keep it. Prefer defining TDPUB_SERVICE_SECRET in wp-config.php.', 'technical-document-publisher' ) : __( 'Not set. Prefer defining TDPUB_SERVICE_SECRET in wp-config.php.', 'technical-document-publisher' ) ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="f-engine">' . esc_html__( 'Engine', 'technical-document-publisher' ) . '</label></th><td><select id="f-engine" name="' . esc_attr( Settings::OPT ) . '[engine]">';
		foreach ( array( 'auto' => 'Auto (Docling if installed, else native)', 'docling' => 'Docling', 'native' => 'Native (pdfplumber)' ) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['engine'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		$f( 'max_upload_mb', __( 'Max file size (MB)', 'technical-document-publisher' ), 'number' );
		$f( 'max_pages', __( 'Max pages', 'technical-document-publisher' ), 'number' );
		$f( 'timeout', __( 'Conversion timeout (seconds)', 'technical-document-publisher' ), 'number' );
		$f( 'max_attempts', __( 'Max attempts for transient failures', 'technical-document-publisher' ), 'number' );
		$f( 'toc_min', __( 'TOC first heading level', 'technical-document-publisher' ), 'number' );
		$f( 'toc_max', __( 'TOC last heading level', 'technical-document-publisher' ), 'number' );
		$f( 'family_base', __( 'Stable document URL base', 'technical-document-publisher' ), 'text', __( 'Changing this changes every authoritative document URL. Do not change after publication.', 'technical-document-publisher' ) );
		$f( 'archive_label', __( 'Breadcrumb label (when no category)', 'technical-document-publisher' ) );
		echo '</table>';
		submit_button();
		echo '</form></div>';
	}

	/* ---------- import page ---------- */
	public static function languages() {
		$langs = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( is_array( $langs ) && $langs ) {
			$out = array();
			foreach ( $langs as $code => $l ) {
				$out[ $code ] = $l['native_name'] ?? $code;
			}
			return $out;
		}
		return array( 'en' => 'English', 'el' => 'Ελληνικά' );
	}

	public static function version_action( $actions, $post ) {
		if ( 'publish' === $post->post_status && 'current' === Lifecycle::meta( $post->ID, 'lifecycle' ) && Lifecycle::is_managed( $post->ID ) && Caps::can_import() && current_user_can( 'edit_post', $post->ID ) ) {
			$url = add_query_arg( array( 'post_type' => Settings::cpt(), 'page' => 'tdpub-import', 'replace' => $post->ID ), admin_url( 'edit.php' ) );
			$actions['tdpub_update'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Upload new version', 'technical-document-publisher' ) . '</a>';
		}
		return $actions;
	}

	public static function import_page() {
		if ( ! Caps::can_import() ) {
			wp_die( esc_html__( 'Not allowed.', 'technical-document-publisher' ), 403 );
		}
		$tx   = Settings::taxonomies();
		$target = absint( $_GET['replace'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preselection.
		if ( $target && ( ! Lifecycle::is_managed( $target ) || 'current' !== Lifecycle::meta( $target, 'lifecycle' ) || 'publish' !== get_post_status( $target ) || ! current_user_can( 'edit_post', $target ) ) ) {
			wp_die( esc_html__( 'Open the current document and choose Upload new version again.', 'technical-document-publisher' ) );
		}
		$docs = get_posts( array( 'post_type' => Settings::cpt(), 'post_status' => 'publish', 'numberposts' => 200, 'meta_query' => array( array( 'key' => Lifecycle::M . 'lifecycle', 'value' => 'current' ) ), 'suppress_filters' => true ) ); // phpcs:ignore
		if ( $target ) {
			$docs = array( get_post( $target ) );
			echo '<h2>' . esc_html__( 'Updating', 'technical-document-publisher' ) . ' ' . esc_html( get_the_title( $target ) ) . '</h2>';
		}
		echo '<div class="wrap tdpub-admin"><h1>' . esc_html__( 'Import technical document from Word or PDF', 'technical-document-publisher' ) . '</h1>';
		echo '<p>' . esc_html__( 'A Word (.docx) file is converted into an editable draft with no extra software. A PDF file is converted too. Nothing is published until you review the draft and publish it.', 'technical-document-publisher' ) . '</p>';
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Use the Word file if you have it.', 'technical-document-publisher' ) . '</strong> ' . esc_html__( 'Word files with heading styles give the best contents list. Headings from a PDF are only a proposal: you must check and confirm them before you can publish.', 'technical-document-publisher' ) . '</p></div>';
		$pdf = PdfEngine::status();
		echo '<p class="tdp-engine"><strong>' . esc_html__( 'PDF conversion', 'technical-document-publisher' ) . ':</strong> ' . esc_html( $pdf['ok'] ? __( 'Available', 'technical-document-publisher' ) : __( 'Not available', 'technical-document-publisher' ) ) . ' · ' . esc_html( $pdf['label'] ) . ( $pdf['ok'] ? '' : ' · ' . esc_html( $pdf['detail'] ) ) . '</p>';
		echo '<form id="tdpub-import" class="tdpub-form" enctype="multipart/form-data" novalidate><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="tdp-file">' . esc_html__( 'Word or PDF file', 'technical-document-publisher' ) . '</label></th><td><div id="tdp-drop"><strong>' . esc_html__( 'Drop one DOCX or PDF here to create a draft immediately', 'technical-document-publisher' ) . '</strong><p>' . esc_html__( 'Set options below before dropping, or browse and select Start import.', 'technical-document-publisher' ) . ' ' . esc_html( size_format( min( wp_max_upload_size(), (int) Settings::get( 'max_upload_mb' ) * MB_IN_BYTES ) ) ) . '</p><input type="file" id="tdp-file" accept=".docx,.pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/pdf"> <button type="button" class="button" id="tdp-pick">' . esc_html__( 'Choose from Media Library', 'technical-document-publisher' ) . '</button> <span id="tdp-picked" aria-live="polite"></span><input type="hidden" id="tdp-att" value=""></div></td></tr>';
		echo '<tr><th scope="row"><label for="tdp-lang">' . esc_html__( 'Document language', 'technical-document-publisher' ) . '</label></th><td><select id="tdp-lang"><option value="">' . esc_html__( 'Detect automatically', 'technical-document-publisher' ) . '</option>';
		foreach ( self::languages() as $c => $n ) {
			echo '<option value="' . esc_attr( $c ) . '"' . selected( $target ? Lifecycle::meta( $target, 'lang' ) : '', $c, false ) . '>' . esc_html( $n ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="tdp-fam">' . esc_html__( 'Which document?', 'technical-document-publisher' ) . '</label></th><td><select id="tdp-fam"><option value="auto">' . esc_html__( 'Match by title and language', 'technical-document-publisher' ) . '</option><option value="">' . esc_html__( 'New document', 'technical-document-publisher' ) . '</option>';
		foreach ( $docs as $d ) {
			echo '<option value="' . esc_attr( Lifecycle::meta( $d->ID, 'family_id' ) ) . '"' . selected( $target, $d->ID, false ) . '>' . esc_html( sprintf( '%s — v%s (%s)', $d->post_title, Lifecycle::meta( $d->ID, 'version' ), Lifecycle::meta( $d->ID, 'lang' ) ) ) . '</option>';
		}
		echo '</select><p class="description">' . esc_html__( 'One exact match creates a version of that document. Otherwise you get a separate draft. Choose New document to keep similar titles separate.', 'technical-document-publisher' ) . '</p></td></tr>';
		foreach ( array( 'category' => __( 'Category', 'technical-document-publisher' ), 'classification' => __( 'Classification', 'technical-document-publisher' ) ) as $k => $label ) {
			if ( $tx[ $k ] ) {
				echo '<tr><th scope="row"><label for="tdp-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td>' . wp_dropdown_categories( array( 'taxonomy' => $tx[ $k ], 'hide_empty' => 0, 'show_option_none' => '—', 'option_none_value' => 0, 'name' => $k, 'id' => 'tdp-' . $k, 'echo' => 0, 'hierarchical' => 1 ) ) . '</td></tr>'; // phpcs:ignore
			}
		}
		echo '</table><p><button type="submit" class="button button-primary" id="tdp-go">' . esc_html__( 'Start import', 'technical-document-publisher' ) . '</button></p></form>';
		echo '<div id="tdp-status" role="status" aria-live="polite" class="tdp-status"></div>';
		echo '<p class="tdp-run"><progress id="tdp-progress" aria-label="' . esc_attr__( 'Import progress', 'technical-document-publisher' ) . '" max="6" value="0" hidden></progress> <button type="button" class="button" id="tdp-cancel" hidden>' . esc_html__( 'Cancel import', 'technical-document-publisher' ) . '</button> <button type="button" class="button" id="tdp-retry" hidden>' . esc_html__( 'Try again', 'technical-document-publisher' ) . '</button></p>';
		echo '<h2>' . esc_html__( 'Recent imports', 'technical-document-publisher' ) . '</h2><table class="widefat striped"><thead><tr><th>#</th><th>' . esc_html__( 'Status', 'technical-document-publisher' ) . '</th><th>' . esc_html__( 'Language', 'technical-document-publisher' ) . '</th><th>' . esc_html__( 'Message', 'technical-document-publisher' ) . '</th><th>' . esc_html__( 'Draft', 'technical-document-publisher' ) . '</th></tr></thead><tbody>';
		foreach ( Jobs::recent( 20, current_user_can( 'edit_others_posts' ) ? 0 : get_current_user_id() ) as $j ) {
			$link = $j['post_id'] ? '<a href="' . esc_url( get_edit_post_link( (int) $j['post_id'], 'raw' ) ) . '">' . esc_html__( 'Review', 'technical-document-publisher' ) . '</a>' : '';
			echo '<tr><td>' . (int) $j['id'] . '</td><td>' . esc_html( self::job_status( $j['status'] ) ) . '</td><td>' . esc_html( $j['lang'] ) . '</td><td>' . esc_html( (string) $j['message'] ) . '</td><td>' . $link . '</td></tr>'; // phpcs:ignore
		}
		echo '</tbody></table></div>';
	}

	private static function job_status( $s ) {
		$t = array(
			'queued'    => __( 'Queued', 'technical-document-publisher' ),
			'waiting'   => __( 'Being read in the browser', 'technical-document-publisher' ),
			'running'   => __( 'Running', 'technical-document-publisher' ),
			'succeeded' => __( 'Draft created', 'technical-document-publisher' ),
			'failed'    => __( 'Failed', 'technical-document-publisher' ),
			'cancelled' => __( 'Cancelled', 'technical-document-publisher' ),
		);
		return $t[ $s ] ?? $s;
	}

	private static function element( $name ) {
		$t = array(
			'heading'   => __( 'Headings', 'technical-document-publisher' ),
			'paragraph' => __( 'Paragraphs', 'technical-document-publisher' ),
			'list'      => __( 'Lists', 'technical-document-publisher' ),
			'table'     => __( 'Tables', 'technical-document-publisher' ),
			'image'     => __( 'Pictures', 'technical-document-publisher' ),
			'footnote'  => __( 'Footnotes', 'technical-document-publisher' ),
			'cell'      => __( 'Table cells', 'technical-document-publisher' ),
			'link'      => __( 'Links', 'technical-document-publisher' ),
		);
		return $t[ $name ] ?? $name;
	}

	private static function severity( $level ) {
		$t = array(
			'error'   => __( 'Problem', 'technical-document-publisher' ),
			'warning' => __( 'Check', 'technical-document-publisher' ),
			'info'    => __( 'Note', 'technical-document-publisher' ),
		);
		return $t[ $level ] ?? $level;
	}

	private static function event( $name ) {
		$t = array(
			'import_queued'          => __( 'Import started', 'technical-document-publisher' ),
			'draft_created'          => __( 'Draft created', 'technical-document-publisher' ),
			'import_failed'          => __( 'Import failed', 'technical-document-publisher' ),
			'version_attached'       => __( 'Joined to a published document', 'technical-document-publisher' ),
			'lifecycle_publish'      => __( 'Published', 'technical-document-publisher' ),
			'version_superseded'     => __( 'Moved to version history', 'technical-document-publisher' ),
			'version_archived'       => __( 'Added to version history', 'technical-document-publisher' ),
			'version_withdrawn'      => __( 'Withdrawn', 'technical-document-publisher' ),
			'headings_reviewed'      => __( 'Headings confirmed', 'technical-document-publisher' ),
			'publish_denied'         => __( 'Publication refused', 'technical-document-publisher' ),
			'headings_reset'         => __( 'Headings must be confirmed again', 'technical-document-publisher' ),
			'sources_secured'        => __( 'Earlier files made private', 'technical-document-publisher' ),
			'source_move_failed'     => __( 'A source file could not be moved', 'technical-document-publisher' ),
			'media_relocated'        => __( 'File moved', 'technical-document-publisher' ),
			'private_files_migrated' => __( 'Private files moved', 'technical-document-publisher' ),
		);
		return $t[ $name ] ?? $name;
	}

	private static function page( $numbers ) {
		return sprintf( /* translators: %s: page number or numbers */ __( 'page %s', 'technical-document-publisher' ), $numbers );
	}

	/* ---------- document meta box ---------- */
	public static function metabox() {
		$cpt = Settings::cpt();
		if ( $cpt ) {
			add_meta_box( 'tdpub', __( 'Document details and conversion review', 'technical-document-publisher' ), array( __CLASS__, 'render_box' ), $cpt, 'normal', 'high' );
		}
	}

	public static function render_box( $post ) {
		if ( ! Lifecycle::is_managed( $post->ID ) ) {
			echo '<p>' . esc_html__( 'This document was not created by the document importer and uses the standard theme template.', 'technical-document-publisher' ) . '</p>';
			return;
		}
		wp_nonce_field( 'tdpub_save_' . $post->ID, 'tdpub_nonce' );
		$m = function ( $k ) use ( $post ) {
			return Lifecycle::meta( $post->ID, $k );
		};
		echo '<div class="tdpub-admin">';
		$base = (int) $m( 'base_id' );
		$older = $base && 'draft' === $m( 'lifecycle' ) && Lifecycle::is_older( $post->ID, $base );
		echo '<p><strong>' . esc_html( Lifecycle::status_label( $post->ID ) ) . '</strong> · ' . esc_html( $m( 'lang' ) ) . '</p>';
		if ( 'draft' === $m( 'lifecycle' ) ) {
			if ( $base ) {
				echo '<p><strong>' . esc_html( get_the_title( $base ) ) . ' · ' . esc_html( Lifecycle::meta( $base, 'version' ) ) . '</strong></p>';
				echo '<p>' . esc_html( $older ? __( 'This older edition will appear in version history. The current page will stay live.', 'technical-document-publisher' ) : __( 'Publishing replaces this page and moves its previous version into history.', 'technical-document-publisher' ) ) . '</p>';
				echo '<p>' . esc_html__( 'Save any changes to the version number before publishing.', 'technical-document-publisher' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'This is a separate document. Publishing it will leave existing pages unchanged.', 'technical-document-publisher' ) . '</p>';
				$near = array_filter( array_map( 'get_post', array_map( 'intval', (array) $m( 'match_candidates' ) ) ), static function ( $p ) {
					return $p && 'current' === Lifecycle::meta( $p->ID, 'lifecycle' );
				} );
				if ( $near ) {
					echo '<p><label>' . esc_html__( 'Is this an edition of a published document?', 'technical-document-publisher' ) . ' <select name="tdpub_attach"><option value="0">' . esc_html__( 'No, keep it separate', 'technical-document-publisher' ) . '</option>';
					foreach ( $near as $p ) {
						echo '<option value="' . (int) $p->ID . '">' . esc_html( sprintf( '%s — v%s', $p->post_title, Lifecycle::meta( $p->ID, 'version' ) ) ) . '</option>';
					}
					echo '</select></label> ' . esc_html__( 'Save the draft to apply this.', 'technical-document-publisher' ) . '</p>';
				}
			}
		}
		echo '<details><summary>' . esc_html__( 'Preview summary for version history', 'technical-document-publisher' ) . '</summary><p>' . esc_html( Summary::for_post( $post ) ) . '</p></details>';
		echo '<p><label>' . esc_html__( 'Version', 'technical-document-publisher' ) . ' <input type="text" name="tdpub_version" value="' . esc_attr( $m( 'version' ) ) . '" pattern="[0-9A-Za-z.\-]{1,20}" size="10"></label> ';
		echo '<label>' . esc_html__( 'Official publication date', 'technical-document-publisher' ) . ' <input type="date" name="tdpub_pub_date" value="' . esc_attr( $m( 'pub_date' ) ) . '"></label></p>';
		$info  = array();
		$dates = (array) $m( 'file_dates' );
		if ( $m( 'identifier' ) ) {
			$info[] = __( 'Identifier in the document', 'technical-document-publisher' ) . ': ' . $m( 'identifier' );
		}
		if ( $m( 'authority' ) ) {
			$info[] = __( 'Issuing authority in the document', 'technical-document-publisher' ) . ': ' . $m( 'authority' );
		}
		if ( ! empty( $dates['created'] ) ) {
			$info[] = __( 'PDF file created (not the official date)', 'technical-document-publisher' ) . ': ' . $dates['created'];
		}
		if ( ! empty( $dates['modified'] ) ) {
			$info[] = __( 'PDF file changed (not the official date)', 'technical-document-publisher' ) . ': ' . $dates['modified'];
		}
		$info[] = __( 'Uploaded to this site', 'technical-document-publisher' ) . ': ' . get_the_date( 'Y-m-d', $post );
		echo '<p class="description">' . esc_html( implode( ' · ', $info ) ) . '</p>';
		echo '<p><label>' . esc_html__( 'Comments (publication table)', 'technical-document-publisher' ) . '<br><input type="text" class="large-text" name="tdpub_comments" value="' . esc_attr( $m( 'comments' ) ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'Description (italic block under the title)', 'technical-document-publisher' ) . '<br><textarea class="large-text" rows="2" name="tdpub_description">' . esc_textarea( $m( 'description' ) ) . '</textarea></label></p>';
		$pdf = (int) $m( 'pdf_id' );
		if ( $pdf ) {
			echo '<p>' . esc_html__( 'Original document:', 'technical-document-publisher' ) . ' <a href="' . esc_url( 'publish' === $post->post_status ? wp_get_attachment_url( $pdf ) : Media::download_url( $post->ID ) ) . '">' . esc_html( basename( get_attached_file( $pdf ) ) ) . '</a> · SHA-256 <code>' . esc_html( substr( $m( 'pdf_sha256' ), 0, 16 ) ) . '…</code></p>';
		}
		if ( Lifecycle::needs_heading_review( $post->ID ) || ( $m( 'headings_reviewed' ) && ! $m( 'published_gmt' ) ) ) {
			echo '<input type="hidden" name="tdpub_headings_epoch" id="tdp-headings-epoch" value="' . (int) Lifecycle::heading_epoch( $post->ID ) . '">';
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Check the headings of this PDF', 'technical-document-publisher' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'A PDF usually does not say which lines are headings, so the headings in this draft are a proposal. Many headings can be wrong or missing. Compare every heading and its level with the original before you publish.', 'technical-document-publisher' ) . '</p>';
			echo '<p><input type="hidden" name="tdpub_headings_shown" value="1"><label><input type="checkbox" id="tdp-headings" name="tdpub_headings" value="1"' . checked( (bool) $m( 'headings_reviewed' ), true, false ) . '> ' . esc_html__( 'I compared all headings and their levels with the original and corrected them.', 'technical-document-publisher' ) . '</label></p></div>';
		}
		if ( 'current' !== $m( 'lifecycle' ) && Caps::can_publish( $post->ID ) ) {
			echo '<p><button type="button" class="button button-primary" id="tdp-publish" data-version="' . esc_attr( $m( 'version' ) ) . '" data-id="' . (int) $post->ID . '">' . esc_html( $older ? __( 'Add to version history', 'technical-document-publisher' ) : __( 'Publish as current version', 'technical-document-publisher' ) ) . '</button> <span id="tdp-publish-status" role="status" aria-live="polite"></span></p>';
		}
		$rev = json_decode( (string) $m( 'review' ), true );
		if ( $rev ) {
			$cov = $rev['verification']['coverage'] ?? null;
			echo '<h3>' . esc_html__( 'Conversion review', 'technical-document-publisher' ) . '</h3><p>' . esc_html( sprintf( /* translators: 1: converter name 2: percentage */ __( 'Read with: %1$s · text carried over: %2$s', 'technical-document-publisher' ), 'browser-pdfjs' === ( $rev['engine']['engine'] ?? '' ) ? __( 'Browser (PDF.js)', 'technical-document-publisher' ) : ( $rev['engine']['engine'] ?? '?' ), null === $cov ? '—' : round( $cov * 100, 2 ) . '%' ) ) . '</p>';
			if ( ! empty( $rev['reconciliation'] ) ) {
				$report = $rev['reconciliation'];
				echo '<details open><summary>' . esc_html__( 'Structure at import', 'technical-document-publisher' ) . '</summary>';
				echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Element', 'technical-document-publisher' ) . '</th><th>' . esc_html__( 'Extracted', 'technical-document-publisher' ) . '</th><th>' . esc_html__( 'Saved', 'technical-document-publisher' ) . '</th></tr></thead><tbody>';
				foreach ( $report['extracted'] as $name => $count ) {
					printf( '<tr><th scope="row">%s</th><td>%d</td><td>%d</td></tr>', esc_html( self::element( $name ) ), (int) $count, (int) $report['saved'][ $name ] );
				}
				echo '</tbody></table><p>' . esc_html( $report['text_ok'] ? __( 'Compiled text matches the initial saved draft.', 'technical-document-publisher' ) : __( 'Text changed when the draft was saved.', 'technical-document-publisher' ) ) . '</p></details>';
			}
			if ( ! empty( $rev['flags'] ) ) {
				echo '<ul class="tdp-flags">';
				foreach ( $rev['flags'] as $f ) {
					printf( '<li class="sev-%s" data-code="%s"><strong>%s</strong>%s — %s</li>', esc_attr( $f['severity'] ), esc_attr( $f['code'] ), esc_html( self::severity( $f['severity'] ) ), isset( $f['page'] ) && '' !== (string) $f['page'] ? ', ' . esc_html( self::page( $f['page'] ) ) : '', esc_html( $f['message'] ) );
				}
				echo '</ul>';
			}
			if ( ! empty( $rev['removed'] ) ) {
				echo '<details><summary>' . esc_html__( 'Content not copied into the body (recorded, not lost)', 'technical-document-publisher' ) . '</summary><ul>';
				foreach ( $rev['removed'] as $r ) {
					echo '<li>' . ( $r['pages'] ? esc_html( self::page( implode( ', ', $r['pages'] ) ) ) . ': ' : '' ) . esc_html( $r['text'] ) . '</li>';
				}
				echo '</ul></details>';
			}
		}
		echo '<h3>' . esc_html__( 'Audit trail', 'technical-document-publisher' ) . '</h3><ul>';
		foreach ( Audit::recent( 15, $post->ID ) as $a ) {
			echo '<li>' . esc_html( get_date_from_gmt( $a['created_gmt'], 'Y-m-d H:i' ) . ' — ' . self::event( $a['event'] ) . ' (' . ( get_the_author_meta( 'display_name', (int) $a['user_id'] ) ?: '—' ) . ')' ) . '</li>';
		}
		echo '</ul></div>';
	}

	public static function save_meta( $post_id, $post ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || ! isset( $_POST['tdpub_nonce'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tdpub_nonce'] ) ), 'tdpub_save_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) || ! Lifecycle::is_managed( $post_id ) ) {
			return;
		}
		$v = sanitize_text_field( wp_unslash( $_POST['tdpub_version'] ?? '' ) );
		if ( preg_match( '/^[0-9A-Za-z.\-]{1,20}$/', $v ) ) {
			update_post_meta( $post_id, Lifecycle::M . 'version', $v );
		}
		$d = sanitize_text_field( wp_unslash( $_POST['tdpub_pub_date'] ?? '' ) );
		if ( '' === $d ) {
			update_post_meta( $post_id, Lifecycle::M . 'pub_date', '' );
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) && checkdate( (int) substr( $d, 5, 2 ), (int) substr( $d, 8, 2 ), (int) substr( $d, 0, 4 ) ) ) {
			update_post_meta( $post_id, Lifecycle::M . 'pub_date', $d );
		}
		if ( ! empty( $_POST['tdpub_headings_shown'] ) ) {
			Lifecycle::set_heading_review( $post_id, ! empty( $_POST['tdpub_headings'] ), absint( $_POST['tdpub_headings_epoch'] ?? 0 ) );
		}
		if ( ! empty( $_POST['tdpub_attach'] ) ) {
			Matcher::attach( $post_id, absint( $_POST['tdpub_attach'] ) );
		}
		update_post_meta( $post_id, Lifecycle::M . 'comments', sanitize_text_field( wp_unslash( $_POST['tdpub_comments'] ?? '' ) ) );
		update_post_meta( $post_id, Lifecycle::M . 'description', sanitize_textarea_field( wp_unslash( $_POST['tdpub_description'] ?? '' ) ) );
	}
}
