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
	// Concept: rendering a block can ENQUEUE assets as a side effect (the Navigation block enqueues a script module that
	// needs the page's import map). wp_head() prints the import map from what is enqueued SO FAR, so header/footer template
	// parts must be rendered BEFORE wp_head() - exactly what core does for block-theme templates. Rendering them after it
	// (RC1 behaviour) left the module without an import map: "Failed to resolve module specifier @wordpress/interactivity".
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
	?>
<main id="tdpub-main" class="tdpub" lang="<?php echo esc_attr( $v['lang'] ); ?>" data-lifecycle="<?php echo esc_attr( $v['lifecycle'] ); ?>">
	<nav class="tdpub__crumbs" aria-label="<?php echo esc_attr( Labels::get( 'breadcrumb', $v['lang'] ) ); ?>">
		<ol>
			<li><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></a></li>
			<li>
			<?php if ( $v['crumb2'][0] && ! is_wp_error( $v['crumb2'][0] ) ) : ?>
				<a href="<?php echo esc_url( $v['crumb2'][0] ); ?>"><?php echo esc_html( $v['crumb2'][1] ); ?></a>
			<?php else : ?>
				<span aria-current="page"><?php echo esc_html( $v['crumb2'][1] ); ?></span>
			<?php endif; ?>
			</li>
		</ol>
	</nav>

	<h1 class="tdpub__title"><?php echo esc_html( $v['title'] ); ?></h1>

	<p class="tdpub__meta">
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

	<div class="tdpub__layout">
		<div class="tdpub__main">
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

			<div class="tdpub__body entry-content"><?php echo $v['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- the_content output ?></div>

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
		</div>

		<aside class="tdpub__side" aria-labelledby="tdpub-history-title">
			<h2 id="tdpub-history-title" class="tdpub__side-title"><?php echo esc_html( Labels::get( 'history', $v['lang'] ) ); ?></h2>
			<?php if ( $v['history'] ) : ?>
				<ul class="tdpub__history">
					<?php foreach ( $v['history'] as $h ) : ?>
						<li><a href="<?php echo esc_url( $h['url'] ); ?>"><?php echo esc_html( $h['label'] ); ?></a></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p class="tdpub__nohistory"><?php echo esc_html( Labels::get( 'no_history', $v['lang'] ) ); ?></p>
			<?php endif; ?>
		</aside>
	</div>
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
