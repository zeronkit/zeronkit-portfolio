<?php
/**
 * One time upgrade from the old zkt_ names to the zeronkit1_ names (version 2.0.0).
 *
 * Version 1.x and the older ZeronKit Themes Core plugin stored everything under the
 * short zkt_ prefix. This renames that data in place, so nothing is lost: post types,
 * taxonomies, options, post meta keys, menu items that point to a post type or
 * taxonomy, per user screen options and the names of the generated image sizes.
 *
 * Every step only touches rows that still carry an old name, so running it again
 * changes nothing. The finished version is stored in the zeronkit1_db_version option.
 *
 * @package zeronkit-portfolio
 */

defined( 'ABSPATH' ) || exit;

/** Database version this code expects. */
const ZERONKIT1_DB_VERSION = '2.0.0';

/**
 * Old name => new name for every renamed post type and taxonomy.
 *
 * @return array<string,string>
 */
function zeronkit1_upgrade_type_map() {
	return array(
		'zkt_project'      => 'zeronkit1_project',
		'zkt_service'      => 'zeronkit1_service',
		'zkt_inquiry'      => 'zeronkit1_inquiry',
		'zkt_testimonial'  => 'zeronkit1_quote',
		'zkt_category'     => 'zeronkit1_category',
		'zkt_project_type' => 'zeronkit1_project_type',
		'zkt_place'        => 'zeronkit1_place',
	);
}

/** Runs the upgrade once per site, when the stored version is older than this code. */
function zeronkit1_upgrade() {
	if ( version_compare( (string) get_option( 'zeronkit1_db_version', '0' ), ZERONKIT1_DB_VERSION, '>=' ) ) {
		return;
	}
	$changed = zeronkit1_upgrade_rename_data();
	update_option( 'zeronkit1_db_version', ZERONKIT1_DB_VERSION );
	if ( $changed ) {
		// The rows were changed with direct queries, so cached copies are out of date.
		wp_cache_flush();
		// The stored rewrite rules name the old post types. WordPress rebuilds them on the next request.
		delete_option( 'rewrite_rules' );
	}
}
add_action( 'init', 'zeronkit1_upgrade', 1 );

/**
 * Renames the stored data. Safe to run more than once.
 *
 * @return int Number of database rows changed.
 */
function zeronkit1_upgrade_rename_data() {
	global $wpdb;
	$changed = 0;
	$types   = zeronkit1_upgrade_type_map();

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a one time bulk rename, there is no API that renames a post type, taxonomy or meta key.

	// Post types and taxonomies.
	foreach ( $types as $old => $new ) {
		$changed += (int) $wpdb->update( $wpdb->posts, array( 'post_type' => $new ), array( 'post_type' => $old ) );
		$changed += (int) $wpdb->update( $wpdb->term_taxonomy, array( 'taxonomy' => $new ), array( 'taxonomy' => $old ) );
		// Menu items that link to the portfolio archive or to a project category, type or place.
		$changed += (int) $wpdb->update(
			$wpdb->postmeta,
			array( 'meta_value' => $new ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			array(
				'meta_key'   => '_menu_item_object', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $old, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
	}

	// Post meta keys of projects, services, kind words, inquiries and sample pictures.
	foreach ( array( 'location', 'date', 'client', 'gallery', 'featured', 'price', 'duration', 'includes', 'source', 'link', 'email', 'placeholder' ) as $field ) {
		$changed += (int) $wpdb->update(
			$wpdb->postmeta,
			array( 'meta_key' => '_zeronkit1_' . $field ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			array( 'meta_key' => '_zkt_' . $field ) // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		);
	}

	// Options. An option that already exists under the new name is left as it is, and so is its old copy.
	$options = array(
		'zkt_settings'              => 'zeronkit1_settings',
		'zkt_hero_images'           => 'zeronkit1_hero_images',
		'zeronkit_portfolio_seeded' => 'zeronkit1_seeded',
		'zkt_category_children'     => 'zeronkit1_category_children',
		'zkt_place_children'        => 'zeronkit1_place_children',
	);
	foreach ( $options as $old => $new ) {
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $new ) );
		if ( ! (int) $exists ) {
			$changed += (int) $wpdb->update( $wpdb->options, array( 'option_name' => $new ), array( 'option_name' => $old ) );
		}
	}

	// Screen options saved per user, for example "edit_zkt_project_per_page", "metaboxhidden_zkt_service"
	// or "manageedit-zkt_projectcolumnshidden". Longer names go first, so zkt_project_type is renamed
	// as a whole before zkt_project is looked for.
	$by_length = $types;
	uksort( $by_length, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
	$keys = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT umeta_id, meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
			'%' . $wpdb->esc_like( 'zkt_' ) . '%'
		)
	);
	foreach ( $keys as $row ) {
		$key = str_replace( array_keys( $by_length ), array_values( $by_length ), $row->meta_key );
		if ( $key !== $row->meta_key ) {
			$changed += (int) $wpdb->update( $wpdb->usermeta, array( 'meta_key' => $key ), array( 'umeta_id' => (int) $row->umeta_id ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
	}

	// Image sizes generated under the old names, so the existing files keep being used.
	$sizes = array(
		'zkt-sm' => 'zeronkit1-sm',
		'zkt-md' => 'zeronkit1-md',
		'zkt-lg' => 'zeronkit1-lg',
		'zkt-xl' => 'zeronkit1-xl',
	);
	$ids   = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND meta_value LIKE %s",
			'%' . $wpdb->esc_like( '"zkt-' ) . '%'
		)
	);
	// phpcs:enable

	foreach ( $ids as $id ) {
		$meta = wp_get_attachment_metadata( (int) $id, true );
		if ( ! is_array( $meta ) || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) {
			continue;
		}
		$renamed = false;
		foreach ( $sizes as $old => $new ) {
			if ( isset( $meta['sizes'][ $old ] ) && ! isset( $meta['sizes'][ $new ] ) ) {
				$meta['sizes'][ $new ] = $meta['sizes'][ $old ];
				unset( $meta['sizes'][ $old ] );
				$renamed = true;
			}
		}
		if ( $renamed ) {
			wp_update_attachment_metadata( (int) $id, $meta );
			++$changed;
		}
	}

	return $changed;
}
