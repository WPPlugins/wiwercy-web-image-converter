<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class WWIC_Conversion_Log {
    private const CACHE_GROUP = 'wwic_conversion_log';
    private const DB_VERSION = '1.0';
    private const DB_VERSION_OPTION = 'wwic_db_version';
    private const LEGACY_MIGRATED_OPTION = 'wwic_conversion_log_migrated';

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wwic_conversions';
    }

    public static function maybe_upgrade(): void {
        if ( self::DB_VERSION === (string) get_option( self::DB_VERSION_OPTION, '' ) ) {
            return;
        }

        self::install();
        self::migrate_legacy();
        update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
    }

    private static function install(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = self::table();
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source varchar(20) NOT NULL DEFAULT 'upload',
            file_name varchar(255) NOT NULL DEFAULT '',
            result varchar(120) NOT NULL DEFAULT '',
            target_format varchar(20) NOT NULL DEFAULT '',
            backend varchar(60) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'converted',
            before_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
            after_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
            saved_bytes bigint(20) NOT NULL DEFAULT 0,
            saved_percent decimal(8,2) NOT NULL DEFAULT 0,
            message text NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY status (status),
            KEY source (source),
            KEY target_format (target_format),
            KEY attachment_id (attachment_id)
        ) {$charset_collate};";

        dbDelta( $sql );
        wp_cache_set_last_changed( self::CACHE_GROUP );
    }

    private static function migrate_legacy(): void {
        if ( get_option( self::LEGACY_MIGRATED_OPTION, false ) ) {
            return;
        }

        $legacy = get_option( 'wwic_recent_log', [] );
        if ( is_array( $legacy ) ) {
            foreach ( array_reverse( $legacy ) as $entry ) {
                if ( is_array( $entry ) ) {
                    $entry['source'] = 'legacy';
                    self::add( $entry );
                }
            }
        }

        update_option( self::LEGACY_MIGRATED_OPTION, 1, false );
    }

    private static function normalize( array $entry ): array {
        $file = sanitize_text_field( (string) ( $entry['file_name'] ?? $entry['file'] ?? '' ) );
        $attachment_id = absint( $entry['attachment_id'] ?? 0 );

        if ( 0 === $attachment_id && preg_match( '/^#(\d+)\s+(.+)$/', $file, $match ) ) {
            $attachment_id = absint( $match[1] );
            $file = sanitize_text_field( $match[2] );
        }

        $result = sanitize_text_field( (string) ( $entry['result'] ?? '' ) );
        $lower_result = strtolower( $result );

        $source = sanitize_key( (string) ( $entry['source'] ?? '' ) );
        if ( ! in_array( $source, [ 'upload', 'bulk', 'legacy' ], true ) ) {
            $source = str_starts_with( $lower_result, 'bulk ' ) ? 'bulk' : 'upload';
        }

        $status = sanitize_key( (string) ( $entry['status'] ?? '' ) );
        if ( ! in_array( $status, [ 'converted', 'skipped', 'failed' ], true ) ) {
            if ( str_contains( $lower_result, 'failed' ) ) {
                $status = 'failed';
            } elseif ( str_contains( $lower_result, 'kept' ) || str_contains( $lower_result, 'skip' ) ) {
                $status = 'skipped';
            } else {
                $status = 'converted';
            }
        }

        $target = sanitize_key( (string) ( $entry['target_format'] ?? '' ) );
        if ( ! in_array( $target, [ 'avif', 'webp' ], true ) ) {
            if ( str_contains( $lower_result, 'avif' ) ) {
                $target = 'avif';
            } elseif ( str_contains( $lower_result, 'webp' ) ) {
                $target = 'webp';
            } else {
                $target = '';
            }
        }

        $before = max( 0, (int) ( $entry['before_bytes'] ?? $entry['before'] ?? 0 ) );
        $after  = max( 0, (int) ( $entry['after_bytes'] ?? $entry['after'] ?? 0 ) );
        $saved_bytes = (int) ( $entry['saved_bytes'] ?? ( $before > 0 && $after > 0 ? $before - $after : 0 ) );

        if ( isset( $entry['saved_percent'] ) ) {
            $saved_percent = (float) $entry['saved_percent'];
        } elseif ( isset( $entry['saved_pct'] ) ) {
            $saved_percent = (float) $entry['saved_pct'];
        } else {
            $saved_percent = $before > 0 && $after > 0 ? round( ( 1 - ( $after / $before ) ) * 100, 2 ) : 0;
        }

        return [
            'attachment_id' => $attachment_id,
            'source'        => $source,
            'file_name'     => $file,
            'result'        => $result,
            'target_format' => $target,
            'backend'       => sanitize_text_field( (string) ( $entry['backend'] ?? '' ) ),
            'status'        => $status,
            'before_bytes'  => $before,
            'after_bytes'   => $after,
            'saved_bytes'   => $saved_bytes,
            'saved_percent' => $saved_percent,
            'message'       => sanitize_textarea_field( (string) ( $entry['message'] ?? '' ) ),
            'created_at'    => sanitize_text_field( (string) ( $entry['created_at'] ?? $entry['time'] ?? current_time( 'mysql' ) ) ),
        ];
    }

    public static function add( array $entry ): void {
        global $wpdb;

        $row = self::normalize( $entry );
        $inserted = $wpdb->insert(
            self::table(),
            $row,
            [ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%f', '%s', '%s' ]
        );
        if ( false !== $inserted ) {
            wp_cache_set_last_changed( self::CACHE_GROUP );
        }
    }

    private static function cache_key( string $operation, array $args = [] ): string {
        return $operation . ':' . md5( self::table() . wp_json_encode( $args ) ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
    }

    public static function recent( int $limit = 7 ): array {
        global $wpdb;

        $limit = max( 1, min( 100, $limit ) );
        $cache_key = self::cache_key( 'recent', [ $limit ] );
        $cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( is_array( $cached ) ) {
            return $cached;
        }
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT %d',
                self::table(),
                $limit
            ),
            ARRAY_A
        );

        $result = is_array( $rows ) ? $rows : [];
        wp_cache_set( $cache_key, $result, self::CACHE_GROUP, 60 );
        return $result;
    }

    public static function stats(): array {
        global $wpdb;

        $cache_key = self::cache_key( 'stats' );
        $cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN status = 'converted' THEN 1 ELSE 0 END) AS converted,
                    SUM(CASE WHEN status = 'skipped' THEN 1 ELSE 0 END) AS skipped,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN status = 'converted' AND saved_bytes > 0 THEN saved_bytes ELSE 0 END) AS saved_bytes
                 FROM %i",
                self::table()
            ),
            ARRAY_A
        );

        $result = [
            'total'       => (int) ( $row['total'] ?? 0 ),
            'converted'   => (int) ( $row['converted'] ?? 0 ),
            'skipped'     => (int) ( $row['skipped'] ?? 0 ),
            'failed'      => (int) ( $row['failed'] ?? 0 ),
            'saved_bytes' => (int) ( $row['saved_bytes'] ?? 0 ),
        ];
        wp_cache_set( $cache_key, $result, self::CACHE_GROUP, 60 );
        return $result;
    }

    public static function query( array $args = [] ): array {
        global $wpdb;

        $args = wp_parse_args(
            $args,
            [
                'search'   => '',
                'status'   => '',
                'source'   => '',
                'target'   => '',
                'orderby'  => 'date',
                'order'    => 'desc',
                'page'     => 1,
                'per_page' => 25,
            ]
        );

        $search = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
        $status = in_array( $args['status'], [ 'converted', 'skipped', 'failed' ], true ) ? (string) $args['status'] : '';
        $source = in_array( $args['source'], [ 'upload', 'bulk', 'legacy' ], true ) ? (string) $args['source'] : '';
        $target = in_array( $args['target'], [ 'avif', 'webp' ], true ) ? (string) $args['target'] : '';

        $columns = [
            'date'    => 'created_at',
            'file'    => 'file_name',
            'source'  => 'source',
            'result'  => 'result',
            'backend' => 'backend',
            'before'  => 'before_bytes',
            'after'   => 'after_bytes',
            'saved'   => 'saved_percent',
            'status'  => 'status',
        ];

        $orderby = $columns[ $args['orderby'] ] ?? 'created_at';
        $ascending = 'asc' === strtolower( (string) $args['order'] );
        $page = max( 1, absint( $args['page'] ) );
        $per_page = max( 1, min( 100, absint( $args['per_page'] ) ) );
        $offset = ( $page - 1 ) * $per_page;
        $cache_key = self::cache_key( 'query', [ $search, $status, $source, $target, $orderby, $ascending, $page, $per_page ] );
        $cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
        if ( is_array( $cached ) ) {
            return $cached;
        }

        $total = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM %i
                 WHERE file_name LIKE %s
                   AND (%s = '' OR status = %s)
                   AND (%s = '' OR source = %s)
                   AND (%s = '' OR target_format = %s)",
                self::table(),
                $search,
                $status,
                $status,
                $source,
                $source,
                $target,
                $target
            )
        );

        if ( $ascending ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM %i
                     WHERE file_name LIKE %s
                       AND (%s = '' OR status = %s)
                       AND (%s = '' OR source = %s)
                       AND (%s = '' OR target_format = %s)
                     ORDER BY %i ASC, id ASC
                     LIMIT %d OFFSET %d",
                    self::table(),
                    $search,
                    $status,
                    $status,
                    $source,
                    $source,
                    $target,
                    $target,
                    $orderby,
                    $per_page,
                    $offset
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM %i
                     WHERE file_name LIKE %s
                       AND (%s = '' OR status = %s)
                       AND (%s = '' OR source = %s)
                       AND (%s = '' OR target_format = %s)
                     ORDER BY %i DESC, id DESC
                     LIMIT %d OFFSET %d",
                    self::table(),
                    $search,
                    $status,
                    $status,
                    $source,
                    $source,
                    $target,
                    $target,
                    $orderby,
                    $per_page,
                    $offset
                ),
                ARRAY_A
            );
        }

        $result = [
            'items' => is_array( $rows ) ? $rows : [],
            'total' => $total,
        ];
        wp_cache_set( $cache_key, $result, self::CACHE_GROUP, 60 );
        return $result;
    }
}

