<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Read-only uploads/image inventory for the Wiwercy admin pages.
 */
final class WWIC_Storage_Audit {
    private const LAST_SCAN_OPTION = 'wwic_storage_last_scan';
    private const NONCE_ACTION = 'wwic_storage_tools';

    public static function script_nonce(): string {
        return wp_create_nonce( self::NONCE_ACTION );
    }

    public static function init(): void {
        add_action( 'wp_ajax_wwic_storage_scan', [ self::class, 'ajax_scan' ] );
    }

    public static function summary(): array {
        $last = get_option( self::LAST_SCAN_OPTION, [] );
        return is_array( $last ) ? $last : [];
    }

    private static function other_format_counts( array $by_extension ): array {
        $groups = [
            'HEIC / HEIF' => [ 'heic', 'heif' ],
            'BMP'         => [ 'bmp' ],
            'TIFF / TIF'  => [ 'tif', 'tiff' ],
            'JXL (not converted)' => [ 'jxl' ],
            'GIF'         => [ 'gif' ],
            'SVG'         => [ 'svg' ],
            'ICO'         => [ 'ico' ],
        ];

        $counts = [];
        foreach ( $groups as $label => $extensions ) {
            $count = 0;
            foreach ( $extensions as $extension ) {
                $count += (int) ( $by_extension[ $extension ]['count'] ?? 0 );
            }
            if ( $count > 0 ) {
                $counts[ $label ] = $count;
            }
        }

        return $counts;
    }

    private static function render_other_format_items( array $counts ): void {
        foreach ( $counts as $label => $count ) {
            echo '<span><strong>' . esc_html( $label ) . '</strong> ' . esc_html( number_format_i18n( (int) $count ) ) . '</span>';
        }
    }

    public static function render_dashboard_overview(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        self::render_overview( true );
    }

    public static function render_body(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        self::render_overview( false );
    }

    private static function render_overview( bool $dashboard ): void {
        $last = self::summary();
        $stats = class_exists( 'WWIC_Conversion_Log' ) ? WWIC_Conversion_Log::stats() : [];
        $by_extension = is_array( $last['by_extension'] ?? null ) ? $last['by_extension'] : [];
        $other = self::other_format_counts( $by_extension );
        $other_total = array_sum( $other );
        $prefix = $dashboard ? 'wwic-dashboard-' : 'wwic-';
        $status_id = $dashboard ? 'wwic-dashboard-storage-status' : 'wwic-storage-status';

        $avif = (int) ( $by_extension['avif']['count'] ?? 0 );
        $webp = (int) ( $by_extension['webp']['count'] ?? 0 );
        $jpeg = (int) ( $by_extension['jpg']['count'] ?? 0 ) + (int) ( $by_extension['jpeg']['count'] ?? 0 );
        $png = (int) ( $by_extension['png']['count'] ?? 0 );
        ?>
        <section class="wwic-panel wwic-dashboard-storage">
            <div class="wwic-panel-head">
                <div>
                    <h2><?php esc_html_e( 'Storage overview', 'wiwercy-web-image-converter' ); ?></h2>
                    <p class="wwic-muted">
                        <?php
                        echo esc_html(
                            $dashboard
                                ? __( 'Current image formats make the optimization result visible at a glance.', 'wiwercy-web-image-converter' )
                                : __( 'A simple, read-only view of image storage. This page never deletes, moves, or repairs files.', 'wiwercy-web-image-converter' )
                        );
                        ?>
                    </p>
                </div>
                <?php if ( ! $dashboard ) : ?>
                    <button type="button" class="button" id="wwic-storage-refresh"><?php esc_html_e( 'Refresh storage', 'wiwercy-web-image-converter' ); ?></button>
                <?php endif; ?>
            </div>

            <div class="wwic-format-results" aria-label="<?php esc_attr_e( 'Current image formats', 'wiwercy-web-image-converter' ); ?>">
                <div class="is-modern"><span>AVIF</span><strong id="<?php echo esc_attr( $prefix . 'format-avif' ); ?>"><?php echo esc_html( number_format_i18n( $avif ) ); ?></strong></div>
                <div class="is-modern"><span>WebP</span><strong id="<?php echo esc_attr( $prefix . 'format-webp' ); ?>"><?php echo esc_html( number_format_i18n( $webp ) ); ?></strong></div>
                <div><span>JPEG</span><strong id="<?php echo esc_attr( $prefix . 'format-jpeg' ); ?>"><?php echo esc_html( number_format_i18n( $jpeg ) ); ?></strong></div>
                <div><span>PNG</span><strong id="<?php echo esc_attr( $prefix . 'format-png' ); ?>"><?php echo esc_html( number_format_i18n( $png ) ); ?></strong></div>
            </div>

            <details class="wwic-details wwic-format-details" id="<?php echo esc_attr( $prefix . 'storage-other-formats' ); ?>" <?php echo $other_total > 0 ? '' : 'hidden'; ?>>
                <summary><?php esc_html_e( 'Other image formats ·', 'wiwercy-web-image-converter' ); ?> <span id="<?php echo esc_attr( $prefix . 'other-formats-total' ); ?>"><?php echo esc_html( number_format_i18n( $other_total ) ); ?> <?php esc_html_e( 'files', 'wiwercy-web-image-converter' ); ?></span></summary>
                <div class="wwic-other-format-list" id="<?php echo esc_attr( $prefix . 'other-formats-list' ); ?>"><?php self::render_other_format_items( $other ); ?></div>
            </details>

            <div class="wwic-storage-result-summary">
                <span><strong id="<?php echo esc_attr( $prefix . 'storage-images' ); ?>"><?php echo esc_html( number_format_i18n( (int) ( $last['image_file_count'] ?? 0 ) ) ); ?></strong> <?php esc_html_e( 'image files', 'wiwercy-web-image-converter' ); ?></span>
                <span><strong id="<?php echo esc_attr( $prefix . 'storage-total' ); ?>"><?php echo esc_html( self::fmt( (int) ( $last['uploads_total_bytes'] ?? 0 ) ) ); ?></strong> <?php esc_html_e( 'uploads storage', 'wiwercy-web-image-converter' ); ?></span>
                <?php if ( $dashboard ) : ?>
                    <span><strong id="wwic-dashboard-storage-converted"><?php echo esc_html( number_format_i18n( (int) ( $stats['converted'] ?? 0 ) ) ); ?></strong> <?php esc_html_e( 'conversions', 'wiwercy-web-image-converter' ); ?></span>
                    <span><strong id="wwic-dashboard-storage-saved"><?php echo esc_html( self::fmt( (int) ( $stats['saved_bytes'] ?? 0 ) ) ); ?></strong> <?php esc_html_e( 'saved', 'wiwercy-web-image-converter' ); ?></span>
                <?php endif; ?>
            </div>

            <p class="wwic-muted" id="<?php echo esc_attr( $status_id ); ?>">
                <?php
                echo ! empty( $last['scanned_at'] )
                    ? esc_html( __( 'Last checked:', 'wiwercy-web-image-converter' ) . ' ' . wp_date( 'Y-m-d H:i', (int) $last['scanned_at'] ) )
                    : esc_html__( 'Collecting current storage statistics…', 'wiwercy-web-image-converter' );
                ?>
            </p>
        </section>
        <?php
    }

    public static function ajax_scan(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'wiwercy-web-image-converter' ) ], 403 );
        }

        check_ajax_referer( self::NONCE_ACTION, 'nonce' );

        $scan = self::scan();
        update_option( self::LAST_SCAN_OPTION, $scan, false );

        wp_send_json_success(
            [
                'scan'             => $scan,
                'conversion_stats' => class_exists( 'WWIC_Conversion_Log' ) ? WWIC_Conversion_Log::stats() : [],
            ]
        );
    }

    private static function scan(): array {
        $uploads = wp_get_upload_dir();
        $basedir = ! empty( $uploads['basedir'] ) ? wp_normalize_path( (string) $uploads['basedir'] ) : '';

        $stats = [
            'scanned_at'          => time(),
            'uploads_file_count'  => 0,
            'uploads_total_bytes' => 0,
            'image_file_count'    => 0,
            'image_total_bytes'   => 0,
            'by_extension'        => [],
        ];

        if ( '' === $basedir ) {
            return $stats;
        }

        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        global $wp_filesystem;
        if ( ! WP_Filesystem() || ! $wp_filesystem ) {
            return $stats;
        }

        $image_extensions = [
            'jpg', 'jpeg', 'jpe', 'png', 'avif', 'webp', 'heic', 'heif',
            'bmp', 'tif', 'tiff', 'jxl', 'gif', 'svg', 'ico',
        ];

        $queue = [ $basedir ];
        while ( $queue ) {
            $directory = array_pop( $queue );
            $entries = $wp_filesystem->dirlist( $directory, true, false );
            if ( ! is_array( $entries ) ) {
                continue;
            }

            foreach ( $entries as $name => $entry ) {
                if ( ! is_array( $entry ) ) {
                    continue;
                }

                $type = (string) ( $entry['type'] ?? '' );
                $path = wp_normalize_path( trailingslashit( $directory ) . $name );

                if ( 'd' === $type ) {
                    $queue[] = $path;
                    continue;
                }
                if ( 'f' !== $type ) {
                    continue;
                }

                $bytes = max( 0, (int) ( $entry['size'] ?? 0 ) );
                ++$stats['uploads_file_count'];
                $stats['uploads_total_bytes'] += $bytes;

                $extension = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
                if ( ! in_array( $extension, $image_extensions, true ) ) {
                    continue;
                }

                ++$stats['image_file_count'];
                $stats['image_total_bytes'] += $bytes;
                if ( ! isset( $stats['by_extension'][ $extension ] ) ) {
                    $stats['by_extension'][ $extension ] = [ 'count' => 0, 'bytes' => 0 ];
                }
                ++$stats['by_extension'][ $extension ]['count'];
                $stats['by_extension'][ $extension ]['bytes'] += $bytes;
            }
        }

        ksort( $stats['by_extension'] );
        return $stats;
    }

    private static function fmt( int $bytes ): string {
        return $bytes > 0 ? size_format( $bytes, 1 ) : '—';
    }
}
