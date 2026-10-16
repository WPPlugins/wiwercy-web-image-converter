<?php
/**
 * Public release updater for Wiwercy Web Image Converter.
 *
 * Development stays in a private repository. Stable WordPress packages are
 * published to the public distribution repository as GitHub Release assets.
 * Customer sites need no GitHub token and no wp-config.php changes.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class WWIC_GitHub_Updater {
    private const SLUG = 'wiwercy-web-image-converter';
    private const DISTRIBUTION_OWNER = 'EPAPavely';
    private const DISTRIBUTION_REPO = 'wiwercy-web-image-converter-releases';
    private const STATUS_OPTION = 'wwic_github_update_status';
    private const RELEASE_CACHE_KEY = 'wwic_public_release_metadata_v1';
    private const UPDATE_HOST = 'github.com';

    private static string $plugin_file = '';
    private static string $plugin_basename = '';

    public static function init( string $plugin_file ): void {
        self::$plugin_file = $plugin_file;
        self::$plugin_basename = plugin_basename( $plugin_file );

        add_filter( 'update_plugins_' . self::UPDATE_HOST, [ self::class, 'filter_update' ], 10, 4 );
        add_filter( 'plugins_api', [ self::class, 'plugins_api' ], 20, 3 );
        add_filter( 'upgrader_pre_download', [ self::class, 'upgrader_pre_download' ], 20, 4 );
        add_action( 'upgrader_process_complete', [ self::class, 'upgrader_process_complete' ], 20, 2 );
        add_action( 'admin_post_wwic_check_github_updates', [ self::class, 'admin_force_check' ] );
    }

    public static function config(): array {
        return [
            'enabled' => true,
            'owner' => self::DISTRIBUTION_OWNER,
            'repo' => self::DISTRIBUTION_REPO,
            'token' => '',
            'metadata_url' => self::metadata_url(),
        ];
    }

    public static function status(): array {
        $status = get_option( self::STATUS_OPTION, [] );
        return is_array( $status ) ? $status : [];
    }

    public static function check_on_system_page(): array {
        if ( ! current_user_can( 'manage_options' ) ) {
            return self::status();
        }

        // System is an explicit diagnostics page, so opening it should refresh
        // update knowledge automatically. latest_release() already uses a
        // 30-minute transient, preventing repeated GitHub HTTP requests while
        // still making every System visit reflect the freshest cached result.
        self::latest_release();

        return self::status();
    }

    public static function filter_update( $update, array $plugin_data, string $plugin_file, array $locales ) {
        unset( $plugin_data, $locales );

        if ( $plugin_file !== self::$plugin_basename ) {
            return $update;
        }

        $release = self::latest_release();
        if ( is_wp_error( $release ) ) {
            return false;
        }

        $installed = self::installed_version();
        $latest = (string) $release['version'];

        if ( '' === $latest || ! version_compare( $latest, $installed, '>' ) ) {
            return false;
        }

        return [
            'id' => self::repository_url(),
            'slug' => self::SLUG,
            'version' => $latest,
            'url' => (string) $release['release_url'],
            'package' => (string) $release['package_url'],
            'requires' => (string) ( $release['requires'] ?? '6.5' ),
            'requires_php' => (string) ( $release['requires_php'] ?? '8.0' ),
            'autoupdate' => false,
        ];
    }

    public static function plugins_api( $result, string $action, $args ) {
        if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== self::SLUG ) {
            return $result;
        }

        $release = self::latest_release();
        if ( is_wp_error( $release ) ) {
            return $result;
        }

        $body = trim( (string) ( $release['changelog'] ?? '' ) );
        if ( '' === $body ) {
            $body = self::t( 'Release notes are available on the Wiwercy public release page.' );
        }

        $info = new stdClass();
        $info->name = 'Wiwercy Web Image Converter';
        $info->slug = self::SLUG;
        $info->version = (string) $release['version'];
        $info->author = 'EPA';
        $info->homepage = self::repository_url();
        $info->download_link = (string) $release['package_url'];
        $info->requires = (string) ( $release['requires'] ?? '6.5' );
        $info->requires_php = (string) ( $release['requires_php'] ?? '8.0' );
        $info->last_updated = (string) ( $release['published_at'] ?? '' );
        $info->sections = [
            'description' => '<p>' . esc_html( self::t( 'Converts supported WordPress source images to AVIF or WebP and supports safe Media Library conversion.' ) ) . '</p>',
            'changelog' => '<pre style="white-space:pre-wrap">' . esc_html( $body ) . '</pre>',
        ];

        return $info;
    }

    public static function upgrader_pre_download( $reply, string $package, $upgrader, array $hook_extra ) {
        unset( $upgrader );

        if ( false !== $reply ) {
            return $reply;
        }

        if ( ( $hook_extra['plugin'] ?? '' ) !== self::$plugin_basename ) {
            return $reply;
        }

        if ( ! self::is_allowed_package_url( $package ) ) {
            return new WP_Error( 'wwic_update_package_host', self::t( 'The Wiwercy update package URL is not an approved public release URL.' ) );
        }

        $release = self::latest_release();
        if ( is_wp_error( $release ) ) {
            return $release;
        }

        if ( (string) ( $release['package_url'] ?? '' ) !== $package ) {
            return new WP_Error( 'wwic_update_package_mismatch', self::t( 'The requested update package does not match the current Wiwercy release metadata.' ) );
        }

        return self::download_release_asset(
            $package,
            (string) ( $release['package_name'] ?? ( self::SLUG . '.zip' ) ),
            (string) ( $release['sha256'] ?? '' )
        );
    }

    public static function upgrader_process_complete( $upgrader, array $hook_extra ): void {
        unset( $upgrader );

        if ( 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'update' !== ( $hook_extra['action'] ?? '' ) ) {
            return;
        }

        $plugins = [];
        if ( isset( $hook_extra['plugin'] ) ) {
            $plugins[] = (string) $hook_extra['plugin'];
        }
        if ( isset( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
            $plugins = array_merge( $plugins, array_map( 'strval', $hook_extra['plugins'] ) );
        }

        if ( in_array( self::$plugin_basename, $plugins, true ) ) {
            self::clear_cache();
        }
    }

    private static function download_release_asset( string $asset_url, string $filename, string $expected_sha256 ) {
        if ( ! function_exists( 'wp_tempnam' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $tmp = wp_tempnam( sanitize_file_name( $filename ) ?: ( self::SLUG . '.zip' ) );
        if ( ! $tmp ) {
            return new WP_Error( 'wwic_temp_file_failed', self::t( 'Could not create a temporary file for the Wiwercy update.' ) );
        }

        $response = wp_safe_remote_get(
            $asset_url,
            [
                'timeout' => 300,
                'redirection' => 5,
                'stream' => true,
                'filename' => $tmp,
                'headers' => [
                    'User-Agent' => 'Wiwercy-Web-Image-Converter/' . self::installed_version(),
                ],
            ]
        );

        if ( is_wp_error( $response ) ) {
            wp_delete_file( $tmp );
            return new WP_Error( 'wwic_update_download_failed', $response->get_error_message() );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 || ! is_file( $tmp ) || filesize( $tmp ) < 1 ) {
            wp_delete_file( $tmp );
            return new WP_Error( 'wwic_update_download_http_error', self::t( 'Wiwercy update download failed with HTTP ' ) . $code . '.' );
        }

        $digest_error = self::verify_sha256( $tmp, $expected_sha256 );
        if ( is_wp_error( $digest_error ) ) {
            wp_delete_file( $tmp );
            return $digest_error;
        }

        return $tmp;
    }

    private static function verify_sha256( string $file, string $expected_sha256 ) {
        $expected_sha256 = strtolower( trim( $expected_sha256 ) );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_sha256 ) ) {
            return new WP_Error( 'wwic_update_digest_invalid', self::t( 'Wiwercy release metadata does not contain a valid SHA-256 checksum.' ) );
        }

        $actual = hash_file( 'sha256', $file );
        if ( ! is_string( $actual ) || ! hash_equals( $expected_sha256, strtolower( $actual ) ) ) {
            return new WP_Error( 'wwic_update_digest_mismatch', self::t( 'The downloaded Wiwercy plugin ZIP failed SHA-256 verification.' ) );
        }

        return true;
    }

    public static function admin_force_check(): void {
        if ( ! current_user_can( 'update_plugins' ) ) {
            wp_die( esc_html( self::t( 'You are not allowed to check plugin updates.' ) ) );
        }

        check_admin_referer( 'wwic_check_github_updates' );

        self::clear_cache();
        delete_site_transient( 'update_plugins' );
        wp_update_plugins();

        $redirect = admin_url( 'admin.php?page=wiwercy-web-image-converter-server&wwic_update_checked=1#updates' );
        wp_safe_redirect( $redirect );
        exit;
    }

    public static function clear_cache(): void {
        delete_transient( self::RELEASE_CACHE_KEY );
        delete_option( self::STATUS_OPTION );
    }

    private static function latest_release() {
        $cached = get_transient( self::RELEASE_CACHE_KEY );
        if ( is_array( $cached ) && ! empty( $cached['version'] ) ) {
            return $cached;
        }

        $response = wp_safe_remote_get(
            self::metadata_url(),
            [
                'timeout' => 15,
                'redirection' => 5,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => 'Wiwercy-Web-Image-Converter/' . self::installed_version(),
                ],
            ]
        );

        if ( is_wp_error( $response ) ) {
            self::save_status( [
                'ok' => false,
                'last_checked' => time(),
                'error' => $response->get_error_message(),
            ] );
            return $response;
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );

        if ( 200 !== $code || ! is_array( $json ) ) {
            $message = self::t( 'Public Wiwercy release metadata returned HTTP ' ) . $code . '.';
            $error = new WP_Error( 'wwic_public_release_error', $message );
            self::save_status( [
                'ok' => false,
                'last_checked' => time(),
                'http_code' => $code,
                'error' => $message,
            ] );
            return $error;
        }

        $version = trim( (string) ( $json['version'] ?? '' ) );
        $package_url = trim( (string) ( $json['download_url'] ?? '' ) );
        $sha256 = strtolower( trim( (string) ( $json['sha256'] ?? '' ) ) );
        $package_name = wp_basename( (string) wp_parse_url( $package_url, PHP_URL_PATH ) );

        if (
            ! preg_match( '/^\d+\.\d+\.\d+$/', $version )
            || ! preg_match( '/^[a-f0-9]{64}$/', $sha256 )
            || ! self::is_allowed_package_url( $package_url, $version )
            || $package_name !== self::SLUG . '-' . $version . '.zip'
        ) {
            $message = self::t( 'Public Wiwercy release metadata failed validation.' );
            $error = new WP_Error( 'wwic_public_release_invalid', $message );
            self::save_status( [
                'ok' => false,
                'last_checked' => time(),
                'error' => $message,
            ] );
            return $error;
        }

        $release_url = trim( (string) ( $json['release_url'] ?? '' ) );
        if ( '' === $release_url || ! self::is_distribution_url( $release_url ) ) {
            $release_url = self::repository_url() . '/releases/tag/v' . rawurlencode( $version );
        }

        $release = [
            'version' => $version,
            'package_url' => $package_url,
            'package_name' => $package_name,
            'sha256' => $sha256,
            'release_url' => $release_url,
            'published_at' => (string) ( $json['published_at'] ?? '' ),
            'requires' => (string) ( $json['requires'] ?? '6.5' ),
            'requires_php' => (string) ( $json['requires_php'] ?? '8.0' ),
            'changelog' => (string) ( $json['changelog'] ?? '' ),
        ];

        set_transient( self::RELEASE_CACHE_KEY, $release, 30 * MINUTE_IN_SECONDS );
        self::save_status( [
            'ok' => true,
            'last_checked' => time(),
            'latest_version' => $version,
            'release_url' => $release_url,
            'package_name' => $package_name,
        ] );

        return $release;
    }

    private static function metadata_url(): string {
        return self::repository_url() . '/releases/latest/download/latest.json';
    }

    private static function repository_url(): string {
        return 'https://github.com/' . self::DISTRIBUTION_OWNER . '/' . self::DISTRIBUTION_REPO;
    }

    private static function is_allowed_package_url( string $url, string $version = '' ): bool {
        if ( ! self::is_distribution_url( $url ) ) {
            return false;
        }

        $path = (string) wp_parse_url( $url, PHP_URL_PATH );
        $prefix = '/' . self::DISTRIBUTION_OWNER . '/' . self::DISTRIBUTION_REPO . '/releases/download/';
        if ( ! str_starts_with( $path, $prefix ) ) {
            return false;
        }

        if ( '' !== $version ) {
            $expected = $prefix . 'v' . $version . '/' . self::SLUG . '-' . $version . '.zip';
            return $path === $expected;
        }

        return true;
    }

    private static function is_distribution_url( string $url ): bool {
        if ( '' === $url || ! wp_http_validate_url( $url ) ) {
            return false;
        }

        $parts = wp_parse_url( $url );
        return 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
            && 'github.com' === strtolower( (string) ( $parts['host'] ?? '' ) );
    }

    private static function installed_version(): string {
        return defined( 'WWIC_VERSION' ) ? (string) constant( 'WWIC_VERSION' ) : '0.0.0';
    }

    private static function t( string $text ): string {
        return class_exists( 'WWIC_I18n' ) ? WWIC_I18n::t( $text ) : $text;
    }

    private static function save_status( array $status ): void {
        update_option( self::STATUS_OPTION, $status, false );
    }
}

