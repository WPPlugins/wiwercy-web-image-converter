<?php

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'wwic_settings' );
delete_option( 'wwic_recent_log' );
delete_option( 'wwic_db_version' );
delete_option( 'wwic_conversion_log_migrated' );
delete_option( 'wwic_quality_preview' );
delete_option( 'wwic_quality_preview_source' );
delete_option( 'wwic_storage_last_scan' );
delete_option( 'wwic_github_update_status' );
delete_option( 'wwic_v090_updater_cleanup_done' );
delete_transient( 'wwic_public_release_metadata_v1' );
delete_transient( 'wwic_last_notice' );

// Clean legacy version 0.1 options after migration to the renamed plugin.
delete_option( 'smic_settings' );
delete_option( 'smic_recent_log' );
delete_transient( 'smic_last_notice' );

$wwic_uploads = wp_upload_dir();
if ( is_array( $wwic_uploads ) && empty( $wwic_uploads['error'] ) && ! empty( $wwic_uploads['basedir'] ) ) {
    $wwic_preview_dir = trailingslashit( (string) $wwic_uploads['basedir'] ) . 'wwic-preview';

    if ( ! function_exists( 'WP_Filesystem' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }

    global $wp_filesystem;
    if ( WP_Filesystem() && $wp_filesystem && $wp_filesystem->is_dir( $wwic_preview_dir ) ) {
        // Remove only plugin-owned files; never recurse into unexpected subdirectories.
        $wwic_preview_entries = $wp_filesystem->dirlist( $wwic_preview_dir, true, false );
        if ( is_array( $wwic_preview_entries ) && ! is_link( $wwic_preview_dir ) ) {
            foreach ( $wwic_preview_entries as $wwic_name => $wwic_entry ) {
                if (
                    is_array( $wwic_entry )
                    && 'f' === ( $wwic_entry['type'] ?? '' )
                    && preg_match( '/^(?:source-|preview-|wwic-preview-)/', $wwic_name )
                    && wp_basename( $wwic_name ) === $wwic_name
                ) {
                    $wp_filesystem->delete( trailingslashit( $wwic_preview_dir ) . $wwic_name, false );
                }
            }
            $wp_filesystem->delete( $wwic_preview_dir, false );
        }
    }
}

global $wpdb;
$wpdb->query(
    $wpdb->prepare(
        'DROP TABLE IF EXISTS %i',
        $wpdb->prefix . 'wwic_conversions'
    )
);
wp_cache_set_last_changed( 'wwic_conversion_log' );

