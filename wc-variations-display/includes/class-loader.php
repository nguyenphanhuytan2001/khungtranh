<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * WC Variations Display - Loader
 *
 * Modules:
 * - WCVD_Data
 * - WCVD_Admin
 * - WCVD_Frontend
 * - WCVD_Variant_Column
 *
 * This loader:
 * - defines WCVD_PLUGIN_DIR reliably
 * - includes class files
 * - waits for plugins_loaded / woocommerce_loaded before instantiating modules that depend on WooCommerce
 * - conditionally loads WP-CLI helper and preload snippet only when appropriate
 */

if ( ! defined( 'WCVD_PLUGIN_DIR' ) ) {
    // Assuming this loader is in plugin-root/includes/, dirname( __DIR__ ) -> plugin root
    define( 'WCVD_PLUGIN_DIR', trailingslashit( dirname( __DIR__ ) ) );
}

class WC_Variations_Display_Loader {

    public function __construct() {
        $this->includes();

        // Defer initialization until plugins_loaded so WooCommerce has a chance to load.
        add_action( 'plugins_loaded', [ $this, 'init' ], 20 );
    }

    /**
     * Init called on plugins_loaded
     */
    public function init() {
        // If WooCommerce not loaded yet, try to wait for it
        if ( ! class_exists( 'WooCommerce' ) ) {
            // If WC fires woocommerce_loaded, hook into it; otherwise give up (modules will not run)
            if ( has_action( 'woocommerce_loaded' ) || ! did_action( 'woocommerce_loaded' ) ) {
                add_action( 'woocommerce_loaded', [ $this, 'maybe_init_after_wc' ], 10 );
                return;
            } else {
                // final check — if still not present, do not instantiate WC-dependent modules
                return;
            }
        }

        // WooCommerce present now
        $this->maybe_init_after_wc();
    }

    /**
     * Instantiate modules that require WooCommerce.
     */
    public function maybe_init_after_wc() {
        // Admin module: only in admin
        if ( is_admin() && class_exists( 'WCVD_Admin' ) ) {
            try {
                new WCVD_Admin();
            } catch ( \Throwable $e ) {
                // fail-safe: don't crash admin if admin class has issues
                error_log( 'WCVD_Admin init error: ' . $e->getMessage() );
            }
        }

        // Frontend: archive / category flatten + permalink
        if ( ! is_admin() && class_exists( 'WCVD_Frontend' ) ) {
            try {
                new WCVD_Frontend();
            } catch ( \Throwable $e ) {
                error_log( 'WCVD_Frontend init error: ' . $e->getMessage() );
            }
        }

        // Frontend: variant column on single product (we want this to always run on frontend)
        if ( ! is_admin() && class_exists( 'WCVD_Variant_Column' ) ) {
            try {
                new WCVD_Variant_Column();
            } catch ( \Throwable $e ) {
                error_log( 'WCVD_Variant_Column init error: ' . $e->getMessage() );
            }
        }

        // preload-lcp: only needed on frontend (it adds a hook)
        $preload_file = WCVD_PLUGIN_DIR . 'includes/preload-lcp.php';
        if ( ! is_admin() && file_exists( $preload_file ) ) {
            require_once $preload_file;
        }
    }

    private function includes() {
        $base = trailingslashit( WCVD_PLUGIN_DIR ) . 'includes/';

        // Core data: always load
        $file = $base . 'class-wcvd-data.php';
        if ( file_exists( $file ) ) {
            require_once $file;
        }

        // Admin
        $file = $base . 'class-admin.php';
        if ( file_exists( $file ) ) {
            require_once $file;
        }

        // Frontend flatten
        $file = $base . 'class-frontend.php';
        if ( file_exists( $file ) ) {
            require_once $file;
        }

        // Variant column
        $file = $base . 'class-variant-column.php';
        if ( file_exists( $file ) ) {
            require_once $file;
        }

        // WP-CLI helper: only include when running WP-CLI
        $cli_file = $base . 'wcvd-wp-cli.php';
        if ( defined( 'WP_CLI' ) && WP_CLI && file_exists( $cli_file ) ) {
            require_once $cli_file;
        }
    }
}