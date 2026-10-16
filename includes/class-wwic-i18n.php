<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class WWIC_I18n {
    public const DOMAIN = 'wiwercy-web-image-converter';

    private static ?array $catalog = null;

    public static function t( string $text ): string {
        if ( '' === $text ) {
            return $text;
        }

        $catalog = self::catalog();
        if ( isset( $catalog[ $text ] ) ) {
            return $catalog[ $text ];
        }

        return strtr( $text, $catalog );
    }

    public static function render_admin_page( callable $render ): void {
        $base_level = ob_get_level();
        ob_start();

        try {
            $render();
            while ( ob_get_level() > $base_level + 1 ) {
                ob_end_flush();
            }
            $html = ob_get_clean();
        } catch ( Throwable $error ) {
            while ( ob_get_level() > $base_level ) {
                ob_end_clean();
            }
            throw $error;
        }

        echo self::filter_output_buffer( is_string( $html ) ? $html : '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The captured admin markup is rendered by this plugin and escaped at its output points.
    }

    public static function filter_output_buffer( string $buffer ): string {
        $marker = '<div class="wrap wwic-admin">';
        $offset = strpos( $buffer, $marker );
        if ( false === $offset ) {
            return $buffer;
        }

        return substr( $buffer, 0, $offset ) . self::translate_admin_fragment( substr( $buffer, $offset ) );
    }

    private static function translate_admin_fragment( string $html ): string {
        $parts = preg_split(
            '/(<script\\b[^>]*>.*?<\\/script>)/is',
            $html,
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );

        if ( ! is_array( $parts ) ) {
            return self::t( $html );
        }

        foreach ( $parts as $index => $part ) {
            if ( preg_match( '/^<script\\b/i', $part ) ) {
                $parts[ $index ] = preg_replace_callback(
                    '/(<script\\b[^>]*>)(.*?)(<\\/script>)/is',
                    static function ( array $match ): string {
                        return $match[1] . self::translate_javascript_strings( $match[2] ) . $match[3];
                    },
                    $part
                ) ?? $part;
            } else {
                $parts[ $index ] = self::t( $part );
            }
        }

        return implode( '', $parts );
    }

    private static function translate_javascript_strings( string $script ): string {
        $patterns = [
            "/'((?:\\\\.|[^'\\\\])*)'/s",
            '/"((?:\\\\.|[^"\\\\])*)"/s',
            '/`((?:\\\\.|[^`\\\\])*)`/s',
        ];

        foreach ( $patterns as $pattern ) {
            $script = preg_replace_callback(
                $pattern,
                static function ( array $match ): string {
                    $quote = $match[0][0];
                    return $quote . self::t( $match[1] ) . $quote;
                },
                $script
            ) ?? $script;
        }

        return $script;
    }

    private static function catalog(): array {
        if ( null !== self::$catalog ) {
            return self::$catalog;
        }

        $catalog = [
            'Search file name…' => __( 'Search file name…', 'wiwercy-web-image-converter' ),
            'Original sample image' => __( 'Original sample image', 'wiwercy-web-image-converter' ),
            'Converted quality preview' => __( 'Converted quality preview', 'wiwercy-web-image-converter' ),
            'Review current image storage.' => __( 'Review current image storage.', 'wiwercy-web-image-converter' ),
            '(invalid relative path)' => __( '(invalid relative path)', 'wiwercy-web-image-converter' ),
            'Converts enabled JPEG/PNG, HEIC/HEIF, BMP, TIFF/TIF images to AVIF or WebP. Supports Imagick and GD.' => __( 'Converts enabled JPEG/PNG, HEIC/HEIF, BMP, TIFF/TIF images to AVIF or WebP. Supports Imagick and GD.', 'wiwercy-web-image-converter' ),
            'Wiwercy Images' => __( 'Wiwercy Images', 'wiwercy-web-image-converter' ),
            'Dashboard' => __( 'Dashboard', 'wiwercy-web-image-converter' ),
            'Conversion' => __( 'Conversion', 'wiwercy-web-image-converter' ),
            'Settings' => __( 'Settings', 'wiwercy-web-image-converter' ),
            'System' => __( 'System', 'wiwercy-web-image-converter' ),
            'Storage' => __( 'Storage', 'wiwercy-web-image-converter' ),
            'Donate' => __( 'Donate', 'wiwercy-web-image-converter' ),
            '♥ Support development' => __( '♥ Support development', 'wiwercy-web-image-converter' ),
            '♥ Support this free plugin' => __( '♥ Support this free plugin', 'wiwercy-web-image-converter' ),
            'Fast, safe image optimization for WordPress with a simple workflow.' => __( 'Fast, safe image optimization for WordPress with a simple workflow.', 'wiwercy-web-image-converter' ),
            '● Ready to optimize images' => __( '● Ready to optimize images', 'wiwercy-web-image-converter' ),
            '● Setup needs attention' => __( '● Setup needs attention', 'wiwercy-web-image-converter' ),
            'New uploads can be optimized automatically. Existing enabled source images can be processed one attachment at a time, and Wiwercy keeps the original image family when the converted family is not smaller.' => __( 'New uploads can be optimized automatically. Existing enabled source images can be processed one attachment at a time, and Wiwercy keeps the original image family when the converted family is not smaller.', 'wiwercy-web-image-converter' ),
            'Check conversion settings or server support before processing images.' => __( 'Check conversion settings or server support before processing images.', 'wiwercy-web-image-converter' ),
            'Optimize Media Library' => __( 'Optimize Media Library', 'wiwercy-web-image-converter' ),
            'Review settings' => __( 'Review settings', 'wiwercy-web-image-converter' ),
            'About Wiwercy' => __( 'About Wiwercy', 'wiwercy-web-image-converter' ),
            'Wiwercy is a multidisciplinary, non-commercial team working on an online game and independent web projects.' => __( 'Wiwercy is a multidisciplinary, non-commercial team working on an online game and independent web projects.', 'wiwercy-web-image-converter' ),
            'We originally built this converter for our game, where we needed to keep artwork quality high while reducing image size and traffic.' => __( 'We originally built this converter for our game, where we needed to keep artwork quality high while reducing image size and traffic.', 'wiwercy-web-image-converter' ),
            /* translators: %s is the wiwercy.info website link. */
            'We later adapted the same solution for our information site, %s, and decided to make it freely available to everyone as a WordPress plugin.' => __( 'We later adapted the same solution for our information site, %s, and decided to make it freely available to everyone as a WordPress plugin.', 'wiwercy-web-image-converter' ),
            'If Wiwercy Web Image Converter is useful to you, a donation helps us maintain the plugin and continue developing our non-commercial projects.' => __( 'If Wiwercy Web Image Converter is useful to you, a donation helps us maintain the plugin and continue developing our non-commercial projects.', 'wiwercy-web-image-converter' ),
            'Inputs' => __( 'Inputs', 'wiwercy-web-image-converter' ),
            'Outputs' => __( 'Outputs', 'wiwercy-web-image-converter' ),
            'Engines' => __( 'Engines', 'wiwercy-web-image-converter' ),
            'Only one compatible conversion engine is needed for a file. HEIC/HEIF, TIFF normally rely on Imagick delegates; GD can cover JPEG, PNG and BMP when the required PHP functions are available.' => __( 'Only one compatible conversion engine is needed for a file. HEIC/HEIF, TIFF normally rely on Imagick delegates; GD can cover JPEG, PNG and BMP when the required PHP functions are available.', 'wiwercy-web-image-converter' ),
            'Quick settings' => __( 'Quick settings', 'wiwercy-web-image-converter' ),
            'Optimized images' => __( 'Optimized images', 'wiwercy-web-image-converter' ),
            'View conversion history' => __( 'View conversion history', 'wiwercy-web-image-converter' ),
            'Total saved' => __( 'Total saved', 'wiwercy-web-image-converter' ),
            'Smaller media files mean less storage and lighter image payloads.' => __( 'Smaller media files mean less storage and lighter image payloads.', 'wiwercy-web-image-converter' ),
            'Server' => __( 'Server', 'wiwercy-web-image-converter' ),
            'Details' => __( 'Details', 'wiwercy-web-image-converter' ),
            'Uploads storage' => __( 'Uploads storage', 'wiwercy-web-image-converter' ),
            'Storage details' => __( 'Storage details', 'wiwercy-web-image-converter' ),
            'Image files' => __( 'Image files', 'wiwercy-web-image-converter' ),
            'Active' => __( 'Active', 'wiwercy-web-image-converter' ),
            'Paused' => __( 'Paused', 'wiwercy-web-image-converter' ),
            'Ready' => __( 'Ready', 'wiwercy-web-image-converter' ),
            'Check' => __( 'Check', 'wiwercy-web-image-converter' ),
            '● Active' => __( '● Active', 'wiwercy-web-image-converter' ),
            '● Paused' => __( '● Paused', 'wiwercy-web-image-converter' ),
            '● Ready' => __( '● Ready', 'wiwercy-web-image-converter' ),
            '● Check server' => __( '● Check server', 'wiwercy-web-image-converter' ),
            'Image conversion' => __( 'Image conversion', 'wiwercy-web-image-converter' ),
            'Common conversion settings are available here without leaving Dashboard.' => __( 'Common conversion settings are available here without leaving Dashboard.', 'wiwercy-web-image-converter' ),
            'Automatic conversion' => __( 'Automatic conversion', 'wiwercy-web-image-converter' ),
            'Optimize new uploads automatically' => __( 'Optimize new uploads automatically', 'wiwercy-web-image-converter' ),
            'Output format' => __( 'Output format', 'wiwercy-web-image-converter' ),
            'AVIF usually produces smaller files. WebP offers broad compatibility.' => __( 'AVIF usually produces smaller files. WebP offers broad compatibility.', 'wiwercy-web-image-converter' ),
            'Quality' => __( 'Quality', 'wiwercy-web-image-converter' ),
            'Exact quality' => __( 'Exact quality', 'wiwercy-web-image-converter' ),
            'Suggested starting point: AVIF 70, WebP 80. Save to regenerate the preview.' => __( 'Suggested starting point: AVIF 70, WebP 80. Save to regenerate the preview.', 'wiwercy-web-image-converter' ),
            'Input formats' => __( 'Input formats', 'wiwercy-web-image-converter' ),
            'These source-format choices apply to both new uploads and Optimize Media Library. AVIF and WebP remain output-only formats.' => __( 'These source-format choices apply to both new uploads and Optimize Media Library. AVIF and WebP remain output-only formats.', 'wiwercy-web-image-converter' ),
            'Optimization' => __( 'Optimization', 'wiwercy-web-image-converter' ),
            'Keep the original when the converted image family is not smaller' => __( 'Keep the original when the converted image family is not smaller', 'wiwercy-web-image-converter' ),
            'Remove unnecessary metadata after auto-orienting' => __( 'Remove unnecessary metadata after auto-orienting', 'wiwercy-web-image-converter' ),
            'Save settings & refresh preview' => __( 'Save settings & refresh preview', 'wiwercy-web-image-converter' ),
            'Detailed settings' => __( 'Detailed settings', 'wiwercy-web-image-converter' ),
            'The settings most users need are kept here.' => __( 'The settings most users need are kept here.', 'wiwercy-web-image-converter' ),
            'Choose any value from 10 to 100. Suggested starting point: AVIF 70, WebP 80.' => __( 'Choose any value from 10 to 100. Suggested starting point: AVIF 70, WebP 80.', 'wiwercy-web-image-converter' ),
            'These choices control both new uploads and Optimize Media Library. HEIC/HEIF, TIFF require an engine with a matching decoder; System shows live input support. AVIF and WebP are output-only.' => __( 'These choices control both new uploads and Optimize Media Library. HEIC/HEIF, TIFF require an engine with a matching decoder; System shows live input support. AVIF and WebP are output-only.', 'wiwercy-web-image-converter' ),
            'Conversion engine' => __( 'Conversion engine', 'wiwercy-web-image-converter' ),
            'Auto: Imagick → GD' => __( 'Auto: Imagick → GD', 'wiwercy-web-image-converter' ),
            'Auto · Imagick → GD' => __( 'Auto · Imagick → GD', 'wiwercy-web-image-converter' ),
            'Imagick only' => __( 'Imagick only', 'wiwercy-web-image-converter' ),
            'GD only' => __( 'GD only', 'wiwercy-web-image-converter' ),
            'Auto · chooses the first compatible engine' => __( 'Auto · chooses the first compatible engine', 'wiwercy-web-image-converter' ),
            'Auto is recommended. Availability is detected from this server; System contains the complete diagnostics.' => __( 'Auto is recommended. Availability is detected from this server; System contains the complete diagnostics.', 'wiwercy-web-image-converter' ),
            'Advanced engine settings' => __( 'Advanced engine settings', 'wiwercy-web-image-converter' ),
            'ImageMagick convert path' => __( 'ImageMagick convert path', 'wiwercy-web-image-converter' ),
            'Leave empty for automatic detection.' => __( 'Leave empty for automatic detection.', 'wiwercy-web-image-converter' ),
            'Save settings' => __( 'Save settings', 'wiwercy-web-image-converter' ),
            'Choose how images are optimized and preview the current quality.' => __( 'Choose how images are optimized and preview the current quality.', 'wiwercy-web-image-converter' ),
            'Quality preview' => __( 'Quality preview', 'wiwercy-web-image-converter' ),
            'Compare a JPEG/PNG sample with the current AVIF/WebP quality setting. The sample is copied into Wiwercy\'s preview cache and is never converted as Media Library content.' => __( 'Compare a JPEG/PNG sample with the current AVIF/WebP quality setting. The sample is copied into Wiwercy\'s preview cache and is never converted as Media Library content.', 'wiwercy-web-image-converter' ),
            'Clear preview cache' => __( 'Clear preview cache', 'wiwercy-web-image-converter' ),
            'Remove sample' => __( 'Remove sample', 'wiwercy-web-image-converter' ),
            'Preview image' => __( 'Preview image', 'wiwercy-web-image-converter' ),
            'JPEG/JPG or PNG. The uploaded sample is stored only in the Wiwercy preview cache, not added to Media Library.' => __( 'JPEG/JPG or PNG. The uploaded sample is stored only in the Wiwercy preview cache, not added to Media Library.', 'wiwercy-web-image-converter' ),
            'Replace sample' => __( 'Replace sample', 'wiwercy-web-image-converter' ),
            'Upload sample' => __( 'Upload sample', 'wiwercy-web-image-converter' ),
            'Sample' => __( 'Sample', 'wiwercy-web-image-converter' ),
            'Original sample' => __( 'Original sample', 'wiwercy-web-image-converter' ),
            'Custom preview upload' => __( 'Custom preview upload', 'wiwercy-web-image-converter' ),
            'Media Library sample' => __( 'Media Library sample', 'wiwercy-web-image-converter' ),
            'Sample size reduced by' => __( 'Sample size reduced by', 'wiwercy-web-image-converter' ),
            'Sample size increased by' => __( 'Sample size increased by', 'wiwercy-web-image-converter' ),
            'With “Keep the original” enabled, normal conversion would retain the original file for this sample.' => __( 'With “Keep the original” enabled, normal conversion would retain the original file for this sample.', 'wiwercy-web-image-converter' ),
            'A quality preview is not available yet.' => __( 'A quality preview is not available yet.', 'wiwercy-web-image-converter' ),
            'Choose a JPEG or PNG sample below to generate a quality preview.' => __( 'Choose a JPEG or PNG sample below to generate a quality preview.', 'wiwercy-web-image-converter' ),
            'WordPress uploads storage is not available for the preview cache.' => __( 'WordPress uploads storage is not available for the preview cache.', 'wiwercy-web-image-converter' ),
            'Wiwercy could not create the preview cache directory.' => __( 'Wiwercy could not create the preview cache directory.', 'wiwercy-web-image-converter' ),
            'Preview conversion is not available with the current format/backend selection.' => __( 'Preview conversion is not available with the current format/backend selection.', 'wiwercy-web-image-converter' ),
            'You are not allowed to upload a Wiwercy preview image.' => __( 'You are not allowed to upload a Wiwercy preview image.', 'wiwercy-web-image-converter' ),
            'Choose a JPEG or PNG image before uploading a preview sample.' => __( 'Choose a JPEG or PNG image before uploading a preview sample.', 'wiwercy-web-image-converter' ),
            'Wiwercy could not upload the preview sample:' => __( 'Wiwercy could not upload the preview sample:', 'wiwercy-web-image-converter' ),
            'unknown upload error' => __( 'unknown upload error', 'wiwercy-web-image-converter' ),
            'Preview samples must use one of the supported source formats.' => __( 'Preview samples must use one of the supported source formats.', 'wiwercy-web-image-converter' ),
            'Wiwercy could not move the preview sample into its private cache folder.' => __( 'Wiwercy could not move the preview sample into its private cache folder.', 'wiwercy-web-image-converter' ),
            'Preview sample uploaded. Wiwercy will use it on Dashboard and Settings.' => __( 'Preview sample uploaded. Wiwercy will use it on Dashboard and Settings.', 'wiwercy-web-image-converter' ),
            'You are not allowed to remove the Wiwercy preview image.' => __( 'You are not allowed to remove the Wiwercy preview image.', 'wiwercy-web-image-converter' ),
            'Custom preview sample removed.' => __( 'Custom preview sample removed.', 'wiwercy-web-image-converter' ),
            'You are not allowed to clear the Wiwercy preview cache.' => __( 'You are not allowed to clear the Wiwercy preview cache.', 'wiwercy-web-image-converter' ),
            'Quality preview cache cleared. It will be regenerated using the current settings.' => __( 'Quality preview cache cleared. It will be regenerated using the current settings.', 'wiwercy-web-image-converter' ),
            'Environment' => __( 'Environment', 'wiwercy-web-image-converter' ),
            'Upload limit' => __( 'Upload limit', 'wiwercy-web-image-converter' ),
            'Execution time' => __( 'Execution time', 'wiwercy-web-image-converter' ),
            'Selected format' => __( 'Selected format', 'wiwercy-web-image-converter' ),
            'A simple readiness check for image conversion on this WordPress site.' => __( 'A simple readiness check for image conversion on this WordPress site.', 'wiwercy-web-image-converter' ),
            'Everything is ready' => __( 'Everything is ready', 'wiwercy-web-image-converter' ),
            'System needs attention' => __( 'System needs attention', 'wiwercy-web-image-converter' ),
            'At least one selected conversion backend can create ' => __( 'At least one selected conversion backend can create ', 'wiwercy-web-image-converter' ),
            ' images. A limitation in one backend does not block another compatible backend.' => __( ' images. A limitation in one backend does not block another compatible backend.', 'wiwercy-web-image-converter' ),
            'No available backend in the current selection can write ' => __( 'No available backend in the current selection can write ', 'wiwercy-web-image-converter' ),
            'Conversion status' => __( 'Conversion status', 'wiwercy-web-image-converter' ),
            'Output' => __( 'Output', 'wiwercy-web-image-converter' ),
            'Backend selection' => __( 'Backend selection', 'wiwercy-web-image-converter' ),
            'Readiness' => __( 'Readiness', 'wiwercy-web-image-converter' ),
            'Enabled input coverage' => __( 'Enabled input coverage', 'wiwercy-web-image-converter' ),
            'Unavailable optional inputs' => __( 'Unavailable optional inputs', 'wiwercy-web-image-converter' ),
            'Updates' => __( 'Updates', 'wiwercy-web-image-converter' ),
            'Plugin version and update status.' => __( 'Plugin version and update status.', 'wiwercy-web-image-converter' ),
            'Installed' => __( 'Installed', 'wiwercy-web-image-converter' ),
            'Latest available' => __( 'Latest available', 'wiwercy-web-image-converter' ),
            'Last checked' => __( 'Last checked', 'wiwercy-web-image-converter' ),
            'Last checked:' => __( 'Last checked:', 'wiwercy-web-image-converter' ),
            'Automatic update check failed:' => __( 'Automatic update check failed:', 'wiwercy-web-image-converter' ),
            'Updates are checked automatically when System is opened. GitHub release metadata is cached for 30 minutes.' => __( 'Updates are checked automatically when System is opened. GitHub release metadata is cached for 30 minutes.', 'wiwercy-web-image-converter' ),
            'Check now' => __( 'Check now', 'wiwercy-web-image-converter' ),
            '● Check failed' => __( '● Check failed', 'wiwercy-web-image-converter' ),
            '● Update available' => __( '● Update available', 'wiwercy-web-image-converter' ),
            '● Up to date' => __( '● Up to date', 'wiwercy-web-image-converter' ),
            'Not checked yet' => __( 'Not checked yet', 'wiwercy-web-image-converter' ),
            'Unknown' => __( 'Unknown', 'wiwercy-web-image-converter' ),
            'Diagnostics' => __( 'Diagnostics', 'wiwercy-web-image-converter' ),
            'Technical backend details for troubleshooting.' => __( 'Technical backend details for troubleshooting.', 'wiwercy-web-image-converter' ),
            'Available' => __( 'Available', 'wiwercy-web-image-converter' ),
            'Reads enabled inputs' => __( 'Reads enabled inputs', 'wiwercy-web-image-converter' ),
            '● Yes' => __( '● Yes', 'wiwercy-web-image-converter' ),
            '● No' => __( '● No', 'wiwercy-web-image-converter' ),
            '● Write' => __( '● Write', 'wiwercy-web-image-converter' ),
            'Conversion history' => __( 'Conversion history', 'wiwercy-web-image-converter' ),
            'Optimize existing images and review the results in one place.' => __( 'Optimize existing images and review the results in one place.', 'wiwercy-web-image-converter' ),
            'No conversions logged yet.' => __( 'No conversions logged yet.', 'wiwercy-web-image-converter' ),
            'Date' => __( 'Date', 'wiwercy-web-image-converter' ),
            'File' => __( 'File', 'wiwercy-web-image-converter' ),
            'Source' => __( 'Source', 'wiwercy-web-image-converter' ),
            'Result' => __( 'Result', 'wiwercy-web-image-converter' ),
            'Backend' => __( 'Backend', 'wiwercy-web-image-converter' ),
            'Before' => __( 'Before', 'wiwercy-web-image-converter' ),
            'After' => __( 'After', 'wiwercy-web-image-converter' ),
            'Saved' => __( 'Saved', 'wiwercy-web-image-converter' ),
            'Status' => __( 'Status', 'wiwercy-web-image-converter' ),
            'optimized ·' => __( 'optimized ·', 'wiwercy-web-image-converter' ),
            'All statuses' => __( 'All statuses', 'wiwercy-web-image-converter' ),
            'Converted' => __( 'Converted', 'wiwercy-web-image-converter' ),
            'Skipped' => __( 'Skipped', 'wiwercy-web-image-converter' ),
            'Failed' => __( 'Failed', 'wiwercy-web-image-converter' ),
            'All sources' => __( 'All sources', 'wiwercy-web-image-converter' ),
            'Upload' => __( 'Upload', 'wiwercy-web-image-converter' ),
            'Bulk' => __( 'Bulk', 'wiwercy-web-image-converter' ),
            'Legacy' => __( 'Legacy', 'wiwercy-web-image-converter' ),
            'All formats' => __( 'All formats', 'wiwercy-web-image-converter' ),
            'Filter' => __( 'Filter', 'wiwercy-web-image-converter' ),
            'Reset' => __( 'Reset', 'wiwercy-web-image-converter' ),
            'No matching conversion records.' => __( 'No matching conversion records.', 'wiwercy-web-image-converter' ),
            'Optimize existing images' => __( 'Optimize existing images', 'wiwercy-web-image-converter' ),
            'Convert enabled JPEG/JPG, PNG, HEIC/HEIF, BMP, TIFF/TIF attachments already in the Media Library. Existing image sizes are preserved 1:1; Wiwercy does not generate extra theme sizes.' => __( 'Convert enabled JPEG/JPG, PNG, HEIC/HEIF, BMP, TIFF/TIF attachments already in the Media Library. Existing image sizes are preserved 1:1; Wiwercy does not generate extra theme sizes.', 'wiwercy-web-image-converter' ),
            'input formats' => __( 'input formats', 'wiwercy-web-image-converter' ),
            'keep only if smaller' => __( 'keep only if smaller', 'wiwercy-web-image-converter' ),
            'Stop after current image' => __( 'Stop after current image', 'wiwercy-web-image-converter' ),
            'Skip failed image and continue' => __( 'Skip failed image and continue', 'wiwercy-web-image-converter' ),
            'Safety tools' => __( 'Safety tools', 'wiwercy-web-image-converter' ),
            'Scan Media Library' => __( 'Scan Media Library', 'wiwercy-web-image-converter' ),
            'Convert 1 test image' => __( 'Convert 1 test image', 'wiwercy-web-image-converter' ),
            'Use a one-image test before a large first run if you want an additional manual check.' => __( 'Use a one-image test before a large first run if you want an additional manual check.', 'wiwercy-web-image-converter' ),
            'Status:' => __( 'Status:', 'wiwercy-web-image-converter' ),
            'Ready.' => __( 'Ready.', 'wiwercy-web-image-converter' ),
            'Converted: 0 · Skipped: 0 · Failed: 0' => __( 'Converted: 0 · Skipped: 0 · Failed: 0', 'wiwercy-web-image-converter' ),
            'Converted:' => __( 'Converted:', 'wiwercy-web-image-converter' ),
            'Skipped:' => __( 'Skipped:', 'wiwercy-web-image-converter' ),
            'Failed:' => __( 'Failed:', 'wiwercy-web-image-converter' ),
            'Operation log' => __( 'Operation log', 'wiwercy-web-image-converter' ),
            'No bulk operation started.' => __( 'No bulk operation started.', 'wiwercy-web-image-converter' ),
            'Empty response from WordPress.' => __( 'Empty response from WordPress.', 'wiwercy-web-image-converter' ),
            'Scanning…' => __( 'Scanning…', 'wiwercy-web-image-converter' ),
            'Stopped by administrator. You can start again; already converted attachments will no longer match the enabled source formats.' => __( 'Stopped by administrator. You can start again; already converted attachments will no longer match the enabled source formats.', 'wiwercy-web-image-converter' ),
            'Test conversion complete. Review the result, Conversions history and disk usage before starting the full library.' => __( 'Test conversion complete. Review the result, Conversions history and disk usage before starting the full library.', 'wiwercy-web-image-converter' ),
            'Stopped because of a server error:' => __( 'Stopped because of a server error:', 'wiwercy-web-image-converter' ),
            'ERROR:' => __( 'ERROR:', 'wiwercy-web-image-converter' ),
            'Scan failed:' => __( 'Scan failed:', 'wiwercy-web-image-converter' ),
            'Could not start:' => __( 'Could not start:', 'wiwercy-web-image-converter' ),
            'Converting one test attachment…' => __( 'Converting one test attachment…', 'wiwercy-web-image-converter' ),
            'Could not start test:' => __( 'Could not start test:', 'wiwercy-web-image-converter' ),
            'Stop requested; finishing the current image…' => __( 'Stop requested; finishing the current image…', 'wiwercy-web-image-converter' ),
            'Caught PHP ' => __( 'Caught PHP ', 'wiwercy-web-image-converter' ),
            'Unknown result' => __( 'Unknown result', 'wiwercy-web-image-converter' ),
            '[Suppressed PHP output:' => __( '[Suppressed PHP output:', 'wiwercy-web-image-converter' ),
            'Repaired an interrupted 0.2.0 migration and restored the existing JPEG before retry.' => __( 'Repaired an interrupted 0.2.0 migration and restored the existing JPEG before retry.', 'wiwercy-web-image-converter' ),
            'Insufficient permissions.' => __( 'Insufficient permissions.', 'wiwercy-web-image-converter' ),
            'Attachment is not one of the currently enabled source formats; skipped.' => __( 'Attachment is not one of the currently enabled source formats; skipped.', 'wiwercy-web-image-converter' ),
            'Attached ' => __( 'Attached ', 'wiwercy-web-image-converter' ),
            ' file is missing or unreadable.' => __( ' file is missing or unreadable.', 'wiwercy-web-image-converter' ),
            'No readable managed source-format files were found for this attachment.' => __( 'No readable managed source-format files were found for this attachment.', 'wiwercy-web-image-converter' ),
            'Unsupported managed source file ' => __( 'Unsupported managed source file ', 'wiwercy-web-image-converter' ),
            'Could not convert managed file ' => __( 'Could not convert managed file ', 'wiwercy-web-image-converter' ),
            ' via ' => __( ' via ', 'wiwercy-web-image-converter' ),
            'Could not move converted file ' => __( 'Could not move converted file ', 'wiwercy-web-image-converter' ),
            ' into place.' => __( ' into place.', 'wiwercy-web-image-converter' ),
            'The main attachment file was not included in the conversion family.' => __( 'The main attachment file was not included in the conversion family.', 'wiwercy-web-image-converter' ),
            'Managed family would not be smaller (' => __( 'Managed family would not be smaller (', 'wiwercy-web-image-converter' ),
            '); original source family kept. No extra theme sizes were generated.' => __( '); original source family kept. No extra theme sizes were generated.', 'wiwercy-web-image-converter' ),
            'Could not update attachment MIME type:' => __( 'Could not update attachment MIME type:', 'wiwercy-web-image-converter' ),
            'Could not update _wp_attached_file.' => __( 'Could not update _wp_attached_file.', 'wiwercy-web-image-converter' ),
            'New attachment metadata could not be verified.' => __( 'New attachment metadata could not be verified.', 'wiwercy-web-image-converter' ),
            'Could not update existing post/page image URLs.' => __( 'Could not update existing post/page image URLs.', 'wiwercy-web-image-converter' ),
            'managed file(s) converted 1:1; no new theme/plugin sizes generated.' => __( 'managed file(s) converted 1:1; no new theme/plugin sizes generated.', 'wiwercy-web-image-converter' ),
            'Converted ' => __( 'Converted ', 'wiwercy-web-image-converter' ),
            ' managed file(s) 1:1 to ' => __( ' managed file(s) 1:1 to ', 'wiwercy-web-image-converter' ),
            'family ' => __( 'family ', 'wiwercy-web-image-converter' ),
            'saved ' => __( 'saved ', 'wiwercy-web-image-converter' ),
            'updated ' => __( 'updated ', 'wiwercy-web-image-converter' ),
            ' post/page reference(s).' => __( ' post/page reference(s).', 'wiwercy-web-image-converter' ),
            ' WordPress image-edit backup file(s) were protected and left untouched.' => __( ' WordPress image-edit backup file(s) were protected and left untouched.', 'wiwercy-web-image-converter' ),
            ' Warning: ' => __( ' Warning: ', 'wiwercy-web-image-converter' ),
            ' replaced source file(s) could not be deleted.' => __( ' replaced source file(s) could not be deleted.', 'wiwercy-web-image-converter' ),
            'Safe Family Migration rolled back/kept the original source family after ' => __( 'Safe Family Migration rolled back/kept the original source family after ', 'wiwercy-web-image-converter' ),
            'Bulk ' => __( 'Bulk ', 'wiwercy-web-image-converter' ),
            ' · family 1:1' => __( ' · family 1:1', 'wiwercy-web-image-converter' ),
            'Conversion failed; original kept' => __( 'Conversion failed; original kept', 'wiwercy-web-image-converter' ),
            'Image conversion failed for ' => __( 'Image conversion failed for ', 'wiwercy-web-image-converter' ),
            '; WordPress kept the original file.' => __( '; WordPress kept the original file.', 'wiwercy-web-image-converter' ),
            'Original kept: ' => __( 'Original kept: ', 'wiwercy-web-image-converter' ),
            ' conversion would not be smaller (' => __( ' conversion would not be smaller (', 'wiwercy-web-image-converter' ),
            'Image was converted but could not be moved into place. Original kept.' => __( 'Image was converted but could not be moved into place. Original kept.', 'wiwercy-web-image-converter' ),
            ' but could not delete the original file. Check filesystem permissions.' => __( ' but could not delete the original file. Check filesystem permissions.', 'wiwercy-web-image-converter' ),
            'Conversion failed for ' => __( 'Conversion failed for ', 'wiwercy-web-image-converter' ),
            'cannot read ' => __( 'cannot read ', 'wiwercy-web-image-converter' ),
            'cannot write ' => __( 'cannot write ', 'wiwercy-web-image-converter' ),
            'convert binary not found' => __( 'convert binary not found', 'wiwercy-web-image-converter' ),
            'Imagick extension is not loaded' => __( 'Imagick extension is not loaded', 'wiwercy-web-image-converter' ),
            'writeImage failed' => __( 'writeImage failed', 'wiwercy-web-image-converter' ),
            'GD extension is not loaded' => __( 'GD extension is not loaded', 'wiwercy-web-image-converter' ),
            'imageavif() is unavailable' => __( 'imageavif() is unavailable', 'wiwercy-web-image-converter' ),
            'imagewebp() is unavailable' => __( 'imagewebp() is unavailable', 'wiwercy-web-image-converter' ),
            'Unsupported GD input type' => __( 'Unsupported GD input type', 'wiwercy-web-image-converter' ),
            'GD could not decode the source image' => __( 'GD could not decode the source image', 'wiwercy-web-image-converter' ),
            'GD encoder returned false' => __( 'GD encoder returned false', 'wiwercy-web-image-converter' ),
            'No command execution function is available' => __( 'No command execution function is available', 'wiwercy-web-image-converter' ),
            'Imagick loaded' => __( 'Imagick loaded', 'wiwercy-web-image-converter' ),
            'Not loaded' => __( 'Not loaded', 'wiwercy-web-image-converter' ),
            'GD loaded' => __( 'GD loaded', 'wiwercy-web-image-converter' ),
            '(execution functions disabled)' => __( '(execution functions disabled)', 'wiwercy-web-image-converter' ),
            'Storage overview' => __( 'Storage overview', 'wiwercy-web-image-converter' ),
            'Current image formats make the optimization result visible at a glance.' => __( 'Current image formats make the optimization result visible at a glance.', 'wiwercy-web-image-converter' ),
            'Refreshing…' => __( 'Refreshing…', 'wiwercy-web-image-converter' ),
            'View storage details' => __( 'View storage details', 'wiwercy-web-image-converter' ),
            'JXL (not converted)' => __( 'JXL (not converted)', 'wiwercy-web-image-converter' ),
            'Other image formats ·' => __( 'Other image formats ·', 'wiwercy-web-image-converter' ),
            ' file' => __( ' file', 'wiwercy-web-image-converter' ),
            ' files' => __( ' files', 'wiwercy-web-image-converter' ),
            'image files' => __( 'image files', 'wiwercy-web-image-converter' ),
            'uploads storage' => __( 'uploads storage', 'wiwercy-web-image-converter' ),
            'Why can source files remain?' => __( 'Why can source files remain?', 'wiwercy-web-image-converter' ),
            'This is expected. Wiwercy deliberately keeps the original when the converted AVIF/WebP image family would not be smaller. Individual source formats are optional, and some older or unmanaged files may not have been processed yet.' => __( 'This is expected. Wiwercy deliberately keeps the original when the converted AVIF/WebP image family would not be smaller. Individual source formats are optional, and some older or unmanaged files may not have been processed yet.', 'wiwercy-web-image-converter' ),
            'Collecting current storage statistics…' => __( 'Collecting current storage statistics…', 'wiwercy-web-image-converter' ),
            'Up to date' => __( 'Up to date', 'wiwercy-web-image-converter' ),
            'Refresh failed' => __( 'Refresh failed', 'wiwercy-web-image-converter' ),
            'A simple, read-only view of image storage. This page never deletes, moves or repairs files.' => __( 'A simple, read-only view of image storage. This page never deletes, moves or repairs files.', 'wiwercy-web-image-converter' ),
            'Refresh storage' => __( 'Refresh storage', 'wiwercy-web-image-converter' ),
            'Conversions completed' => __( 'Conversions completed', 'wiwercy-web-image-converter' ),
            'Space saved' => __( 'Space saved', 'wiwercy-web-image-converter' ),
            'Current image formats' => __( 'Current image formats', 'wiwercy-web-image-converter' ),
            'Run Refresh storage for the first scan.' => __( 'Run Refresh storage for the first scan.', 'wiwercy-web-image-converter' ),
            'Storage information updated.' => __( 'Storage information updated.', 'wiwercy-web-image-converter' ),
            'All files in uploads' => __( 'All files in uploads', 'wiwercy-web-image-converter' ),
            'DB-managed image files' => __( 'DB-managed image files', 'wiwercy-web-image-converter' ),
            'Unreferenced image files' => __( 'Unreferenced image files', 'wiwercy-web-image-converter' ),
            'AVIF thumbnails' => __( 'AVIF thumbnails', 'wiwercy-web-image-converter' ),
            'Registered managed thumbnails' => __( 'Registered managed thumbnails', 'wiwercy-web-image-converter' ),
            'Unregistered managed thumbnails' => __( 'Unregistered managed thumbnails', 'wiwercy-web-image-converter' ),
            'Legacy duplicate candidates' => __( 'Legacy duplicate candidates', 'wiwercy-web-image-converter' ),
            'WWIC temp files' => __( 'WWIC temp files', 'wiwercy-web-image-converter' ),
            'No scan data yet.' => __( 'No scan data yet.', 'wiwercy-web-image-converter' ),
            'Yes' => __( 'Yes', 'wiwercy-web-image-converter' ),
            'No' => __( 'No', 'wiwercy-web-image-converter' ),
            'Review' => __( 'Review', 'wiwercy-web-image-converter' ),
            'WordPress uploads directory is unavailable.' => __( 'WordPress uploads directory is unavailable.', 'wiwercy-web-image-converter' ),
            'The most recent quarantine manifest is missing.' => __( 'The most recent quarantine manifest is missing.', 'wiwercy-web-image-converter' ),
            'Strong path' => __( 'Strong path', 'wiwercy-web-image-converter' ),
            'Basename only' => __( 'Basename only', 'wiwercy-web-image-converter' ),
            '(empty)' => __( '(empty)', 'wiwercy-web-image-converter' ),
            'Complete Managed Thumbnail Cleanup Dry Run before quarantine.' => __( 'Complete Managed Thumbnail Cleanup Dry Run before quarantine.', 'wiwercy-web-image-converter' ),
            'Managed-thumbnail quarantine manifest is missing.' => __( 'Managed-thumbnail quarantine manifest is missing.', 'wiwercy-web-image-converter' ),
            'Complete Managed Thumbnail Cleanup Dry Run before repairing missing metadata.' => __( 'Complete Managed Thumbnail Cleanup Dry Run before repairing missing metadata.', 'wiwercy-web-image-converter' ),
            'Missing-metadata repair manifest is unavailable.' => __( 'Missing-metadata repair manifest is unavailable.', 'wiwercy-web-image-converter' ),
            'Permanent cleanup confirmation is missing.' => __( 'Permanent cleanup confirmation is missing.', 'wiwercy-web-image-converter' ),
            'Complete Managed Thumbnail Cleanup Dry Run before permanent cleanup.' => __( 'Complete Managed Thumbnail Cleanup Dry Run before permanent cleanup.', 'wiwercy-web-image-converter' ),
            'REVIEW — no longer registered; do not remove until reference analysis' => __( 'REVIEW — no longer registered; do not remove until reference analysis', 'wiwercy-web-image-converter' ),
            'Flexible · crop' => __( 'Flexible · crop', 'wiwercy-web-image-converter' ),
            'Flexible' => __( 'Flexible', 'wiwercy-web-image-converter' ),
            '· crop' => __( '· crop', 'wiwercy-web-image-converter' ),
            '· proportional' => __( '· proportional', 'wiwercy-web-image-converter' ),
            'Release notes are available on the Wiwercy public release page.' => __( 'Release notes are available on the Wiwercy public release page.', 'wiwercy-web-image-converter' ),
            'Converts supported WordPress source images to AVIF or WebP and supports safe Media Library conversion.' => __( 'Converts supported WordPress source images to AVIF or WebP and supports safe Media Library conversion.', 'wiwercy-web-image-converter' ),
            'The Wiwercy update package URL is not an approved public release URL.' => __( 'The Wiwercy update package URL is not an approved public release URL.', 'wiwercy-web-image-converter' ),
            'The requested update package does not match the current Wiwercy release metadata.' => __( 'The requested update package does not match the current Wiwercy release metadata.', 'wiwercy-web-image-converter' ),
            'Could not create a temporary file for the Wiwercy update.' => __( 'Could not create a temporary file for the Wiwercy update.', 'wiwercy-web-image-converter' ),
            'Wiwercy update download failed with HTTP ' => __( 'Wiwercy update download failed with HTTP ', 'wiwercy-web-image-converter' ),
            'Wiwercy release metadata does not contain a valid SHA-256 checksum.' => __( 'Wiwercy release metadata does not contain a valid SHA-256 checksum.', 'wiwercy-web-image-converter' ),
            'The downloaded Wiwercy plugin ZIP failed SHA-256 verification.' => __( 'The downloaded Wiwercy plugin ZIP failed SHA-256 verification.', 'wiwercy-web-image-converter' ),
            'You are not allowed to check plugin updates.' => __( 'You are not allowed to check plugin updates.', 'wiwercy-web-image-converter' ),
            'Public Wiwercy release metadata returned HTTP ' => __( 'Public Wiwercy release metadata returned HTTP ', 'wiwercy-web-image-converter' ),
            'Public Wiwercy release metadata failed validation.' => __( 'Public Wiwercy release metadata failed validation.', 'wiwercy-web-image-converter' ),
            'ImageMagick convert path must be an absolute path to an executable file.' => __( 'ImageMagick convert path must be an absolute path to an executable file.', 'wiwercy-web-image-converter' ),
            'At least one source type is required. JPEG was enabled.' => __( 'At least one source type is required. JPEG was enabled.', 'wiwercy-web-image-converter' ),
        ];

        uksort(
            $catalog,
            static function ( string $left, string $right ): int {
                $length = strlen( $right ) <=> strlen( $left );
                return 0 !== $length ? $length : strcmp( $left, $right );
            }
        );

        self::$catalog = $catalog;
        return self::$catalog;
    }
}

