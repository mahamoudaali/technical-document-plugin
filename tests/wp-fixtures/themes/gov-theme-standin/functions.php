<?php add_action('wp_enqueue_scripts', function(){ wp_enqueue_style('gov-theme-standin', get_stylesheet_uri(), array(), '0.1'); }); add_theme_support('title-tag');
