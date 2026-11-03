<?php
/**
 * Folder galleries: [gallery folder="logos"] (and Enhanced Media Library's [gallery media_category="…"]),
 * and a Folder gallery block.
 *
 * @package Shelfwright
 */

namespace Shelfwright;

defined( 'ABSPATH' ) || exit;

/**
 * The folder a gallery names: a term ID, a slug, the exact name, or the name written the way a slug is
 * ("new-name" for "New name"). A renamed folder keeps its old slug, so its new name has to work as well.
 *
 * @param string|int $value One folder from a block or shortcode.
 * @return int Term ID, or 0 when no folder matches.
 */
function folder_term_id( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return 0;
	}
	if ( ctype_digit( $value ) ) {
		$t = get_term( (int) $value, TAX );
		return $t && ! is_wp_error( $t ) ? (int) $t->term_id : 0;
	}
	$t = get_term_by( 'slug', sanitize_title( $value ), TAX );
	if ( ! $t ) {
		$t = get_term_by( 'name', $value, TAX );
	}
	if ( $t && ! is_wp_error( $t ) ) {
		return (int) $t->term_id;
	}
	foreach ( folders() as $f ) {
		if ( sanitize_title( $f['name'] ) === sanitize_title( $value ) ) {
			return (int) $f['id'];
		}
	}
	return 0;
}

/**
 * Term IDs for the folders a shortcode names. A folder that does not exist becomes 0, which matches no file:
 * with "+" (all of these) the gallery is then empty, and a list of only missing folders never turns into an
 * empty term list (which WordPress would read as "no filter", the whole library).
 *
 * @param string[] $values Folders as written in the shortcode.
 * @param bool     $all    "+": every folder must match.
 * @return int[]
 */
function folder_terms( $values, $all ) {
	$ids = array();
	foreach ( $values as $v ) {
		$id = folder_term_id( $v );
		if ( $id || $all ) {
			$ids[] = $id;
		}
	}
	return $ids ? $ids : array( 0 );
}

/**
 * Image IDs in the given folders.
 *
 * @param string|int[] $folders  Folder slugs or IDs, comma separated or an array.
 * @param array        $opts     limit, orderby, order, children, mime.
 * @return int[]
 */
function gallery_ids( $folders, $opts = array() ) {
	$opts  = array_merge(
		array(
			'limit'    => -1,
			'orderby'  => 'menu_order',
			'order'    => 'ASC',
			'children' => false,
			'mime'     => 'image',
		),
		$opts
	);
	$list  = is_array( $folders ) ? $folders : preg_split( '/\s*,\s*/', (string) $folders, -1, PREG_SPLIT_NO_EMPTY );
	$terms = array_values( array_filter( array_map( __NAMESPACE__ . '\\folder_term_id', $list ) ) );
	if ( ! $terms ) {
		return array();
	}
	$orderby = strtolower( (string) $opts['orderby'] );
	$map     = array(
		'menu_order' => 'menu_order',
		'menu'       => 'menu_order',
		'title'      => 'title',
		'date'       => 'date',
		'modified'   => 'modified',
		'id'         => 'ID',
		'rand'       => 'rand',
		'random'     => 'rand',
	);
	$q       = new \WP_Query(
		array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'post_mime_type'         => $opts['mime'],
			// 0 (or no limit) means every image in the folder; a positive limit is used as given.
			'posts_per_page'         => (int) $opts['limit'] > 0 ? (int) $opts['limit'] : -1,
			'fields'                 => 'ids',
			'orderby'                => $map[ $orderby ] ?? 'menu_order',
			'order'                  => 'DESC' === strtoupper( (string) $opts['order'] ) ? 'DESC' : 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a gallery of one folder needs it.
			'tax_query'              => array(
				array(
					'taxonomy'         => TAX,
					'field'            => 'term_id',
					'terms'            => $terms,
					'include_children' => (bool) $opts['children'],
				),
			),
		)
	);
	return array_map( 'intval', $q->posts );
}

/**
 * Attachment IDs for a [gallery] or [playlist] that names folders, the way Enhanced Media Library did it:
 * any media taxonomy as an attribute ("media_category", "genre", …) or Shelfwright's "folder".
 * In a value, "," means any of these and "+" means all of these; numbers are term IDs, the rest slugs.
 *
 * @param array<string, mixed> $atts Raw shortcode attributes.
 * @param string               $type Default media type: image, audio or video.
 * @return int[]|null Null when the shortcode names no folder.
 */
function shortcode_ids( $atts, $type ) {
	$atts  = is_array( $atts ) ? $atts : array();
	$tq    = array();
	$named = false;
	$lib   = get_option( 'wpuxss_eml_lib_options' );
	$lib   = is_array( $lib ) ? $lib : array();
	foreach ( get_taxonomies_for_attachments( 'names' ) as $tax ) {
		if ( ! isset( $atts[ $tax ] ) || '' === trim( (string) $atts[ $tax ] ) ) {
			continue;
		}
		$named = true;
		$value = (string) $atts[ $tax ];
		$and   = false !== strpos( $value, '+' );
		$terms = preg_split( '/\s*[+,]\s*/', $value, -1, PREG_SPLIT_NO_EMPTY );
		$ids   = count( array_filter( $terms, 'ctype_digit' ) ) === count( $terms );
		if ( TAX === $tax ) {
			// Folders are found by ID, slug or name (a renamed folder keeps its old slug).
			$ids   = true;
			$terms = folder_terms( $terms, $and );
		}
		$tq[]  = array(
			'taxonomy'         => $tax,
			'field'            => $ids ? 'term_id' : 'slug',
			'terms'            => $ids ? array_map( 'intval', $terms ) : array_map( 'sanitize_title', $terms ),
			'operator'         => $and ? 'AND' : 'IN',
			// Enhanced Media Library included subfolders unless its setting said otherwise.
			'include_children' => isset( $atts['include_children'] ) ? wp_validate_boolean( $atts['include_children'] ) : ( isset( $lib['include_children'] ) ? (bool) $lib['include_children'] : true ),
		);
	}
	if ( isset( $atts['folder'] ) && '' !== trim( (string) $atts['folder'] ) ) {
		$named   = true;
		$folders = preg_split( '/\s*,\s*/', (string) $atts['folder'], -1, PREG_SPLIT_NO_EMPTY );
		$tq[]    = array(
			'taxonomy'         => TAX,
			'field'            => 'term_id',
			'terms'            => folder_terms( $folders, false ),
			'include_children' => isset( $atts['include_children'] ) && wp_validate_boolean( $atts['include_children'] ),
		);
	}
	if ( ! $named ) {
		return null;
	}
	$types = array(
		'pdf'   => 'application/pdf',
		'image' => 'image',
		'audio' => 'audio',
		'video' => 'video',
	);
	$mime  = $types[ strtolower( (string) ( $atts['type'] ?? '' ) ) ] ?? $type;
	// Without an order in the shortcode, keep Enhanced Media Library's library order if the site set one.
	$orderby = strtolower( (string) ( $atts['orderby'] ?? '' ) );
	$order   = strtoupper( (string) ( $atts['order'] ?? '' ) );
	if ( '' === $orderby ) {
		$eml     = (string) ( $lib['media_orderby'] ?? '' );
		$orderby = 'menuOrder' === $eml ? 'menu_order' : ( '' !== $eml ? strtolower( $eml ) : 'menu_order' );
		$order   = '' !== $order ? $order : strtoupper( (string) ( $lib['media_order'] ?? ( 'menu_order' === $orderby ? 'ASC' : 'DESC' ) ) );
	}
	$map  = array(
		'menu_order' => 'menu_order',
		'title'      => 'title',
		'date'       => 'date',
		'modified'   => 'modified',
		'id'         => 'ID',
		'rand'       => 'rand',
	);
	$args = array(
		'post_type'              => 'attachment',
		'post_status'            => 'inherit',
		'post_mime_type'         => $mime,
		// Without a limit the gallery holds every matching file, as [gallery] does.
		'posts_per_page'         => isset( $atts['limit'] ) && (int) $atts['limit'] > 0 ? (int) $atts['limit'] : -1,
		'fields'                 => 'ids',
		'orderby'                => $map[ $orderby ] ?? 'menu_order',
		'order'                  => 'DESC' === $order ? 'DESC' : 'ASC',
		'no_found_rows'          => true,
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- a gallery of one folder needs it.
		'tax_query'              => array_merge( array( 'relation' => 'AND' ), $tq ),
	);
	if ( ! empty( $atts['monthnum'] ) && ! empty( $atts['year'] ) ) {
		$args['monthnum'] = (int) $atts['monthnum'];
		$args['year']     = (int) $atts['year'];
	}
	if ( ! empty( $atts['id'] ) && (int) $atts['id'] ) {
		$args['post_parent'] = (int) $atts['id'];
	}
	$q = new \WP_Query( $args );
	return array_map( 'intval', $q->posts );
}

/**
 * Attachment IDs for a shortcode, worked out once per page: the empty check below and the
 * attributes filter ask the same question for the same shortcode.
 *
 * @param array<string, mixed>|string $atts Raw shortcode attributes.
 * @param string                      $type Default media type.
 * @return int[]|null
 */
function shortcode_ids_once( $atts, $type ) {
	static $seen = array();
	$atts = is_array( $atts ) ? $atts : array();
	if ( ! empty( $atts['ids'] ) || ! empty( $atts['include'] ) ) {
		return null;
	}
	$key = md5( (string) wp_json_encode( array( $atts, $type ) ) );
	if ( ! array_key_exists( $key, $seen ) ) {
		$seen[ $key ] = shortcode_ids( $atts, $type );
	}
	return $seen[ $key ];
}

/**
 * A shortcode that names a folder with no matching files shows nothing. WordPress itself would fall back
 * to the post's own attachments when "include" is empty, so the output is settled here, before that.
 *
 * @param string                      $output Output so far.
 * @param array<string, mixed>|string $attr   Raw attributes.
 * @param string                      $type   Default media type.
 * @return string
 */
function empty_folder_output( $output, $attr, $type ) {
	if ( '' !== $output ) {
		return $output;
	}
	return array() === shortcode_ids_once( $attr, $type ) ? '<!-- Shelfwright: no files in this folder -->' : $output;
}
add_filter(
	'post_gallery',
	function ( $output, $attr ) {
		return empty_folder_output( (string) $output, $attr, 'image' );
	},
	10,
	2
);
add_filter(
	'post_playlist',
	function ( $output, $attr ) {
		$attr = is_array( $attr ) ? $attr : array();
		return empty_folder_output( (string) $output, $attr, 'video' === ( $attr['type'] ?? 'audio' ) ? 'video' : 'audio' );
	},
	10,
	2
);

/**
 * [gallery folder="logos"], [gallery media_category="logos"] and the same for [playlist]: fill "include".
 *
 * @param array<string, mixed> $out  Combined attributes.
 * @param array<string, mixed> $atts Raw attributes.
 * @param string               $type Default media type.
 * @return array<string, mixed>
 */
function fill_shortcode( $out, $atts, $type ) {
	$ids = shortcode_ids_once( $atts, $type );
	if ( null === $ids ) {
		return $out;
	}
	// Normally an empty folder never gets here (see empty_folder_output). If another plugin builds the
	// gallery from these attributes, an ID no attachment has keeps it empty: "0" or "" would mean "no filter".
	$out['include'] = $ids ? implode( ',', $ids ) : (string) PHP_INT_MAX;
	$out['orderby'] = 'rand' === strtolower( (string) ( $atts['orderby'] ?? '' ) ) ? 'rand' : 'post__in';
	return $out;
}
add_filter(
	'shortcode_atts_gallery',
	function ( $out, $pairs, $atts ) {
		return fill_shortcode( $out, $atts, 'image' );
	},
	10,
	3
);
add_filter(
	'shortcode_atts_playlist',
	function ( $out, $pairs, $atts ) {
		return fill_shortcode( $out, $atts, 'video' === ( $out['type'] ?? 'audio' ) ? 'video' : 'audio' );
	},
	10,
	3
);

/**
 * The Folder gallery block.
 */
add_action(
	'init',
	function () {
		register_block_type( SHELFWRIGHT_DIR . 'blocks/folder-gallery' );
	}
);

/**
 * Render the Folder gallery block with WordPress' own gallery markup.
 *
 * @param array<string, mixed> $a Block attributes.
 * @return string
 */
function render_gallery_block( $a ) {
	$folder = (int) ( $a['folder'] ?? 0 );
	if ( ! $folder ) {
		return '';
	}
	$ids = gallery_ids(
		array( $folder ),
		array(
			'limit'    => (int) ( $a['limit'] ?? 0 ),
			'orderby'  => (string) ( $a['orderby'] ?? 'menu_order' ),
			'order'    => (string) ( $a['order'] ?? 'ASC' ),
			'children' => ! empty( $a['subfolders'] ),
		)
	);
	if ( ! $ids ) {
		return '';
	}
	$size    = in_array( $a['size'] ?? 'medium', get_intermediate_image_sizes(), true ) || 'full' === ( $a['size'] ?? '' ) ? $a['size'] : 'medium';
	$link    = in_array( $a['link'] ?? 'file', array( 'file', 'none', 'post' ), true ) ? $a['link'] : 'file';
	$gallery = gallery_shortcode(
		array(
			'include' => implode( ',', $ids ),
			'columns' => max( 1, min( 9, (int) ( $a['columns'] ?? 3 ) ) ),
			'size'    => $size,
			'link'    => 'post' === $link ? '' : $link,
			'orderby' => 'post__in',
		)
	);
	return '<div ' . get_block_wrapper_attributes( array( 'class' => 'shelfwright-gallery' ) ) . '>' . $gallery . '</div>';
}
