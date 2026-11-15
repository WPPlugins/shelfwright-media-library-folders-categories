<?php
/**
 * Remove Shelfwright's settings. Folders stay unless the site chose to delete them, because they are
 * the same media categories Enhanced Media Library uses and a site may switch back.
 *
 * @package Shelfwright
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The free plugin and Pro share their data; keep it while the other one is still installed. The free plugin's
// folder is its WordPress.org slug, or "shelfwright" when it was installed from a zip.
$shelfwright_free  = array( 'shelfwright-media-library-folders-categories/shelfwright.php', 'shelfwright/shelfwright.php' );
$shelfwright_other = 'shelfwright-pro/shelfwright-pro.php' === WP_UNINSTALL_PLUGIN ? $shelfwright_free : array( 'shelfwright-pro/shelfwright-pro.php' );
$shelfwright_left  = array_filter(
	$shelfwright_other,
	function ( $p ) {
		return WP_UNINSTALL_PLUGIN !== $p && file_exists( WP_PLUGIN_DIR . '/' . $p );
	}
);
if ( $shelfwright_left ) {
	return;
}

/**
 * Remove Shelfwright's data from the current site.
 */
function shelfwright_uninstall_site() {
	global $wpdb;
	$settings = get_option( 'shelfwright_settings', array() );
	$delete   = is_array( $settings ) && ! empty( $settings['delete_data'] );

	// The folders go first and the settings last: a run that stops half way (a large library) keeps the
	// "delete all folders" choice for the next attempt.
	if ( $delete ) {
		// Folder order and colours belong to the folders: they stay with them for a reinstall, and go with them here.
		delete_metadata( 'term', 0, 'shelfwright_order', '', true );
		delete_metadata( 'term', 0, 'shelfwright_color', '', true );
		if ( ! taxonomy_exists( 'media_category' ) ) {
			register_taxonomy( 'media_category', 'attachment', array( 'hierarchical' => true ) );
		}
		wp_defer_term_counting( true );
		$terms = get_terms(
			array(
				'taxonomy'   => 'media_category',
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		if ( is_array( $terms ) ) {
			foreach ( $terms as $term ) {
				wp_delete_term( (int) $term, 'media_category' );
			}
		}
		wp_defer_term_counting( false );
	}

	delete_option( 'shelfwright_settings' );
	delete_option( 'shelfwright_flush' );
	delete_option( 'shelfwright_imported' );
	delete_option( 'shelfwright_review_notice' );
	delete_option( 'shelfwright_server_sources' );
	delete_transient( 'shelfwright_sources' );
	// Import progress and kept failures (one option per source; transients before 1.0.8), what each attachment
	// form saved last, failed-save notices, and locks left by a request that died.
	$prefixes = array(
		'shelfwright_import_',
		'shelfwright_server_job',
		'_transient_shelfwright_import_',
		'_transient_timeout_shelfwright_import_',
		'_transient_shelfwright_form_',
		'_transient_timeout_shelfwright_form_',
		'_transient_shelfwright_notice_',
		'_transient_timeout_shelfwright_notice_',
		'shelfwright_lock_',
	);
	foreach ( $prefixes as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- removing this plugin's own transients on uninstall.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) );
	}
	delete_metadata( 'post', 0, '_shelfwright_ai', '', true );
	delete_metadata( 'post', 0, '_shelfwright_meta_pending', '', true );
	delete_metadata( 'post', 0, '_shelfwright_server_source', '', true );
	delete_metadata( 'post', 0, '_shelfwright_ai_pending', '', true );
	delete_metadata( 'post', 0, '_shelfwright_upload_error', '', true );

	flush_rewrite_rules( false );
}

// On a network every site has its own settings, folders and schedule.
if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $shelfwright_site ) {
		switch_to_blog( (int) $shelfwright_site );
		shelfwright_uninstall_site();
		restore_current_blog();
	}
} else {
	shelfwright_uninstall_site();
}
