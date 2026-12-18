<?php
/**
 * Template B — Technical Document (fixed). Header/navigation/footer come from the active theme.
 * Order: breadcrumbs, title, date|category|classification, two columns [hr, description+version, publication table,
 * inline TOC, body, original document] | [hr, Version history].
 */
defined( 'ABSPATH' ) || exit;

use TechDocPublisher\Frontend;
use TechDocPublisher\Labels;

$is_block = function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
if ( $is_block ) {
	// Render template parts before wp_head() so their script modules enter the import map.
	$tdpub_header = do_blocks( '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->' );
	$tdpub_footer = do_blocks( '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->' );
	?><!DOCTYPE html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo( 'charset' ); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_head(); ?></head><body <?php body_class(); ?>><?php wp_body_open(); ?>
	<?php echo $tdpub_header; // phpcs:ignore WordPress.Security.EscapeOutput
} else {
	get_header();
}
while ( have_posts() ) :
	the_post();
	$v = Frontend::view( get_post() );
	$native = apply_filters( 'tdpub_use_govcy', wp_style_is( 'govcy-cms-css', 'enqueued' ) || wp_style_is( 'govcy-cms-css', 'done' ) );
	$classes = static function ( $fallback, $govcy ) use ( $native ) {
		return $native ? $govcy : $fallback;
	};
	?>
<main id="tdpub-main" class="<?php echo esc_attr( $classes( 'tdpub', 'tdpub-govcy govcy-container govcy-mb-10' ) ); ?>" lang="<?php echo esc_attr( $v['lang'] ); ?>" data-lifecycle="<?php echo esc_attr( $v['lifecycle'] ); ?>">
	<nav class="<?php echo esc_attr( $classes( 'tdpub__crumbs', 'tdpub-govcy-crumbs' ) ); ?>" aria-label="<?php echo esc_attr( Labels::get( 'breadcrumb', $v['lang'] ) ); ?>">
		<ol class="<?php echo esc_attr( $classes( '', 'govcy-breadcrumb govcy-breadcrumbs-collapse-on-mobile' ) ); ?>">
			<li class="<?php echo esc_attr( $classes( '', 'govcy-breadcrumb-item' ) ); ?>"><a class="<?php echo esc_attr( $classes( '', 'govcy-breadcrumb-link' ) ); ?>" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></a></li>
			<li class="<?php echo esc_attr( $classes( '', 'govcy-breadcrumb-item' ) ); ?>">
			<?php if ( $v['crumb2'][0] && ! is_wp_error( $v['crumb2'][0] ) ) : ?>
				<a class="<?php echo esc_attr( $classes( '', 'govcy-breadcrumb-link' ) ); ?>" href="<?php echo esc_url( $v['crumb2'][0] ); ?>"><?php echo esc_html( $v['crumb2'][1] ); ?></a>
			<?php else : ?>
				<span aria-current="page"><?php echo esc_html( $v['crumb2'][1] ); ?></span>
			<?php endif; ?>
			</li>
		</ol>
	</nav>
<?php if ( 'superseded' === $v['lifecycle'] && $v['pdf_url'] ) : ?>
	<?php
	// Derive the archive excerpt from this revision only. Keep the full blocks intact.
	$summary = trim( wp_strip_all_tags( get_the_excerpt( get_post() ) ) );
	if ( ! has_excerpt() ) {
		$paragraphs = array();
		foreach ( parse_blocks( get_post_field( 'post_content', get_the_ID(), 'raw' ) ) as $block ) {
			if ( 'core/paragraph' === $block['blockName'] ) {
				$paragraphs[] = wp_strip_all_tags( strip_shortcodes( $block['innerHTML'] ) );
			}
			if ( strlen( implode( ' ', $paragraphs ) ) > 1600 ) {
				break;
			}
		}
		$lead = trim( implode( ' ', $paragraphs ) );
		$summary = $lead ?: ( $v['description'] ?: $summary );
	}
	$summary = wp_trim_words( html_entity_decode( $summary, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 55, '…' );
	$details = array_filter( array( $v['date_long'], $v['category']->name ?? '', $v['class']->name ?? '', Labels::get( 'version', $v['lang'], $v['version'] ) ) );
	$format = 'docx' === $v['src_type'] ? 'DOCX' : 'PDF';
	?>
	<article class="tdpub-archive govcy-row">
		<div class="govcy-col-8 govcy-m-auto">
			<h1 class="govcy-fw-500 govcy-text-center"><?php echo esc_html( $v['title'] ); ?></h1>
			<hr>
			<p class="govcy-hint govcy-text-center"><?php echo esc_html( implode( ' | ', $details ) ); ?></p>
			<hr>
			<?php if ( $summary ) : ?><p class="tdpub-summary"><?php echo esc_html( $summary ); ?></p><?php endif; ?>
			<div class="tdpub-attachment govcy-bg-main-shade-3 govcy-p-2 govcy-rounded-3 govcy-mb-6">
				<span class="tdpub-format" aria-hidden="true"><?php echo esc_html( $format ); ?></span>
				<div>
					<p class="govcy-mb-0 govcy-attachment-file-title"><a href="<?php echo esc_url( $v['pdf_url'] ); ?>" download><?php echo esc_html( $v['title'] ); ?></a></p>
					<span class="govcy-attachment-type-text"><?php echo esc_html( $format . ( $v['pdf_size'] ? ', ' . $v['pdf_size'] : '' ) ); ?></span>
				</div>
			</div>
			<?php if ( $v['current_url'] ) : ?><p><a href="<?php echo esc_url( $v['current_url'] ); ?>"><?php echo esc_html( Labels::get( 'view_current', $v['lang'] ) ); ?></a></p><?php endif; ?>
		</div>
	</article>
<?php else : ?>

	<?php if ( $native ) : ?><div class="govcy-row"><div class="govcy-col-8"><?php endif; ?>
	<h1 class="<?php echo esc_attr( $classes( 'tdpub__title', 'tdpub-govcy-title' ) ); ?>"><?php echo esc_html( $v['title'] ); ?></h1>

	<p class="<?php echo esc_attr( $classes( 'tdpub__meta', 'govcy-mt-3 govcy-mb-6 govcy-hint' ) ); ?>">
		<?php
		$parts = array();
		if ( $v['date_short'] ) {
			$parts[] = '<time datetime="' . esc_attr( gmdate( 'Y-m-d', strtotime( $v['date_long'] ? str_replace( '/', '-', $v['date_long'] ) : 'now' ) ) ) . '">' . esc_html( $v['date_short'] ) . '</time>';
		}
		if ( $v['category'] ) {
			$parts[] = '<span>' . esc_html( $v['category']->name ) . '</span>';
		}
		if ( $v['class'] ) {
			$parts[] = '<span>' . esc_html( $v['class']->name ) . '</span>';
		}
		echo implode( '<span class="tdpub__sep" aria-hidden="true">|</span>', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput -- parts escaped above.
		?>
	</p>
	<?php if ( $native ) : ?></div></div><?php endif; ?>

	<div class="<?php echo esc_attr( $classes( 'tdpub__layout', 'govcy-row' ) ); ?>">
		<div class="<?php echo esc_attr( $classes( 'tdpub__main', 'govcy-col-8' ) ); ?>">

		<?php if ( $native ) : ?><div class="govcy-cms-section-wrapper"><div class="govcy-cms-section tdpub-section"><?php endif; ?>
			<?php if ( 'superseded' === $v['lifecycle'] ) : ?>
				<div class="tdpub__notice" role="note">
					<p><strong><?php echo esc_html( Labels::get( 'superseded', $v['lang'] ) ); ?></strong>
					<?php if ( $v['current_url'] ) : ?><a href="<?php echo esc_url( $v['current_url'] ); ?>"><?php echo esc_html( Labels::get( 'view_current', $v['lang'] ) ); ?></a><?php endif; ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $v['description'] || $v['version'] ) : ?>
			<div class="tdpub__desc">
				<?php if ( $v['description'] ) : ?><p><?php echo esc_html( $v['description'] ); ?></p><?php endif; ?>
				<?php if ( $v['version'] ) : ?><p><?php echo esc_html( Labels::get( 'version', $v['lang'], $v['version'] ) ); ?></p><?php endif; ?>
			</div>
			<?php endif; ?>

			<table class="tdpub__pubtable">
				<caption class="screen-reader-text tdpub__sr"><?php echo esc_html( Labels::get( 'pub_details', $v['lang'] ) ); ?></caption>
				<thead><tr><th scope="col"><?php echo esc_html( Labels::get( 'col_version', $v['lang'] ) ); ?></th><th scope="col"><?php echo esc_html( Labels::get( 'col_date', $v['lang'] ) ); ?></th><th scope="col"><?php echo esc_html( Labels::get( 'col_comments', $v['lang'] ) ); ?></th></tr></thead>
				<tbody><tr><td><?php echo esc_html( $v['version'] ); ?></td><td><?php echo esc_html( $v['date_long'] ); ?></td><td><?php echo esc_html( $v['comments'] ); ?></td></tr></tbody>
			</table>

			<?php echo $v['toc']; // phpcs:ignore WordPress.Security.EscapeOutput -- built and escaped in Toc::render ?>

			<div class="<?php echo esc_attr( $classes( 'tdpub__body entry-content', 'tdpub-govcy-body' ) ); ?>"><?php echo $v['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></div>

			<?php if ( $v['pdf_url'] ) : ?>
			<p class="tdpub__download">
				<a href="<?php echo esc_url( $v['pdf_url'] ); ?>" download>
					<?php
					echo esc_html( Labels::get( 'docx' === $v['src_type'] ? 'download_docx' : 'download', $v['lang'] ) );
					?>
				</a>
				<span class="tdpub__filemeta">(<?php echo 'docx' === $v['src_type'] ? 'DOCX' : 'PDF'; echo $v['pdf_size'] ? ', ' . esc_html( $v['pdf_size'] ) : ''; ?>)</span>
			</p>
			<?php endif; ?>
		<?php if ( $native ) : ?></div></div><?php endif; ?>
		</div>

		<aside class="<?php echo esc_attr( $classes( 'tdpub__side', 'govcy-col-4' ) ); ?>" aria-labelledby="tdpub-history-title">

		<?php if ( $native ) : ?><div class="govcy-cms-section-wrapper"><div class="govcy-cms-section tdpub-section"><?php endif; ?>
			<h2 id="tdpub-history-title" class="<?php echo esc_attr( $classes( 'tdpub__side-title', 'tdpub-govcy-history' ) ); ?>"><?php echo esc_html( Labels::get( 'history', $v['lang'] ) ); ?></h2>
			<?php if ( $v['history'] ) : ?>
				<ul class="<?php echo esc_attr( $classes( 'tdpub__history', 'govcy-list-unstyled govcy-list-medium' ) ); ?>">
					<?php foreach ( $v['history'] as $h ) : ?>
						<li><a href="<?php echo esc_url( $h['url'] ); ?>"><?php echo esc_html( $h['label'] ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="tdpub__nohistory"><?php echo esc_html( Labels::get( 'no_history', $v['lang'] ) ); ?></p>
			<?php endif; ?>
		<?php if ( $native ) : ?></div></div><?php endif; ?>
		</aside>
	</div>
<?php endif; ?>
</main>
	<?php
endwhile;
if ( $is_block ) {
	echo $tdpub_footer; // phpcs:ignore WordPress.Security.EscapeOutput
	wp_footer();
	echo '</body></html>';
} else {
	get_footer();
}
