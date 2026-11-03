<?php
/**
 * Folder gallery block on the front end.
 *
 * @package Shelfwright
 *
 * @var array<string, mixed> $attributes Block attributes.
 */

defined( 'ABSPATH' ) || exit;

echo \Shelfwright\render_gallery_block( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gallery_shortcode() and get_block_wrapper_attributes() return escaped markup.
