<?php
/**
 * Image sizes used by zeronkit1_image() and the lightbox.
 *
 * @package zeronkit-portfolio
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'after_setup_theme',
	static function () {
		add_image_size( 'zeronkit1-sm', 640, 0 );
		add_image_size( 'zeronkit1-md', 1024, 0 );
		add_image_size( 'zeronkit1-lg', 1600, 0 );
		add_image_size( 'zeronkit1-xl', 2400, 0 );
	},
	5
);

// Lets the srcset reach the 2400px copy on large screens.
add_filter( 'max_srcset_image_width', static fn( $max ) => max( (int) $max, 2400 ) );
