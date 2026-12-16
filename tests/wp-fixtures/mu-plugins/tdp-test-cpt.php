<?php
/** TEST FIXTURE ONLY: stand-in for the production "Documents" CPT (real slug/meta unknown). Not shipped. */
add_action( 'init', function () {
	register_post_type( 'document', array(
		'label' => 'Documents', 'labels' => array( 'name' => 'Documents', 'singular_name' => 'Document' ), 'public' => true, 'has_archive' => true,
		'show_in_rest' => true, 'supports' => array( 'title', 'editor', 'excerpt', 'revisions', 'custom-fields', 'thumbnail' ),
		'rewrite' => array( 'slug' => 'documents' ), 'taxonomies' => array( 'document_category', 'document_classification' ),
	) );
	register_taxonomy( 'document_category', 'document', array( 'label' => 'Document category', 'public' => true, 'hierarchical' => true, 'show_in_rest' => true ) );
	register_taxonomy( 'document_classification', 'document', array( 'label' => 'Classification', 'public' => true, 'hierarchical' => true, 'show_in_rest' => true ) );
} );
