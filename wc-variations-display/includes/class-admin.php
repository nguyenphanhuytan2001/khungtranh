<?php
/**
 * Plugin Name: WC Variations Display (Global Toggle, Prefetch Optimized)
 * Description: Thêm checkbox "Hiển thị TẤT CẢ trong danh mục" ở đầu tab Variations + tối ưu cho nhiều biến thể (prefetch 1 lần, không truy vấn per-variation).
 * Version: 1.1.0
 * Author: Your Name
 * Text Domain: wc-variations-display
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'WCVD_Admin' ) ) :

final class WCVD_Admin {

    /**
     * Cache trạng thái theo product_id, để variation field không phải query per-variation.
     * ['global_on' => bool, 'include_set' => array[id=>true], 'exclude_set' => array[id=>true]]
     */
    private static $state = [];

    public function __construct() {
        // Giới hạn số biến thể mỗi trang trong admin (tránh load 1.5k một phát)
        add_filter( 'woocommerce_admin_meta_boxes_variations_per_page', function( $per_page ) {
            // ép về 50 nếu user đặt quá cao; vẫn tôn trọng nếu họ đặt thấp hơn
            if ( $per_page > 50 ) return 50;
            return $per_page;
        }, 999 );

        // UI: checkbox tổng ngay đầu tab Variations (render server-side)
        add_action( 'woocommerce_variable_product_before_variations', [ $this, 'render_global_toggle_in_variations' ], 5 );

        // UI: checkbox từng biến thể (đặt ở Pricing), sử dụng prefetch để không query per-variation
        add_action( 'woocommerce_variation_options_pricing', [ $this, 'variation_checkbox' ], 10, 3 );

        // Lưu từng biến thể (KHÔNG rebuild tại đây)
        add_action( 'woocommerce_save_product_variation', [ $this, 'save_variation_checkbox' ], 10, 2 );

        // Sau khi bấm "Save changes" (AJAX) ở tab Variations → rebuild MỘT LẦN
        add_action( 'woocommerce_ajax_save_product_variations', [ $this, 'rebuild_after_bulk_save' ], 10, 1 );

        // Đồng bộ khi thumbnail của variation đổi
        add_action( 'updated_post_meta', [ $this, 'maybe_rebuild_on_thumb_meta' ], 10, 4 );
        add_action( 'added_post_meta',   [ $this, 'maybe_rebuild_on_thumb_meta' ], 10, 4 );
        add_action( 'deleted_post_meta', [ $this, 'maybe_rebuild_on_thumb_meta_delete' ], 10, 4 );

        // AJAX: bật/tắt "hiển thị TẤT CẢ" + dọn meta + rebuild
        add_action( 'wp_ajax_wcvd_toggle_display_all', [ $this, 'ajax_toggle_display_all' ] );
    }

    /**
     * Prefetch 1 lần trạng thái include/exclude cho toàn bộ variations của 1 product.
     * Lưu vào self::$state[ $parent_id ] để dùng lại trong variation_checkbox().
     */
    private function prefetch_flags( $parent_id ) {
        if ( isset( self::$state[ $parent_id ] ) ) return;

        $global_on = get_post_meta( $parent_id, '_wcvd_display_all_in_loop', true ) === 'yes';

        global $wpdb;

        if ( $global_on ) {
            // Lấy danh sách bị exclude (ít), để mặc định CHECK tất cả còn lại
            $excluded = $wpdb->get_col( $wpdb->prepare("
                SELECT p.ID
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} m_ex
                    ON m_ex.post_id = p.ID
                   AND m_ex.meta_key = '_wcvd_exclude_from_loop'
                   AND m_ex.meta_value = 'yes'
                WHERE p.post_parent = %d
                  AND p.post_type   = 'product_variation'
                  AND p.post_status IN ('publish','private')
            ", $parent_id ) );
            $exclude_set = $excluded ? array_fill_keys( array_map( 'intval', $excluded ), true ) : [];
            self::$state[ $parent_id ] = [
                'global_on'  => true,
                'include_set'=> [],      // không cần
                'exclude_set'=> $exclude_set,
            ];
        } else {
            // Chế độ cũ: lấy danh sách được include
            $included = $wpdb->get_col( $wpdb->prepare("
                SELECT p.ID
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} m_in
                    ON m_in.post_id = p.ID
                   AND m_in.meta_key = '_wcvd_display_in_loop'
                   AND m_in.meta_value = 'yes'
                WHERE p.post_parent = %d
                  AND p.post_type   = 'product_variation'
                  AND p.post_status IN ('publish','private')
            ", $parent_id ) );
            $include_set = $included ? array_fill_keys( array_map( 'intval', $included ), true ) : [];
            self::$state[ $parent_id ] = [
                'global_on'  => false,
                'include_set'=> $include_set,
                'exclude_set'=> [],      // không cần
            ];
        }
    }

    /**
     * Render checkbox tổng + nút "Lưu cài đặt tổng" (không phụ thuộc file JS ngoài)
     * Đồng thời prefetch trạng thái để giảm query về 0 trong variation_checkbox().
     */
    public function render_global_toggle_in_variations() {
        global $post;
        if ( ! $post ) return;

        $product = wc_get_product( $post->ID );
        if ( ! $product || 'variable' !== $product->get_type() ) return;

        // Prefetch 1 lần
        $this->prefetch_flags( $post->ID );

        $on    = ! empty( self::$state[ $post->ID ]['global_on'] );
        $nonce = wp_create_nonce( 'wcvd_toggle_display_all' );
        ?>
        <div id="wcvd-global-controls" class="wcvd-global-controls" style="margin:12px 0;padding:12px;border:1px solid #ccd0d4;background:#fff;">
            <label style="display:inline-flex;align-items:center;gap:8px;">
                <input type="checkbox" id="wcvd_display_all_in_loop" <?php checked( $on ); ?> />
                <strong><?php esc_html_e( 'Hiển thị TẤT CẢ biến thể trong danh mục', 'wc-variations-display' ); ?></strong>
            </label>
            <button type="button" class="button button-primary" id="wcvd_apply_display_all" style="margin-left:8px;">
                <?php esc_html_e( 'Lưu cài đặt tổng', 'wc-variations-display' ); ?>
            </button>
            <span class="spinner" style="float:none;margin:0 0 0 6px;"></span>
            <p class="description" style="margin:8px 0 0;">
                <?php esc_html_e( 'Bật để mặc định hiển thị tất cả biến thể có thumbnail. Sau đó bỏ chọn thủ công ở các biến thể cần loại trừ.', 'wc-variations-display' ); ?>
            </p>
        </div>
        <script type="text/javascript">
        jQuery(function($){
            var $wrap = $('#wcvd-global-controls'),
                $btn  = $('#wcvd_apply_display_all'),
                $chk  = $('#wcvd_display_all_in_loop'),
                $spin = $wrap.find('.spinner');

            $btn.on('click', function(){
                $btn.prop('disabled', true);
                $spin.addClass('is-active');

                $.post(ajaxurl, {
                    action: 'wcvd_toggle_display_all',
                    nonce:  '<?php echo esc_js( $nonce ); ?>',
                    product_id: <?php echo (int) $post->ID; ?>,
                    turn_on: $chk.is(':checked') ? 1 : 0
                }).done(function(resp){
                    if (resp && resp.success) {
                        if (resp.data && resp.data.turned_on) {
                            // Khi bật tổng: check toàn bộ checkbox con trên UI để user bỏ bớt
                            $('input[name^="_wcvd_display_in_loop"]').prop('checked', true).trigger('change');
                        }
                    } else {
                        alert('<?php echo esc_js( __( 'Không áp dụng được. Vui lòng thử lại.', 'wc-variations-display' ) ); ?>');
                    }
                }).fail(function(){
                    alert('<?php echo esc_js( __( 'Lỗi kết nối. Vui lòng thử lại.', 'wc-variations-display' ) ); ?>');
                }).always(function(){
                    $btn.prop('disabled', false);
                    $spin.removeClass('is-active');
                });
            });
        });
        </script>
        <?php
    }

    /**
     * Field checkbox trong mỗi variation: đọc từ self::$state để TRÁNH query per-variation.
     */
    public function variation_checkbox( $loop, $variation_data, $variation ) {
        $parent_id = (int) $variation->post_parent;

        // Nếu chưa prefetch (trường hợp gọi hook qua AJAX reload), prefetch ngay:
        if ( ! isset( self::$state[ $parent_id ] ) ) {
            $this->prefetch_flags( $parent_id );
        }
        $st = self::$state[ $parent_id ] ?? [ 'global_on' => false, 'include_set' => [], 'exclude_set' => [] ];

        if ( ! empty( $st['global_on'] ) ) {
            $excluded = isset( $st['exclude_set'][ $variation->ID ] );
            $value    = $excluded ? '' : 'yes';
            $label    = __( 'Hiển thị trong danh mục (đang bật Hiển thị TẤT CẢ — bỏ check để loại trừ)', 'wc-variations-display' );
        } else {
            $included = isset( $st['include_set'][ $variation->ID ] );
            $value    = $included ? 'yes' : '';
            $label    = __( 'Hiển thị trong danh mục', 'wc-variations-display' );
        }

        woocommerce_wp_checkbox( [
            'id'            => "_wcvd_display_in_loop[{$loop}]",
            'name'          => "_wcvd_display_in_loop[{$loop}]",
            'wrapper_class' => 'form-row form-row-first',
            'label'         => $label,
            'value'         => $value,
            'cbvalue'       => 'yes',
        ] );
    }

    /** Lưu meta của từng variation (không rebuild tại đây) */
    public function save_variation_checkbox( $variation_id, $i ) {
        if ( ! current_user_can( 'edit_post', $variation_id ) ) return;

        $parent_id = (int) wp_get_post_parent_id( $variation_id );
        $global_on = $parent_id && ( get_post_meta( $parent_id, '_wcvd_display_all_in_loop', true ) === 'yes' );
        $checked   = ! empty( $_POST['_wcvd_display_in_loop'][ $i ] );

        if ( $global_on ) {
            // Chế độ tổng: lưu ngoại lệ
            if ( $checked ) {
                delete_post_meta( $variation_id, '_wcvd_exclude_from_loop' );
            } else {
                update_post_meta( $variation_id, '_wcvd_exclude_from_loop', 'yes' );
            }
            delete_post_meta( $variation_id, '_wcvd_display_in_loop' );
        } else {
            // Chế độ cũ: lưu include
            if ( $checked ) {
                update_post_meta( $variation_id, '_wcvd_display_in_loop', 'yes' );
            } else {
                delete_post_meta( $variation_id, '_wcvd_display_in_loop' );
            }
            delete_post_meta( $variation_id, '_wcvd_exclude_from_loop' );
        }
    }

    /** Rebuild sau khi lưu tất cả variations (AJAX) */
    public function rebuild_after_bulk_save( $product_id ) {
        if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) return;
        $this->rebuild_parent_variations_list( (int) $product_id );
        // Làm mới cache để lần render tiếp theo dùng dữ liệu mới
        unset( self::$state[ (int) $product_id ] );
    }

    /** AJAX: bật/tắt "Hiển thị TẤT CẢ" + dọn meta con + rebuild */
    public function ajax_toggle_display_all() {
        if ( ! current_user_can( 'edit_products' ) ) {
            wp_send_json_error( [ 'message' => 'permission_denied' ], 403 );
        }

        check_ajax_referer( 'wcvd_toggle_display_all', 'nonce' );

        $product_id = isset( $_POST['product_id'] ) ? (int) $_POST['product_id'] : 0;
        $turn_on    = ! empty( $_POST['turn_on'] );

        if ( ! $product_id ) {
            wp_send_json_error( [ 'message' => 'invalid_product' ], 400 );
        }

        if ( $turn_on ) {
            update_post_meta( $product_id, '_wcvd_display_all_in_loop', 'yes' );

            // Xoá nhanh meta ngoại lệ/bao gồm cũ (1 lệnh SQL, KHÔNG loop)
            global $wpdb;
            $wpdb->query( $wpdb->prepare("
                DELETE pm FROM {$wpdb->postmeta} pm
                INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                WHERE p.post_parent = %d
                  AND p.post_type   = 'product_variation'
                  AND pm.meta_key IN ('_wcvd_exclude_from_loop','_wcvd_display_in_loop')
            ", $product_id ) );
        } else {
            delete_post_meta( $product_id, '_wcvd_display_all_in_loop' );
            // Không mass-update meta con; admin sẽ tự include thủ công.
        }

        // Rebuild danh sách hiển thị
        $this->rebuild_parent_variations_list( $product_id );

        // Làm mới cache
        unset( self::$state[ (int) $product_id ] );

        wp_send_json_success( [ 'turned_on' => (bool) $turn_on ] );
    }

    /** Cốt lõi: build danh sách hiển thị bằng JOIN (NHANH) */
    private function rebuild_parent_variations_list( $parent_id ) {
        global $wpdb;

        $global_on = get_post_meta( $parent_id, '_wcvd_display_all_in_loop', true ) === 'yes';

        if ( $global_on ) {
            // Tất cả biến thể có thumbnail, trừ cái bị exclude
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
            // Chỉ biến thể có meta include + thumbnail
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

        $ids = array_values( array_unique( array_map( 'intval', (array) $ids ) ) );

        if ( $ids ) {
            update_post_meta( $parent_id, '_wcvd_display_variations', $ids );
        } else {
            delete_post_meta( $parent_id, '_wcvd_display_variations' );
        }
    }

    /** Khi _thumbnail_id đổi trên variation → rebuild để không lệch dữ liệu */
    public function maybe_rebuild_on_thumb_meta( $meta_id, $object_id, $meta_key, $meta_value ) {
        if ( '_thumbnail_id' !== $meta_key ) return;

        $post = get_post( $object_id );
        if ( ! $post || 'product_variation' !== $post->post_type ) return;

        $parent_id = (int) $post->post_parent;
        if ( $parent_id ) {
            $this->rebuild_parent_variations_list( $parent_id );
            unset( self::$state[ $parent_id ] );
        }
    }

    public function maybe_rebuild_on_thumb_meta_delete( $meta_ids, $object_id, $meta_key, $meta_value ) {
        $this->maybe_rebuild_on_thumb_meta( 0, $object_id, $meta_key, $meta_value );
    }
}

endif;

// Khởi tạo plugin khi WooCommerce sẵn sàng
add_action( 'plugins_loaded', function(){
    if ( class_exists( 'WooCommerce' ) ) {
        new WCVD_Admin();
    }
} );
