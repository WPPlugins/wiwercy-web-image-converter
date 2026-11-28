=== Wiwercy Web Image Converter ===
Contributors: wiwercy
Donate link: https://www.paypal.com/donate/?hosted_button_id=N3LARLZHAUT7E
Tags: avif, webp, image optimization, media library, performance
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.10.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Convert images on your server to AVIF or WebP. Safely migrate Media Library image families and optimize new uploads.

== Description ==

Wiwercy Web Image Converter optimizes WordPress images by converting supported source formats to AVIF or WebP directly on your server.

The plugin is designed for both new uploads and existing Media Library attachments. Conversion runs on your server with Imagick or GD; images are not sent to a remote optimizer. Its Safe Family Migration workflow converts the managed image family, preserves the existing size set 1:1, and verifies attachment metadata and matching post references before removing replaced source files. Failures before that point trigger recovery of the original attachment state and exact post contents. If recovery cannot be verified, both original and replacement files are retained and the problem is reported.

= Main features =

* AVIF or WebP output with quality control from 10 to 100.
* JPEG/JPG input enabled by default.
* Optional PNG, HEIC/HEIF, BMP, TIFF/TIF source formats.
* Automatic backend selection: Imagick, then GD.
* Backend diagnostics show which enabled inputs can be read and whether AVIF/WebP can be written.
* Optional metadata stripping and JPEG orientation correction.
* "Keep original if not smaller" safeguard.
* Safe Media Library conversion that preserves the current WordPress image family 1:1.
* Existing matching image URLs in posts and pages are updated after successful attachment migration.
* Conversion history, storage overview and quality preview.
* SSH batch processing through WP-CLI using the same Imagick/GD conversion pipeline.
* No paid tier and no feature locking.
* Translation-ready admin interface. WordPress.org delivers community translations through translate.wordpress.org.

Before processing an existing Media Library, create a current backup of the WordPress database and uploads directory.

= Privacy =

Wiwercy Web Image Converter processes images locally on the WordPress server.

The plugin does not send images to an external conversion service, does not collect telemetry or analytics, and does not transmit site usage data to Wiwercy.

The plugin does not load third-party JavaScript, CSS or tracking resources. The optional donation link opens PayPal only when the administrator chooses to click it.

Plugin updates for the WordPress.org distribution are handled by the standard WordPress.org update system.

== Installation ==

1. Install and activate Wiwercy Web Image Converter.
2. Open Wiwercy Images > System.
3. Confirm that at least one available backend can write your selected AVIF or WebP output.
4. Open Wiwercy Images > Settings and choose the input formats, output format and quality.
5. Upload a test image through Media > Add New.
6. To optimize existing images, open Wiwercy Images > Conversion and start with one test attachment before processing the full Media Library.
7. To process images over SSH, run `wp wiwercy convert --dry-run` from the WordPress directory, then run `wp wiwercy convert --limit=100` and confirm the prompt. Add `--yes` for a non-interactive run.

== Frequently Asked Questions ==

= Are my images uploaded to Wiwercy or another external service? =

No. Image conversion is performed locally on your WordPress server using Imagick or GD, depending on what your hosting environment supports.

= Does the plugin collect analytics or telemetry? =

No. Wiwercy Web Image Converter does not collect analytics, telemetry or site usage statistics.

= Which source formats are supported? =

JPEG/JPG is enabled by default. PNG, HEIC/HEIF, BMP, TIFF/TIF can be enabled when the selected server backend can decode them.

AVIF and WebP are output-only formats. JPEG XL is not a conversion input in 0.9.1; existing JXL attachments are left unchanged. Wiwercy does not enable JXL uploads.

= Why are some JPEG or PNG files still present after optimization? =

This can be expected. The plugin may keep the original when the converted image family is not smaller, when a source format is disabled, or when a file is not part of a managed WordPress attachment family.

= How does Wiwercy work with WordPress 7.2? =

Automatic conversion selects server-side processing. Disable it to allow native browser processing; reload existing editors after changing the setting. Finish uploads before bulk or CLI conversion.

= Does Media Library conversion regenerate all image sizes? =

No. Safe Family Migration intentionally converts only the files already present in the attachment metadata and preserves that existing size set 1:1. This avoids unexpectedly generating every size currently registered by themes or plugins.

= Does the plugin delete original files? =

For a successful Media Library migration, replaced source-family files are removed only after the converted files, WordPress attachment state and matching post references have been verified. A failure before source cleanup triggers recovery. If recovery is blocked, original and replacement files are retained with a diagnostic message. An interruption after source cleanup begins preserves the verified replacement state. WordPress image-edit backup files are protected. Enable "Keep original if not smaller" to reject conversions that would not reduce the complete managed image family.

Always keep a current backup before a large bulk conversion.

= Why is HEIC or TIFF unavailable on my server? =

Those formats normally require Imagick with the corresponding decoder/delegate installed by the hosting provider. The System page shows live input and output capability information.

= Do I need ImageMagick? =

No. The plugin can use Imagick or GD. The available formats depend on the backend and libraries installed on the server.

= What happens when I uninstall the plugin? =

Plugin settings, conversion logs, internal plugin tables and the Wiwercy quality-preview cache are removed. Converted Media Library images are not deleted simply because the plugin is uninstalled.

= How are plugin updates delivered? =

The WordPress.org edition uses the standard WordPress.org plugin update system.

= Can I run bulk conversion over SSH? =

Yes. From the WordPress installation directory, run `wp wiwercy convert --dry-run` to inspect the next batch. Then run `wp wiwercy convert --limit=100` and confirm the prompt, or add `--yes` for a non-interactive run. The command uses the input formats, output format, quality and Imagick/GD backend selected in Wiwercy Images > Settings. It processes up to 100 attachments per run by default; use `--after-id=ATTACHMENT_ID --limit=100 --yes` to continue with later attachment IDs. You can also pass specific attachment IDs, for example `wp wiwercy convert 123 456`. Run WP-CLI as the operating-system user that owns the WordPress files/uploads, not as root, so converted files do not become root-owned.

== Screenshots ==

1. Dashboard with conversion status, optimized-image totals, saved space and server readiness.
2. Dashboard quick settings with input formats, AVIF/WebP quality controls, quality preview and storage overview.
3. Conversion page for optimizing existing Media Library attachments and reviewing conversion history.
4. Settings with automatic uploads, source formats, output quality, backend selection and optimization safeguards.
5. Quality preview comparing the original sample with AVIF output and showing this sample's file-size reduction.
6. System overview with environment information, conversion readiness and storage usage.
7. Backend diagnostics showing available input decoders and AVIF/WebP writers for Imagick and GD.

== Changelog ==

= 0.10.1 =
* WordPress 7.2 compatibility update: automatic Wiwercy conversion uses the classic server-side upload pipeline on WordPress 7.1 and later.
* Preserve native browser processing when automatic conversion is disabled; protect REST media create, sideload and finalize operations from premature conversion and deletion.
* Preserve existing Safe Family Migration, Imagick/GD, WP-CLI and quality safeguards.
* Added REST compatibility regression coverage and WordPress 7.2 RC3 CI environments.

= 0.9.3 =
* Bundled 14 interface translations for localized WordPress administration.
* Added local translation catalog loading for the plugin.
* Improved multilingual availability without requiring WordPress.org language-pack approval.

= 0.9.2 =
* Added `wp wiwercy convert` for controlled Media Library batch processing over SSH.
* Added dry-run inspection, explicit attachment IDs, batch limits, continuation by attachment ID and confirmation before conversion.
* Reused the existing Safe Family Migration flow with PHP Imagick/GD; no external image process is launched.

= 0.9.1 =
* Removed JPEG XL conversion input selection and plugin-added JXL upload MIME handling.
* Retired saved JXL settings while preserving existing JXL attachments.
* Updated descriptions and diagnostics for Imagick/GD and five conversion input groups.
* Enqueued dashboard scripts and styles, removed the unclosed admin-wide output buffer and stopped changing other plugins' activation state.
* Switched the contributor slug to the WordPress.org account name and removed bundled translation catalogs from the directory package.
* Kept legacy JXL files visible in the read-only storage inventory as not converted.
* Removed obsolete directory screenshots that advertised retired inputs.

= 0.9.0 =
* Prepared WordPress.org distribution, licensing, Plugin Check CI and compatibility testing.
* Preserved safe migration, rollback and storage diagnostics.
