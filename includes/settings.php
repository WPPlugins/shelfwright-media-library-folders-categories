<?php
/**
 * Settings: a "Folders" section on Settings → Media.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

const OPTION  = 'shelfwright_settings';
const SECTION = 'shelfwright_folders';

/**
 * Saved settings with defaults filled in.
 *
 * @return array<string, mixed>
 */
function settings() {
	$s = get_option( OPTION, array() );
	return array_merge(
		/**
		 * Filters the default settings (Pro adds its own).
		 *
		 * @param array<string, mixed> $defaults Defaults.
		 */
		(array) apply_filters(
			'shelfwright_default_settings',
			array(
				'sidebar'    => 1,
				'drag'       => 'move',
				'subfolders' => 0,
				'counts'     => 1,
				'modal'      => 1,
				'upload'     => 1,
				'archives'   => 0,
				'delete_data' => 0,
			)
		),
		is_array( $s ) ? $s : array()
	);
}

/**
 * Clean submitted settings.
 *
 * @param mixed $in Raw input.
 * @return array<string, mixed>
 */
function sanitize_settings( $in ) {
	$in  = is_array( $in ) ? $in : array();
	$out = array();
	foreach ( array( 'sidebar', 'subfolders', 'counts', 'modal', 'upload', 'archives', 'delete_data' ) as $k ) {
		$out[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
	}
	$out['drag'] = in_array( $in['drag'] ?? '', array( 'move', 'add' ), true ) ? $in['drag'] : 'move';
	/**
	 * Filters the cleaned settings (Pro cleans its own keys here).
	 *
	 * @param array<string, mixed> $out Cleaned settings.
	 * @param array<string, mixed> $in  Raw input.
	 */
	$out = (array) apply_filters( 'shelfwright_sanitize_settings', $out, $in );
	if ( (int) settings()['archives'] !== $out['archives'] ) {
		// Folder archive URLs appear or disappear: rebuild the rewrite rules on the next load.
		update_option( 'shelfwright_flush', 1, false );
	}
	return $out;
}

add_action(
	'init',
	function () {
		if ( get_option( 'shelfwright_flush' ) ) {
			delete_option( 'shelfwright_flush' );
			flush_rewrite_rules( false );
		}
	},
	99
);

add_action(
	'admin_init',
	function () {
		register_setting(
			'media',
			OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => 'Shelfwright\\sanitize_settings',
				'default'           => array(),
			)
		);
		add_settings_section(
			SECTION,
			__( 'Folders', 'shelfwright-media-library-folders-categories' ),
			function () {
				echo '<p id="shelfwright-settings">' . esc_html__( 'How Shelfwright shows folders in the Media Library.', 'shelfwright-media-library-folders-categories' ) . '</p>';
			},
			'media'
		);
		$box = function ( $key, $label, $help = '' ) {
			return function () use ( $key, $label, $help ) {
				$s = settings();
				printf(
					'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>%5$s',
					esc_attr( OPTION ),
					esc_attr( $key ),
					checked( (int) $s[ $key ], 1, false ),
					esc_html( $label ),
					$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
				);
			};
		};
		add_settings_field( 'shelfwright_sidebar', __( 'Folder tree', 'shelfwright-media-library-folders-categories' ), $box( 'sidebar', __( 'Show the folder tree beside the Media Library', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
		add_settings_field( 'shelfwright_modal', __( 'Insert media', 'shelfwright-media-library-folders-categories' ), $box( 'modal', __( 'Add a folder filter to the media dialogs in the editor', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
		add_settings_field( 'shelfwright_upload', __( 'Uploads', 'shelfwright-media-library-folders-categories' ), $box( 'upload', __( 'Put new uploads into the folder that is open', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
		add_settings_field(
			'shelfwright_drag',
			__( 'Dragging files', 'shelfwright-media-library-folders-categories' ),
			function () {
				$s = settings();
				printf(
					'<label><input type="radio" name="%1$s[drag]" value="move" %2$s> %3$s</label><br><label><input type="radio" name="%1$s[drag]" value="add" %4$s> %5$s</label>',
					esc_attr( OPTION ),
					checked( $s['drag'], 'move', false ),
					esc_html__( 'Move: dragging from a folder takes the files out of it (hold Ctrl or Alt to copy)', 'shelfwright-media-library-folders-categories' ),
					checked( $s['drag'], 'add', false ),
					esc_html__( 'Add: files stay in their folders and are added to the new one', 'shelfwright-media-library-folders-categories' )
				);
			},
			'media',
			SECTION
		);
		add_settings_field( 'shelfwright_subfolders', __( 'Subfolders', 'shelfwright-media-library-folders-categories' ), $box( 'subfolders', __( 'Show the files in subfolders too when a folder is open', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
		add_settings_field( 'shelfwright_counts', __( 'Counts', 'shelfwright-media-library-folders-categories' ), $box( 'counts', __( 'Show the number of files next to each folder', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
		add_settings_field( 'shelfwright_delete', __( 'Deleting Shelfwright', 'shelfwright-media-library-folders-categories' ), $box( 'delete_data', __( 'Also delete all folders when Shelfwright is deleted', 'shelfwright-media-library-folders-categories' ), __( 'Off by default: your folders stay when you delete the plugin, so you can switch back to Enhanced Media Library or reinstall. Your files are never deleted either way.', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
		add_settings_field( 'shelfwright_archives', __( 'Folder pages', 'shelfwright-media-library-folders-categories' ), $box( 'archives', __( 'Give each folder a public page on the site (like a category archive)', 'shelfwright-media-library-folders-categories' ), __( 'Off by default. Turn it on if your theme or links used Enhanced Media Library category pages.', 'shelfwright-media-library-folders-categories' ) ), 'media', SECTION );
	}
);

/**
 * Link to the settings from the plugin list.
 */
add_filter(
	'plugin_action_links_' . plugin_basename( SHELFWRIGHT_FILE ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-media.php#shelfwright-settings' ) ) . '">' . esc_html__( 'Settings', 'shelfwright-media-library-folders-categories' ) . '</a>' );
		return $links;
	}
);
