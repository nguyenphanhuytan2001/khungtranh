<?php
// WP-CLI command: wp wcvd precompute [--categories] [--shop]
// Place this file in your plugin and include it (or register via main plugin file).
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'wcvd precompute', function( $args, $assoc_args ) {
        $start = microtime( true );
        $frontend_class = 'WCVD_Frontend';
        if ( ! class_exists( $frontend_class ) ) {
            WP_CLI::error( "Class {$frontend_class} not found. Ensure plugin is loaded." );
            return;
        }
        $inst = new $frontend_class();

        $do_shop = isset( $assoc_args['shop'] ) ? true : false;
        $do_categories = isset( $assoc_args['categories'] ) ? true : false;

        if ( ! $do_shop && ! $do_categories ) {
            // Default: run shop + all categories
            $do_shop = true;
            $do_categories = true;
        }

        if ( $do_shop ) {
            WP_CLI::log( "Precomputing shop (is_shop / archive)..." );
            $query_vars = [
                'post_type' => 'product',
                'posts_per_page' => -1,
                'wc_query' => 'product_query',
            ];
            $res = $inst->precompute_for_query_vars( $query_vars );
            WP_CLI::log( "Shop flattened_count=" . count( $res ) );
        }

        if ( $do_categories ) {
            $terms = get_terms( [
                'taxonomy' => 'product_cat',
                'hide_empty' => false,
            ] );
            $total_terms = is_array( $terms ) ? count( $terms ) : 0;
            WP_CLI::log( "Found {$total_terms} product_cat terms; precomputing each..." );
            $i = 0;
            if ( is_array( $terms ) ) {
                foreach ( $terms as $term ) {
                    $i++;
                    WP_CLI::log( "  [{$i}/{$total_terms}] term_id={$term->term_id} slug={$term->slug}" );
                    $qv = [
                        'post_type' => 'product',
                        'posts_per_page' => -1,
                        'tax_query' => [
                            [
                                'taxonomy' => 'product_cat',
                                'field'    => 'term_id',
                                'terms'    => (int) $term->term_id,
                            ],
                        ],
                        'wc_query' => 'product_query',
                    ];
                    $res = $inst->precompute_for_query_vars( $qv );
                    WP_CLI::log( "    flattened_count=" . count( $res ) );
                }
            }
        }

        $time = microtime( true ) - $start;
        WP_CLI::success( "Done. Took " . round( $time, 2 ) . "s" );
    } );
}