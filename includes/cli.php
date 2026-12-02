<?php
/**
 * WP-CLI command: wp zeronkit-portfolio seed [--force] [--yes]
 *
 * Imports the sample pictures that ship in assets/samples and creates projects,
 * services, journal posts, pages and menus. Runs only from the command line.
 *
 * Nothing the site owner already has is overwritten by default: pages with the
 * same slug, menus with the same name, the homepage settings, the hero images and
 * the inquiry email are kept, and a warning names each one that was kept. With
 * --force they are replaced, after a confirmation that --yes answers.
 *
 * @package zeronkit-portfolio
 */

defined( 'ABSPATH' ) || exit;

WP_CLI::add_command(
	'zeronkit-portfolio seed',
	'zeronkit1_cli_seed',
	array(
		'shortdesc' => 'Adds sample projects, services, journal posts, pages and menus.',
		'longdesc'  => "Pages with the same slug and menus with the same name are kept as they are, with a warning.\nWith --force the sample content is added again and those pages and menus are replaced, after a confirmation.\n\n## EXAMPLES\n\n    wp zeronkit-portfolio seed\n    wp zeronkit-portfolio seed --force\n    wp zeronkit-portfolio seed --force --yes",
		'synopsis'  => array(
			array(
				'type'        => 'flag',
				'name'        => 'force',
				'optional'    => true,
				'description' => 'Add the sample content again, and replace existing pages and menus that have the same slug or name. Asks for confirmation first.',
			),
			array(
				'type'        => 'flag',
				'name'        => 'yes',
				'optional'    => true,
				'description' => 'Answer yes to the confirmation asked by --force.',
			),
		),
	)
);

/**
 * Pages of the sample content that already exist on the site.
 *
 * @param string[] $slugs Page slugs.
 * @return array<string,int> Slug => page ID.
 */
function zeronkit1_cli_existing_pages( array $slugs ) {
	$found = array();
	foreach ( $slugs as $slug ) {
		// get_page_by_path() also matches attachments, so only real pages count.
		$page = get_page_by_path( $slug, OBJECT, 'page' );
		if ( $page && 'page' === $page->post_type ) {
			$found[ $slug ] = (int) $page->ID;
		}
	}
	return $found;
}

/**
 * The seed command.
 *
 * @param array $args  Positional arguments (none).
 * @param array $assoc Flags: force, yes.
 */
function zeronkit1_cli_seed( $args, $assoc ) {
	$force = (bool) WP_CLI\Utils\get_flag_value( $assoc, 'force', false );
	if ( get_option( 'zeronkit1_seeded' ) && ! $force ) {
		WP_CLI::warning( 'Sample content already exists. Use --force to add it again.' );
		return;
	}

	$data       = require ZERONKIT1_DIR . 'includes/seed-data.php';
	$pages      = $data['pages'] + array(
		// The journal is the WordPress posts page, so it needs a page of its own.
		'journal' => array(
			'title'   => 'Journal',
			'content' => '',
		),
	);
	$menu_names = array(
		'primary' => 'Main menu',
		'footer'  => 'Footer menu',
	);

	// Look before writing anything, so declining the confirmation leaves the site untouched.
	$existing_pages = zeronkit1_cli_existing_pages( array_keys( $pages ) );
	$existing_menus = array();
	foreach ( $menu_names as $location => $name ) {
		$menu = wp_get_nav_menu_object( $name );
		if ( $menu ) {
			$existing_menus[ $location ] = (int) $menu->term_id;
		}
	}
	if ( $force && ( $existing_pages || $existing_menus ) ) {
		$names = array();
		foreach ( array_keys( $existing_pages ) as $slug ) {
			$names[] = "page \"{$slug}\"";
		}
		foreach ( array_keys( $existing_menus ) as $location ) {
			$names[] = "menu \"{$menu_names[ $location ]}\"";
		}
		WP_CLI::confirm( 'These already exist and will be replaced with the sample content (text and status): ' . implode( ', ', $names ) . '. Continue?', $assoc );
	}

	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';

	$dir  = ZERONKIT1_DIR . 'assets/samples';
	$site = zeronkit1_site_name();
	$text = static fn( $value ) => str_replace( '%SITE%', $site, (string) $value );

	$images = array();
	$import = static function ( $key ) use ( $dir, &$images, $data ) {
		if ( isset( $images[ $key ] ) ) {
			return $images[ $key ];
		}
		$src = "{$dir}/sample-{$key}.jpg";
		if ( ! file_exists( $src ) ) {
			WP_CLI::warning( "Missing {$src}" );
			return 0;
		}
		$tmp = wp_tempnam( $src );
		copy( $src, $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- media_handle_sideload() moves the temporary copy, not the bundled file.
		$alt = $data['alts'][ $key ] ?? 'Sample picture';
		$id  = media_handle_sideload(
			array(
				'name'     => "zeronkit1-sample-{$key}.jpg",
				'tmp_name' => $tmp,
			),
			0,
			$alt
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::warning( $id->get_error_message() );
			return 0;
		}
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $id, '_zeronkit1_placeholder', '1' );
		$images[ $key ] = $id;
		return $id;
	};

	foreach ( $data['projects'] as $order => $p ) {
		$gallery = array_filter( array_map( $import, $p['photos'] ) );
		$id      = wp_insert_post(
			array(
				'post_type'    => 'zeronkit1_project',
				'post_status'  => 'publish',
				'post_title'   => $p['title'],
				'post_excerpt' => $p['excerpt'],
				'post_content' => $text( $p['content'] ),
				'menu_order'   => $order,
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		set_post_thumbnail( $id, reset( $gallery ) );
		update_post_meta( $id, '_zeronkit1_gallery', implode( ',', $gallery ) );
		update_post_meta( $id, '_zeronkit1_location', $p['location'] );
		update_post_meta( $id, '_zeronkit1_date', $p['date'] );
		update_post_meta( $id, '_zeronkit1_featured', $p['featured'] ? '1' : '' );
		wp_set_object_terms( $id, $p['category'], 'zeronkit1_category' );
		wp_set_object_terms( $id, $p['type'], 'zeronkit1_project_type' );
		wp_set_object_terms( $id, $p['place'], 'zeronkit1_place' );
		WP_CLI::log( "Project: {$p['title']}" );
	}

	foreach ( $data['services'] as $order => $s ) {
		$id = wp_insert_post(
			array(
				'post_type'    => 'zeronkit1_service',
				'post_status'  => 'publish',
				'post_title'   => $s['title'],
				'post_excerpt' => $s['excerpt'],
				'post_content' => $text( $s['content'] ),
				'menu_order'   => $order,
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		set_post_thumbnail( $id, $import( $s['photo'] ) );
		update_post_meta( $id, '_zeronkit1_price', $s['price'] );
		update_post_meta( $id, '_zeronkit1_duration', $s['duration'] );
		update_post_meta( $id, '_zeronkit1_includes', implode( "\n", $s['includes'] ) );
	}

	foreach ( $data['posts'] as $post ) {
		$id = wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => $post['title'],
				'post_excerpt' => $post['excerpt'],
				'post_content' => $text( $post['content'] ),
				'post_date'    => $post['date'] . ' 09:00:00',
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		set_post_thumbnail( $id, $import( $post['photo'] ) );
		WP_CLI::log( "Journal: {$post['title']}" );
	}

	// Pages: an existing page with the same slug is kept unless --force was given and confirmed.
	$page_ids = array();
	$created  = 0;
	foreach ( $pages as $slug => $page ) {
		if ( isset( $existing_pages[ $slug ] ) && ! $force ) {
			$page_ids[ $slug ] = $existing_pages[ $slug ];
			WP_CLI::warning( "Page \"{$slug}\" already exists and was kept as it is. Use --force to replace it." );
			continue;
		}
		$id = wp_insert_post(
			array(
				'ID'           => $existing_pages[ $slug ] ?? 0,
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $page['title'],
				'post_name'    => $slug,
				'post_content' => $text( $page['content'] ),
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		$page_ids[ $slug ] = $id;
		++$created;
		if ( ! empty( $page['photo'] ) ) {
			set_post_thumbnail( $id, $import( $page['photo'] ) );
		}
		WP_CLI::log( ( isset( $existing_pages[ $slug ] ) ? 'Page replaced: ' : 'Page: ' ) . $page['title'] );
	}

	// Homepage and posts page: kept when the site already has a static homepage.
	if ( $force || 'page' !== get_option( 'show_on_front' ) || ! get_option( 'page_on_front' ) ) {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $page_ids['home'] );
		update_option( 'page_for_posts', $page_ids['journal'] );
	} else {
		WP_CLI::warning( 'The site already has a static homepage, so Settings > Reading was kept as it is.' );
	}
	if ( $force || ! get_post( (int) get_option( 'wp_page_for_privacy_policy' ) ) ) {
		update_option( 'wp_page_for_privacy_policy', $page_ids['privacy-policy'] );
	}

	if ( $force || ! get_option( 'zeronkit1_hero_images' ) ) {
		$hero = array_map( $import, $data['hero'] );
		update_option( 'zeronkit1_hero_images', array_values( array_filter( $hero ) ) );
	} else {
		WP_CLI::warning( 'Homepage hero images are already set and were kept.' );
	}

	// Menus: an existing menu with the same name is kept unless --force was given and confirmed.
	$menus = array();
	foreach ( $data['menus'] as $location => $items ) {
		$name = $menu_names[ $location ];
		if ( isset( $existing_menus[ $location ] ) && ! $force ) {
			$menus[ $location ] = $existing_menus[ $location ];
			WP_CLI::warning( "Menu \"{$name}\" already exists and was kept as it is. Use --force to replace it." );
			continue;
		}
		$mid = $existing_menus[ $location ] ?? wp_create_nav_menu( $name );
		if ( is_wp_error( $mid ) ) {
			WP_CLI::warning( $mid->get_error_message() );
			continue;
		}
		$old_items = wp_get_nav_menu_items( $mid );
		foreach ( $old_items ? $old_items : array() as $old ) {
			wp_delete_post( $old->ID, true );
		}
		foreach ( $items as $pos => $item ) {
			$args = array(
				'menu-item-status'   => 'publish',
				'menu-item-position' => $pos + 1,
			);
			if ( 'portfolio' === $item ) {
				$args += array(
					'menu-item-type'   => 'post_type_archive',
					'menu-item-object' => 'zeronkit1_project',
					'menu-item-title'  => 'Portfolio',
				);
			} else {
				$args += array(
					'menu-item-type'      => 'post_type',
					'menu-item-object'    => 'page',
					'menu-item-object-id' => $page_ids[ $item ],
				);
			}
			wp_update_nav_menu_item( $mid, 0, $args );
		}
		$menus[ $location ] = $mid;
	}
	// Menu locations of the active theme: only empty ones are filled unless --force was given.
	$current   = (array) get_theme_mod( 'nav_menu_locations', array() );
	$locations = array_intersect_key( $menus, get_registered_nav_menus() );
	if ( ! $force ) {
		$locations = array_diff_key( $locations, array_filter( $current ) );
	}
	if ( $locations ) {
		set_theme_mod( 'nav_menu_locations', array_merge( $current, $locations ) );
	}

	// Site details: saved values win, and the private inquiry email is only filled in when empty.
	$settings = (array) get_option( 'zeronkit1_settings', array() );
	if ( empty( $settings['notify'] ) ) {
		$settings['notify'] = get_option( 'admin_email' );
	}
	update_option( 'zeronkit1_settings', array_merge( zeronkit1_info(), $settings ) );
	update_option( 'zeronkit1_seeded', time() );
	flush_rewrite_rules();
	WP_CLI::success( count( $images ) . ' pictures, ' . count( $data['projects'] ) . ' projects, ' . count( $data['services'] ) . ' services, ' . count( $data['posts'] ) . ' journal posts, ' . $created . ' pages created or replaced, ' . ( count( $pages ) - $created ) . ' existing pages kept.' );
}
