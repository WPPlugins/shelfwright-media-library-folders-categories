<?php
/**
 * Plugin Name:       Shelfwright – Media Library Folders & Categories
 * Plugin URI:        https://karelialabs.com/tools/shelfwright
 * Description:       Organize the Media Library into folders: a folder tree beside the library, drag and drop, uploads straight into a folder, filters, bulk moves and folder galleries. Keeps Enhanced Media Library categories as they are, imports FileBird and Real Media Library folders, and imports server folders with their structure.
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Karelia Labs
 * Author URI:        https://karelialabs.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shelfwright-media-library-folders-categories
 *
 * @package Shelfwright
 */

defined( 'ABSPATH' ) || exit;

// Shelfwright Pro contains everything in this plugin; let it take over when active.
if ( defined( 'SHELFWRIGHT_VERSION' )
	|| in_array( 'shelfwright-pro/shelfwright-pro.php', (array) get_option( 'active_plugins', array() ), true )
	|| ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )['shelfwright-pro/shelfwright-pro.php'] ) ) ) {
	return;
}

define( 'SHELFWRIGHT_VERSION', '1.1.0' );
define( 'SHELFWRIGHT_FILE', __FILE__ );
define( 'SHELFWRIGHT_DIR', plugin_dir_path( __FILE__ ) );
define( 'SHELFWRIGHT_URL', plugin_dir_url( __FILE__ ) );

require_once SHELFWRIGHT_DIR . 'includes/folders.php';
require_once SHELFWRIGHT_DIR . 'includes/settings.php';
require_once SHELFWRIGHT_DIR . 'includes/rest.php';
require_once SHELFWRIGHT_DIR . 'includes/library.php';
require_once SHELFWRIGHT_DIR . 'includes/gallery.php';
require_once SHELFWRIGHT_DIR . 'includes/import.php';
require_once SHELFWRIGHT_DIR . 'includes/server-import.php';
require_once SHELFWRIGHT_DIR . 'includes/review-notice.php';
