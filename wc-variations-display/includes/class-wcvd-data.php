<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'WCVD_Data' ) ) :

class WCVD_Data {

    const CACHE_GROUP = 'wcvd';
    const CACHE_TTL   = 12 * HOUR_IN_SECONDS;

    /** @var array<int,int[]> static cache trong request */
    private static $ids_cache = [];

    /**
     * Lấy danh sách variation ID nên hiển thị cho 1 product cha.
     * - Ưu tiên _wcvd_display_variations (kể cả mảng rỗng).
     * - Nếu chưa có, dùng global flags (_wcvd_display_all_in_loop, _wcvd_display_in_loop, exclude).
     * - Chỉ trả về ID hợp lệ (int, unique).
     */
    public static function get_display_variation_ids( $parent_id ) {
        $parent_id = (int) $parent_id;
        if ( $parent_id <= 0 ) {
            return [];
        }

        if ( isset( self::$ids_cache[ $parent_id ] ) ) {
            return self::$ids_cache[ $parent_id ];
        }

        $cache_key = 'wcvd_display_ids_v2_' . $parent_id;

        // 1) Object cache
        $cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( is_array( $cached ) ) {
            return self::$ids_cache[ $parent_id ] = $cached;
        }

        // 2) Transient fallback
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            wp_cache_set( $cache_key, $cached, self::CACHE_GROUP, self::CACHE_TTL );
            return self::$ids_cache[ $parent_id ] = $cached;
        }

        // 3) Build mới
        $ids = [];

        if ( metadata_exists( 'post', $parent_id, '_wcvd_display_variations' ) ) {
            $raw = get_post_meta( $parent_id, '_wcvd_display_variations', true );
            $ids = is_array( $raw ) ? $raw : [];
        } else {
            global $wpdb;

            $global_on = ( get_post_meta( $parent_id, '_wcvd_display_all_in_loop', true ) === 'yes' );

            if ( $global_on ) {
                $ids = $wpdb->get_col( $wpdb->prepare("
                    SELECT p.ID
                    FROM {$wpdb->posts} p
                    INNER JOIN {$wpdb->postmeta} m_thumb
                        ON m_thumb.post_id = p.ID AND m_thumb.meta_key = '_thumbnail_id'
                    LEFT JOIN {$wpdb->postmeta} m_ex
                        ON m_ex.post_id = p.ID AND m_ex.meta_key = '_wcvd_exclude_from_loop' AND m_ex.meta_value = 'yes'
                    WHERE p.post_parent = %d
                      AND p.post_type   = 'product_variation'
                      AND p.post_status IN ('publish','private')
                      AND m_ex.post_id IS NULL
                ", $parent_id ) );
            } else {
                $ids = $wpdb->get_col( $wpdb->prepare("
                    SELECT p.ID
                    FROM {$wpdb->posts} p
                    INNER JOIN {$wpdb->postmeta} m_in
                        ON m_in.post_id = p.ID AND m_in.meta_key = '_wcvd_display_in_loop' AND m_in.meta_value = 'yes'
                    INNER JOIN {$wpdb->postmeta} m_thumb
                        ON m_thumb.post_id = p.ID AND m_thumb.meta_key = '_thumbnail_id'
                    WHERE p.post_parent = %d
                      AND p.post_type   = 'product_variation'
                      AND p.post_status IN ('publish','private')
                ", $parent_id ) );
            }
        }

        $ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );

        wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, self::CACHE_TTL );
        set_transient( $cache_key, $ids, self::CACHE_TTL );

        return self::$ids_cache[ $parent_id ] = $ids;
    }

    /**
     * Xoá cache (object + transient + static) cho 1 product cha.
     */
    public static function clear_cache( $parent_id ) {
        $parent_id = (int) $parent_id;
        if ( $parent_id <= 0 ) {
            return;
        }
        $key = 'wcvd_display_ids_v2_' . $parent_id;
        delete_transient( $key );
        wp_cache_delete( $key, self::CACHE_GROUP );
        unset( self::$ids_cache[ $parent_id ] );
    }
}

endif;
