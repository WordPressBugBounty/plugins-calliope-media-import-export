<?php
/*
Plugin Name: Export/Import Media - CSV Media Library Import & Export
Description: CSV export/import for your media library with preview, batch processing, duplicate prevention, and core metadata columns.
Version: 2.0.2
Requires at least: 5.6
Requires PHP: 7.4
Author: CalliopeWP
Author URI: https://calliopewp.com/
License: GPLv2 or later
Text Domain: calliope-media-import-export
Domain Path: /languages
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Prevent fatal errors when two copies of the plugin are loaded at the same time.
if ( defined( 'EIM_BOOTSTRAPPED_FILE' ) ) {
    return;
}

define( 'EIM_BOOTSTRAPPED_FILE', __FILE__ );

if ( ! defined( 'EIM_FILE' ) ) {
    define( 'EIM_FILE', __FILE__ );
}

if ( ! defined( 'EIM_VERSION' ) ) {
    define( 'EIM_VERSION', '2.0.2' );
}

if ( ! defined( 'EIM_PUBLIC_SLUG' ) ) {
    define( 'EIM_PUBLIC_SLUG', 'calliope-media-import-export' );
}

if ( ! defined( 'EIM_TEXT_DOMAIN' ) ) {
    define( 'EIM_TEXT_DOMAIN', 'calliope-media-import-export' );
}

if ( ! defined( 'EIM_ADMIN_PAGE_SLUG' ) ) {
    define( 'EIM_ADMIN_PAGE_SLUG', 'export-import-media' );
}

if ( ! defined( 'EIM_PATH' ) ) {
    define( 'EIM_PATH', plugin_dir_path( EIM_FILE ) );
}

if ( ! defined( 'EIM_URL' ) ) {
    define( 'EIM_URL', plugin_dir_url( EIM_FILE ) );
}

if ( ! defined( 'EIM_BASENAME' ) ) {
    define( 'EIM_BASENAME', plugin_basename( EIM_FILE ) );
}

if ( ! defined( 'EIM_INSTALLED_AT_OPTION' ) ) {
    define( 'EIM_INSTALLED_AT_OPTION', 'eim_installed_at' );
}

if ( ! defined( 'EIM_REVIEW_POPUP_DISMISSED_OPTION' ) ) {
    define( 'EIM_REVIEW_POPUP_DISMISSED_OPTION', 'eim_review_popup_dismissed' );
}

if ( ! function_exists( 'eim_load_textdomain' ) ) {
    /**
     * Load bundled translations for the free plugin.
     *
     * @return void
     */
    function eim_load_textdomain() {
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Bundled translations are retained for installs that are not using WordPress.org language packs.
        load_plugin_textdomain( EIM_TEXT_DOMAIN, false, dirname( EIM_BASENAME ) . '/languages' );
    }
}

add_action( 'plugins_loaded', 'eim_load_textdomain' );

$eim_vendor_autoload = EIM_PATH . 'vendor/autoload.php';
if ( file_exists( $eim_vendor_autoload ) ) {
    require_once $eim_vendor_autoload;
}

require_once EIM_PATH . 'includes/class-config.php';
require_once EIM_PATH . 'includes/class-eim-service-registry.php';

if ( ! function_exists( 'eim_get_setting' ) ) {
    /**
     * Get a plugin setting using dot notation.
     *
     * @param string $path    Dot notation path.
     * @param mixed  $default Default value when setting does not exist.
     * @return mixed
     */
    function eim_get_setting( $path, $default = null ) {
        return EIM_Config::get( $path, $default );
    }
}

if ( ! function_exists( 'eim_get_public_slug' ) ) {
    /**
     * Get the canonical public plugin slug.
     *
     * @return string
     */
    function eim_get_public_slug() {
        return (string) apply_filters( 'eim_public_slug', EIM_PUBLIC_SLUG );
    }
}

if ( ! function_exists( 'eim_get_required_capability' ) ) {
    /**
     * Capability required to access plugin features.
     *
     * Filterable so future extensions can align permissions without forking core.
     *
     * @return string
     */
    function eim_get_required_capability() {
        $default    = eim_get_setting( 'required_capability', 'manage_options' );
        $capability = apply_filters( 'eim_required_capability', $default );

        if ( ! is_string( $capability ) || '' === trim( $capability ) ) {
            return 'manage_options';
        }

        return trim( $capability );
    }
}

if ( ! function_exists( 'eim_current_user_can_manage' ) ) {
    /**
     * Check whether the current user can access the plugin.
     *
     * @return bool
     */
    function eim_current_user_can_manage() {
        return current_user_can( eim_get_required_capability() );
    }
}

if ( ! function_exists( 'eim_is_pro_active' ) ) {
    /**
     * Whether a Pro add-on is active.
     *
     * The add-on can define a constant or use the filter to report itself.
     *
     * @return bool
     */
    function eim_is_pro_active() {
        $is_active = (
            defined( 'EIM_PRO_VERSION' ) ||
            defined( 'EXPORT_IMPORT_MEDIA_PRO_VERSION' ) ||
            class_exists( 'EIM_Pro_Plugin', false ) ||
            class_exists( 'EIM_Pro_Bootstrap', false )
        );

        return (bool) apply_filters( 'eim_is_pro_active', $is_active );
    }
}

if ( ! function_exists( 'eim_is_feature_enabled' ) ) {
    /**
     * Check whether a feature flag is enabled.
     *
     * @param string $feature Feature slug.
     * @return bool
     */
    function eim_is_feature_enabled( $feature ) {
        $feature = sanitize_key( (string) $feature );
        if ( '' === $feature ) {
            return false;
        }

        $flags   = EIM_Config::get_feature_flags();
        $enabled = ! empty( $flags[ $feature ] );

        return (bool) apply_filters( 'eim_is_feature_enabled', $enabled, $feature, $flags );
    }
}

if ( ! function_exists( 'eim_get_service' ) ) {
    /**
     * Fetch a bootstrapped plugin service.
     *
     * @param string|null $service Service key. Pass null to retrieve the full map.
     * @return mixed|null
     */
    function eim_get_service( $service = null ) {
        $services = EIM_Service_Registry::all();

        if ( null === $service || '' === $service ) {
            return $services;
        }

        return EIM_Service_Registry::get( $service );
    }
}

if ( ! class_exists( 'EIM_Csv_Reader', false ) ) {
    require_once EIM_PATH . 'includes/class-csv-reader.php';
}

if ( ! class_exists( 'EIM_Filesystem', false ) ) {
    require_once EIM_PATH . 'includes/class-filesystem.php';
}

if ( ! class_exists( 'EIM_Attachment_Matcher', false ) ) {
    require_once EIM_PATH . 'includes/class-attachment-matcher.php';
}

if ( ! class_exists( 'EIM_Svg_Import_Validator', false ) ) {
    require_once EIM_PATH . 'includes/class-svg-import-validator.php';
}

if ( ! class_exists( 'EIM_Attachment_Writer', false ) ) {
    require_once EIM_PATH . 'includes/class-attachment-writer.php';
}

if ( ! class_exists( 'EIM_Temp_File_Manager', false ) ) {
    require_once EIM_PATH . 'includes/class-temp-file-manager.php';
}

if ( ! class_exists( 'EIM_Importer', false ) ) {
    require_once EIM_PATH . 'includes/class-importer.php';
}

if ( ! class_exists( 'EIM_Admin', false ) ) {
    require_once EIM_PATH . 'admin/class-admin.php';
}

require_once EIM_PATH . 'admin/class-setup.php';

if ( ! class_exists( 'EIM_Exporter', false ) ) {
    require_once EIM_PATH . 'includes/class-exporter.php';
}


if ( ! function_exists( 'eim_init_plugin' ) ) {
    /**
     * Bootstrap plugin services.
     */
    function eim_init_plugin() {
        static $booted = false;

        if ( $booted ) {
            return;
        }

        $booted = true;

        $services     = [];
        $filesystem   = class_exists( 'EIM_Filesystem' ) ? new EIM_Filesystem() : null;

        if ( $filesystem ) {
            $services['filesystem'] = $filesystem;
        }

        if ( class_exists( 'EIM_Admin' ) ) {
            $services['admin'] = new EIM_Admin();
            if ( is_admin() ) { new EIM_Setup(); }
        }

        if ( class_exists( 'EIM_Importer' ) ) {
            $services['importer'] = new EIM_Importer( $filesystem );
        }

        if ( class_exists( 'EIM_Exporter' ) ) {
            $services['exporter'] = new EIM_Exporter( $filesystem );
        }

        EIM_Service_Registry::set_services( $services );

        do_action( 'eim_plugin_ready', $services );
    }
}

add_action( 'plugins_loaded', 'eim_init_plugin' );

if ( class_exists( 'EIM_Importer' ) ) {
    register_activation_hook( EIM_FILE, [ 'EIM_Setup', 'activate' ] );
    register_deactivation_hook( EIM_FILE, [ 'EIM_Importer', 'deactivate_plugin' ] );
}
