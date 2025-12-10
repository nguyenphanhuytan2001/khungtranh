<?php
// Template snippet: place this at start of loop to preload first product image.
// Usage: include 'path/to/preload-lcp.php' at the top of your product loop template.
// It will output a <link rel="preload"> for the first product's thumbnail (if present).

global $wp_query;
static $wcvd_preload_done = false;

if ( $wcvd_preload_done ) {
    return;
}

$first_post = null;
if ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) && count( $wp_query->posts ) ) {
    $first_post = $wp_query->posts[0];
}

if ( $first_post ) {
    $thumb_id = get_post_thumbnail_id( $first_post->ID );
    if ( $thumb_id ) {
        $src = wp_get_attachment_image_url( $thumb_id, 'full' );
        if ( $src ) {
            // Preload LCP image (only for first item)
            echo '<link rel="preload" as="image" href="' . esc_url( $src ) . '">' . "\n";
            $wcvd_preload_done = true;
        }
    }
}