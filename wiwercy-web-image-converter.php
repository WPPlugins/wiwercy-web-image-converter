<?php
/**
 * Plugin Name: Wiwercy Web Image Converter
 * Description: Converts WordPress images to AVIF or WebP with safe Media Library migration and local conversion backends.
 * Version: 0.9.3
 * Author: Wiwercy
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wiwercy-web-image-converter
 * Requires at least: 6.5
 * Requires PHP: 8.0
 */

 /*
  * Wiwercy Web Image Converter is free software: you can redistribute it
  * and/or modify it under the terms of the GNU General Public License as
  * published by the Free Software Foundation, either version 2 of the
  * License, or any later version.
  *
  * Wiwercy Web Image Converter is distributed in the hope that it will be
  * useful, but WITHOUT ANY WARRANTY; without even the implied warranty of
  * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General
  * Public License for more details.
  */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'WWIC_VERSION' ) ) {
    define( 'WWIC_VERSION', '0.9.3' );
}

require_once __DIR__ . '/includes/class-wwic-i18n.php';
// Load bundled translations even while WordPress.org locale reviews are pending.
add_action( 'init', static function (): void {
    load_plugin_textdomain( 'wiwercy-web-image-converter', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}, 1 );
require_once __DIR__ . '/includes/class-wwic-conversion-log.php';
require_once __DIR__ . '/includes/class-wwic-storage-audit.php';

final class Wiwercy_Web_Image_Converter {
    private const OPTION = 'wwic_settings';
    private const DONATE_URL = 'https://www.paypal.com/donate/?hosted_button_id=N3LARLZHAUT7E';
    private const NOTICE_TRANSIENT = 'wwic_last_notice';
    private const LOG_OPTION = 'wwic_recent_log';
    private const DASHBOARD_PAGE = 'wiwercy-web-image-converter';
    private const CONVERSIONS_PAGE = 'wiwercy-web-image-converter-conversions';
    private const BULK_PAGE = 'wiwercy-web-image-converter-bulk';
    private const SETTINGS_PAGE = 'wiwercy-web-image-converter-settings';
    private const SERVER_PAGE = 'wiwercy-web-image-converter-server';
    private const UPDATES_PAGE = 'wiwercy-web-image-converter-updates';
    private const STORAGE_PAGE = 'wiwercy-web-image-converter-storage';
    private const AJAX_NONCE_ACTION = 'wwic_bulk';
    private const PREVIEW_OPTION = 'wwic_quality_preview';
    private const PREVIEW_SOURCE_OPTION = 'wwic_quality_preview_source';
    private const PREVIEW_DIR = 'wwic-preview';
    private const PREVIEW_NONCE_ACTION = 'wwic_quality_preview';
    private const V090_UPDATER_CLEANUP_OPTION = 'wwic_v090_updater_cleanup_done';

    public static function activate(): void {
        self::maybe_migrate_v01_options();
        self::cleanup_retired_source_settings();
        WWIC_Conversion_Log::maybe_upgrade();
    }

    public static function init(): void {
        WWIC_Conversion_Log::maybe_upgrade();
        WWIC_Storage_Audit::init();

        add_action( 'admin_init', [ self::class, 'maybe_migrate_v01_options' ], 1 );
        add_action( 'admin_init', [ self::class, 'cleanup_legacy_updater_state' ], 2 );
        add_action( 'admin_init', [ self::class, 'cleanup_retired_source_settings' ], 3 );
        add_action( 'admin_menu', [ self::class, 'admin_menu' ] );
        add_action( 'admin_init', [ self::class, 'register_settings' ] );
        add_action( 'admin_init', [ self::class, 'maybe_redirect_legacy_admin_pages' ], 20 );
        add_action( 'admin_notices', [ self::class, 'admin_notice' ] );
        add_action( 'admin_enqueue_scripts', [ self::class, 'admin_enqueue_assets' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ self::class, 'plugin_action_links' ] );

        add_filter( 'wp_handle_upload', [ self::class, 'convert_upload' ], 20, 2 );
        add_filter( 'mime_types', [ self::class, 'allow_modern_mimes' ] );
        add_filter( 'upload_mimes', [ self::class, 'allow_modern_mimes' ] );
        add_filter( 'ext2type', [ self::class, 'allow_image_ext_types' ] );
        add_filter( 'getimagesize_mimes_to_exts', [ self::class, 'allow_image_mime_extensions' ] );
        add_filter( 'admin_footer_text', [ self::class, 'filter_admin_footer_text' ], 999 );

        add_action( 'wp_ajax_wwic_bulk_scan', [ self::class, 'ajax_bulk_scan' ] );
        add_action( 'wp_ajax_wwic_bulk_process', [ self::class, 'ajax_bulk_process' ] );
        add_action( 'admin_post_wwic_clear_quality_preview', [ self::class, 'admin_clear_quality_preview' ] );
        add_action( 'admin_post_wwic_upload_quality_preview', [ self::class, 'admin_upload_quality_preview' ] );
        add_action( 'admin_post_wwic_remove_quality_preview_source', [ self::class, 'admin_remove_quality_preview_source' ] );

        // WP-CLI is optional. The command reuses the same PHP Imagick/GD migration
        // pipeline as Bulk Conversion and never shells out to an image executable.
        if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
            \WP_CLI::add_command( 'wiwercy convert', [ self::class, 'cli_bulk_convert' ] );
        }
    }

    public static function defaults(): array {
        return [
            'enabled'         => 1,
            'target'          => 'avif',
            'quality'         => 70,
            'jpeg'            => 1,
            'png'             => 0,
            'heic'            => 0,
            'bmp'             => 0,
            'tiff'            => 0,
            'backend'         => 'auto',
            'strip_metadata'  => 1,
            'only_if_smaller' => 1,
        ];
    }

    public static function maybe_migrate_v01_options(): void {
        if ( false === get_option( self::OPTION, false ) ) {
            $old = get_option( 'smic_settings', false );
            if ( is_array( $old ) ) {
                $old['quality'] = self::normalize_quality( (int) ( $old['quality'] ?? 70 ) );
                add_option( self::OPTION, wp_parse_args( $old, self::defaults() ), '', false );
            }
        }

        if ( false === get_option( self::LOG_OPTION, false ) ) {
            $old_log = get_option( 'smic_recent_log', false );
            if ( is_array( $old_log ) ) {
                add_option( self::LOG_OPTION, $old_log, '', false );
            }
        }
    }

    private static function settings(): array {
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        $saved = self::without_retired_source_settings( $saved );
        return wp_parse_args( $saved, self::defaults() );
    }

    private static function source_format_definitions(): array {
        return [
            'jpeg' => [
                'label' => 'JPEG / JPG',
                'mimes' => [ 'image/jpeg' ],
                'extensions' => [ 'jpg', 'jpeg', 'jpe' ],
                'coders' => [ 'JPEG', 'JPG' ],
                'gd_loader' => 'imagecreatefromjpeg',
            ],
            'png' => [
                'label' => 'PNG',
                'mimes' => [ 'image/png' ],
                'extensions' => [ 'png' ],
                'coders' => [ 'PNG' ],
                'gd_loader' => 'imagecreatefrompng',
            ],
            'heic' => [
                'label' => 'HEIC / HEIF',
                'mimes' => [ 'image/heic', 'image/heif' ],
                'extensions' => [ 'heic', 'heif' ],
                'coders' => [ 'HEIC', 'HEIF' ],
                'gd_loader' => '',
            ],
            'bmp' => [
                'label' => 'BMP',
                'mimes' => [ 'image/bmp', 'image/x-ms-bmp', 'image/x-bmp' ],
                'extensions' => [ 'bmp' ],
                'coders' => [ 'BMP' ],
                'gd_loader' => 'imagecreatefrombmp',
            ],
            'tiff' => [
                'label' => 'TIFF / TIF',
                'mimes' => [ 'image/tiff', 'image/x-tiff' ],
                'extensions' => [ 'tif', 'tiff' ],
                'coders' => [ 'TIFF' ],
                'gd_loader' => '',
            ],
        ];
    }

    private static function all_source_mimes(): array {
        $mimes = [];
        foreach ( self::source_format_definitions() as $format ) {
            $mimes = array_merge( $mimes, $format['mimes'] );
        }
        return array_values( array_unique( $mimes ) );
    }

    private static function all_source_extensions(): array {
        $extensions = [];
        foreach ( self::source_format_definitions() as $format ) {
            $extensions = array_merge( $extensions, $format['extensions'] );
        }
        return array_values( array_unique( $extensions ) );
    }

    private static function source_key_for_mime( string $mime ): string {
        $mime = strtolower( trim( $mime ) );
        foreach ( self::source_format_definitions() as $key => $format ) {
            if ( in_array( $mime, $format['mimes'], true ) ) {
                return $key;
            }
        }
        return '';
    }

    private static function source_mime_from_path( string $file ): string {
        $ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
        $extension_mimes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'jpe' => 'image/jpeg',
            'png' => 'image/png',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'bmp' => 'image/bmp',
            'tif' => 'image/tiff',
            'tiff' => 'image/tiff',
        ];
        return $extension_mimes[ $ext ] ?? '';
    }

    private static function source_extension_for_mime( string $mime ): string {
        $key = self::source_key_for_mime( $mime );
        if ( '' === $key ) {
            return '';
        }
        $format = self::source_format_definitions()[ $key ];
        return (string) ( $format['extensions'][0] ?? '' );
    }

    private static function source_label_for_mime( string $mime ): string {
        $key = self::source_key_for_mime( $mime );
        return '' !== $key ? (string) self::source_format_definitions()[ $key ]['label'] : strtoupper( $mime );
    }

    private static function enabled_source_mimes( array $s ): array {
        $mimes = [];
        foreach ( self::source_format_definitions() as $key => $format ) {
            if ( ! empty( $s[ $key ] ) ) {
                $mimes = array_merge( $mimes, $format['mimes'] );
            }
        }
        return array_values( array_unique( $mimes ?: [ 'image/jpeg' ] ) );
    }

    private static function enabled_source_label( array $s ): string {
        $labels = [];
        foreach ( self::source_format_definitions() as $key => $format ) {
            if ( ! empty( $s[ $key ] ) ) {
                $labels[] = $format['label'];
            }
        }
        return implode( ' + ', $labels ?: [ 'JPEG / JPG' ] );
    }

    private static function bulk_source_mime_slots( array $s ): array {
        $mimes = self::enabled_source_mimes( $s );
        while ( count( $mimes ) < 10 ) {
            $mimes[] = 'application/x-wwic-disabled';
        }

        return array_slice( $mimes, 0, 10 );
    }

    private static function normalize_quality( int $quality ): int {
        return max( 10, min( 100, $quality ) );
    }

    public static function allow_modern_mimes( array $mimes ): array {
        $mimes['jpg|jpeg|jpe'] = 'image/jpeg';
        $mimes['png'] = 'image/png';
        $mimes['heic'] = 'image/heic';
        $mimes['heif'] = 'image/heif';
        $mimes['bmp'] = 'image/bmp';
        $mimes['tiff|tif'] = 'image/tiff';
        $mimes['webp'] = 'image/webp';
        $mimes['avif'] = 'image/avif';
        return $mimes;
    }

    public static function allow_image_ext_types( array $types ): array {
        $types['image'] = isset( $types['image'] ) && is_array( $types['image'] ) ? $types['image'] : [];
        $types['image'] = array_values(
            array_unique(
                array_merge(
                    $types['image'],
                    [ 'jpg', 'jpeg', 'jpe', 'png', 'heic', 'heif', 'bmp', 'tif', 'tiff', 'webp', 'avif' ]
                )
            )
        );
        return $types;
    }

    public static function allow_image_mime_extensions( array $mime_to_ext ): array {
        $mime_to_ext['image/jpeg'] = 'jpg';
        $mime_to_ext['image/png'] = 'png';
        $mime_to_ext['image/heic'] = 'heic';
        $mime_to_ext['image/heif'] = 'heif';
        $mime_to_ext['image/bmp'] = 'bmp';
        $mime_to_ext['image/tiff'] = 'tif';
        $mime_to_ext['image/webp'] = 'webp';
        $mime_to_ext['image/avif'] = 'avif';
        return $mime_to_ext;
    }

    private static function without_retired_source_settings( array $saved ): array {
        if ( ! array_key_exists( 'jxl', $saved ) ) {
            return $saved;
        }
        unset( $saved['jxl'] );
        $has_source = false;
        foreach ( array_keys( self::source_format_definitions() ) as $source_key ) {
            $has_source = $has_source || ! empty( $saved[ $source_key ] );
        }
        if ( ! $has_source ) {
            $saved['jpeg'] = 1;
        }
        return $saved;
    }

    public static function cleanup_retired_source_settings(): void {
        $saved = get_option( self::OPTION, [] );
        if ( is_array( $saved ) && array_key_exists( 'jxl', $saved ) ) {
            $saved = self::without_retired_source_settings( $saved );
            update_option( self::OPTION, $saved, false );
        }
    }

    public static function cleanup_legacy_updater_state(): void {
        if ( get_option( self::V090_UPDATER_CLEANUP_OPTION, false ) ) {
            return;
        }

        delete_option( 'wwic_github_update_status' );
        delete_transient( 'wwic_public_release_metadata_v1' );
        update_option( self::V090_UPDATER_CLEANUP_OPTION, 1, false );
    }

    public static function register_settings(): void {
        register_setting(
            'wwic_group',
            self::OPTION,
            [
                'type'              => 'array',
                'sanitize_callback' => [ self::class, 'sanitize_settings' ],
                'default'           => self::defaults(),
            ]
        );
    }

    public static function sanitize_settings( $input ): array {
        $input = is_array( $input ) ? $input : [];
        $section = sanitize_key( (string) ( $input['_section'] ?? 'conversion' ) );
        $current = self::settings();

        if ( 'conversion' !== $section ) {
            return $current;
        }

        $out = $current;
        $out['enabled'] = empty( $input['enabled'] ) ? 0 : 1;
        $out['target'] = in_array( $input['target'] ?? '', [ 'avif', 'webp' ], true ) ? $input['target'] : 'avif';
        $out['quality'] = self::normalize_quality( absint( $input['quality'] ?? 70 ) );
        foreach ( array_keys( self::source_format_definitions() ) as $source_key ) {
            $out[ $source_key ] = empty( $input[ $source_key ] ) ? 0 : 1;
        }
        $out['backend'] = in_array( $input['backend'] ?? '', [ 'auto', 'imagick', 'gd' ], true ) ? $input['backend'] : 'auto';
        $out['strip_metadata'] = empty( $input['strip_metadata'] ) ? 0 : 1;
        $out['only_if_smaller'] = empty( $input['only_if_smaller'] ) ? 0 : 1;

        $has_source = false;
        foreach ( array_keys( self::source_format_definitions() ) as $source_key ) {
            if ( ! empty( $out[ $source_key ] ) ) {
                $has_source = true;
                break;
            }
        }
        if ( ! $has_source ) {
            $out['jpeg'] = 1;
            add_settings_error( self::OPTION, 'wwic_source_required', __( 'At least one source type is required. JPEG was enabled.', 'wiwercy-web-image-converter' ), 'warning' );
        }

        unset( $out['jxl'], $out['github_updates'], $out['github_owner'], $out['github_repo'], $out['cli_path'] );

        return $out;
    }


    public static function admin_menu(): void {
        add_menu_page(
            'Wiwercy Web Image Converter',
            __( 'Wiwercy Images', 'wiwercy-web-image-converter' ),
            'manage_options',
            self::DASHBOARD_PAGE,
            [ self::class, 'render_dashboard_page' ],
            plugins_url( 'assets/images/wiwercy-admin-icon.svg', __FILE__ ),
            58
        );

        add_submenu_page( self::DASHBOARD_PAGE, __( 'Dashboard', 'wiwercy-web-image-converter' ), __( 'Dashboard', 'wiwercy-web-image-converter' ), 'manage_options', self::DASHBOARD_PAGE, [ self::class, 'render_dashboard_page' ] );
        add_submenu_page( self::DASHBOARD_PAGE, __( 'Conversion', 'wiwercy-web-image-converter' ), __( 'Conversion', 'wiwercy-web-image-converter' ), 'manage_options', self::CONVERSIONS_PAGE, [ self::class, 'render_conversions_page' ] );
        add_submenu_page( self::DASHBOARD_PAGE, __( 'Settings', 'wiwercy-web-image-converter' ), __( 'Settings', 'wiwercy-web-image-converter' ), 'manage_options', self::SETTINGS_PAGE, [ self::class, 'render_settings_page' ] );
        add_submenu_page( self::DASHBOARD_PAGE, __( 'System', 'wiwercy-web-image-converter' ), __( 'System', 'wiwercy-web-image-converter' ), 'manage_options', self::SERVER_PAGE, [ self::class, 'render_server_page' ] );
    }

    /** Read-only navigation input; never used to authorize writes. */
    private static function admin_query_value( string $key, string $default = '' ): string {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only page routing/filtering; writes have separate nonce and capability guards.
        if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
            return $default;
        }
        return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    private static function conversion_filter_args(): array {
        return [
            's'       => self::admin_query_value( 's' ),
            'status'  => sanitize_key( self::admin_query_value( 'status' ) ),
            'source'  => sanitize_key( self::admin_query_value( 'source' ) ),
            'target'  => sanitize_key( self::admin_query_value( 'target' ) ),
            'orderby' => sanitize_key( self::admin_query_value( 'orderby', 'date' ) ),
            'order'   => 'asc' === strtolower( self::admin_query_value( 'order' ) ) ? 'asc' : 'desc',
            'paged'   => max( 1, absint( self::admin_query_value( 'paged', '1' ) ) ),
        ];
    }

    /** Resolve symlinks and traversal before touching a managed file. */
    private static function file_is_within_directory( string $file, string $directory ): bool {
        if ( '' === $file || '' === $directory || ! is_dir( $directory ) ) {
            return false;
        }
        $resolved_file = realpath( $file );
        $resolved_directory = realpath( $directory );
        if ( false === $resolved_file || false === $resolved_directory ) {
            return false;
        }
        return str_starts_with(
            wp_normalize_path( $resolved_file ),
            trailingslashit( wp_normalize_path( $resolved_directory ) )
        );
    }

    public static function maybe_redirect_legacy_admin_pages(): void {
        if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $page = sanitize_key( self::admin_query_value( 'page' ) );
        $destination = '';

        if ( self::BULK_PAGE === $page ) {
            $destination = admin_url( 'admin.php?page=' . self::CONVERSIONS_PAGE );
        } elseif ( self::STORAGE_PAGE === $page ) {
            $destination = admin_url( 'admin.php?page=' . self::SERVER_PAGE . '#storage' );
        } elseif ( self::UPDATES_PAGE === $page ) {
            $destination = admin_url( 'admin.php?page=' . self::SERVER_PAGE );
        }

        if ( '' !== $destination ) {
            wp_safe_redirect( $destination );
            exit;
        }
    }

    private static function admin_pages(): array {
        return [
            self::DASHBOARD_PAGE,
            self::CONVERSIONS_PAGE,
            self::BULK_PAGE,
            self::SETTINGS_PAGE,
            self::SERVER_PAGE,
            self::STORAGE_PAGE,
            self::UPDATES_PAGE,
        ];
    }

    private static function is_our_admin_page(): bool {
        if ( ! is_admin() ) {
            return false;
        }
        $page = sanitize_key( self::admin_query_value( 'page' ) );
        return in_array( $page, self::admin_pages(), true );
    }

    public static function admin_enqueue_assets(): void {
        wp_enqueue_style( 'wwic-admin-menu', plugins_url( 'assets/admin-menu.css', __FILE__ ), [], WWIC_VERSION );
        if ( ! self::is_our_admin_page() ) {
            return;
        }
        wp_enqueue_style( 'wwic-admin', plugins_url( 'assets/admin.css', __FILE__ ), [], WWIC_VERSION );
        wp_enqueue_script( 'wwic-admin', plugins_url( 'assets/admin.js', __FILE__ ), [ 'wp-i18n' ], WWIC_VERSION, true );
        wp_set_script_translations( 'wwic-admin', WWIC_I18n::DOMAIN );
        $page = sanitize_key( self::admin_query_value( 'page' ) );

        if ( self::CONVERSIONS_PAGE === $page ) {
            wp_enqueue_script( 'wwic-bulk', plugins_url( 'assets/bulk-conversion.js', __FILE__ ), [ 'wp-i18n' ], WWIC_VERSION, true );
            wp_set_script_translations( 'wwic-bulk', WWIC_I18n::DOMAIN );
            $bulk_config = [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce' => wp_create_nonce( self::AJAX_NONCE_ACTION ),
                'inputLabel' => self::enabled_source_label( self::settings() ),
            ];
            wp_add_inline_script( 'wwic-bulk', 'window.wwicAdminConfig = ' . wp_json_encode( $bulk_config ) . ';', 'before' );
        }

        if ( in_array( $page, [ self::DASHBOARD_PAGE, self::SERVER_PAGE, self::STORAGE_PAGE ], true ) ) {
            wp_enqueue_script( 'wwic-storage-audit', plugins_url( 'assets/storage-audit.js', __FILE__ ), [ 'wp-i18n' ], WWIC_VERSION, true );
            wp_set_script_translations( 'wwic-storage-audit', WWIC_I18n::DOMAIN );
            $storage_config = [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce' => WWIC_Storage_Audit::script_nonce(),
                'strings' => [
                    'refreshing' => __( 'Refreshing…', 'wiwercy-web-image-converter' ),
                    'refreshed' => __( 'Storage information refreshed.', 'wiwercy-web-image-converter' ),
                    'failed' => __( 'Refresh failed', 'wiwercy-web-image-converter' ),
                ],
            ];
            wp_add_inline_script( 'wwic-storage-audit', 'window.wwicStorageConfig = ' . wp_json_encode( $storage_config ) . ';', 'before' );
        }
    }

    public static function plugin_action_links( array $links ): array {
        $dashboard = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::DASHBOARD_PAGE ) ) . '">' . esc_html__( 'Dashboard', 'wiwercy-web-image-converter' ) . '</a>';
        $settings  = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SETTINGS_PAGE ) ) . '">' . esc_html__( 'Settings', 'wiwercy-web-image-converter' ) . '</a>';
        $donate    = '<a href="' . esc_url( self::DONATE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Donate', 'wiwercy-web-image-converter' ) . '</a>';
        array_unshift( $links, $donate );
        array_unshift( $links, $settings );
        array_unshift( $links, $dashboard );
        return $links;
    }

    public static function filter_admin_footer_text( $text ): string {
        $text = is_string( $text ) ? $text : '';

        return self::is_our_admin_page() ? '' : $text;
    }

    private static function render_admin_header( string $title, string $description = '' ): void {
        $logo = plugins_url( 'assets/images/wiwercy-brand.webp', __FILE__ );
        ?>
        <div class="wwic-hero">
            <img class="wwic-logo" src="<?php echo esc_url( $logo ); ?>" alt="">
            <div class="wwic-hero-content">
                <div class="wwic-title-row">
                    <h1><?php echo esc_html( $title ); ?></h1>
                    <span class="wwic-version">v<?php echo esc_html( WWIC_VERSION ); ?></span>
                    <a class="wwic-donate-link" href="<?php echo esc_url( self::DONATE_URL ); ?>" target="_blank" rel="noopener noreferrer">♥ Support development</a>
                </div>
                <?php if ( '' !== $description ) : ?><p><?php echo esc_html( $description ); ?></p><?php endif; ?>
            </div>
        </div>
        <?php
    }

    private static function format_saved( int $before, int $after ): string {
        if ( $before <= 0 || $after <= 0 || $after >= $before ) {
            return '—';
        }
        return self::format_bytes( $before - $after );
    }

    private static function selected_backend_label( array $s ): string {
        $labels = [
            'auto'    => 'Auto · Imagick → GD',
            'imagick' => 'Imagick',
            'gd'      => 'GD',
        ];
        return $labels[ (string) $s['backend'] ] ?? ucfirst( (string) $s['backend'] );
    }

    private static function preview_directory(): array {
        $uploads = wp_upload_dir();

        if (
            ! is_array( $uploads )
            || ! empty( $uploads['error'] )
            || empty( $uploads['basedir'] )
            || empty( $uploads['baseurl'] )
        ) {
            return [];
        }

        return [
            'path' => wp_normalize_path( trailingslashit( (string) $uploads['basedir'] ) . self::PREVIEW_DIR ),
            'url'  => trailingslashit( (string) $uploads['baseurl'] ) . self::PREVIEW_DIR,
        ];
    }

    private static function custom_quality_preview_source(): array {
        $source = get_option( self::PREVIEW_SOURCE_OPTION, [] );
        $source = is_array( $source ) ? $source : [];
        $preview_dir = self::preview_directory();

        if (
            empty( $source['path'] )
            || empty( $source['url'] )
            || empty( $source['mime'] )
            || ! is_file( (string) $source['path'] )
            || ! is_readable( (string) $source['path'] )
            || ! self::file_is_within_directory( (string) $source['path'], (string) ( $preview_dir['path'] ?? '' ) )
            || ! in_array( strtolower( (string) $source['mime'] ), self::all_source_mimes(), true )
        ) {
            return [];
        }

        return [
            'attachment_id' => 0,
            'file'          => wp_normalize_path( (string) $source['path'] ),
            'url'           => (string) $source['url'],
            'mime'          => (string) $source['mime'],
            'size_name'     => 'preview upload',
            'source_kind'   => 'upload',
            'source_name'   => (string) ( $source['name'] ?? wp_basename( (string) $source['path'] ) ),
        ];
    }

    private static function quality_preview_source( int $preferred_attachment_id = 0 ): array {
        $custom = self::custom_quality_preview_source();
        if ( ! empty( $custom ) ) {
            return $custom;
        }

        $ids = [];
        $uploads = wp_get_upload_dir();
        $uploads_root = (string) ( $uploads['basedir'] ?? '' );

        if ( $preferred_attachment_id > 0 ) {
            $ids[] = $preferred_attachment_id;
        }

        $recent = get_posts( [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'post_mime_type' => self::all_source_mimes(),
            'posts_per_page' => 20,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ] );

        if ( is_array( $recent ) ) {
            $ids = array_merge( $ids, array_map( 'absint', $recent ) );
        }

        foreach ( array_unique( $ids ) as $attachment_id ) {
            if ( $attachment_id <= 0 ) {
                continue;
            }

            $file = get_attached_file( $attachment_id );
            $mime = strtolower( (string) get_post_mime_type( $attachment_id ) );

            if (
                ! is_string( $file )
                || '' === $file
                || ! is_file( $file )
                || ! is_readable( $file )
                || ! self::file_is_within_directory( $file, $uploads_root )
                || ! in_array( $mime, self::all_source_mimes(), true )
            ) {
                continue;
            }

            $source_file = wp_normalize_path( $file );
            $source_url = (string) wp_get_attachment_url( $attachment_id );
            $size_name = 'original';
            $meta = wp_get_attachment_metadata( $attachment_id );

            if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
                foreach ( [ 'large', 'medium_large', 'medium' ] as $candidate_size ) {
                    $size = $meta['sizes'][ $candidate_size ] ?? null;
                    if ( ! is_array( $size ) || empty( $size['file'] ) ) {
                        continue;
                    }

                    $candidate = wp_normalize_path( trailingslashit( dirname( $file ) ) . wp_basename( (string) $size['file'] ) );
                    if ( ! is_file( $candidate ) || ! is_readable( $candidate ) || ! self::file_is_within_directory( $candidate, $uploads_root ) ) {
                        continue;
                    }

                    $candidate_mime = self::source_mime_from_path( $candidate );
                    if ( '' === $candidate_mime ) {
                        continue;
                    }

                    $candidate_url = wp_get_attachment_image_url( $attachment_id, $candidate_size );
                    $source_file = $candidate;
                    $source_url = is_string( $candidate_url ) && '' !== $candidate_url ? $candidate_url : $source_url;
                    $mime = $candidate_mime;
                    $size_name = $candidate_size;
                    break;
                }
            }

            return [
                'attachment_id' => $attachment_id,
                'file'          => $source_file,
                'url'           => $source_url,
                'mime'          => $mime,
                'size_name'     => $size_name,
                'source_kind'   => 'media',
                'source_name'   => wp_basename( $source_file ),
            ];
        }

        return [];
    }

    private static function clear_quality_preview_cache(): void {
        delete_option( self::PREVIEW_OPTION );

        $preview_dir = self::preview_directory();
        if ( empty( $preview_dir['path'] ) || ! is_dir( (string) $preview_dir['path'] ) ) {
            return;
        }

        foreach ( [ 'preview-*', 'wwic-preview-*' ] as $pattern ) {
            $files = glob( trailingslashit( (string) $preview_dir['path'] ) . $pattern );
            if ( is_array( $files ) ) {
                foreach ( $files as $file ) {
                    if ( is_file( $file ) && self::file_is_within_directory( $file, (string) $preview_dir['path'] ) ) {
                        wp_delete_file( $file );
                    }
                }
            }
        }
    }

    private static function remove_custom_quality_preview_source(): void {
        $source = get_option( self::PREVIEW_SOURCE_OPTION, [] );
        $source = is_array( $source ) ? $source : [];
        $preview_dir = self::preview_directory();

        if (
            ! empty( $source['path'] )
            && ! empty( $preview_dir['path'] )
            && is_file( (string) $source['path'] )
        ) {
            $path = wp_normalize_path( (string) $source['path'] );
            $root = trailingslashit( wp_normalize_path( (string) $preview_dir['path'] ) );

            if ( self::file_is_within_directory( $path, $root ) ) {
                wp_delete_file( $path );
            }
        }

        delete_option( self::PREVIEW_SOURCE_OPTION );
        self::clear_quality_preview_cache();
    }

    private static function preview_return_url( string $page ): string {
        $page = self::SETTINGS_PAGE === $page ? self::SETTINGS_PAGE : self::DASHBOARD_PAGE;
        return admin_url( 'admin.php?page=' . $page . '#quality-preview' );
    }

    private static function requested_preview_return_page(): string {
        check_admin_referer( self::PREVIEW_NONCE_ACTION );
        $page = isset( $_POST['return_page'] ) && is_string( $_POST['return_page'] ) ? sanitize_key( wp_unslash( $_POST['return_page'] ) ) : '';
        return self::SETTINGS_PAGE === $page ? self::SETTINGS_PAGE : self::DASHBOARD_PAGE;
    }

    private static function quality_preview( array $s ): array {
        $cached = get_option( self::PREVIEW_OPTION, [] );
        $cached = is_array( $cached ) ? $cached : [];
        $preferred_id = absint( $cached['attachment_id'] ?? 0 );
        $source = self::quality_preview_source( $preferred_id );

        if ( empty( $source ) ) {
            return [
                'ok'      => false,
                'message' => 'Choose a JPEG or PNG sample below to generate a quality preview.',
            ];
        }

        $preview_dir = self::preview_directory();
        if ( empty( $preview_dir['path'] ) || empty( $preview_dir['url'] ) ) {
            return [
                'ok'      => false,
                'message' => 'WordPress uploads storage is not available for the preview cache.',
            ];
        }

        $target_ext = 'webp' === (string) $s['target'] ? 'webp' : 'avif';
        $quality = self::normalize_quality( (int) $s['quality'] );
        $source_mtime = (int) @filemtime( (string) $source['file'] );
        $cache_key = hash(
            'sha256',
            implode(
                '|',
                [
                    (string) $source['attachment_id'],
                    (string) $source['file'],
                    (string) $source_mtime,
                    $target_ext,
                    (string) $quality,
                    (string) $s['backend'],
                    ! empty( $s['strip_metadata'] ) ? 'strip' : 'keep-meta',
                ]
            )
        );

        if (
            (string) ( $cached['cache_key'] ?? '' ) === $cache_key
            && ! empty( $cached['preview_path'] )
            && is_file( (string) $cached['preview_path'] )
        ) {
            return $cached;
        }

        self::clear_quality_preview_cache();

        $dir = (string) $preview_dir['path'];
        if ( ! wp_mkdir_p( $dir ) ) {
            return [
                'ok'      => false,
                'message' => 'Wiwercy could not create the preview cache directory.',
            ];
        }

        $filename = sprintf(
            'preview-%s-%d-%s.%s',
            $target_ext,
            $quality,
            substr( $cache_key, 0, 10 ),
            $target_ext
        );
        $preview_path = wp_normalize_path( trailingslashit( $dir ) . $filename );

        $result = self::convert_file(
            (string) $source['file'],
            $preview_path,
            (string) $source['mime'],
            $target_ext,
            $quality,
            $s
        );

        if ( empty( $result['ok'] ) || ! is_file( $preview_path ) || filesize( $preview_path ) < 32 ) {
            wp_delete_file( $preview_path );
            return [
                'ok'      => false,
                'message' => 'Preview conversion is not available with the current format/backend selection.',
                'error'   => (string) ( $result['error'] ?? '' ),
            ];
        }

        $before = (int) filesize( (string) $source['file'] );
        $after = (int) filesize( $preview_path );
        $preview = [
            'ok'            => true,
            'cache_key'     => $cache_key,
            'attachment_id' => (int) $source['attachment_id'],
            'source_url'    => (string) $source['url'],
            'source_path'   => (string) $source['file'],
            'source_size'   => (string) $source['size_name'],
            'source_kind'   => (string) $source['source_kind'],
            'source_name'   => (string) $source['source_name'],
            'preview_url'   => trailingslashit( (string) $preview_dir['url'] ) . rawurlencode( $filename ),
            'preview_path'  => $preview_path,
            'before'        => $before,
            'after'         => $after,
            'target'        => $target_ext,
            'quality'       => $quality,
            'backend'       => (string) ( $result['backend'] ?? '' ),
            'generated_at'  => time(),
        ];

        update_option( self::PREVIEW_OPTION, $preview, false );

        return $preview;
    }

    public static function admin_upload_quality_preview(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to upload a Wiwercy preview image.', 'wiwercy-web-image-converter' ) );
        }

        check_admin_referer( self::PREVIEW_NONCE_ACTION );

        $return_page = self::requested_preview_return_page();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate shape below; wp_handle_upload validates the actual upload, MIME and extension. Do not alter PHP's temporary path.
        $file = $_FILES['wwic_preview_image'] ?? null;
        if ( is_array( $file ) ) {
            foreach ( [ 'name', 'type', 'tmp_name', 'error', 'size' ] as $field ) {
                if ( ! isset( $file[ $field ] ) || ! is_scalar( $file[ $field ] ) ) {
                    $file = null;
                    break;
                }
            }
        }

        if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
            self::set_notice( 'Choose a JPEG or PNG image before uploading a preview sample.', 'warning' );
            wp_safe_redirect( self::preview_return_url( $return_page ) );
            exit;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        remove_filter( 'wp_handle_upload', [ self::class, 'convert_upload' ], 20 );
        $uploaded = wp_handle_upload(
            $file,
            [
                'test_form' => false,
                'mimes'     => [
                    'jpg|jpeg|jpe' => 'image/jpeg',
                    'png'          => 'image/png',
                ],
            ]
        );
        add_filter( 'wp_handle_upload', [ self::class, 'convert_upload' ], 20, 2 );

        if ( ! is_array( $uploaded ) || ! empty( $uploaded['error'] ) || empty( $uploaded['file'] ) ) {
            self::set_notice( 'Wiwercy could not upload the preview sample: ' . (string) ( $uploaded['error'] ?? 'unknown upload error' ), 'error' );
            wp_safe_redirect( self::preview_return_url( $return_page ) );
            exit;
        }

        $mime = strtolower( (string) ( $uploaded['type'] ?? '' ) );
        if ( ! in_array( $mime, self::all_source_mimes(), true ) ) {
            wp_delete_file( (string) $uploaded['file'] );
            self::set_notice( 'Preview samples must use one of the supported source formats.', 'warning' );
            wp_safe_redirect( self::preview_return_url( $return_page ) );
            exit;
        }

        $preview_dir = self::preview_directory();
        if ( empty( $preview_dir['path'] ) || empty( $preview_dir['url'] ) || ! wp_mkdir_p( (string) $preview_dir['path'] ) ) {
            wp_delete_file( (string) $uploaded['file'] );
            self::set_notice( 'Wiwercy could not create the preview cache directory.', 'error' );
            wp_safe_redirect( self::preview_return_url( $return_page ) );
            exit;
        }

        $ext = self::source_extension_for_mime( $mime );
        $ext = '' !== $ext ? $ext : 'img';
        $name = sanitize_file_name( (string) ( $file['name'] ?? 'preview.' . $ext ) );
        $target_name = wp_unique_filename(
            (string) $preview_dir['path'],
            'source-' . sanitize_file_name( pathinfo( $name, PATHINFO_FILENAME ) ) . '.' . $ext
        );
        $target_path = wp_normalize_path( trailingslashit( (string) $preview_dir['path'] ) . $target_name );

        if ( ! self::move_into_place( wp_normalize_path( (string) $uploaded['file'] ), $target_path ) ) {
            wp_delete_file( (string) $uploaded['file'] );
            self::set_notice( 'Wiwercy could not move the preview sample into its private cache folder.', 'error' );
            wp_safe_redirect( self::preview_return_url( $return_page ) );
            exit;
        }

        $previous = get_option( self::PREVIEW_SOURCE_OPTION, [] );
        $previous = is_array( $previous ) ? $previous : [];
        if ( ! empty( $previous['path'] ) && is_file( (string) $previous['path'] ) ) {
            $previous_path = wp_normalize_path( (string) $previous['path'] );
            $root = trailingslashit( wp_normalize_path( (string) $preview_dir['path'] ) );
            if ( self::file_is_within_directory( $previous_path, $root ) && $previous_path !== $target_path ) {
                wp_delete_file( $previous_path );
            }
        }

        update_option(
            self::PREVIEW_SOURCE_OPTION,
            [
                'path'        => $target_path,
                'url'         => trailingslashit( (string) $preview_dir['url'] ) . rawurlencode( $target_name ),
                'mime'        => $mime,
                'name'        => $name,
                'uploaded_at' => time(),
            ],
            false
        );

        self::clear_quality_preview_cache();
        self::set_notice( 'Preview sample uploaded. Wiwercy will use it on Dashboard and Settings.', 'success' );
        wp_safe_redirect( self::preview_return_url( $return_page ) );
        exit;
    }

    public static function admin_remove_quality_preview_source(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to remove the Wiwercy preview image.', 'wiwercy-web-image-converter' ) );
        }

        check_admin_referer( self::PREVIEW_NONCE_ACTION );
        $return_page = self::requested_preview_return_page();

        self::remove_custom_quality_preview_source();
        self::set_notice( 'Custom preview sample removed.', 'success' );

        wp_safe_redirect( self::preview_return_url( $return_page ) );
        exit;
    }

    public static function admin_clear_quality_preview(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to clear the Wiwercy preview cache.', 'wiwercy-web-image-converter' ) );
        }

        check_admin_referer( self::PREVIEW_NONCE_ACTION );
        $return_page = self::requested_preview_return_page();

        self::clear_quality_preview_cache();
        self::set_notice( 'Quality preview cache cleared. It will be regenerated using the current settings.', 'success' );

        wp_safe_redirect( self::preview_return_url( $return_page ) );
        exit;
    }

    private static function render_quality_preview_panel( array $s, array $preview, string $return_page ): void {
        $return_page = self::SETTINGS_PAGE === $return_page ? self::SETTINGS_PAGE : self::DASHBOARD_PAGE;
        $clear_url = wp_nonce_url(
            add_query_arg(
                [
                    'action'      => 'wwic_clear_quality_preview',
                    'return_page' => $return_page,
                ],
                admin_url( 'admin-post.php' )
            ),
            self::PREVIEW_NONCE_ACTION
        );
        $remove_url = wp_nonce_url(
            add_query_arg(
                [
                    'action'      => 'wwic_remove_quality_preview_source',
                    'return_page' => $return_page,
                ],
                admin_url( 'admin-post.php' )
            ),
            self::PREVIEW_NONCE_ACTION
        );
        ?>
        <div class="wwic-quality-preview" id="quality-preview">
            <div class="wwic-preview-head">
                <div>
                    <h3>Quality preview</h3>
                    <p>Compare a JPEG/PNG sample with the current AVIF/WebP quality setting. The sample is copied into Wiwercy's preview cache and is never converted as Media Library content.</p>
                </div>
                <div class="wwic-preview-head-actions">
                    <a class="button button-small" href="<?php echo esc_url( $clear_url ); ?>">Clear preview cache</a>
                    <?php if ( 'upload' === (string) ( $preview['source_kind'] ?? '' ) ) : ?>
                        <a class="button button-small" href="<?php echo esc_url( $remove_url ); ?>">Remove sample</a>
                    <?php endif; ?>
                </div>
            </div>

            <form class="wwic-preview-upload" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
                <input type="hidden" name="action" value="wwic_upload_quality_preview">
                <input type="hidden" name="return_page" value="<?php echo esc_attr( $return_page ); ?>">
                <?php wp_nonce_field( self::PREVIEW_NONCE_ACTION ); ?>
                <label>
                    <strong>Preview image</strong>
                    <input type="file" name="wwic_preview_image" accept=".jpg,.jpeg,.png,image/jpeg,image/png" required>
                </label>
                <button type="submit" class="button"><?php echo 'upload' === (string) ( $preview['source_kind'] ?? '' ) ? 'Replace sample' : 'Upload sample'; ?></button>
                <span class="wwic-muted">JPEG/JPG or PNG. The uploaded sample is stored only in the Wiwercy preview cache, not added to Media Library.</span>
            </form>

            <?php if ( ! empty( $preview['ok'] ) ) : ?>
                <?php
                $before = (int) ( $preview['before'] ?? 0 );
                $after = (int) ( $preview['after'] ?? 0 );
                $delta = $before > 0 ? round( ( ( $after - $before ) / $before ) * 100, 1 ) : 0;
                $saved = $before > 0 ? round( ( 1 - ( $after / $before ) ) * 100, 1 ) : 0;
                $is_smaller = $after < $before;
                ?>
                <div class="wwic-preview-source-name">
                    <span>Sample</span>
                    <strong><?php echo esc_html( (string) ( $preview['source_name'] ?? 'Image' ) ); ?></strong>
                    <small><?php echo 'upload' === (string) ( $preview['source_kind'] ?? '' ) ? 'Custom preview upload' : 'Media Library sample'; ?></small>
                </div>

                <div class="wwic-preview-images">
                    <figure>
                        <div class="wwic-preview-frame"><img src="<?php echo esc_url( (string) $preview['source_url'] ); ?>" alt="Original sample image"></div>
                        <figcaption><span>Original sample</span><strong><?php echo esc_html( self::format_bytes( $before ) ); ?></strong></figcaption>
                    </figure>
                    <figure>
                        <div class="wwic-preview-frame"><img src="<?php echo esc_url( (string) $preview['preview_url'] ); ?>" alt="Converted quality preview"></div>
                        <figcaption><span><?php echo esc_html( strtoupper( (string) $preview['target'] ) . ' · ' . (string) $preview['quality'] . '%' ); ?></span><strong><?php echo esc_html( self::format_bytes( $after ) ); ?></strong></figcaption>
                    </figure>
                </div>

                <div class="wwic-preview-result <?php echo $is_smaller ? 'is-smaller' : 'is-larger'; ?>">
                    <strong>
                        <?php
                        echo $is_smaller
                            ? esc_html( 'Sample size reduced by ' . rtrim( rtrim( number_format( $saved, 1, '.', '' ), '0' ), '.' ) . '%' )
                            : esc_html( 'Sample size increased by ' . rtrim( rtrim( number_format( abs( $delta ), 1, '.', '' ), '0' ), '.' ) . '%' );
                        ?>
                    </strong>
                    <span>
                        <?php
                        echo esc_html(
                            self::format_bytes( $before )
                            . ' → '
                            . self::format_bytes( $after )
                            . ' · '
                            . ucfirst( (string) $preview['backend'] )
                        );
                        ?>
                    </span>
                    <?php if ( ! $is_smaller && ! empty( $s['only_if_smaller'] ) ) : ?>
                        <small>With “Keep the original” enabled, normal conversion would retain the original file for this sample.</small>
                    <?php endif; ?>
                </div>
            <?php else : ?>
                <div class="wwic-empty">
                    <?php echo esc_html( (string) ( $preview['message'] ?? 'A quality preview is not available yet.' ) ); ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_conversion_rows( array $logs, bool $compact = false ): void {
        if ( empty( $logs ) ) {
            echo '<div class="wwic-empty">No conversions logged yet.</div>';
            return;
        }
        ?>
        <div class="wwic-table-wrap">
            <table class="widefat striped wwic-table">
                <thead><tr>
                    <th>Date</th><th>File</th>
                    <?php if ( ! $compact ) : ?><th>Source</th><?php endif; ?>
                    <th>Result</th><th>Backend</th><th>Before</th><th>After</th><th>Saved</th>
                    <?php if ( ! $compact ) : ?><th>Status</th><?php endif; ?>
                </tr></thead>
                <tbody>
                <?php foreach ( $logs as $log ) : ?>
                    <?php
                    $before = (int) ( $log['before_bytes'] ?? $log['before'] ?? 0 );
                    $after  = (int) ( $log['after_bytes'] ?? $log['after'] ?? 0 );
                    $pct    = isset( $log['saved_percent'] ) ? (float) $log['saved_percent'] : ( isset( $log['saved_pct'] ) ? (float) $log['saved_pct'] : null );
                    $status = sanitize_key( (string) ( $log['status'] ?? 'converted' ) );
                    $date   = (string) ( $log['created_at'] ?? $log['time'] ?? '' );
                    ?>
                    <tr>
                        <td class="wwic-nowrap"><?php echo esc_html( $date ); ?></td>
                        <td><strong><?php echo esc_html( (string) ( $log['file_name'] ?? $log['file'] ?? '' ) ); ?></strong></td>
                        <?php if ( ! $compact ) : ?><td><?php echo esc_html( ucfirst( (string) ( $log['source'] ?? 'upload' ) ) ); ?></td><?php endif; ?>
                        <td><?php echo esc_html( (string) ( $log['result'] ?? '' ) ); ?></td>
                        <td><code><?php echo esc_html( (string) ( $log['backend'] ?? '' ) ); ?></code></td>
                        <td><?php echo esc_html( self::format_bytes( $before ) ); ?></td>
                        <td><?php echo esc_html( self::format_bytes( $after ) ); ?></td>
                        <td>
                            <?php if ( null !== $pct && $pct > 0 ) : ?>
                                <strong><?php echo esc_html( rtrim( rtrim( number_format( $pct, 1, '.', '' ), '0' ), '.' ) ); ?>%</strong>
                                <span class="wwic-muted"><?php echo esc_html( self::format_saved( $before, $after ) ); ?></span>
                            <?php else : ?>—<?php endif; ?>
                        </td>
                        <?php if ( ! $compact ) : ?><td><span class="wwic-status wwic-status-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( ucfirst( $status ) ); ?></span></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public static function render_dashboard_page(): void {
        WWIC_I18n::render_admin_page( static function (): void {
            self::render_dashboard_page_content();
        } );
    }

    private static function render_dashboard_page_content(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $s = self::settings();
        $stats = WWIC_Conversion_Log::stats();
        $servers = self::backend_status( $s );
        $storage = WWIC_Storage_Audit::summary();
        $preview = self::quality_preview( $s );

        $readiness = self::conversion_readiness( $s, $servers );
        $server_ready = ! empty( $readiness['output_ready'] );
        $conversion_ready = ! empty( $s['enabled'] ) && $server_ready;
        $settings_url = admin_url( 'admin.php?page=' . self::SETTINGS_PAGE . '#conversion-settings' );
        $storage_url = admin_url( 'admin.php?page=' . self::SERVER_PAGE . '#storage' );
        $conversion_url = admin_url( 'admin.php?page=' . self::CONVERSIONS_PAGE );
        ?>
        <div class="wrap wwic-admin">
            <?php self::render_admin_header( 'Wiwercy Web Image Converter', 'Fast, safe image optimization for WordPress with a simple workflow.' ); ?>

            <div class="wwic-ready-banner <?php echo $conversion_ready ? 'is-ready' : 'needs-attention'; ?>">
                <div>
                    <strong><?php echo $conversion_ready ? '● Ready to optimize images' : '● Setup needs attention'; ?></strong>
                    <span>
                        <?php
                        echo $conversion_ready
                            ? 'New uploads can be optimized automatically. Existing enabled source images can be processed one attachment at a time, and Wiwercy keeps the original image family when the converted family is not smaller.'
                            : 'Check conversion settings or server support before processing images.';
                        ?>
                    </span>
                </div>
                <a class="button button-primary button-hero" href="<?php echo esc_url( $conversion_ready ? $conversion_url : $settings_url ); ?>">
                    <?php echo $conversion_ready ? 'Optimize Media Library' : 'Review settings'; ?>
                </a>
            </div>

            <section class="wwic-panel wwic-about-panel">
                <div class="wwic-about-grid">
                    <div>
                        <h2><?php esc_html_e( 'About Wiwercy', 'wiwercy-web-image-converter' ); ?></h2>
                        <p>
                            <?php esc_html_e( 'Wiwercy is a multidisciplinary, non-commercial team working on an online game and independent web projects.', 'wiwercy-web-image-converter' ); ?>
                            <?php esc_html_e( 'We originally built this converter for our game, where we needed to keep artwork quality high while reducing image size and traffic.', 'wiwercy-web-image-converter' ); ?>
                            <?php
                            printf(
                                /* translators: %s: wiwercy.info website name wrapped in strong emphasis. */
                                esc_html__( 'We later adapted the same solution for our information site, %s, and decided to make it freely available to everyone as a WordPress plugin.', 'wiwercy-web-image-converter' ),
                                '<strong>wiwercy.info</strong>'
                            );
                            ?>
                            <?php esc_html_e( 'If Wiwercy Web Image Converter is useful to you, a donation helps us maintain the plugin and continue developing our non-commercial projects.', 'wiwercy-web-image-converter' ); ?>
                        </p>
                    </div>
                    <div class="wwic-about-facts">
                        <span><strong>Inputs</strong> JPEG/JPG · PNG · HEIC/HEIF · BMP · TIFF/TIF</span>
                        <span><strong>Outputs</strong> AVIF · WebP</span>
                        <span><strong>Engines</strong> Imagick · GD</span>
                    </div>
                </div>
                <div class="wwic-about-foot">
                    <p class="wwic-muted">Only one compatible conversion engine is needed for a file. HEIC/HEIF, TIFF normally rely on Imagick delegates; GD can cover JPEG, PNG and BMP when the required PHP functions are available.</p>
                    <a class="button wwic-donate-button" href="<?php echo esc_url( self::DONATE_URL ); ?>" target="_blank" rel="noopener noreferrer">♥ Support this free plugin</a>
                </div>
            </section>

            <div class="wwic-cards wwic-cards-3">
                <div class="wwic-card">
                    <div class="wwic-card-label">Conversion</div>
                    <div class="wwic-card-value"><span class="wwic-dot <?php echo ! empty( $s['enabled'] ) ? 'is-on' : 'is-off'; ?>"></span><?php echo ! empty( $s['enabled'] ) ? 'Active' : 'Paused'; ?></div>
                    <div class="wwic-card-meta"><?php echo esc_html( strtoupper( (string) $s['target'] ) ); ?> · <?php echo esc_html( (string) $s['quality'] ); ?>% <?php esc_html_e( 'quality', 'wiwercy-web-image-converter' ); ?> · <a href="#quick-conversion-settings">Quick settings</a></div>
                </div>
                <div class="wwic-card">
                    <div class="wwic-card-label">Optimized images</div>
                    <div class="wwic-card-value"><?php echo esc_html( number_format_i18n( (int) $stats['converted'] ) ); ?></div>
                    <div class="wwic-card-meta"><a href="<?php echo esc_url( $conversion_url ); ?>">View conversion history</a></div>
                </div>
                <div class="wwic-card">
                    <div class="wwic-card-label">Total saved</div>
                    <div class="wwic-card-value"><?php echo esc_html( self::format_bytes( (int) $stats['saved_bytes'] ) ); ?></div>
                    <div class="wwic-card-meta">Smaller media files mean less storage and lighter image payloads.</div>
                </div>
                <div class="wwic-card">
                    <div class="wwic-card-label">Server</div>
                    <div class="wwic-card-value"><span class="wwic-dot <?php echo $server_ready ? 'is-on' : 'is-off'; ?>"></span><?php echo $server_ready ? 'Ready' : 'Check'; ?></div>
                    <div class="wwic-card-meta">
                        <?php echo esc_html( self::selected_backend_label( $s ) ); ?>
                        <?php if ( $server_ready && ! empty( $readiness['enabled_count'] ) ) : ?>
                            · <?php echo esc_html( (string) $readiness['supported_count'] ); ?>/<?php echo esc_html( (string) $readiness['enabled_count'] ); ?> enabled inputs available
                        <?php endif; ?>
                        · <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SERVER_PAGE ) ); ?>">Details</a>
                    </div>
                </div>
                <div class="wwic-card">
                    <div class="wwic-card-label">Uploads storage</div>
                    <div class="wwic-card-value" id="wwic-dashboard-card-storage"><?php echo ! empty( $storage['uploads_total_bytes'] ) ? esc_html( self::format_bytes( (int) $storage['uploads_total_bytes'] ) ) : '—'; ?></div>
                    <div class="wwic-card-meta"><a href="<?php echo esc_url( $storage_url ); ?>">Storage details</a></div>
                </div>
                <div class="wwic-card">
                    <div class="wwic-card-label">Image files</div>
                    <div class="wwic-card-value" id="wwic-dashboard-card-images"><?php echo isset( $storage['image_file_count'] ) ? esc_html( number_format_i18n( (int) $storage['image_file_count'] ) ) : '—'; ?></div>
                    <div class="wwic-card-meta"><a href="<?php echo esc_url( $storage_url ); ?>">Storage details</a></div>
                </div>
            </div>

            <?php WWIC_Storage_Audit::render_dashboard_overview(); ?>

            <section class="wwic-panel" id="quick-conversion-settings">
                <div class="wwic-panel-head">
                    <div>
                        <h2>Image conversion</h2>
                        <p class="wwic-muted">Common conversion settings are available here without leaving Dashboard.</p>
                    </div>
                    <span class="wwic-status <?php echo ! empty( $s['enabled'] ) ? 'wwic-status-converted' : 'wwic-status-skipped'; ?>"><?php echo ! empty( $s['enabled'] ) ? '● Active' : '● Paused'; ?></span>
                </div>

                <div class="wwic-dashboard-settings-grid">
                    <div class="wwic-quick-settings">
                        <form method="post" action="options.php">
                            <?php settings_fields( 'wwic_group' ); ?>
                            <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[_section]" value="conversion">
                            <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[backend]" value="<?php echo esc_attr( (string) $s['backend'] ); ?>">

                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row">Automatic conversion</th>
                                    <td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?>> Optimize new uploads automatically</label></td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="wwic-dashboard-target">Output format</label></th>
                                    <td>
                                        <select id="wwic-dashboard-target" name="<?php echo esc_attr( self::OPTION ); ?>[target]">
                                            <option value="avif" <?php selected( $s['target'], 'avif' ); ?>>AVIF</option>
                                            <option value="webp" <?php selected( $s['target'], 'webp' ); ?>>WebP</option>
                                        </select>
                                        <p class="description">AVIF usually produces smaller files. WebP offers broad compatibility.</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="wwic-dashboard-quality">Quality</label></th>
                                    <td>
                                        <div class="wwic-quality-control">
                                            <input id="wwic-dashboard-quality" type="range" min="10" max="100" step="1" value="<?php echo esc_attr( (string) $s['quality'] ); ?>">
                                            <label class="screen-reader-text" for="wwic-dashboard-quality-number">Exact quality</label>
                                            <input id="wwic-dashboard-quality-number" class="small-text" type="number" min="10" max="100" step="1" name="<?php echo esc_attr( self::OPTION ); ?>[quality]" value="<?php echo esc_attr( (string) $s['quality'] ); ?>">
                                            <span>%</span>
                                        </div>
                                        <p class="description">Suggested starting point: AVIF 70, WebP 80. Save to regenerate the preview.</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Input formats</th>
                                    <td>
                                        <?php foreach ( self::source_format_definitions() as $source_key => $format ) : ?>
                                            <label style="display:inline-block;margin:0 16px 6px 0;"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[<?php echo esc_attr( $source_key ); ?>]" value="1" <?php checked( ! empty( $s[ $source_key ] ), true ); ?>> <?php echo esc_html( (string) $format['label'] ); ?></label>
                                        <?php endforeach; ?>
                                        <p class="description">These source-format choices apply to both new uploads and Optimize Media Library. AVIF and WebP remain output-only formats.</p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Optimization</th>
                                    <td>
                                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[only_if_smaller]" value="1" <?php checked( $s['only_if_smaller'], 1 ); ?>> Keep the original when the converted image family is not smaller</label><br>
                                        <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[strip_metadata]" value="1" <?php checked( $s['strip_metadata'], 1 ); ?>> Remove unnecessary metadata after auto-orienting</label>
                                    </td>
                                </tr>
                            </table>

                            <div class="wwic-inline-actions">
                                <?php submit_button( 'Save settings & refresh preview', 'primary', 'submit', false ); ?>
                                <a href="<?php echo esc_url( $settings_url ); ?>">Detailed settings</a>
                            </div>
                        </form>
                    </div>

                    <div>
                        <?php self::render_quality_preview_panel( $s, $preview, self::DASHBOARD_PAGE ); ?>
                    </div>
                </div>
            </section>
        </div>
<?php
    }


    public static function render_settings_page(): void {
        WWIC_I18n::render_admin_page( static function (): void {
            self::render_settings_page_content();
        } );
    }

    private static function render_settings_page_content(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $s = self::settings();
        $servers = self::backend_status( $s );
        $preview = self::quality_preview( $s );
        ?>
        <div class="wrap wwic-admin">
            <?php self::render_admin_header( 'Settings', 'Choose how images are optimized and preview the current quality.' ); ?>

            <section class="wwic-panel wwic-panel-form" id="conversion-settings">
                <div class="wwic-panel-head">
                    <div><h2>Image conversion</h2><p class="wwic-muted">The settings most users need are kept here.</p></div>
                    <span class="wwic-status <?php echo ! empty( $s['enabled'] ) ? 'wwic-status-converted' : 'wwic-status-skipped'; ?>"><?php echo ! empty( $s['enabled'] ) ? '● Active' : '● Paused'; ?></span>
                </div>

                <form method="post" action="options.php">
                    <?php settings_fields( 'wwic_group' ); ?>
                    <input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>[_section]" value="conversion">

                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row">Automatic conversion</th>
                            <td><label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[enabled]" value="1" <?php checked( $s['enabled'], 1 ); ?>> Optimize new uploads automatically</label></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wwic-target">Output format</label></th>
                            <td>
                                <select id="wwic-target" name="<?php echo esc_attr( self::OPTION ); ?>[target]">
                                    <option value="avif" <?php selected( $s['target'], 'avif' ); ?>>AVIF</option>
                                    <option value="webp" <?php selected( $s['target'], 'webp' ); ?>>WebP</option>
                                </select>
                                <p class="description">AVIF usually produces smaller files. WebP offers broad compatibility.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wwic-quality">Quality</label></th>
                            <td>
                                <div class="wwic-quality-control">
                                    <input id="wwic-quality" type="range" min="10" max="100" step="1" value="<?php echo esc_attr( (string) $s['quality'] ); ?>">
                                    <label class="screen-reader-text" for="wwic-quality-number">Exact quality</label>
                                    <input id="wwic-quality-number" class="small-text" type="number" min="10" max="100" step="1" name="<?php echo esc_attr( self::OPTION ); ?>[quality]" value="<?php echo esc_attr( (string) $s['quality'] ); ?>">
                                    <span>%</span>
                                </div>
                                <p class="description">Choose any value from 10 to 100. Suggested starting point: AVIF 70, WebP 80.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Input formats</th>
                            <td>
                                <?php foreach ( self::source_format_definitions() as $source_key => $format ) : ?>
                                    <label style="display:inline-block;margin:0 16px 6px 0;"><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[<?php echo esc_attr( $source_key ); ?>]" value="1" <?php checked( ! empty( $s[ $source_key ] ), true ); ?>> <?php echo esc_html( (string) $format['label'] ); ?></label>
                                <?php endforeach; ?>
                                <p class="description">These choices control both new uploads and Optimize Media Library. HEIC/HEIF, TIFF require an engine with a matching decoder; System shows live input support. AVIF and WebP are output-only.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="wwic-backend">Conversion engine</label></th>
                            <td>
                                <select id="wwic-backend" name="<?php echo esc_attr( self::OPTION ); ?>[backend]">
                                    <option value="auto" <?php selected( $s['backend'], 'auto' ); ?>>Auto: Imagick → GD</option>
                                    <option value="imagick" <?php selected( $s['backend'], 'imagick' ); ?>>Imagick only</option>
                                    <option value="gd" <?php selected( $s['backend'], 'gd' ); ?>>GD only</option>
                                </select>
                                <div class="wwic-backend-capabilities">
                                    <span class="wwic-backend-chip is-auto">Auto · chooses the first compatible engine</span>
                                    <?php foreach ( $servers as $row ) : ?>
                                        <?php
                                        $available = ! empty( $row['available'] );
                                        $avif = $available && ! empty( $row['avif'] );
                                        $webp = $available && ! empty( $row['webp'] );
                                        ?>
                                        <span class="wwic-backend-chip <?php echo $available ? 'is-available' : 'is-unavailable'; ?>">
                                            <strong><?php echo esc_html( (string) $row['name'] ); ?></strong>
                                            · AVIF <?php echo $avif ? '✓' : '—'; ?>
                                            · WebP <?php echo $webp ? '✓' : '—'; ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description">Auto is recommended. Availability is detected from this server; System contains the complete diagnostics.</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row">Optimization</th>
                            <td>
                                <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[only_if_smaller]" value="1" <?php checked( $s['only_if_smaller'], 1 ); ?>> Keep the original when the converted image family is not smaller</label><br>
                                <label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>[strip_metadata]" value="1" <?php checked( $s['strip_metadata'], 1 ); ?>> Remove unnecessary metadata after auto-orienting</label>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button( 'Save settings' ); ?>
                </form>
            </section>

            <section class="wwic-panel">
                <?php self::render_quality_preview_panel( $s, $preview, self::SETTINGS_PAGE ); ?>
            </section>
<?php
    }


    public static function render_server_page(): void {
        WWIC_I18n::render_admin_page( static function (): void {
            self::render_server_page_content();
        } );
    }

    private static function render_server_page_content(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $s = self::settings();
        $status = self::backend_status( $s );
        $readiness = self::conversion_readiness( $s, $status );
        $ready = ! empty( $readiness['output_ready'] );

        $env = [
            'WordPress' => get_bloginfo( 'version' ),
            'PHP' => PHP_VERSION,
            'PHP memory_limit' => (string) ini_get( 'memory_limit' ),
            'Upload limit' => (string) ini_get( 'upload_max_filesize' ),
            'Execution time' => (string) ini_get( 'max_execution_time' ) . ' s',
            'Selected format' => strtoupper( (string) $s['target'] ) . ' · ' . (string) $s['quality'] . '%',
        ];
        ?>
        <div class="wrap wwic-admin">
            <?php self::render_admin_header( 'System', 'A simple readiness check for image conversion on this WordPress site.' ); ?>

            <section class="wwic-system-ready <?php echo $ready ? 'is-ready' : 'needs-attention'; ?>">
                <div class="wwic-system-ready-icon"><?php echo $ready ? '✓' : '!'; ?></div>
                <div>
                    <h2><?php echo $ready ? 'Everything is ready' : 'System needs attention'; ?></h2>
                    <p><?php echo $ready
                        ? esc_html( 'At least one selected conversion backend can create ' . strtoupper( (string) $s['target'] ) . ' images. A limitation in one backend does not block another compatible backend.' )
                        : esc_html( 'No available backend in the current selection can write ' . strtoupper( (string) $s['target'] ) . '.' ); ?></p>
                </div>
            </section>

            <div class="wwic-grid-2">
                <section class="wwic-panel">
                    <h2>Environment</h2>
                    <div class="wwic-kv">
                        <?php foreach ( $env as $name => $value ) : ?>
                            <div><span><?php echo esc_html( $name ); ?></span><strong><?php echo esc_html( (string) $value ); ?></strong></div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <section class="wwic-panel">
                    <h2>Conversion status</h2>
                    <div class="wwic-kv">
                        <div><span>Output</span><strong><?php echo esc_html( strtoupper( (string) $s['target'] ) ); ?></strong></div>
                        <div><span>Quality</span><strong><?php echo esc_html( (string) $s['quality'] ); ?>%</strong></div>
                        <div><span>Backend selection</span><strong><?php echo esc_html( self::selected_backend_label( $s ) ); ?></strong></div>
                        <div><span>Readiness</span><strong class="<?php echo $ready ? 'wwic-good' : 'wwic-bad'; ?>"><?php echo $ready ? '● Ready' : '● Check server'; ?></strong></div>
                        <div><span>Enabled input coverage</span><strong><?php echo esc_html( (string) $readiness['supported_count'] ); ?>/<?php echo esc_html( (string) $readiness['enabled_count'] ); ?></strong></div>
                        <?php if ( ! empty( $readiness['missing'] ) ) : ?>
                            <div><span>Unavailable optional inputs</span><strong class="wwic-muted"><?php echo esc_html( implode( ', ', $readiness['missing'] ) ); ?></strong></div>
                        <?php endif; ?>
                    </div>
                </section>
            </div>

            <div id="storage"></div>
            <?php WWIC_Storage_Audit::render_body(); ?>

            <section class="wwic-panel">
                <div class="wwic-panel-head"><div><h2>Diagnostics</h2><p class="wwic-muted">Technical backend details for troubleshooting.</p></div></div>
                <div class="wwic-table-wrap"><table class="widefat striped wwic-table">
                    <thead><tr><th>Backend</th><th>Available</th><th>Reads enabled inputs</th><th>AVIF</th><th>WebP</th><th>Details</th></tr></thead>
                    <tbody>
                    <?php foreach ( $status as $row ) : ?>
                        <tr>
                            <td><strong><?php echo esc_html( $row['name'] ); ?></strong></td>
                            <td><?php echo $row['available'] ? '<span class="wwic-good">● Yes</span>' : '<span class="wwic-bad">● No</span>'; ?></td>
                            <td><code><?php echo esc_html( self::input_status_summary( $row, $s ) ); ?></code></td>
                            <td><?php echo $row['avif'] ? '<span class="wwic-good">● Write</span>' : '—'; ?></td>
                            <td><?php echo $row['webp'] ? '<span class="wwic-good">● Write</span>' : '—'; ?></td>
                            <td><code><?php echo esc_html( $row['details'] ); ?></code></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            </section>
        </div>
        <?php
    }


    public static function render_storage_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <div class="wrap wwic-admin">
            <?php self::render_admin_header( 'Storage', 'Review current image storage.' ); ?>
            <?php WWIC_Storage_Audit::render_body(); ?>
        </div>
        <?php
    }


    private static function conversion_sort_url( string $column, string $current_orderby, string $current_order ): string {
        $next = ( $column === $current_orderby && 'asc' === $current_order ) ? 'desc' : 'asc';
        $args = self::conversion_filter_args();
        $args['page'] = self::CONVERSIONS_PAGE;
        $args['orderby'] = $column;
        $args['order'] = $next;
        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    public static function render_conversions_page(): void {
        WWIC_I18n::render_admin_page( static function (): void {
            self::render_conversions_page_content();
        } );
    }

    private static function render_conversions_page_content(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $filters = self::conversion_filter_args();
        $search = $filters['s'];
        $status = $filters['status'];
        $source = $filters['source'];
        $target = $filters['target'];
        $orderby = $filters['orderby'];
        $order = $filters['order'];
        $paged = $filters['paged'];
        $per_page = 25;

        $data = WWIC_Conversion_Log::query( [
            'search' => $search,
            'status' => $status,
            'source' => $source,
            'target' => $target,
            'orderby' => $orderby,
            'order' => $order,
            'page' => $paged,
            'per_page' => $per_page,
        ] );
        $stats = WWIC_Conversion_Log::stats();
        $headers = [ 'date'=>'Date', 'file'=>'File', 'source'=>'Source', 'result'=>'Result', 'backend'=>'Backend', 'before'=>'Before', 'after'=>'After', 'saved'=>'Saved', 'status'=>'Status' ];
        ?>
        <div class="wrap wwic-admin">
            <?php self::render_admin_header( 'Conversion', 'Optimize existing images and review the results in one place.' ); ?>

            <?php self::render_bulk_panel(); ?>

            <section class="wwic-panel">
                <div class="wwic-panel-head">
                    <div><h2>Conversion history</h2><p class="wwic-muted"><?php echo esc_html( number_format_i18n( (int) $stats['converted'] ) ); ?> optimized · <?php echo esc_html( self::format_bytes( (int) $stats['saved_bytes'] ) ); ?> <?php esc_html_e( 'saved', 'wiwercy-web-image-converter' ); ?></p></div>
                </div>

                <form method="get" class="wwic-filters">
                    <input type="hidden" name="page" value="<?php echo esc_attr( self::CONVERSIONS_PAGE ); ?>">
                    <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Search file name…">
                    <select name="status"><option value="">All statuses</option><option value="converted" <?php selected( $status, 'converted' ); ?>>Converted</option><option value="skipped" <?php selected( $status, 'skipped' ); ?>>Skipped</option><option value="failed" <?php selected( $status, 'failed' ); ?>>Failed</option></select>
                    <select name="source"><option value="">All sources</option><option value="upload" <?php selected( $source, 'upload' ); ?>>Upload</option><option value="bulk" <?php selected( $source, 'bulk' ); ?>>Bulk</option><option value="legacy" <?php selected( $source, 'legacy' ); ?>>Legacy</option></select>
                    <select name="target"><option value="">All formats</option><option value="avif" <?php selected( $target, 'avif' ); ?>>AVIF</option><option value="webp" <?php selected( $target, 'webp' ); ?>>WebP</option></select>
                    <button class="button">Filter</button>
                    <?php if ( $search || $status || $source || $target ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::CONVERSIONS_PAGE ) ); ?>">Reset</a><?php endif; ?>
                </form>

                <div class="wwic-table-wrap"><table class="widefat striped wwic-table"><thead><tr>
                <?php foreach ( $headers as $key=>$label ) : ?><th><a class="wwic-sort" href="<?php echo esc_url( self::conversion_sort_url( $key, $orderby, $order ) ); ?>"><?php echo esc_html( $label ); ?><?php echo $key === $orderby ? ( 'asc' === $order ? ' ↑' : ' ↓' ) : ''; ?></a></th><?php endforeach; ?>
                </tr></thead><tbody>
                <?php if ( empty( $data['items'] ) ) : ?><tr><td colspan="9">No matching conversion records.</td></tr><?php else : foreach ( $data['items'] as $log ) :
                    $before=(int)$log['before_bytes']; $after=(int)$log['after_bytes']; $pct=(float)$log['saved_percent']; $state=sanitize_key((string)$log['status']); ?>
                    <tr>
                        <td class="wwic-nowrap"><?php echo esc_html( (string) $log['created_at'] ); ?></td>
                        <td><strong><?php echo esc_html( (string) $log['file_name'] ); ?></strong><?php echo (int)$log['attachment_id']>0 ? '<div class="wwic-muted">Attachment #'.esc_html((string)$log['attachment_id']).'</div>' : ''; ?></td>
                        <td><?php echo esc_html( ucfirst( (string) $log['source'] ) ); ?></td>
                        <td><?php echo esc_html( (string) $log['result'] ); ?></td>
                        <td><code><?php echo esc_html( (string) $log['backend'] ); ?></code></td>
                        <td><?php echo esc_html( self::format_bytes( $before ) ); ?></td>
                        <td><?php echo esc_html( self::format_bytes( $after ) ); ?></td>
                        <td><?php echo $pct>0 ? '<strong>'.esc_html(rtrim(rtrim(number_format($pct,1,'.',''),'0'),'.')).'%</strong><div class="wwic-muted">'.esc_html(self::format_saved($before,$after)).'</div>' : '—'; ?></td>
                        <td><span class="wwic-status wwic-status-<?php echo esc_attr( $state ); ?>"><?php echo esc_html( ucfirst( $state ) ); ?></span></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody></table></div>
                <?php
                $pages=(int)ceil((int)$data['total']/$per_page);
                if($pages>1){
                    $base_args=$filters; $base_args['page']=self::CONVERSIONS_PAGE; $base_args['paged']='%#%';
                    echo '<div class="tablenav"><div class="tablenav-pages">';
                    echo wp_kses_post(paginate_links(['base'=>add_query_arg($base_args,admin_url('admin.php')),'format'=>'','current'=>$paged,'total'=>$pages,'prev_text'=>'‹','next_text'=>'›']));
                    echo '</div></div>';
                }
                ?>
            </section>
        </div>
        <?php
    }


    private static function render_bulk_panel(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $s = self::settings();
        $nonce = wp_create_nonce( self::AJAX_NONCE_ACTION );
        ?>
        <section class="wwic-panel wwic-bulk-panel">
            <div class="wwic-panel-head">
                <div>
                    <h2>Optimize existing images</h2>
                    <p class="wwic-muted">Convert enabled JPEG/JPG, PNG, HEIC/HEIF, BMP, TIFF/TIF attachments already in the Media Library. Existing image sizes are preserved 1:1; Wiwercy does not generate extra theme sizes.</p>
                </div>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SETTINGS_PAGE . '#conversion-settings' ) ); ?>">Settings</a>
            </div>

            <div class="wwic-bulk-summary">
                <span><strong><?php echo esc_html( strtoupper( (string) $s['target'] ) ); ?></strong> <?php esc_html_e( 'output', 'wiwercy-web-image-converter' ); ?></span>
                <span><strong><?php echo esc_html( (string) $s['quality'] ); ?>%</strong> <?php esc_html_e( 'quality', 'wiwercy-web-image-converter' ); ?></span>
                <span><strong><?php echo esc_html( self::enabled_source_label( $s ) ); ?></strong> input formats</span>
                <span><strong><?php echo ! empty( $s['only_if_smaller'] ) ? 'On' : 'Off'; ?></strong> keep only if smaller</span>
            </div>

            <div class="wwic-primary-actions">
                <button type="button" class="button button-primary button-hero" id="wwic-start">Optimize Media Library</button>
                <button type="button" class="button" id="wwic-stop" disabled>Stop after current image</button>
                <button type="button" class="button" id="wwic-skip" disabled style="display:none">Skip failed image and continue</button>
            </div>

            <details class="wwic-details">
                <summary>Safety tools</summary>
                <p>
                    <button type="button" class="button" id="wwic-scan">Scan Media Library</button>
                    <button type="button" class="button" id="wwic-test-one">Convert 1 test image</button>
                </p>
                <p class="wwic-muted">Use a one-image test before a large first run if you want an additional manual check.</p>
            </details>

            <div id="wwic-summary" style="max-width:900px;margin-top:18px">
                <p><strong>Status:</strong> <span id="wwic-status">Ready.</span></p>
                <progress id="wwic-progress" max="100" value="0" style="width:100%;height:22px"></progress>
                <p id="wwic-counts">Converted: 0 · Skipped: 0 · Failed: 0</p>
            </div>

            <details class="wwic-details wwic-log-details">
                <summary>Operation log</summary>
                <div id="wwic-bulk-log" class="code wwic-bulk-log">No bulk operation started.</div>
            </details>
        </section>
<?php
    }

    public static function ajax_bulk_scan(): void {
        self::verify_bulk_ajax();
        global $wpdb;

        $repair = self::repair_interrupted_v020_migrations();
        $s = self::settings();
        $source_mimes = self::bulk_source_mime_slots( $s );

        $total = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(ID) FROM %i
                 WHERE post_type = 'attachment'
                   AND post_mime_type IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
                $wpdb->posts,
                $source_mimes[ 0 ],
                $source_mimes[ 1 ],
                $source_mimes[ 2 ],
                $source_mimes[ 3 ],
                $source_mimes[ 4 ],
                $source_mimes[ 5 ],
                $source_mimes[ 6 ],
                $source_mimes[ 7 ],
                $source_mimes[ 8 ],
                $source_mimes[ 9 ]
            )
        );

        wp_send_json_success( [
            'total'     => $total,
            'source_formats' => self::enabled_source_label( $s ),
            'repaired'  => (int) $repair['repaired'],
            'repair_messages' => $repair['messages'],
        ] );
    }

    /**
     * Converts enabled Media Library source images from WP-CLI.
     *
     * ## OPTIONS
     *
     * [<attachment-ids>...]
     * : Optional attachment IDs to attempt. Without IDs, scans enabled source formats.
     *
     * [--limit=<limit>]
     * : Maximum number of scanned attachments. Between 1 and 1000. Default: 100.
     *
     * [--after-id=<id>]
     * : When scanning the library, only include attachment IDs greater than this value.
     *
     * [--dry-run]
     * : List candidate attachments without conversion. Codec support is checked during conversion.
     *
     * [--yes]
     * : Run without an interactive confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp wiwercy convert --dry-run
     *     wp wiwercy convert --limit=100 --yes
     *     wp wiwercy convert --after-id=5000 --limit=100 --yes
     *     wp wiwercy convert 123 456 --yes
     *
     * The output format and quality are read from Wiwercy Images settings.
     *
     * @param array<string>          $args       Positional attachment IDs.
     * @param array<string, mixed>    $assoc_args Command options.
     */
    public static function cli_bulk_convert( array $args, array $assoc_args ): void {
        if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
            return;
        }

        $limit = isset( $assoc_args['limit'] ) && is_scalar( $assoc_args['limit'] )
            ? absint( $assoc_args['limit'] )
            : 100;
        if ( $limit < 1 || $limit > 1000 ) {
            \WP_CLI::error( 'The --limit value must be between 1 and 1000.' );
        }

        $after_id = isset( $assoc_args['after-id'] ) && is_scalar( $assoc_args['after-id'] )
            ? absint( $assoc_args['after-id'] )
            : 0;
        if ( $after_id > 0 && ! empty( $args ) ) {
            \WP_CLI::error( 'Use positional attachment IDs or --after-id, not both.' );
        }

        $s = self::settings();
        $target_ext = 'webp' === $s['target'] ? 'WebP' : 'AVIF';
        $selected_ids = [];
        foreach ( $args as $arg ) {
            if ( ! is_scalar( $arg ) || ! preg_match( '/^[1-9][0-9]*$/', (string) $arg ) ) {
                \WP_CLI::error( 'Attachment IDs must be positive integers.' );
            }
            $selected_ids[] = absint( $arg );
        }
        $selected_ids = array_values( array_unique( array_filter( $selected_ids ) ) );

        if ( ! empty( $selected_ids ) ) {
            if ( count( $selected_ids ) > 1000 ) {
                \WP_CLI::error( 'Pass no more than 1000 attachment IDs per command.' );
            }
            $ids = $selected_ids;
            $total = count( $selected_ids );
            $selection_label = 'explicit attachment ID(s)';
        } else {
            [ $ids, $total ] = self::cli_bulk_candidate_ids( $after_id, $limit, $s );
            $selection_label = 'enabled source-format attachment(s)';
        }

        \WP_CLI::log( sprintf( 'Target: %s · quality %d · backend %s.', $target_ext, (int) $s['quality'], (string) $s['backend'] ) );
        $continuation = empty( $selected_ids ) && $total > count( $ids ) ? ' (continue later with --after-id=<last-ID>)' : '';
        \WP_CLI::log( sprintf( 'Selected %d of %d %s%s.', count( $ids ), $total, $selection_label, $continuation ) );

        if ( ! empty( $assoc_args['dry-run'] ) ) {
            foreach ( $ids as $id ) {
                $post = get_post( $id );
                $file = get_attached_file( $id, true );
                \WP_CLI::log( sprintf( '#%d · %s · %s', $id, $post ? (string) $post->post_mime_type : 'not an attachment', $file ? basename( (string) $file ) : 'no attached file' ) );
            }
            \WP_CLI::success( 'Dry run complete; no images or database records were changed.' );
            return;
        }

        if ( empty( $ids ) ) {
            \WP_CLI::success( 'No matching attachments to process.' );
            return;
        }

        if ( empty( $assoc_args['yes'] ) ) {
            \WP_CLI::confirm( sprintf( 'Convert up to %d attachment(s) to %s using the saved Wiwercy settings?', count( $ids ), $target_ext ), $assoc_args );
        }

        // Match the admin Bulk Conversion recovery behavior, but never mutate during dry-run.
        $confirmed_count = count( $ids );
        $repair = self::repair_interrupted_v020_migrations();
        foreach ( $repair['messages'] as $repair_message ) {
            \WP_CLI::log( (string) $repair_message );
        }
        if ( empty( $selected_ids ) ) {
            [ $ids, $total ] = self::cli_bulk_candidate_ids( $after_id, $limit, $s );
            if ( count( $ids ) !== $confirmed_count && empty( $assoc_args['yes'] ) ) {
                \WP_CLI::confirm( sprintf( 'Recovery changed this batch to %d attachment(s). Continue?', count( $ids ) ), $assoc_args );
            }
        }
        if ( empty( $ids ) ) {
            if ( $repair['repaired'] > 0 ) {
                \WP_CLI::success( 'Recovery completed. Run the command again to process the restored source attachments.' );
                return;
            }
            \WP_CLI::success( 'No matching attachments to process.' );
            return;
        }

        $stats = [ 'converted' => 0, 'skipped' => 0, 'failed' => 0 ];
        foreach ( $ids as $id ) {
            try {
                $result = self::bulk_convert_attachment( (int) $id );
            } catch ( \Throwable $e ) {
                $result = [ 'status' => 'failed', 'message' => 'Caught PHP ' . get_class( $e ) . ': ' . $e->getMessage() ];
            }

            $status = isset( $result['status'] ) && in_array( $result['status'], [ 'converted', 'skipped', 'failed' ], true )
                ? $result['status']
                : 'failed';
            $stats[ $status ]++;
            if ( 'converted' !== $status ) {
                self::log_cli_bulk_result( (int) $id, $result, $status, (string) $s['target'] );
            }
            \WP_CLI::log( sprintf( '#%d · %s · %s', $id, strtoupper( $status ), (string) ( $result['message'] ?? 'Unknown result' ) ) );
            if ( function_exists( 'gc_collect_cycles' ) ) {
                gc_collect_cycles();
            }
        }

        \WP_CLI::log( sprintf( 'Results: %d converted · %d skipped · %d failed.', $stats['converted'], $stats['skipped'], $stats['failed'] ) );
        if ( empty( $selected_ids ) && $total > count( $ids ) ) {
            \WP_CLI::log( sprintf( 'Next page: wp wiwercy convert --after-id=%d --limit=%d', max( $ids ), $limit ) );
        }
        if ( $stats['failed'] > 0 ) {
            \WP_CLI::error( 'One or more attachments failed. Review the output and the Conversions page.' );
        }
        \WP_CLI::success( 'Bulk conversion finished.' );
    }

    /**
     * Returns an ID page and matching total for a CLI bulk operation.
     *
     * @param int   $after_id Continue after this attachment ID.
     * @param int   $limit   Maximum IDs to return.
     * @param array $settings Normalized plugin settings.
     * @return array{0: array<int>, 1: int}
     */
    private static function cli_bulk_candidate_ids( int $after_id, int $limit, array $settings ): array {
        $mimes = self::enabled_source_mimes( $settings );
        if ( empty( $mimes ) ) {
            return [ [], 0 ];
        }

        // Use WP_Query for MIME filtering and found_posts. The scoped WHERE filter
        // adds the numeric cursor without assembling SQL from interpolated values.
        $query = new \WP_Query();
        $after_id_filter = static function ( string $where, \WP_Query $candidate_query ) use ( $query, $after_id ): string {
            if ( $candidate_query !== $query || $after_id < 1 ) {
                return $where;
            }

            global $wpdb;
            return $where . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after_id );
        };

        add_filter( 'posts_where', $after_id_filter, 10, 2 );
        try {
            $query->query(
                [
                    'post_type'              => 'attachment',
                    'post_status'            => 'inherit',
                    'post_mime_type'         => $mimes,
                    'posts_per_page'         => $limit,
                    'orderby'                => 'ID',
                    'order'                  => 'ASC',
                    'fields'                 => 'ids',
                    'no_found_rows'          => false,
                    'cache_results'          => false,
                    'update_post_meta_cache' => false,
                    'update_post_term_cache' => false,
                ]
            );
        } finally {
            remove_filter( 'posts_where', $after_id_filter, 10 );
        }

        $ids = array_map( 'intval', (array) $query->posts );
        return [ $ids, (int) $query->found_posts ];
    }

    /**
     * Adds skipped/failed CLI attempts to the conversion history.
     * Successful conversions are logged by bulk_convert_attachment().
     *
     * @param int    $attachment_id Attachment ID.
     * @param array  $result        Conversion result.
     * @param string $status        Normalized status.
     * @param string $target        Configured output format.
     */
    private static function log_cli_bulk_result( int $attachment_id, array $result, string $status, string $target ): void {
        $file = get_attached_file( $attachment_id, true );
        $file = $file ? wp_normalize_path( $file ) : '';
        $message = (string) ( $result['message'] ?? ucfirst( $status ) );
        self::log( [
            'attachment_id' => $attachment_id,
            'source'        => 'bulk',
            'file'          => $file ? basename( $file ) : '#' . $attachment_id,
            'result'        => $message,
            'status'        => $status,
            'backend'       => (string) ( $result['backend'] ?? '' ),
            'before'        => $file && is_file( $file ) ? (int) filesize( $file ) : 0,
            'after'         => (int) ( $result['after'] ?? 0 ),
            'target_format' => $target,
            'message'       => $message,
        ] );
    }

    public static function ajax_bulk_process(): void {
        self::verify_bulk_ajax();
        global $wpdb;

        // Explicit verification also makes the delegated guard visible to static analysis.
        check_ajax_referer( self::AJAX_NONCE_ACTION, 'nonce' );
        // One attachment per request intentionally resets PHP/Imagick/GD memory between images.
        $after_id   = isset( $_POST['after_id'] ) && is_scalar( $_POST['after_id'] ) ? absint( wp_unslash( $_POST['after_id'] ) ) : 0;
        $batch_size = 1;
        $s = self::settings();
        $source_mimes = self::bulk_source_mime_slots( $s );

        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM %i
                 WHERE post_type = 'attachment'
                   AND post_mime_type IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                   AND ID > %d
                 ORDER BY ID ASC
                 LIMIT %d",
                $wpdb->posts,
                $source_mimes[ 0 ],
                $source_mimes[ 1 ],
                $source_mimes[ 2 ],
                $source_mimes[ 3 ],
                $source_mimes[ 4 ],
                $source_mimes[ 5 ],
                $source_mimes[ 6 ],
                $source_mimes[ 7 ],
                $source_mimes[ 8 ],
                $source_mimes[ 9 ],
                $after_id,
                $batch_size
            )
        );

        if ( empty( $ids ) ) {
            wp_send_json_success( [
                'attempted' => 0,
                'converted' => 0,
                'skipped'   => 0,
                'failed'    => 0,
                'last_id'   => $after_id,
                'has_more'  => false,
                'messages'  => [],
            ] );
        }

        $id = (int) reset( $ids );
        if ( ! headers_sent() ) {
            header( 'X-WWIC-Attachment-ID: ' . $id );
        }

        // Keep PHP notices/warnings from corrupting an otherwise valid JSON response.
        $buffer_level = ob_get_level();
        ob_start();
        try {
            $result = self::bulk_convert_attachment( $id );
        } catch ( Throwable $e ) {
            $result = [
                'status'  => 'failed',
                'message' => 'Caught PHP ' . get_class( $e ) . ': ' . $e->getMessage(),
            ];
        }
        $unexpected_output = '';
        if ( ob_get_level() > $buffer_level ) {
            $unexpected_output = (string) ob_get_clean();
        }
        while ( ob_get_level() > $buffer_level ) {
            ob_end_clean();
        }

        $status = $result['status'] ?? 'failed';
        if ( ! in_array( $status, [ 'converted', 'skipped', 'failed' ], true ) ) {
            $status = 'failed';
        }

        // Successful bulk conversions are logged by bulk_convert_attachment() with exact
        // before/after values. Record skipped and failed attempts here as well so the
        // Conversions dashboard represents the complete bulk run rather than successes only.
        if ( 'converted' !== $status ) {
            $attached_file = get_attached_file( $id, true );
            $attached_file = $attached_file ? wp_normalize_path( $attached_file ) : '';
            $before_bytes  = $attached_file && is_file( $attached_file ) ? (int) filesize( $attached_file ) : 0;
            $message_text  = (string) ( $result['message'] ?? ucfirst( $status ) );

            self::log( [
                'attachment_id' => $id,
                'source'        => 'bulk',
                'file'          => $attached_file ? basename( $attached_file ) : '#' . $id,
                'result'        => $message_text,
                'status'        => $status,
                'backend'       => (string) ( $result['backend'] ?? '' ),
                'before'        => $before_bytes,
                'after'         => (int) ( $result['after'] ?? 0 ),
                'target_format' => (string) $s['target'],
                'message'       => $message_text,
            ] );
        }

        $stats = [ 'converted' => 0, 'skipped' => 0, 'failed' => 0 ];
        $stats[ $status ] = 1;

        $message = sprintf( '#%d — %s', $id, (string) ( $result['message'] ?? 'Unknown result' ) );
        if ( '' !== trim( wp_strip_all_tags( $unexpected_output ) ) ) {
            $noise = preg_replace( '/\\s+/', ' ', trim( wp_strip_all_tags( $unexpected_output ) ) );
            $message .= ' [Suppressed PHP output: ' . substr( (string) $noise, 0, 240 ) . ']';
        }

        $has_more = (bool) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM %i
                 WHERE post_type = 'attachment'
                   AND post_mime_type IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s)
                   AND ID > %d
                 ORDER BY ID ASC
                 LIMIT 1",
                $wpdb->posts,
                $source_mimes[ 0 ],
                $source_mimes[ 1 ],
                $source_mimes[ 2 ],
                $source_mimes[ 3 ],
                $source_mimes[ 4 ],
                $source_mimes[ 5 ],
                $source_mimes[ 6 ],
                $source_mimes[ 7 ],
                $source_mimes[ 8 ],
                $source_mimes[ 9 ],
                $id
            )
        );

        wp_send_json_success( [
            'attempted' => 1,
            'converted' => $stats['converted'],
            'skipped'   => $stats['skipped'],
            'failed'    => $stats['failed'],
            'last_id'   => $id,
            'has_more'  => $has_more,
            'messages'  => [ $message ],
        ] );
    }


    private static function repair_interrupted_v020_migrations(): array {
        global $wpdb;

        $ids = $wpdb->get_col(
            "SELECT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_wp_attachment_metadata'
             WHERE p.post_type = 'attachment'
               AND p.post_mime_type IN ('image/avif', 'image/webp')
               AND (pm.meta_value LIKE '%.jpg%' OR pm.meta_value LIKE '%.jpeg%')"
        );

        $repaired = 0;
        $messages = [];
        $uploads = wp_get_upload_dir();
        $base_dir = ! empty( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';

        foreach ( $ids as $raw_id ) {
            $id = (int) $raw_id;
            $current_file = get_attached_file( $id, true );
            $current_file = $current_file ? wp_normalize_path( $current_file ) : '';
            $current_ext = strtolower( pathinfo( $current_file, PATHINFO_EXTENSION ) );
            if ( ! in_array( $current_ext, [ 'avif', 'webp' ], true ) ) {
                continue;
            }

            $meta = wp_get_attachment_metadata( $id, true );
            if ( ! is_array( $meta ) || empty( $meta['file'] ) ) {
                continue;
            }
            $meta_file = wp_normalize_path( (string) $meta['file'] );
            $meta_ext = strtolower( pathinfo( $meta_file, PATHINFO_EXTENSION ) );
            if ( ! in_array( $meta_ext, [ 'jpg', 'jpeg' ], true ) ) {
                continue;
            }

            $jpeg_file = '';
            if ( $base_dir && ! str_starts_with( $meta_file, '/' ) ) {
                $jpeg_file = wp_normalize_path( trailingslashit( $base_dir ) . ltrim( $meta_file, '/' ) );
            } elseif ( is_file( $meta_file ) ) {
                $jpeg_file = $meta_file;
            }
            if ( ! $jpeg_file || ! is_file( $jpeg_file ) || ! is_readable( $jpeg_file ) ) {
                continue;
            }

            // This exact mismatch is what 0.2.0 could leave if PHP died during sub-size generation.
            update_attached_file( $id, $jpeg_file );
            $post_result = wp_update_post( [ 'ID' => $id, 'post_mime_type' => 'image/jpeg' ], true );
            if ( is_wp_error( $post_result ) ) {
                update_attached_file( $id, $current_file );
                continue;
            }

            if ( $current_file && is_file( $current_file ) ) {
                self::cleanup_generated_files( $current_file, [] );
            }
            clean_post_cache( $id );
            $repaired++;
            $messages[] = sprintf( '#%d — Repaired an interrupted 0.2.0 migration and restored the existing JPEG before retry.', $id );
        }

        return [ 'repaired' => $repaired, 'messages' => $messages ];
    }

    private static function verify_bulk_ajax(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'Insufficient permissions.' ], 403 );
        }
        check_ajax_referer( self::AJAX_NONCE_ACTION, 'nonce' );
    }

    private static function bulk_convert_attachment( int $attachment_id ): array {
        $s = self::settings();
        $post = get_post( $attachment_id );
        $source_mimes = self::enabled_source_mimes( $s );

        if (
            ! $post
            || 'attachment' !== $post->post_type
            || ! in_array( strtolower( (string) $post->post_mime_type ), $source_mimes, true )
        ) {
            return [ 'status' => 'skipped', 'message' => 'Attachment is not one of the currently enabled source formats; skipped.' ];
        }

        $attachment_source_mime = strtolower( (string) $post->post_mime_type );
        $source_label = self::source_label_for_mime( $attachment_source_mime );
        $source = get_attached_file( $attachment_id, true );
        $source = $source ? wp_normalize_path( $source ) : '';
        $uploads = wp_get_upload_dir();
        $uploads_root = (string) ( $uploads['basedir'] ?? '' );
        if ( ! $source || ! is_file( $source ) || ! is_readable( $source ) || ! self::file_is_within_directory( $source, $uploads_root ) ) {
            return [ 'status' => 'failed', 'message' => 'Attached ' . $source_label . ' file is missing or unreadable.' ];
        }

        $target_ext  = 'webp' === $s['target'] ? 'webp' : 'avif';
        $target_mime = 'webp' === $target_ext ? 'image/webp' : 'image/avif';

        $old_meta = wp_get_attachment_metadata( $attachment_id, true );
        $old_meta = is_array( $old_meta ) ? $old_meta : [];
        $old_backup = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
        $old_backup = is_array( $old_backup ) ? $old_backup : [];
        $old_url = wp_get_attachment_url( $attachment_id );
        $old_url = is_string( $old_url ) ? $old_url : '';

        /*
         * Safe Family Migration (0.5.0):
         * Convert exactly the files already managed by this attachment's current metadata.
         * Do not call wp_generate_attachment_metadata(), because doing so regenerates every
         * image size registered by the *current* theme/plugins and can massively expand
         * long-lived Media Libraries.
         */
        $family_files = self::collect_attachment_files( $source, $old_meta, [] );
        $family_files = array_values( array_unique( array_filter( $family_files, static function ( $file ): bool {
            if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) {
                return false;
            }
            return '' !== self::source_mime_from_path( $file );
        } ) ) );

        if ( empty( $family_files ) ) {
            return [ 'status' => 'failed', 'message' => 'No readable managed source-format files were found for this attachment.' ];
        }

        foreach ( $family_files as $family_file ) {
            if ( ! self::file_is_within_directory( $family_file, $uploads_root ) ) {
                return [ 'status' => 'failed', 'message' => 'Managed source file is outside WordPress uploads; original family kept.' ];
            }
        }

        // WordPress image-edit backup files are intentionally protected and left untouched.
        $protected = [];
        $source_dir = dirname( $source );
        foreach ( $old_backup as $backup ) {
            if ( is_array( $backup ) && ! empty( $backup['file'] ) ) {
                $backup_path = wp_normalize_path( trailingslashit( $source_dir ) . wp_basename( (string) $backup['file'] ) );
                $protected[ $backup_path ] = true;
            }
        }

        $file_map = [];
        $created_files = [];
        $backends = [];
        $old_family_bytes = 0;
        $new_family_bytes = 0;
        $url_map = [];
        $post_snapshots = [];
        $db_transition_started = false;
        $migration_committed = false;
        $new_meta = $old_meta;

        try {
            foreach ( $family_files as $old_file ) {
                $old_file = wp_normalize_path( $old_file );
                $old_family_bytes += (int) filesize( $old_file );

                $dir = dirname( $old_file );
                $base = pathinfo( $old_file, PATHINFO_FILENAME );
                $new_name = wp_unique_filename( $dir, $base . '.' . $target_ext );
                $new_file = wp_normalize_path( trailingslashit( $dir ) . $new_name );
                $tmp = $new_file . '.wwic-' . wp_generate_password( 8, false, false ) . '.tmp.' . $target_ext;

                $file_source_mime = self::source_mime_from_path( $old_file );
                if ( '' === $file_source_mime ) {
                    throw new \RuntimeException( 'Unsupported managed source file ' . basename( $old_file ) . '.' );
                }

                $result = self::convert_file( $old_file, $tmp, $file_source_mime, $target_ext, (int) $s['quality'], $s );
                if ( ! $result['ok'] || ! is_file( $tmp ) || filesize( $tmp ) < 32 ) {
                    wp_delete_file( $tmp );
                    throw new \RuntimeException(
                        'Could not convert managed file ' . basename( $old_file ) . ' via ' . ( $result['backend'] ?? 'none' ) . '.'
                    );
                }

                if ( ! self::move_into_place( $tmp, $new_file ) ) {
                    wp_delete_file( $tmp );
                    throw new \RuntimeException( 'Could not move converted file ' . basename( $new_file ) . ' into place.' );
                }

                self::set_file_permissions( $new_file );

                $file_map[ $old_file ] = $new_file;
                $created_files[] = $new_file;
                $new_family_bytes += (int) filesize( $new_file );
                $backends[] = (string) ( $result['backend'] ?? 'unknown' );
            }

            if ( ! isset( $file_map[ $source ] ) ) {
                throw new \RuntimeException( 'The main attachment file was not included in the conversion family.' );
            }

            if ( ! empty( $s['only_if_smaller'] ) && $new_family_bytes >= $old_family_bytes ) {
                foreach ( array_unique( $created_files ) as $file ) {
                    if ( is_file( $file ) ) {
                        wp_delete_file( $file );
                    }
                }

                $pct = $old_family_bytes > 0
                    ? round( ( 1 - ( $new_family_bytes / $old_family_bytes ) ) * 100, 1 )
                    : 0;

                return [
                    'status'  => 'skipped',
                    'message' => sprintf(
                        'Managed family would not be smaller (%s → %s, %s%%); original source family kept. No extra theme sizes were generated.',
                        self::format_bytes( $old_family_bytes ),
                        self::format_bytes( $new_family_bytes ),
                        $pct
                    ),
                    'before'  => $old_family_bytes,
                    'after'   => $new_family_bytes,
                    'backend' => implode( ', ', array_values( array_unique( $backends ) ) ),
                ];
            }

            $new_main = $file_map[ $source ];

            if ( isset( $new_meta['file'] ) && is_string( $new_meta['file'] ) && '' !== $new_meta['file'] ) {
                $relative_dir = dirname( wp_normalize_path( $new_meta['file'] ) );
                $new_meta['file'] = ( '.' === $relative_dir ? '' : trailingslashit( $relative_dir ) ) . wp_basename( $new_main );
            } else {
                $uploads = wp_get_upload_dir();
                $basedir = ! empty( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';
                $new_meta['file'] = $basedir && str_starts_with( $new_main, trailingslashit( $basedir ) )
                    ? ltrim( substr( $new_main, strlen( trailingslashit( $basedir ) ) ), '/' )
                    : wp_basename( $new_main );
            }
            $new_meta['filesize'] = (int) filesize( $new_main );

            if ( ! empty( $new_meta['sizes'] ) && is_array( $new_meta['sizes'] ) ) {
                foreach ( $new_meta['sizes'] as $size_name => $size ) {
                    if ( ! is_array( $size ) || empty( $size['file'] ) ) {
                        continue;
                    }
                    $old_size_file = wp_normalize_path( trailingslashit( $source_dir ) . wp_basename( (string) $size['file'] ) );
                    if ( isset( $file_map[ $old_size_file ] ) ) {
                        $new_size_file = $file_map[ $old_size_file ];
                        $new_meta['sizes'][ $size_name ]['file'] = wp_basename( $new_size_file );
                        $new_meta['sizes'][ $size_name ]['mime-type'] = $target_mime;
                        $new_meta['sizes'][ $size_name ]['filesize'] = (int) filesize( $new_size_file );
                    }
                }
            }

            if ( ! empty( $new_meta['original_image'] ) ) {
                $old_original = wp_normalize_path( trailingslashit( $source_dir ) . wp_basename( (string) $new_meta['original_image'] ) );
                if ( isset( $file_map[ $old_original ] ) ) {
                    $new_meta['original_image'] = wp_basename( $file_map[ $old_original ] );
                }
            }

            // All files are converted and the family-size safeguard has passed. Only now mutate WordPress state.
            $db_transition_started = true;
            $mime_update = wp_update_post(
                [
                    'ID'             => $attachment_id,
                    'post_mime_type' => $target_mime,
                ],
                true
            );
            if ( is_wp_error( $mime_update ) ) {
                throw new \RuntimeException( 'Could not update attachment MIME type: ' . $mime_update->get_error_message() );
            }

            if ( false === update_attached_file( $attachment_id, $new_main ) ) {
                throw new \RuntimeException( 'Could not update _wp_attached_file.' );
            }

            wp_update_attachment_metadata( $attachment_id, $new_meta );
            $verified_meta = wp_get_attachment_metadata( $attachment_id, true );
            if (
                ! self::attachment_metadata_matches( $verified_meta, $new_meta )
                || wp_normalize_path( (string) get_attached_file( $attachment_id, true ) ) !== $new_main
                || get_post_mime_type( $attachment_id ) !== $target_mime
            ) {
                throw new \RuntimeException( 'New attachment metadata could not be verified.' );
            }

            $new_url = wp_get_attachment_url( $attachment_id );
            $new_url = is_string( $new_url ) ? $new_url : '';
            $url_map = self::build_attachment_url_map( $old_url, $old_meta, $new_url, $new_meta );
            $replace = self::replace_urls_in_posts( $url_map, $post_snapshots );
            if ( ! $replace['ok'] ) {
                throw new \RuntimeException( 'Could not update existing post/page image URLs.' );
            }

            // Replacement state and references are verified. Cleanup may now remove sources;
            // no later exception can safely roll back to those potentially removed files.
            $migration_committed = true;
            $delete_candidates = [];
            foreach ( array_keys( $file_map ) as $old_file ) {
                if ( ! isset( $protected[ $old_file ] ) ) {
                    $delete_candidates[] = $old_file;
                }
            }
            $delete_result = self::delete_old_files( $delete_candidates, array_values( $file_map ) );

            $saved_pct = $old_family_bytes > 0
                ? round( ( 1 - ( $new_family_bytes / $old_family_bytes ) ) * 100, 1 )
                : 0;
            $backend_label = implode( ', ', array_values( array_unique( $backends ) ) );

            self::log( [
                'attachment_id' => $attachment_id,
                'source'        => 'bulk',
                'file'          => basename( $source ),
                'result'        => 'Bulk ' . strtoupper( $target_ext ) . ' · family 1:1',
                'target_format' => $target_ext,
                'backend'       => $backend_label,
                'status'        => 'converted',
                'before'        => $old_family_bytes,
                'after'         => $new_family_bytes,
                'saved_pct'     => $saved_pct,
                'message'       => sprintf(
                    '%d managed file(s) converted 1:1; no new theme/plugin sizes generated.',
                    count( $file_map )
                ),
            ] );

            $message = sprintf(
                'Converted %d managed file(s) 1:1 to %s via %s; family %s → %s; saved %s%%; updated %d post/page reference(s).',
                count( $file_map ),
                strtoupper( $target_ext ),
                $backend_label,
                self::format_bytes( $old_family_bytes ),
                self::format_bytes( $new_family_bytes ),
                $saved_pct,
                (int) $replace['posts_updated']
            );

            $protected_count = count( array_intersect_key( $file_map, $protected ) );
            if ( $protected_count > 0 ) {
                $message .= ' ' . $protected_count . ' WordPress image-edit backup file(s) were protected and left untouched.';
            }
            if ( $delete_result['failed'] > 0 ) {
                $message .= ' Warning: ' . $delete_result['failed'] . ' replaced source file(s) could not be deleted.';
            }

            return [
                'status'  => 'converted',
                'message' => $message,
                'before'  => $old_family_bytes,
                'after'   => $new_family_bytes,
                'backend' => $backend_label,
            ];
        } catch ( \Throwable $e ) {
            if ( $migration_committed ) {
                try {
                    self::log( [
                        'attachment_id' => $attachment_id,
                        'source' => 'bulk',
                        'file' => basename( $source ),
                        'result' => 'Bulk ' . strtoupper( $target_ext ) . ' · cleanup interrupted',
                        'target_format' => $target_ext,
                        'status' => 'converted',
                        'before' => $old_family_bytes,
                        'after' => $new_family_bytes,
                        'message' => $e->getMessage(),
                    ] );
                } catch ( \Throwable $log_error ) {
                    // Retain verified output even if the logging backend also fails.
                }
                return [
                    'status' => 'converted',
                    'message' => 'Conversion committed; source cleanup or logging was interrupted: ' . $e->getMessage(),
                    'before' => $old_family_bytes,
                    'after' => $new_family_bytes,
                    'backend' => implode( ', ', array_values( array_unique( $backends ) ) ),
                ];
            }
            $rollback_verified = true;
            if ( $db_transition_started ) {
                try {
                    self::restore_post_snapshots( $post_snapshots );
                } catch ( \Throwable $restore_posts_error ) {
                    $rollback_verified = false;
                }
                try {
                    self::restore_attachment_state( $attachment_id, $source, $old_meta, $attachment_source_mime );
                } catch ( \Throwable $restore_error ) {
                    $rollback_verified = false;
                }
            }

            if ( $rollback_verified ) {
                foreach ( array_unique( $created_files ) as $file ) {
                    if ( is_file( $file ) ) {
                        wp_delete_file( $file );
                    }
                }
            }

            return [
                'status'  => 'failed',
                'message' => ( $rollback_verified
                    ? 'Safe Family Migration rolled back/kept the original source family after '
                    : 'Recovery could not be fully verified; original and generated files were retained after ' ) . get_class( $e ) . ': ' . $e->getMessage(),
                'before'  => $old_family_bytes,
                'after'   => $new_family_bytes,
                'backend' => implode( ', ', array_values( array_unique( $backends ) ) ),
            ];
        }
    }

    private static function restore_attachment_state( int $attachment_id, string $old_file, array $old_meta, string $old_mime ): void {
        update_attached_file( $attachment_id, $old_file );
        wp_update_post( [ 'ID' => $attachment_id, 'post_mime_type' => $old_mime ] );
        if ( ! empty( $old_meta ) ) {
            wp_update_attachment_metadata( $attachment_id, $old_meta );
        } else {
            delete_post_meta( $attachment_id, '_wp_attachment_metadata' );
        }
        $restored_meta = wp_get_attachment_metadata( $attachment_id, true );
        if (
            wp_normalize_path( (string) get_attached_file( $attachment_id, true ) ) !== wp_normalize_path( $old_file )
            || get_post_mime_type( $attachment_id ) !== $old_mime
            || ( ! empty( $old_meta ) && ! self::attachment_metadata_matches( $restored_meta, $old_meta ) )
            || ( empty( $old_meta ) && ! empty( $restored_meta ) )
        ) {
            throw new \RuntimeException( 'Original attachment state could not be verified after recovery.' );
        }
    }

    private static function attachment_metadata_matches( $actual, array $expected ): bool {
        if ( ! is_array( $actual ) ) { return false; }
        foreach ( [ 'file', 'width', 'height', 'sizes', 'original_image' ] as $key ) {
            if ( ( $actual[ $key ] ?? null ) !== ( $expected[ $key ] ?? null ) ) { return false; }
        }
        return true;
    }

    private static function build_attachment_url_map( string $old_url, array $old_meta, string $new_url, array $new_meta ): array {
        $map = [];
        if ( $old_url && $new_url && $old_url !== $new_url ) {
            $map[ $old_url ] = $new_url;
        }

        $old_dir = $old_url ? trailingslashit( dirname( $old_url ) ) : '';
        $new_dir = $new_url ? trailingslashit( dirname( $new_url ) ) : '';
        if ( ! $old_dir || ! $new_dir ) {
            return $map;
        }

        $old_sizes = isset( $old_meta['sizes'] ) && is_array( $old_meta['sizes'] ) ? $old_meta['sizes'] : [];
        $new_sizes = isset( $new_meta['sizes'] ) && is_array( $new_meta['sizes'] ) ? $new_meta['sizes'] : [];
        foreach ( $old_sizes as $size_name => $old_size ) {
            if ( empty( $old_size['file'] ) || empty( $new_sizes[ $size_name ]['file'] ) ) {
                continue;
            }
            $old_size_url = $old_dir . rawurlencode( wp_basename( (string) $old_size['file'] ) );
            $new_size_url = $new_dir . rawurlencode( wp_basename( (string) $new_sizes[ $size_name ]['file'] ) );
            if ( $old_size_url !== $new_size_url ) {
                $map[ $old_size_url ] = $new_size_url;
            }
        }

        if ( ! empty( $old_meta['original_image'] ) && ! empty( $new_meta['original_image'] ) ) {
            $old_original_url = $old_dir . rawurlencode( wp_basename( (string) $old_meta['original_image'] ) );
            $new_original_url = $new_dir . rawurlencode( wp_basename( (string) $new_meta['original_image'] ) );
            if ( $old_original_url !== $new_original_url ) {
                $map[ $old_original_url ] = $new_original_url;
            }
        }
        return self::expand_url_map_variants( $map );
    }

    private static function expand_url_map_variants( array $map ): array {
        $expanded = $map;
        foreach ( $map as $old_url => $new_url ) {
            $old_parts = wp_parse_url( $old_url );
            $new_parts = wp_parse_url( $new_url );
            if ( is_array( $old_parts ) && is_array( $new_parts ) && ! empty( $old_parts['path'] ) && ! empty( $new_parts['path'] ) ) {
                $expanded[ (string) $old_parts['path'] ] = (string) $new_parts['path'];
            }
            if ( str_starts_with( $old_url, 'http://' ) || str_starts_with( $old_url, 'https://' ) ) {
                $expanded[ set_url_scheme( $old_url, 'http' ) ]  = set_url_scheme( $new_url, 'http' );
                $expanded[ set_url_scheme( $old_url, 'https' ) ] = set_url_scheme( $new_url, 'https' );
            }
        }
        return $expanded;
    }

    private static function replace_urls_in_posts( array $url_map, array &$snapshots ): array {
        global $wpdb;
        $updated_ids = [];

        foreach ( $url_map as $old_url => $new_url ) {
            $old_url = (string) $old_url;
            $new_url = (string) $new_url;
            if ( '' === $old_url || '' === $new_url || $old_url === $new_url ) {
                continue;
            }

            $like = '%' . $wpdb->esc_like( $old_url ) . '%';
            $ids = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts}
                     WHERE post_type <> 'revision'
                       AND (post_content LIKE %s OR post_excerpt LIKE %s OR post_content_filtered LIKE %s)",
                    $like,
                    $like,
                    $like
                )
            );

            foreach ( $ids as $raw_id ) {
                $post_id = (int) $raw_id;
                $post = get_post( $post_id );
                if ( ! $post ) {
                    continue;
                }

                $new_content  = str_replace( $old_url, $new_url, (string) $post->post_content );
                $new_excerpt  = str_replace( $old_url, $new_url, (string) $post->post_excerpt );
                $new_filtered = str_replace( $old_url, $new_url, (string) $post->post_content_filtered );

                $data = [];
                $formats = [];
                if ( $new_content !== $post->post_content ) {
                    $data['post_content'] = $new_content;
                    $formats[] = '%s';
                }
                if ( $new_excerpt !== $post->post_excerpt ) {
                    $data['post_excerpt'] = $new_excerpt;
                    $formats[] = '%s';
                }
                if ( $new_filtered !== $post->post_content_filtered ) {
                    $data['post_content_filtered'] = $new_filtered;
                    $formats[] = '%s';
                }
                if ( empty( $data ) ) {
                    continue;
                }

                // Exact migration only: avoid firing arbitrary save_post hooks/revisions for an image URL rewrite.
                if ( ! isset( $snapshots[ $post_id ] ) ) {
                    $snapshots[ $post_id ] = [
                        'post_content' => (string) $post->post_content,
                        'post_excerpt' => (string) $post->post_excerpt,
                        'post_content_filtered' => (string) $post->post_content_filtered,
                    ];
                }
                $result = $wpdb->update( $wpdb->posts, $data, [ 'ID' => $post_id ], $formats, [ '%d' ] );
                if ( false === $result ) {
                    return [ 'ok' => false, 'posts_updated' => count( $updated_ids ) ];
                }
                clean_post_cache( $post_id );
                $updated_ids[ $post_id ] = true;
            }
        }

        return [ 'ok' => true, 'posts_updated' => count( $updated_ids ) ];
    }

    private static function restore_post_snapshots( array $snapshots ): void {
        global $wpdb;
        foreach ( $snapshots as $post_id => $data ) {
            $result = $wpdb->update( $wpdb->posts, $data, [ 'ID' => (int) $post_id ], [ '%s', '%s', '%s' ], [ '%d' ] );
            clean_post_cache( (int) $post_id );
            $post = get_post( (int) $post_id );
            if (
                false === $result || ! $post
                || (string) $post->post_content !== $data['post_content']
                || (string) $post->post_excerpt !== $data['post_excerpt']
                || (string) $post->post_content_filtered !== $data['post_content_filtered']
            ) {
                throw new \RuntimeException( 'Post reference recovery could not be verified.' );
            }
        }
    }

    private static function collect_attachment_files( string $attached_file, array $meta, array $backup_sizes ): array {
        $files = [];
        $attached_file = wp_normalize_path( $attached_file );
        if ( $attached_file ) {
            $files[] = $attached_file;
        }

        $dir = dirname( $attached_file );
        if ( ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
            foreach ( $meta['sizes'] as $size ) {
                if ( ! empty( $size['file'] ) ) {
                    $files[] = wp_normalize_path( trailingslashit( $dir ) . wp_basename( (string) $size['file'] ) );
                }
            }
        }
        if ( ! empty( $meta['original_image'] ) ) {
            $files[] = wp_normalize_path( trailingslashit( $dir ) . wp_basename( (string) $meta['original_image'] ) );
        }
        foreach ( $backup_sizes as $backup ) {
            if ( is_array( $backup ) && ! empty( $backup['file'] ) ) {
                $files[] = wp_normalize_path( trailingslashit( $dir ) . wp_basename( (string) $backup['file'] ) );
            }
        }

        return array_values( array_unique( array_filter( $files ) ) );
    }

    private static function delete_old_files( array $old_files, array $new_files ): array {
        $new_lookup = [];
        foreach ( $new_files as $file ) {
            $new_lookup[ wp_normalize_path( $file ) ] = true;
        }

        $deleted = 0;
        $failed = 0;
        foreach ( array_unique( $old_files ) as $old_file ) {
            $old_file = wp_normalize_path( (string) $old_file );
            if ( isset( $new_lookup[ $old_file ] ) || ! is_file( $old_file ) ) {
                continue;
            }
            $old_ext = strtolower( pathinfo( $old_file, PATHINFO_EXTENSION ) );
            if ( ! in_array( $old_ext, self::all_source_extensions(), true ) ) {
                continue;
            }
            wp_delete_file( $old_file );
            if ( ! file_exists( $old_file ) ) {
                $deleted++;
            } else {
                $failed++;
            }
        }
        return [ 'deleted' => $deleted, 'failed' => $failed ];
    }

    private static function cleanup_generated_files( string $target, array $meta ): void {
        $files = self::collect_attachment_files( $target, $meta, [] );
        $dir   = dirname( $target );
        $stem  = pathinfo( $target, PATHINFO_FILENAME );
        $ext   = pathinfo( $target, PATHINFO_EXTENSION );
        $pattern = trailingslashit( $dir ) . $stem . '-*.' . $ext;
        $globbed = glob( $pattern );
        if ( is_array( $globbed ) ) {
            $files = array_merge( $files, $globbed );
        }
        foreach ( array_unique( $files ) as $file ) {
            if ( is_file( $file ) ) {
                wp_delete_file( $file );
            }
        }
    }

    public static function convert_upload( array $upload, string $context = 'upload' ): array {
        if ( isset( $upload['error'] ) || empty( $upload['file'] ) || empty( $upload['type'] ) ) {
            return $upload;
        }

        $s = self::settings();
        if ( empty( $s['enabled'] ) ) {
            return $upload;
        }

        $source_mime = strtolower( (string) $upload['type'] );
        if ( ! in_array( $source_mime, self::enabled_source_mimes( $s ), true ) ) {
            return $upload;
        }

        $source = wp_normalize_path( (string) $upload['file'] );
        if ( ! is_file( $source ) || ! is_readable( $source ) ) {
            return $upload;
        }

        $target_ext  = 'webp' === $s['target'] ? 'webp' : 'avif';
        $target_mime = 'webp' === $target_ext ? 'image/webp' : 'image/avif';
        $dir         = dirname( $source );
        $base        = pathinfo( $source, PATHINFO_FILENAME );
        $filename    = wp_unique_filename( $dir, $base . '.' . $target_ext );
        $target      = wp_normalize_path( trailingslashit( $dir ) . $filename );
        $tmp         = $target . '.wwic-' . wp_generate_password( 8, false, false ) . '.tmp.' . $target_ext;
        $before      = (int) filesize( $source );

        $backend_result = self::convert_file( $source, $tmp, $source_mime, $target_ext, (int) $s['quality'], $s );

        if ( ! $backend_result['ok'] || ! is_file( $tmp ) || filesize( $tmp ) < 32 ) {
            wp_delete_file( $tmp );
            self::log( [
                'file'    => basename( $source ),
                'result'  => 'Conversion failed; original kept',
                'backend' => $backend_result['backend'] ?? 'none',
                'before'  => $before,
                'after'   => 0,
            ] );
            self::set_notice( 'Image conversion failed for ' . basename( $source ) . '; WordPress kept the original file.', 'warning' );
            return $upload;
        }

        $after = (int) filesize( $tmp );
        if ( ! empty( $s['only_if_smaller'] ) && $after >= $before ) {
            wp_delete_file( $tmp );
            $skip_message = sprintf(
                'Original kept: %s conversion would not be smaller (%s → %s).',
                strtoupper( $target_ext ),
                self::format_bytes( $before ),
                self::format_bytes( $after )
            );
            self::log( [
                'file'          => basename( $source ),
                'source'        => 'upload',
                'result'        => $skip_message,
                'status'        => 'skipped',
                'target_format' => $target_ext,
                'backend'       => $backend_result['backend'],
                'before'        => $before,
                'after'         => $after,
                'message'       => $skip_message,
            ] );
            return $upload;
        }

        if ( ! self::move_into_place( $tmp, $target ) ) {
            wp_delete_file( $tmp );
            self::set_notice( 'Image was converted but could not be moved into place. Original kept.', 'warning' );
            return $upload;
        }

        self::set_file_permissions( $target );

        wp_delete_file( $source );
        clearstatcache( true, $source );
        if ( file_exists( $source ) ) {
            self::set_notice( 'Converted ' . basename( $source ) . ' but could not delete the original file. Check filesystem permissions.', 'warning' );
        }

        $upload['file'] = $target;
        $upload['type'] = $target_mime;
        $upload['url']  = self::replace_url_basename( (string) $upload['url'], $filename );

        $saved_pct = $before > 0 ? round( ( 1 - ( $after / $before ) ) * 100, 1 ) : 0;
        self::log( [
            'file'      => basename( $source ),
            'result'    => strtoupper( $target_ext ),
            'backend'   => $backend_result['backend'],
            'before'    => $before,
            'after'     => $after,
            'saved_pct' => $saved_pct,
        ] );

        return $upload;
    }

    private static function filesystem() {
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        global $wp_filesystem;
        if ( ! WP_Filesystem() || ! $wp_filesystem ) {
            return null;
        }

        return $wp_filesystem;
    }

    private static function move_into_place( string $tmp, string $target ): bool {
        $filesystem = self::filesystem();
        if ( ! $filesystem ) {
            return false;
        }

        return (bool) $filesystem->move( $tmp, $target, true );
    }

    private static function set_file_permissions( string $file ): void {
        $filesystem = self::filesystem();
        if ( ! $filesystem ) {
            return;
        }

        $mode = defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644;
        $filesystem->chmod( $file, $mode );
    }

    private static function replace_url_basename( string $url, string $filename ): string {
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['path'] ) ) {
            return $url;
        }

        $path     = (string) $parts['path'];
        $new_path = trailingslashit( dirname( $path ) ) . rawurlencode( $filename );

        $scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
        $host     = $parts['host'] ?? '';
        $port     = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
        $user     = $parts['user'] ?? '';
        $pass     = isset( $parts['pass'] ) ? ':' . $parts['pass'] : '';
        $pass     = ( $user || $pass ) ? "$pass@" : '';
        $query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
        $fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

        return $scheme . $user . $pass . $host . $port . $new_path . $query . $fragment;
    }

    private static function backend_order( array $s ): array {
        $requested = (string) ( $s['backend'] ?? 'auto' );
        if ( ! in_array( $requested, [ 'auto', 'imagick', 'gd' ], true ) ) {
            $requested = 'auto';
        }
        return 'auto' === $requested ? [ 'imagick', 'gd' ] : [ $requested ];
    }

    private static function backend_can_read_mime( string $backend, string $source_mime, array $s ): bool {
        $key = self::source_key_for_mime( $source_mime );
        if ( '' === $key ) {
            return false;
        }
        $format = self::source_format_definitions()[ $key ];

        if ( 'imagick' === $backend ) {
            if ( ! class_exists( 'Imagick' ) ) {
                return false;
            }
            try {
                foreach ( $format['coders'] as $coder ) {
                    if ( ! empty( \Imagick::queryFormats( strtoupper( (string) $coder ) ) ) ) {
                        return true;
                    }
                }
            } catch ( \Throwable $e ) {
                return false;
            }
            return false;
        }

        if ( 'gd' === $backend ) {
            $loader = (string) ( $format['gd_loader'] ?? '' );
            return extension_loaded( 'gd' ) && '' !== $loader && function_exists( $loader );
        }

        return false;
    }

    private static function backend_can_write_target( string $backend, string $target_ext, array $s ): bool {
        $target_ext = strtolower( $target_ext );
        if ( ! in_array( $target_ext, [ 'avif', 'webp' ], true ) ) {
            return false;
        }

        if ( 'imagick' === $backend ) {
            if ( ! class_exists( 'Imagick' ) ) {
                return false;
            }
            try {
                return ! empty( \Imagick::queryFormats( strtoupper( $target_ext ) ) );
            } catch ( \Throwable $e ) {
                return false;
            }
        }

        if ( 'gd' === $backend ) {
            return extension_loaded( 'gd' )
                && ( 'avif' === $target_ext ? function_exists( 'imageavif' ) : function_exists( 'imagewebp' ) );
        }

        return false;
    }

    private static function source_file_matches_coder( string $file, string $source_key, array $s ): bool {
        $definitions = self::source_format_definitions();
        if ( ! isset( $definitions[ $source_key ] ) || ! is_file( $file ) || ! is_readable( $file ) ) {
            return false;
        }
        $expected = array_map( 'strtoupper', $definitions[ $source_key ]['coders'] );

        if ( class_exists( 'Imagick' ) ) {
            try {
                $img = new \Imagick();
                $img->readImage( $file . '[0]' );
                $detected = strtoupper( (string) $img->getImageFormat() );
                $img->clear();
                $img->destroy();
                return in_array( $detected, $expected, true );
            } catch ( \Throwable $e ) {
                return false;
            }
        }

        return false;
    }

    private static function backend_input_status( string $backend, array $s ): array {
        $status = [];
        foreach ( self::source_format_definitions() as $key => $format ) {
            if ( ! empty( $s[ $key ] ) ) {
                $status[ $key ] = self::backend_can_read_mime( $backend, (string) $format['mimes'][0], $s );
            }
        }
        return $status;
    }

    private static function input_status_summary( array $row, array $s ): string {
        $parts = [];
        foreach ( self::source_format_definitions() as $key => $format ) {
            if ( ! empty( $s[ $key ] ) ) {
                $parts[] = $format['label'] . ' ' . ( ! empty( $row['inputs'][ $key ] ) ? '✓' : '—' );
            }
        }
        return implode( ' · ', $parts );
    }

    private static function conversion_readiness( array $s, array $status ): array {
        $target_key = 'webp' === (string) $s['target'] ? 'webp' : 'avif';
        $selected_backend = (string) ( $s['backend'] ?? 'auto' );
        $candidate_rows = [];

        foreach ( $status as $row ) {
            if ( 'auto' !== $selected_backend && ( $row['key'] ?? '' ) !== $selected_backend ) {
                continue;
            }
            if ( ! empty( $row['available'] ) && ! empty( $row[ $target_key ] ) ) {
                $candidate_rows[] = $row;
            }
        }

        $missing = [];
        $supported_count = 0;
        $enabled_count = 0;

        foreach ( self::source_format_definitions() as $source_key => $format ) {
            if ( empty( $s[ $source_key ] ) ) {
                continue;
            }

            $enabled_count++;
            $supported = false;
            foreach ( $candidate_rows as $row ) {
                if ( ! empty( $row['inputs'][ $source_key ] ) ) {
                    $supported = true;
                    break;
                }
            }

            if ( $supported ) {
                $supported_count++;
            } else {
                $missing[] = (string) $format['label'];
            }
        }

        return [
            // Global readiness is about whether conversion can run at all.
            // A rare unsupported source format must not block unrelated formats.
            'ready'             => ! empty( $candidate_rows ),
            'output_ready'      => ! empty( $candidate_rows ),
            'enabled_count'     => $enabled_count,
            'supported_count'   => $supported_count,
            'missing'           => $missing,
            'limited_sources'   => ! empty( $missing ),
        ];
    }

    private static function convert_file( string $source, string $target, string $source_mime, string $target_ext, int $quality, array $s ): array {
        $order = self::backend_order( $s );
        $errors = [];

        foreach ( $order as $backend ) {
            if ( ! self::backend_can_read_mime( $backend, $source_mime, $s ) ) {
                $errors[] = $backend . ': cannot read ' . self::source_label_for_mime( $source_mime );
                continue;
            }
            if ( ! self::backend_can_write_target( $backend, $target_ext, $s ) ) {
                $errors[] = $backend . ': cannot write ' . strtoupper( $target_ext );
                continue;
            }
            if ( 'imagick' === $backend ) {
                $result = self::convert_imagick( $source, $target, $target_ext, $quality, $s );
            } else {
                $result = self::convert_gd( $source, $target, $source_mime, $target_ext, $quality );
            }

            if ( $result['ok'] ) {
                return [ 'ok' => true, 'backend' => $backend ];
            }
            $errors[] = $backend . ': ' . ( $result['error'] ?? 'unavailable' );
            wp_delete_file( $target );
        }

        return [ 'ok' => false, 'backend' => 'none', 'error' => implode( '; ', $errors ) ];
    }

    private static function convert_imagick( string $source, string $target, string $target_ext, int $quality, array $s ): array {
        if ( ! class_exists( 'Imagick' ) ) {
            return [ 'ok' => false, 'error' => 'Imagick extension is not loaded' ];
        }

        try {
            $formats = \Imagick::queryFormats( strtoupper( $target_ext ) );
            if ( empty( $formats ) ) {
                return [ 'ok' => false, 'error' => strtoupper( $target_ext ) . ' not supported by Imagick' ];
            }

            $img = new \Imagick();
            $img->readImage( $source . '[0]' );
            if ( method_exists( $img, 'autoOrient' ) ) {
                $img->autoOrient();
            } elseif ( method_exists( $img, 'autoOrientImage' ) ) {
                $img->autoOrientImage();
            }
            $img->setImageFormat( $target_ext );
            $img->setImageCompressionQuality( $quality );
            if ( ! empty( $s['strip_metadata'] ) ) {
                $img->stripImage();
            }
            $ok = $img->writeImage( $target );
            $img->clear();
            $img->destroy();

            return [ 'ok' => (bool) $ok, 'error' => $ok ? '' : 'writeImage failed' ];
        } catch ( \Throwable $e ) {
            return [ 'ok' => false, 'error' => $e->getMessage() ];
        }
    }

    private static function convert_gd( string $source, string $target, string $source_mime, string $target_ext, int $quality ): array {
        if ( ! extension_loaded( 'gd' ) ) {
            return [ 'ok' => false, 'error' => 'GD extension is not loaded' ];
        }
        if ( 'avif' === $target_ext && ! function_exists( 'imageavif' ) ) {
            return [ 'ok' => false, 'error' => 'imageavif() is unavailable' ];
        }
        if ( 'webp' === $target_ext && ! function_exists( 'imagewebp' ) ) {
            return [ 'ok' => false, 'error' => 'imagewebp() is unavailable' ];
        }

        $source_key = self::source_key_for_mime( $source_mime );
        $definitions = self::source_format_definitions();
        $loader = isset( $definitions[ $source_key ] ) ? (string) ( $definitions[ $source_key ]['gd_loader'] ?? '' ) : '';
        if ( '' === $loader || ! function_exists( $loader ) ) {
            return [ 'ok' => false, 'error' => 'Unsupported GD input type' ];
        }
        $img = @$loader( $source );

        if ( ! $img ) {
            return [ 'ok' => false, 'error' => 'GD could not decode the source image' ];
        }

        if ( 'image/jpeg' === $source_mime ) {
            $img = self::gd_auto_orient_jpeg( $img, $source );
        }

        imagealphablending( $img, true );
        imagesavealpha( $img, true );

        $ok = 'avif' === $target_ext
            ? @imageavif( $img, $target, $quality )
            : @imagewebp( $img, $target, $quality );

        // GdImage objects are released automatically on all supported PHP versions.
        unset( $img );
        return [ 'ok' => (bool) $ok, 'error' => $ok ? '' : 'GD encoder returned false' ];
    }

    private static function gd_auto_orient_jpeg( $img, string $source ) {
        if ( ! function_exists( 'exif_read_data' ) ) {
            return $img;
        }
        $exif = @exif_read_data( $source );
        $orientation = isset( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;

        switch ( $orientation ) {
            case 2: imageflip( $img, IMG_FLIP_HORIZONTAL ); break;
            case 3: $img = imagerotate( $img, 180, 0 ); break;
            case 4: imageflip( $img, IMG_FLIP_VERTICAL ); break;
            case 5:
                $img = imagerotate( $img, -90, 0 );
                imageflip( $img, IMG_FLIP_HORIZONTAL );
                break;
            case 6: $img = imagerotate( $img, -90, 0 ); break;
            case 7:
                $img = imagerotate( $img, 90, 0 );
                imageflip( $img, IMG_FLIP_HORIZONTAL );
                break;
            case 8: $img = imagerotate( $img, 90, 0 ); break;
        }
        return $img;
    }

    private static function backend_status( array $s ): array {
        $imagick_available = class_exists( 'Imagick' );
        $imagick_version = '';
        if ( $imagick_available ) {
            try {
                $ver = \Imagick::getVersion();
                $imagick_version = is_array( $ver ) && isset( $ver['versionString'] ) ? $ver['versionString'] : 'Imagick loaded';
            } catch ( \Throwable $e ) {
                $imagick_version = $e->getMessage();
            }
        }

        $gd_available = extension_loaded( 'gd' );
        $gd_info = $gd_available && function_exists( 'gd_info' ) ? gd_info() : [];

        return [
            [
                'key' => 'imagick',
                'name' => 'Imagick',
                'available' => $imagick_available,
                'avif' => self::backend_can_write_target( 'imagick', 'avif', $s ),
                'webp' => self::backend_can_write_target( 'imagick', 'webp', $s ),
                'inputs' => self::backend_input_status( 'imagick', $s ),
                'details' => $imagick_version ?: 'Not loaded',
            ],
            [
                'key' => 'gd',
                'name' => 'GD',
                'available' => $gd_available,
                'avif' => self::backend_can_write_target( 'gd', 'avif', $s ),
                'webp' => self::backend_can_write_target( 'gd', 'webp', $s ),
                'inputs' => self::backend_input_status( 'gd', $s ),
                'details' => $gd_available ? ( $gd_info['GD Version'] ?? 'GD loaded' ) : 'Not loaded',
            ],
        ];
    }

    private static function set_notice( string $message, string $type = 'info' ): void {
        set_transient( self::NOTICE_TRANSIENT, [ 'message' => WWIC_I18n::t( $message ), 'type' => $type ], 60 );
    }

    public static function admin_notice(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        if ( is_plugin_active( 'smart-modern-image-converter/smart-modern-image-converter.php' ) ) {
            printf(
                '<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
                esc_html__( 'Smart Modern Image Converter is still active. To avoid processing each upload twice, deactivate it manually before using Wiwercy.', 'wiwercy-web-image-converter' ),
                esc_url( admin_url( 'plugins.php' ) ),
                esc_html__( 'Open Plugins', 'wiwercy-web-image-converter' )
            );
        }

        $notice = get_transient( self::NOTICE_TRANSIENT );
        if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
            return;
        }
        delete_transient( self::NOTICE_TRANSIENT );
        $allowed = [ 'success', 'warning', 'error', 'info' ];
        $type = in_array( $notice['type'] ?? '', $allowed, true ) ? $notice['type'] : 'info';
        printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $notice['message'] ) );
    }

    private static function log( array $entry ): void {
        $entry['time'] = current_time( 'mysql' );
        if ( empty( $entry['target_format'] ) ) {
            $entry['target_format'] = (string) self::settings()['target'];
        }
        WWIC_Conversion_Log::add( $entry );

        // Keep the compact legacy cache for safe rollback to a pre-0.4 build.
        $logs = get_option( self::LOG_OPTION, [] );
        $logs = is_array( $logs ) ? $logs : [];
        array_unshift( $logs, $entry );
        $logs = array_slice( $logs, 0, 20 );
        update_option( self::LOG_OPTION, $logs, false );
    }

    private static function format_bytes( int $bytes ): string {
        if ( $bytes <= 0 ) {
            return '—';
        }
        return size_format( $bytes, 1 );
    }
}

register_activation_hook( __FILE__, [ Wiwercy_Web_Image_Converter::class, 'activate' ] );
Wiwercy_Web_Image_Converter::init();

