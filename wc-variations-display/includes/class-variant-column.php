<?php
/**
 * Plugin Name: WC Variations Display – Frontend Column (Optimized & Fixed)
 * Description: Hiển thị cột biến thể tối ưu, giữ trượt info, auto chọn biến thể, popup trên mobile...
 * Version: 2.1.0
 */

if(!defined('ABSPATH')) exit;
if(!defined('WCVD_PLUGIN_URL')) define('WCVD_PLUGIN_URL', plugin_dir_url(__FILE__));
if(!class_exists('WCVD_Variant_Column')) :

class WCVD_Variant_Column {
    // distinct handles for style and script (avoid confusion/overrides)
    const HANDLE_STYLE  = 'wcvd-variant-column-style';
    const HANDLE_SCRIPT = 'wcvd-variant-column-script';
    const PER_PAGE      = 5;

    private static $rendered_ids = [];
    // cache group (use same group as WCVD_Data if available)
    private static $cache_group = 'wcvd';

    public function __construct() {
        add_shortcode('wcvd_variant_column', [$this, 'shortcode']);
        add_action('woocommerce_before_single_product_summary', [$this, 'maybe_replace_gallery'], 5);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('wp_ajax_wcvd_load_more',        [$this, 'ajax_load_more']);
        add_action('wp_ajax_nopriv_wcvd_load_more', [$this, 'ajax_load_more']);
        add_filter('script_loader_tag', [$this, 'add_defer_to_script'], 10, 2);

        // if WCVD_Data exists, try to reuse its cache group constant
        if ( class_exists('WCVD_Data') && defined('WCVD_Data::CACHE_GROUP') ) {
            // nothing to do; just prefer same group name
        }
    }

    public function add_defer_to_script($tag, $handle) {
        if ($handle === self::HANDLE_SCRIPT) return str_replace('<script ', '<script defer ', $tag);
        return $tag;
    }

    public function register_assets() {
        if(!function_exists('is_product') || !is_product()) return;
        $css = trailingslashit(WCVD_PLUGIN_URL) . 'assets/wcvd-variant-column.css';
        $js  = trailingslashit(WCVD_PLUGIN_URL) . 'assets/wcvd-variant-column.js';

        // Variation add-to-cart script (WP/WC core)
        wp_enqueue_script('wc-add-to-cart-variation');

        // register style & script (don't enqueue here - enqueue only when rendering)
        wp_register_style(self::HANDLE_STYLE,  $css, [], '2.1.0');
        wp_register_script(self::HANDLE_SCRIPT, $js,  ['jquery','wc-add-to-cart-variation'], '2.1.0', true);

        // We still provide a global fallback wcvdVars (not per-column specific)
        wp_localize_script(self::HANDLE_SCRIPT, 'wcvdVars', [
            'ajax'            => admin_url('admin-ajax.php'),
        ]);
    }

    public function shortcode() {
        if(!function_exists('is_product') || !is_product()) return '';
        global $product;
        return $this->render_column($product);
    }

    public function maybe_replace_gallery() {
        if(!function_exists('is_product') || !is_product()) return;
        global $product;
        if(!$product || 'variable' !== $product->get_type()) return;
        $content = get_post_field('post_content', get_the_ID());
        if(has_shortcode($content, 'wcvd_variant_column')) return;
        remove_action('woocommerce_before_single_product_summary', 'woocommerce_show_product_images', 20);
        add_action('woocommerce_before_single_product_summary', function() use ($product){
            echo $this->render_column($product);
        }, 20);
    }

    /**
     * Lấy danh sách variation IDs hợp lệ nhưng tối ưu:
     * - Sử dụng WCVD_Data::get_display_variation_ids (DB + cache) nếu có
     * - Sau đó chỉ instantiate wc_get_product() cho các variation được render (vì render_page_items chỉ in ra PER_PAGE)
     * - Tuy nhiên để đảm bảo FIFO/ordering & preselect check, chúng ta cần danh sách đầy đủ IDs (nhưng không instantiate hàng nghìn sản phẩm).
     * => WCVD_Data trả về IDs phù hợp (thumbnail, exclude flags) bằng query DB nhanh.
     */
    private function get_valid_variations( WC_Product_Variable $product ) {
        $pid = (int)$product->get_id();
        if ($pid <= 0) return [];

        // cache key (object cache)
        $cache_group = defined('WCVD_Data') && defined('WCVD_Data::CACHE_GROUP') ? WCVD_Data::CACHE_GROUP : self::$cache_group;
        $cache_key = 'wcvd_valid_ids_v1_' . $pid;
        $cached = wp_cache_get($cache_key, $cache_group);
        if (is_array($cached)) {
            return $cached;
        }

        // Use WCVD_Data if available to fetch candidate IDs efficiently (ensures thumbnail presence, respects exclude flags)
        if ( class_exists('WCVD_Data') ) {
            $candidate_ids = WCVD_Data::get_display_variation_ids( $pid );
        } else {
            $candidate_ids = $product->get_children();
        }

        $out = [];
        // We will lazy-check purchasable and image only when rendering pages.
        // But to keep parity với behavior cũ (loại bỏ non-purchasable), we filter here.
        foreach ( $candidate_ids as $vid ) {
            // instantiate only minimal time; candidates likely far fewer than raw children
            $v = wc_get_product($vid);
            if ( ! $v ) continue;
            if ( ! $v->is_purchasable() ) continue;
            // ensure we have an image (WCVD_Data already ensures thumbnail but in fallback we verify)
            if ( ! $v->get_image_id() ) continue;
            $out[] = (int) $vid;
        }

        // cache result to object cache & transient to speed up AJAX calls
        wp_cache_set($cache_key, $out, $cache_group, 12 * HOUR_IN_SECONDS);
        set_transient($cache_key, $out, 12 * HOUR_IN_SECONDS);

        return $out;
    }

    private function render_column(WC_Product $product) {
        $pid = $product->get_id();
        if(isset(self::$rendered_ids[$pid])) return '';
        self::$rendered_ids[$pid] = true;
        if('variable' !== $product->get_type()) return '';

        // Use optimized valid list
        $ids = $this->get_valid_variations($product);
        if(empty($ids)) return '';

        $preselect_id = isset($_GET['v']) ? absint($_GET['v']) : 0;
        if($preselect_id > 0 && in_array($preselect_id, $ids, true)) {
            $ids = array_values(array_merge([$preselect_id], array_diff($ids,[$preselect_id])));
        } else $preselect_id = 0;

        // enqueue assets only when we really render
        wp_enqueue_style(self::HANDLE_STYLE);
        wp_enqueue_script(self::HANDLE_SCRIPT);

        $nonce = wp_create_nonce('wcvd_nonce');

        // Build per-column data to avoid relying only on global wcvdVars (which can be overwritten if multiple columns)
        $col_data = [
            'ajax'            => admin_url('admin-ajax.php'),
            'nonce'           => $nonce,
            'pid'             => $product->get_id(),
            'per_page'        => self::PER_PAGE,
            'variant_count'   => count($ids),
            'heavy_threshold' => 300,
            'preselect_id'    => $preselect_id,
            'i18n'            => [
                'more'        => __('Xem thêm', 'wcvd'),
                'add_to_cart' => __('Thêm vào giỏ', 'wcvd'),
            ],
            'flags'           => [
                'scroll_sync' => true,
                'prefetch'    => true,
            ],
        ];
        // Output markup with data-wcvd attribute for per-column config (JSON-encoded)
        ob_start(); ?>
        <div class="wcvd-variant-column"
             data-product="<?php echo esc_attr($product->get_id()); ?>"
             data-nonce="<?php echo esc_attr($nonce); ?>"
             data-page="1"
             data-wcvd="<?php echo esc_attr(wp_json_encode($col_data)); ?>"
             aria-label="<?php esc_attr_e('Variant gallery','wcvd'); ?>">
            <div class="wcvd-variant-list" role="list">
                <?php
                // only render first page (slice)
                $this->render_page_items($product, array_slice($ids, 0, self::PER_PAGE), true);
                ?>
            </div>
            <?php if(count($ids) > self::PER_PAGE): ?>
                <button class="wcvd-loadmore button alt" type="button">
                    <?php echo esc_html($col_data['i18n']['more']); ?>
                </button>
            <?php endif; ?>
        </div>
        <?php return ob_get_clean();
    }

    private function render_page_items(WC_Product $product, array $slice, $is_first_batch=false) {
        $i = 0;
        foreach($slice as $vid) {
            $v = wc_get_product($vid);
            if(!$v) continue;
            // keep behaviour: skip if no image or not purchasable (in case caching got stale)
            if ( !$v->is_purchasable() || !$v->get_image_id() ) continue;

            $attrs = $v->get_attributes();
            $json  = esc_attr(wp_json_encode($attrs));
            $img_id = $v->get_image_id();

            // Try to avoid expensive metadata calls unless necessary.
            $width = $height = null;
            if($img_id) {
                $meta = wp_get_attachment_metadata($img_id);
                $width  = !empty($meta['width'])  ? (int)$meta['width']  : null;
                $height = !empty($meta['height']) ? (int)$meta['height'] : null;
            }

            $attr_img = [
                'loading' => 'lazy',
                'class'   => 'wcvd-variant-img',
            ];
            if($width) $attr_img['width'] = $width;
            if($height) $attr_img['height'] = $height;

            if($is_first_batch && $i==0) {
                $attr_img['fetchpriority'] = 'high';
                $attr_img['decoding']      = 'async';
            }
            $img = $img_id ? wp_get_attachment_image($img_id, 'medium', false, $attr_img) : '';

            printf(
                "<button class='wcvd-variant-item' role='listitem' aria-pressed='false' data-variation-id='%d' data-variation-attrs='%s'>%s</button>",
                (int)$vid, $json, $img
            );
            $i++;
        }
    }

    public function ajax_load_more() {
        check_ajax_referer('wcvd_nonce', 'nonce');
        $pid  = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
        $page = isset($_POST['page']) ? max(1, absint($_POST['page'])) : 1;
        $product = wc_get_product($pid);
        if(!$product || 'variable' !== $product->get_type()){
            wp_send_json_error(['message'=>'Invalid product']);
        }

        // Use same optimized list
        $all = $this->get_valid_variations($product);

        $offset = $page * self::PER_PAGE;
        $slice  = array_slice($all, $offset, self::PER_PAGE);

        ob_start();
        $this->render_page_items($product, $slice, false);
        $html = ob_get_clean();

        $next_page = $page + 1;
        $has_more  = count($all) > $next_page * self::PER_PAGE;
        wp_send_json_success([
            'html'     => $html,
            'has_more' => $has_more,
            'next'     => $next_page,
        ]);
    }
}
new WCVD_Variant_Column();
endif;