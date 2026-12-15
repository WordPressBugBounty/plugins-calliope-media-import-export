<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class EIM_Config {

    const OPTION_KEY = 'eim_settings';

    private static function translate_text( $text ) {
        if ( ! function_exists( 'did_action' ) || ! did_action( 'init' ) ) {
            return $text;
        }

        static $translations = null;
        if ( null === $translations ) {
            $translations = [
                '10 (Safe)' => __( '10 (Safe)', 'calliope-media-import-export' ),
                '50 (Local / advanced servers)' => __( '50 (Local / advanced servers)', 'calliope-media-import-export' ),
                'Local Import Mode' => __( 'Local Import Mode', 'calliope-media-import-export' ),
                'Use the "Relative Path" column to locate files that already exist in this site\'s uploads folder. No remote download is attempted.' => __( 'Use the "Relative Path" column to locate files that already exist in this site\'s uploads folder. No remote download is attempted.', 'calliope-media-import-export' ),
                'Honor Relative Path (Keep folders)' => __( 'Honor Relative Path (Keep folders)', 'calliope-media-import-export' ),
                'Keep the folder structure from "Relative Path" when importing, and reuse files already present in uploads when the same path exists.' => __( 'Keep the folder structure from "Relative Path" when importing, and reuse files already present in uploads when the same path exists.', 'calliope-media-import-export' ),
                'Skip Thumbnail Generation' => __( 'Skip Thumbnail Generation', 'calliope-media-import-export' ),
                'Speed up imports by skipping thumbnail generation. Turn this on if you plan to regenerate thumbnails later.' => __( 'Speed up imports by skipping thumbnail generation. Turn this on if you plan to regenerate thumbnails later.', 'calliope-media-import-export' ),
                'Allow sanitized SVG imports' => __( 'Allow sanitized SVG imports', 'calliope-media-import-export' ),
                'SVG files can contain active content. Leave this off unless you need SVGs. When enabled, every SVG is sanitized before import, and files that cannot be safely sanitized are rejected.' => __( 'SVG files can contain active content. Leave this off unless you need SVGs. When enabled, every SVG is sanitized before import, and files that cannot be safely sanitized are rejected.', 'calliope-media-import-export' ),
                'Images' => __( 'Images', 'calliope-media-import-export' ),
                'All Media' => __( 'All Media', 'calliope-media-import-export' ),
                'Videos' => __( 'Videos', 'calliope-media-import-export' ),
                'Audio' => __( 'Audio', 'calliope-media-import-export' ),
                'Documents (PDF, ZIP, etc.)' => __( 'Documents (PDF, ZIP, etc.)', 'calliope-media-import-export' ),
                'Unattached (Not used in posts)' => __( 'Unattached (Not used in posts)', 'calliope-media-import-export' ),
                'Attached to Posts' => __( 'Attached to Posts', 'calliope-media-import-export' ),
                'Attached to Pages' => __( 'Attached to Pages', 'calliope-media-import-export' ),
                'Attached to Products (WooCommerce)' => __( 'Attached to Products (WooCommerce)', 'calliope-media-import-export' ),
            ];
        }

        return isset( $translations[ $text ] ) ? $translations[ $text ] : $text;
    }

    public static function get_option_key() {
        return (string) apply_filters( 'eim_settings_option_key', self::OPTION_KEY );
    }

    public static function get_defaults() {
        $public_slug = defined( 'EIM_PUBLIC_SLUG' ) ? EIM_PUBLIC_SLUG : 'calliope-media-import-export';

        $defaults = [
            'required_capability' => 'manage_options',
            'import'              => [
                'default_batch_size' => '25',
                'preview_sample_limit' => 5,
                'batch_size_options' => [
                    '10'  => self::translate_text( '10 (Safe)' ),
                    '25'  => '25',
                    '50'  => self::translate_text( '50 (Local / advanced servers)' ),
                ],
                'options'            => [
                    [
                        'id'          => 'eim_local_import',
                        'label'       => self::translate_text( 'Local Import Mode' ),
                        'description' => self::translate_text( 'Use the "Relative Path" column to locate files that already exist in this site\'s uploads folder. No remote download is attempted.' ),
                        'checked'     => false,
                        'feature'     => 'local_import',
                    ],
                    [
                        'id'          => 'eim_honor_relative_path',
                        'label'       => self::translate_text( 'Honor Relative Path (Keep folders)' ),
                        'description' => self::translate_text( 'Keep the folder structure from "Relative Path" when importing, and reuse files already present in uploads when the same path exists.' ),
                        'checked'     => true,
                        'feature'     => 'relative_path',
                    ],
                    [
                        'id'          => 'eim_skip_thumbnails',
                        'label'       => self::translate_text( 'Skip Thumbnail Generation' ),
                        'description' => self::translate_text( 'Speed up imports by skipping thumbnail generation. Turn this on if you plan to regenerate thumbnails later.' ),
                        'checked'     => false,
                        'feature'     => 'skip_thumbnails',
                    ],
                    [
                        'id'          => 'eim_allow_svg_imports',
                        'label'       => self::translate_text( 'Allow sanitized SVG imports' ),
                        'description' => self::translate_text( 'SVG files can contain active content. Leave this off unless you need SVGs. When enabled, every SVG is sanitized before import, and files that cannot be safely sanitized are rejected.' ),
                        'checked'     => false,
                        'feature'     => 'svg_imports',
                    ],
                ],
            ],
            'export'              => [
                'defaults'                  => [
                    'media_type'        => 'all',
                    'attachment_filter' => 'all',
                ],
                'media_type_options'        => [
                    'image'       => self::translate_text( 'Images' ),
                    'all'         => self::translate_text( 'All Media' ),
                    'video'       => self::translate_text( 'Videos' ),
                    'audio'       => self::translate_text( 'Audio' ),
                    'application' => self::translate_text( 'Documents (PDF, ZIP, etc.)' ),
                ],
                'attachment_filter_options' => [
                    'all'        => self::translate_text( 'All Media' ),
                    'unattached' => self::translate_text( 'Unattached (Not used in posts)' ),
                    'post'       => self::translate_text( 'Attached to Posts' ),
                    'page'       => self::translate_text( 'Attached to Pages' ),
                    'product'    => [
                        'label'          => self::translate_text( 'Attached to Products (WooCommerce)' ),
                        'requires_class' => 'WooCommerce',
                    ],
                ],
            ],
            'features'            => [
                'csv_preview'               => true,
                'batch_import'              => true,
                'local_import'              => true,
                'relative_path'             => true,
                'skip_thumbnails'           => true,
                'svg_imports'                => true,
                'duplicate_detection'       => true,
                'advanced_column_mapping'   => false,
                'dry_run'                   => false,
                'background_processing'     => false,
                'scheduled_imports'         => false,
                'external_sources'          => false,
                'advanced_export_filters'   => false,
                'advanced_duplicate_rules'  => false,
                'diagnostics'               => false,
                'cli'                       => false,
            ],
            'pro_features'        => [
                'advanced_column_mapping',
                'dry_run',
                'background_processing',
                'scheduled_imports',
                'external_sources',
                'advanced_export_filters',
                'advanced_duplicate_rules',
                'diagnostics',
                'cli',
            ],
            'urls'                => [
                'documentation' => 'https://calliopewp.com/export-import-media/',
                'support'       => 'https://wordpress.org/support/plugin/' . $public_slug . '/',
                'reviews'       => 'https://wordpress.org/support/plugin/' . $public_slug . '/reviews/#new-post',
                'pro'           => 'https://calliopewp.com/export-import-media/',
            ],
        ];

        return apply_filters( 'eim_config_defaults', $defaults );
    }

    public static function get_settings() {
        $stored = get_option( self::get_option_key(), [] );
        if ( ! is_array( $stored ) ) {
            $stored = [];
        }

        return self::merge_recursive( self::get_defaults(), $stored );
    }

    public static function get( $path, $default = null ) {
        $settings = self::get_settings();
        if ( '' === (string) $path ) {
            return $settings;
        }

        $segments = explode( '.', (string) $path );
        $value    = $settings;

        foreach ( $segments as $segment ) {
            if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
                return $default;
            }

            $value = $value[ $segment ];
        }

        return $value;
    }

    public static function get_feature_flags() {
        $flags = self::get( 'features', [] );
        if ( ! is_array( $flags ) ) {
            $flags = [];
        }

        return apply_filters( 'eim_feature_flags', $flags, self::get_settings() );
    }

    public static function get_pro_features() {
        $features = self::get( 'pro_features', [] );
        return is_array( $features ) ? $features : [];
    }

    public static function is_pro_feature( $feature ) {
        return in_array( (string) $feature, self::get_pro_features(), true );
    }

    public static function get_import_batch_size_options() {
        $options = self::get( 'import.batch_size_options', [] );
        $options = is_array( $options ) ? $options : [];
        return apply_filters( 'eim_import_batch_size_options', $options );
    }

    public static function get_import_option_definitions() {
        $options = self::get( 'import.options', [] );
        $options = is_array( $options ) ? $options : [];

        // Import checkboxes are request-scoped controls, not persistent user
        // preferences. Older releases could leave a stored configuration value
        // that kept thumbnail skipping enabled after an update even though the
        // current safe default is OFF. Keep the current default authoritative
        // while still allowing integrations to override it through the public
        // eim_admin_import_options filter below.
        foreach ( $options as &$option ) {
            if ( isset( $option['id'] ) && 'eim_skip_thumbnails' === $option['id'] ) {
                $option['checked'] = false;
            }
        }
        unset( $option );

        return apply_filters( 'eim_admin_import_options', $options );
    }

    public static function get_export_defaults() {
        $defaults = self::get( 'export.defaults', [] );
        $defaults = is_array( $defaults ) ? $defaults : [];
        return apply_filters( 'eim_export_default_filters', $defaults );
    }

    public static function get_export_media_type_options() {
        $options = self::get( 'export.media_type_options', [] );
        $options = is_array( $options ) ? $options : [];
        return apply_filters( 'eim_export_media_type_options', $options );
    }

    /** Common file formats plus any other MIME types present in this site's library. */
    public static function get_export_file_format_options() {
        $options = [
            'image/jpeg' => 'JPEG / JPG', 'image/png' => 'PNG', 'image/webp' => 'WebP',
            'image/avif' => 'AVIF', 'image/gif' => 'GIF', 'image/svg+xml' => 'SVG',
            'image/tiff' => 'TIFF', 'image/bmp' => 'BMP', 'image/x-icon' => 'ICO',
            'application/pdf' => 'PDF', 'application/zip' => 'ZIP',
            'application/msword' => 'DOC', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'DOCX',
            'application/vnd.ms-excel' => 'XLS', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'XLSX',
            'application/vnd.ms-powerpoint' => 'PPT', 'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'PPTX',
            'text/plain' => 'TXT', 'text/csv' => 'CSV', 'video/mp4' => 'MP4',
            'video/webm' => 'WebM', 'video/quicktime' => 'MOV', 'audio/mpeg' => 'MP3',
            'audio/wav' => 'WAV', 'audio/ogg' => 'OGG', 'audio/flac' => 'FLAC',
            'application/x-font-ttf' => 'TTF', 'font/ttf' => 'TTF', 'font/otf' => 'OTF', 'font/woff' => 'WOFF', 'font/woff2' => 'WOFF2',
        ];
        foreach ( self::detected_format_counts() as $mime => $count ) {
            if ( $count > 0 && ! isset( $options[ $mime ] ) && self::is_exact_mime_type( $mime ) ) {
                $options[ $mime ] = $mime;
            }
        }
        return $options;
    }

    /** Read attachment counts once per request; never scan files for these filters. */
    public static function detected_format_counts() {
        static $counts = null;
        if ( null === $counts ) {
            $counts = [];
            foreach ( (array) wp_count_attachments() as $mime => $count ) {
                if ( self::is_exact_mime_type( $mime ) && (int) $count > 0 ) { $counts[ $mime ] = (int) $count; }
            }
            arsort( $counts );
        }
        return $counts;
    }

    public static function format_category( $mime ) {
        $category = explode( '/', $mime, 2 )[0];
        return 'text' === $category ? 'application' : $category;
    }

    /** Dynamic UI selection. Explicit incompatible/stale selections fail closed. */
    public static function resolve_detected_export_formats( $media, $selected ) {
        $counts = self::detected_format_counts();
        $allowed = array_keys( array_filter( $counts, static function( $mime ) use ( $media ) {
            return 'all' === $media || self::format_category( $mime ) === $media;
        }, ARRAY_FILTER_USE_KEY ) );
        $selected = self::normalize_export_file_formats( $selected );
        if ( $selected ) {
            return array_diff( $selected, $allowed ) ? [ 'invalid/selection' ] : $selected;
        }
        if ( 'all' === $media ) { return []; }
        return $allowed ?: [ 'invalid/selection' ];
    }

    public static function is_exact_mime_type( $value ) {
        return is_string( $value ) && strlen( $value ) <= 150 && (bool) preg_match( '~^[a-z0-9][a-z0-9.-]*/[a-z0-9][a-z0-9.+-]*$~D', $value );
    }

    /** Empty selection means the category filter applies; invalid explicit input fails closed. */
    public static function normalize_export_file_formats( $values ) {
        if ( ! is_array( $values ) ) { return [ 'invalid/selection' ]; }
        $formats = [];
        foreach ( array_slice( $values, 0, 200 ) as $value ) {
            if ( self::is_exact_mime_type( $value ) ) { $formats[] = $value; }
        }
        if ( $values && ! $formats ) { return [ 'invalid/selection' ]; }
        return array_values( array_unique( $formats ) );
    }

    public static function get_export_attachment_filter_options() {
        $options = self::get( 'export.attachment_filter_options', [] );
        $options = is_array( $options ) ? $options : [];
        return apply_filters( 'eim_export_attachment_filter_options', $options );
    }

    private static function merge_recursive( $defaults, $values ) {
        foreach ( $values as $key => $value ) {
            if ( isset( $defaults[ $key ] ) && is_array( $defaults[ $key ] ) && is_array( $value ) ) {
                $defaults[ $key ] = self::merge_recursive( $defaults[ $key ], $value );
            } else {
                $defaults[ $key ] = $value;
            }
        }

        return $defaults;
    }
}
