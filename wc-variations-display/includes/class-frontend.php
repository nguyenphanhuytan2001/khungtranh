<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class WCVD_Frontend {

    /** @var array<int,int[]> parent_id => variation IDs cấu hình hiển thị */
    private $display_variations = [];

    /** @var int[] variation IDs có trong TRANG HIỆN TẠI (để sửa title) */
    private $loop_variation_ids = [];

    /** @var string cache group cho object cache */
    private $cache_group = 'wcvd';

    /** @var int TTL cache giây */
    private $cache_ttl = 600; // 10 phút

    /** @var string option key cho versioned cache */
    private $cache_version_option = 'wcvd_cache_version';

    public function __construct() {
        // Chỉ chạy ở FRONTEND (không admin, không AJAX, không REST)
        if ( is_admin() || wp_doing_ajax() || ( defined('REST_REQUEST') && REST_REQUEST ) ) {
            return;
        }

        // Short-circuit main product loop
        add_filter( 'posts_pre_query', [ $this, 'intercept_main_product_loop' ], 10, 2 );

        // Title & permalink cho variation
        add_filter( 'the_title', [ $this, 'filter_variation_title' ], 10, 2 );
        add_filter( 'woocommerce_product_variation_get_permalink', [ $this, 'variation_permalink' ], 10, 2 );
        add_filter( 'post_type_link', [ $this, 'map_variation_post_type_link' ], 10, 2 );
        add_filter( 'post_link', [ $this, 'map_variation_post_link' ], 10, 3 );

        // Đảm bảo thẻ <a> trong grid dùng fragment-only (hash) thay vì query string ?v=
        add_action( 'init', [ $this, 'bootstrap_loop_links' ], 20 );

        // Redirect cũ ?preselect= hoặc ?v= sang fragment-only (#v=) để tránh cache-bust trên lần truy cập sau
        add_action( 'template_redirect', [ $this, 'redirect_old_preselect_links' ] );

        // Cache invalidation hooks
        add_action( 'save_post', [ $this, 'maybe_bump_cache_on_save' ], 10, 3 );
        add_action( 'added_post_meta', [ $this, 'maybe_bump_cache_on_meta_change' ], 10, 4 );
        add_action( 'updated_post_meta', [ $this, 'maybe_bump_cache_on_meta_change' ], 10, 4 );
        add_action( 'deleted_post_meta', [ $this, 'maybe_bump_cache_on_meta_change' ], 10, 4 );
    }

    /* ======================= INTERCEPT MAIN LOOP (ID-FIRST) ======================= */

    public function intercept_main_product_loop( $return, $q ) {
        // Chỉ áp dụng cho main query của shop/category/tag
        if ( ! ( $q instanceof WP_Query ) || ! $q->is_main_query() ) {
            return $return;
        }
        if ( ! ( is_post_type_archive( 'product' ) || is_tax( [ 'product_cat', 'product_tag', 'product_brand' ] ) || ( function_exists( 'is_shop' ) && is_shop() ) ) ) {
            return $return;
        }

        // Lấy danh sách ID đã flatten (toàn bộ), dùng cache
        $all_ids = $this->get_all_flatten_ids_for_query( $q );
        if ( empty( $all_ids ) ) {
            return $return; // để WP tiếp tục query mặc định (an toàn)
        }

        // Tính trang hiện tại
        $ppp   = $this->get_products_per_page( $q );
        $paged = $this->get_current_paged();

        $total      = count( $all_ids );
        $max_pages  = (int) ceil( $total / max( 1, $ppp ) );
        $offset     = max( 0, ( $paged - 1 ) * max( 1, $ppp ) );
        $page_ids   = array_slice( $all_ids, $offset, $ppp );

        if ( empty( $page_ids ) ) {
            // Tránh 404 sai, trả mảng rỗng nhưng set found_posts
            $q->found_posts   = $total;
            $q->max_num_pages = max( 1, $max_pages );
            return [];
        }

        // Hydrate WP_Post cho TRANG HIỆN TẠI duy nhất
        $posts = get_posts( [
            'post_type'              => [ 'product', 'product_variation' ],
            'post__in'               => $page_ids,
            'orderby'                => 'post__in',
            'numberposts'            => -1,
            'suppress_filters'       => true,
            'post_status'            => 'publish',
            'update_post_term_cache' => false,
            'update_post_meta_cache' => true,
            'fields'                 => 'all',
        ] );

        // Cập nhật đếm/trang cho query hiện tại
        $q->found_posts   = $total;
        $q->max_num_pages = max( 1, $max_pages );

        // Lưu danh sách variation ID có trong TRANG để filter title sau này
        $this->loop_variation_ids = array_values( array_map(
            'intval',
            array_filter( wp_list_pluck( array_filter( $posts, function( $p ) {
                return ( $p instanceof WP_Post ) && $p->post_type === 'product_variation';
            } ), 'ID' ) )
        ) );

        // Trả thẳng posts để short-circuit query mặc định
        return $posts;
    }

    /**
     * Tạo (hoặc lấy từ cache) danh sách ID đã flatten theo thứ tự parent:
     * - Ưu tiên variation trong _wcvd_display_variations có thumbnail
     * - Nếu parent không có variation hợp lệ, dùng parent product
     */
    private function get_all_flatten_ids_for_query( WP_Query $q ) {
        global $wpdb;

        $cache_key = $this->build_cache_key_for_query( $q );
        $cached    = wp_cache_get( $cache_key, $this->cache_group );
        if ( false !== $cached ) {
            return $cached;
        }
        // Fallback transient nếu không có persistent object cache
        $cached_t = get_transient( $cache_key );
        if ( false !== $cached_t ) {
            wp_cache_set( $cache_key, $cached_t, $this->cache_group, $this->cache_ttl );
            return $cached_t;
        }

        // 1) Lấy toàn bộ parent (fields=ids, no paging) theo điều kiện hiện tại
        $parent_ids = $this->query_parent_ids_from_wp_query( $q );
        if ( empty( $parent_ids ) ) {
            wp_cache_set( $cache_key, [], $this->cache_group, $this->cache_ttl );
            set_transient( $cache_key, [], $this->cache_ttl );
            return [];
        }

        // 2) Lấy mapping meta _wcvd_display_variations cho những parent đó
        $display_map = $this->load_display_variations_map( $parent_ids ); // parent_id => [vid,...]

        // 3) Gom tất cả variation ID xuất hiện để kiểm tra thumbnail 1 lần
        $all_vids = [];
        foreach ( $display_map as $vids ) {
            foreach ( (array) $vids as $v ) {
                $v = (int) $v;
                if ( $v > 0 ) { $all_vids[$v] = true; }
            }
        }
        $all_vids = array_keys( $all_vids );

        // 4) Lấy tập variation có thumbnail (dùng 1 query meta cho mỗi chunk)
        $has_thumb = [];
        if ( ! empty( $all_vids ) ) {
            $chunks = array_chunk( $all_vids, 1000 );
            foreach ( $chunks as $chunk ) {
                $in = implode( ',', array_map( 'absint', $chunk ) );
                if ( ! $in ) continue;
                $rows = $wpdb->get_col(
                    "SELECT post_id
                     FROM {$wpdb->postmeta}
                     WHERE meta_key = '_thumbnail_id' AND post_id IN ($in)"
                );
                foreach ( (array) $rows as $pid ) {
                    $has_thumb[ (int) $pid ] = true;
                }
            }
        }

        // 5) Trải phẳng theo thứ tự parent
        $flatten_ids = [];

        // Preload parent publish status in bulk to avoid get_post in loop when possible
        $parent_status = [];
        $chunks = array_chunk( array_map( 'absint', $parent_ids ), 1000 );
        foreach ( $chunks as $pc ) {
            $in = implode( ',', $pc );
            if ( ! $in ) continue;
            $rows = $wpdb->get_results(
                "SELECT ID, post_status FROM {$wpdb->posts} WHERE ID IN ($in) AND post_type='product'"
            );
            foreach ( (array) $rows as $r ) {
                $parent_status[ (int) $r->ID ] = $r->post_status;
            }
        }

        foreach ( $parent_ids as $pid ) {
            $vids = isset( $display_map[ $pid ] ) ? (array) $display_map[ $pid ] : [];

            // Lọc chỉ variation publish & có thumbnail
            $valid_vids = [];
            if ( ! empty( $vids ) ) {
                $vid_chunks = array_chunk( array_map( 'absint', $vids ), 1000 );
                foreach ( $vid_chunks as $vc ) {
                    $in = implode( ',', $vc );
                    $rows = $wpdb->get_results(
                        "SELECT ID, post_status FROM {$wpdb->posts}
                         WHERE ID IN ($in) AND post_type='product_variation'"
                    );
                    foreach ( (array) $rows as $row ) {
                        $id = (int) $row->ID;
                        if ( $row->post_status === 'publish' && isset( $has_thumb[ $id ] ) ) {
                            $valid_vids[] = $id;
                        }
                    }
                }
            }

            if ( ! empty( $valid_vids ) ) {
                // Giữ đúng thứ tự cấu hình trong meta
                foreach ( $vids as $v ) {
                    $v = (int) $v;
                    if ( in_array( $v, $valid_vids, true ) ) {
                        $flatten_ids[] = $v;
                    }
                }
            } else {
                // Fallback về parent product nếu parent publish
                $pp_status = isset( $parent_status[ (int) $pid ] ) ? $parent_status[ (int) $pid ] : '';
                if ( $pp_status === 'publish' ) {
                    $flatten_ids[] = $pid;
                }
            }
        }

        // Cache kết quả
        wp_cache_set( $cache_key, $flatten_ids, $this->cache_group, $this->cache_ttl );
        set_transient( $cache_key, $flatten_ids, $this->cache_ttl );

        return $flatten_ids;
    }

    private function build_cache_key_for_query( WP_Query $q ) {
        $key_parts = [
            'wcvd_v2',
            'version'     => $this->get_cache_version(),
            'is_shop'     => (int) ( function_exists('is_shop') && is_shop() ),
            'is_archive'  => (int) is_post_type_archive('product'),
            'tax'         => [],
            'orderby'     => $q->get('orderby'),
            'order'       => $q->get('order'),
            'ppp'         => (int) $q->get('posts_per_page'),
        ];
        if ( isset( $q->tax_query ) && is_object( $q->tax_query ) ) {
            $key_parts['tax'] = $q->tax_query->queries;
        }
        return 'wcvd:' . md5( wp_json_encode( $key_parts ) );
    }

    private function query_parent_ids_from_wp_query( WP_Query $q ) {
        $args = $this->build_clone_args_from_query( $q );
        if ( empty( $args ) ) return [];

        $all_parents_q  = new WP_Query( $args );
        return array_values( array_unique( array_map( 'intval', (array) $all_parents_q->posts ) ) );
    }

    private function load_display_variations_map( array $all_parent_ids ) {
        global $wpdb;

        $map = [];
        $chunks = array_chunk( $all_parent_ids, 800 );
        foreach ( $chunks as $ids_chunk ) {
            $in = implode( ',', array_map( 'absint', $ids_chunk ) );
            if ( $in === '' ) { continue; }
            $rows = $wpdb->get_results(
                "SELECT post_id, meta_value
                 FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wcvd_display_variations'
                   AND post_id IN ($in)"
            );
            foreach ( (array) $rows as $row ) {
                $ids = maybe_unserialize( $row->meta_value );
                if ( is_array( $ids ) ) {
                    $map[ (int) $row->post_id ] = array_map( 'absint', $ids );
                }
            }
        }
        return $map;
    }

    private function build_clone_args_from_query( WP_Query $q ) {
        $args = $q->query_vars;

        $args['post_type']               = 'product';
        $args['post_status']             = 'publish';
        $args['fields']                  = 'ids';
        $args['posts_per_page']          = -1;
        $args['paged']                   = 1;
        $args['nopaging']                = true;
        $args['no_found_rows']           = true;
        $args['update_post_meta_cache']  = false;
        $args['update_post_term_cache']  = false;
        $args['ignore_sticky_posts']     = true;

        if ( isset( $q->tax_query ) && is_object( $q->tax_query ) ) {
            $args['tax_query'] = $q->tax_query->queries;
        }

        $args['suppress_filters'] = false;
        $args['wc_query']         = 'product_query';

        unset( $args['offset'], $args['pagename'] );

        if ( $q->get( 's' ) )       { $args['s'] = $q->get( 's' ); }
        if ( $q->get( 'orderby' ) ) { $args['orderby'] = $q->get( 'orderby' ); }
        if ( $q->get( 'order' ) )   { $args['order'] = $q->get( 'order' ); }

        return $args;
    }

    private function get_current_paged() {
        $paged = get_query_var( 'paged' );
        if ( ! $paged ) {
            $paged = get_query_var( 'page' );
        }
        $paged = $paged ? (int) $paged : 1;
        return max( 1, $paged );
    }

    private function get_products_per_page( $q ) {
        $per_page = 0;
        if ( $q && $q instanceof WP_Query ) {
            $per_page = (int) $q->get( 'posts_per_page' );
        }
        if ( $per_page > 0 ) {
            return $per_page;
        }
        $per_page = (int) apply_filters( 'loop_shop_per_page', get_option( 'posts_per_page', 12 ) );
        return $per_page > 0 ? $per_page : 12;
    }

    /* ======================= TITLES ======================= */

    public function filter_variation_title( $title, $post_id ) {
        if ( is_admin() || wp_doing_ajax() || ( defined('REST_REQUEST') && REST_REQUEST ) ) {
            return $title;
        }
        if ( ! in_array( (int) $post_id, $this->loop_variation_ids, true ) ) {
            return $title;
        }

        $post = get_post( $post_id );
        if ( ! $post || $post->post_type !== 'product_variation' ) {
            return $title;
        }

        $variation = wc_get_product( $post_id );
        if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
            return $title;
        }

        $parent = wc_get_product( $variation->get_parent_id() );
        if ( ! $parent ) {
            return $title;
        }

        $display_value = $this->first_attribute_display_value( $variation );
        return $display_value ? ( $parent->get_name() . ' – ' . $display_value ) : $parent->get_name();
    }

    private function first_attribute_display_value( WC_Product_Variation $variation ) {
        $attrs = (array) $variation->get_attributes();
        if ( empty( $attrs ) ) {
            return '';
        }
        $key = array_key_first( $attrs );
        $val = $attrs[ $key ];
        if ( empty( $val ) ) {
            return '';
        }
        $clean_key = preg_replace( '/^attribute_/', '', $key );

        if ( taxonomy_exists( $clean_key ) ) {
            $term = get_term_by( 'slug', $val, $clean_key );
            return $term && ! is_wp_error( $term ) ? $term->name : wc_attribute_label( $clean_key );
        }

        return wc_clean( is_string( $val ) ? ucfirst( $val ) : '' );
    }

    /* ======================= PERMALINKS (fragment-only: #v<id>) ======================= */

    public function variation_permalink( $permalink, $product ) {
        if ( $product && is_a( $product, 'WC_Product_Variation' ) ) {
            $parent_id = $product->get_parent_id();
            if ( $parent_id ) {
                $vid = (int) $product->get_id();
                // Use fragment-only to avoid cache bust by query string
                return get_permalink( $parent_id ) . '#v' . $vid;
            }
        }
        return $permalink;
    }

    public function map_variation_post_type_link( $permalink, $post ) {
        if ( $post && $post instanceof WP_Post && $post->post_type === 'product_variation' ) {
            $parent = wp_get_post_parent_id( $post->ID );
            if ( $parent ) {
                $vid = (int) $post->ID;
                return get_permalink( $parent ) . '#v' . $vid;
            }
        }
        return $permalink;
    }

    public function map_variation_post_link( $permalink, $post, $leavename ) {
        if ( $post && $post instanceof WP_Post && $post->post_type === 'product_variation' ) {
            $parent = wp_get_post_parent_id( $post->ID );
            if ( $parent ) {
                $vid = (int) $post->ID;
                return get_permalink( $parent ) . '#v' . $vid;
            }
        }
        return $permalink;
    }

    /* ======================= LOOP LINK MARKUP (fragment-only) ======================= */

    public function bootstrap_loop_links() {
        if ( has_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open' ) ) {
            remove_action( 'woocommerce_before_shop_loop_item', 'woocommerce_template_loop_product_link_open', 10 );
        }
        if ( has_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_product_link_close' ) ) {
            remove_action( 'woocommerce_after_shop_loop_item', 'woocommerce_template_loop_product_link_close', 5 );
        }

        add_action( 'woocommerce_before_shop_loop_item', [ $this, 'wcvd_template_loop_product_link_open' ], 10 );
        add_action( 'woocommerce_after_shop_loop_item', [ $this, 'wcvd_template_loop_product_link_close' ], 5 );
    }

    public function wcvd_template_loop_product_link_open() {
        global $post;

        $url = '';
        if ( $post instanceof WP_Post && $post->post_type === 'product_variation' ) {
            $parent = wp_get_post_parent_id( $post->ID );
            if ( $parent ) {
                $vid = (int) $post->ID;
                // Fragment-only link to avoid cache miss on click from category page
                $url = get_permalink( $parent ) . '#v' . $vid;
            }
        }
        if ( ! $url ) {
            $url = get_permalink( $post ? $post->ID : 0 );
        }

        echo '<a href="' . esc_url( $url ) . '" class="woocommerce-LoopProduct-link woocommerce-loop-product__link">';
    }

    public function wcvd_template_loop_product_link_close() {
        echo '</a>';
    }

    /* ======================= REDIRECT LEGACY QUERY PARAMS TO FRAGMENT ======================= */

    public function redirect_old_preselect_links() {
        // Handle legacy ?preselect= -> redirect to fragment-only
        if ( isset( $_GET['preselect'] ) ) {
            $vid = absint( $_GET['preselect'] );
            if ( $vid ) {
                $parent = wp_get_post_parent_id( $vid );
                if ( $parent ) {
                    $url = get_permalink( $parent ) . '#v' . $vid;
                    wp_safe_redirect( $url, 301 );
                    exit;
                }
            }
        }

        // If someone requested ?v= intentionally (legacy behavior), redirect to parent permalink + fragment-only.
        // This reduces cache misses for subsequent requests because fragment isn't sent to server.
        if ( isset( $_GET['v'] ) ) {
            $vid = absint( $_GET['v'] );
            if ( $vid ) {
                $parent = wp_get_post_parent_id( $vid );
                if ( $parent ) {
                    $url = get_permalink( $parent ) . '#v' . $vid;
                    wp_safe_redirect( $url, 301 );
                    exit;
                }
            }
        }
    }

    /* ======================= CACHE VERSIONING & INVALIDATION ======================= */

    private function get_cache_version() {
        $v = get_option( $this->cache_version_option );
        if ( ! $v ) {
            $v = 1;
            add_option( $this->cache_version_option, $v, '', 'no' );
        }
        return (int) $v;
    }

    private function bump_cache_version() {
        $v = $this->get_cache_version();
        $v++;
        update_option( $this->cache_version_option, $v, false );
    }

    public function maybe_bump_cache_on_save( $post_id, $post, $update ) {
        if ( ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
            return;
        }
        $this->bump_cache_version();
    }

    public function maybe_bump_cache_on_meta_change( $meta_id, $post_id, $meta_key, $meta_value = '' ) {
        if ( in_array( $meta_key, [ '_wcvd_display_variations', '_thumbnail_id' ], true ) ) {
            $this->bump_cache_version();
        }
    }

    /* ======================= PUBLIC WRAPPER FOR PRECOMPUTE ======================= */

    /**
     * Public helper để precompute cache cho một tập query vars.
     * Sử dụng từ WP-CLI hoặc cron để tránh tính nặng trên request trực tiếp.
     *
     * @param array $query_vars WP_Query args (same as query_vars)
     * @return array flattened ids computed
     */
    public function precompute_for_query_vars( array $query_vars ) {
        $q = new WP_Query( $query_vars );
        return $this->get_all_flatten_ids_for_query( $q );
    }
}