# Calico Image Optimizer 1.5.0

[Download the WordPress plugin ZIP](https://github.com/CalicoDesignCo/calico-image-optimizer/releases/latest/download/calico-image-optimizer.zip)

Requires WordPress 6.5+, PHP 7.4+ and local image processing. GPL-2.0-or-later.

Review local WebP or AVIF previews, lock attachments and choose which images to optimize. Originals are kept by default.

## Installation
Upload calico-image-optimizer.zip under Plugins > Add New, activate, then open Media > Image Optimizer. Use writable local uploads and GD or Imagick with WebP support. PHP ZipArchive is required for manual deletion and recovery. Test on staging first.

## Analyze and review
Analyze library or start with one card. New JPEG and PNG uploads are analyzed by default. Each WP-Cron batch processes up to four attachments. Watch the progress bar while the page is open. WordPress continues in the background if you leave. Processed counts include skips. Check Issues separately. Previews take extra disk space. Reanalysis replaces the previous preview and clears its review. It does not change the committed version. Discard removes a preview. Quality defaults to 82 and maximum width to 2560 px. Fine text uses at least 92. AVIF is optional for modern browsers.

Use Compare to inspect both versions at full size. Approve & Optimize applies the preview in one step. Select eligible images on one page for a smaller batch, or use Approve & Optimize All Eligible Images for the entire library, including previously approved previews and other pages regardless of filters. Lock exceptions first. Locks persist until unlocked. Queued, locked, excluded, failed and recovery items and images with no smaller copy are skipped. Keep the tab open during bulk optimization. Stop after batch preserves completed work.

## Image settings

Serve Optimized Images is on for new installations. Upgrades preserve the saved preference. Turn it off and save to serve available originals temporarily without losing optimized copies. Restore removed originals from a recovery ZIP first. Use originals on an individual card removes that image's optimized copies.

Automatically Optimize New Uploads is off by default. Turning it on also enables analysis. It applies to future eligible JPEG and PNG uploads only. Existing images, regenerated thumbnails and library scans remain manual. Save settings to apply changes. Optimization keeps originals. Check copies visually before manually removing originals.

## Bulk originals and recovery
In Media > Image Optimizer, use Find eligible images. This covers ALL pages regardless of search or filters. It requires committed versions with recovery inventories and skips locks, exclusions, queued work, issues, staged changes and removed originals. Version 1.1 commits qualify. Download recovery ZIP and keep it off site. Downloading never removes originals.

Select the saved bulk ZIP under Verify a saved ZIP. Choose Check for deletion. Inspect the matching list and size, confirm and choose Delete verified originals. Keep the browser tab open. Each attachment is independently verified against its saved version and backup, then processed. The plugin skips images locked or changed after verification. Stopping leaves completed operations in place. If interrupted, refresh and check the same ZIP again for remaining matches. Repeated failures pause the run. Keep the plugin active for old links and clear external caches.

For rollback, choose the same bulk ZIP and Check for rollback. Restore all matching attachments or one chosen attachment. No need to extract the download. It is an ordinary ZIP containing one separate recovery ZIP per image, also usable via that image's Rollback card after extraction. Preserve the unchanged bulk ZIP and WordPress database.

Requires HTTPS, JavaScript and PHP ZIP. The browser assembles one ZIP and uploads only one inner archive at a time. Each attachment backup including sizes must fit the server upload limit. Allow free space for downloads, independent backups and restoration. Browsers supporting the file save picker can stream to disk. Others need enough browser storage for the download. Very large libraries may require considerable time.

## Storage and recovery
Originals are never deleted on a schedule. To remove files from a committed attachment, expand Manual delete originals, download the recovery ZIP, keep it in secure independent storage and select the same unmodified ZIP for verification. Confirm the action. This individual option covers one image, including its replaced sizes and any unscaled source. Variants without a smaller replacement remain. The optimizer checks the archive, files, metadata, shared references and missing-file routing before removing originals. Edited attachments, offloaded files, missing PHP ZIP support, oversized backups or unsupported URL routing can prevent removal. Existing v1.0 copies must be analyzed, reviewed and committed again before manual deletion.

Rollback requires this site's attachment record and the exact matching recovery ZIP. Keep a full site backup too. Under Media > Image Optimizer > Rollback, unlock if needed, select the ZIP and choose Roll back deletion. The plugin restores the original bytes and WordPress attachment metadata. Your committed copies stay active. Use originals separately to stop serving them. Resolve any later edits, filename conflicts, disk errors or upload limits before retrying. Never delete the attachment to roll back.

Manual deletion promotes the smaller files to native WordPress media. Old local URLs depend on this plugin's redirects and missing requests reaching WordPress. Keep the plugin active, clear external caches and test direct links. Roll back before deactivation or migration. Saved links to a generated copy may stop working if that copy is later removed. Calico Page Cache is invalidated automatically.

## Elementor and cached pages

Use Prepare Elementor thumbnails to create smaller WebP copies of local custom crops for previously optimized images. Crops are separate cache files, outside the original-deletion inventory, backup ZIP and savings totals. New optimizations schedule preparation when crop metadata is present. Locked images are skipped. Existing Elementor crops are preserved.

With CSS backgrounds enabled, eligible Elementor slideshow URLs use approved copies. Loading priority preloads the first eligible slideshow image. Header logos can use smaller responsive sizes, including Calico navigation logo swaps. Clear existing page caches after upgrading and check a signed-out homepage. Calico Page Cache entries are filtered before storage.

## Compatibility
Only local JPEG and PNG uploads and registered sizes are analyzed. GIFs are skipped. Images over 50 megapixels are skipped by the encoder. Signed or transformed URLs, remote storage, JavaScript-injected markup, typed picture sources and third-party CSS may remain original. Elementor support covers local post, global and custom-frontend stylesheets and inline backgrounds. Avoid overlapping image rewriters. Keep generated cio- files in place. Do not remove them manually.

On sites supporting WordPress Abilities, administrator-only calico-images/stats and calico-images/optimize (analysis only) are available subject to client permissions. No deletion ability is exposed. Update checks contact api.github.com for CalicoDesignCo/calico-image-optimizer. No images are sent to GitHub. GitHub terms https://docs.github.com/en/site-policy/github-terms/github-terms-of-service and privacy https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

## Changelog
### 1.5.0
* Improve cache integration, Elementor slideshows and thumbnails, first-slide loading priority, and responsive header logos.

### 1.4.0
* Combine approval and optimization for individual previews, selections and library batches.
* Show delivery and automatic upload controls at the top of the dashboard. Preserve existing settings and originals.

### 1.3.0
* Add library-wide preview approval and separate approved-image commits, optional automatic commits for new uploads, and live progress for scans and queued work.

### 1.2.1
* Leave Elementor custom crops in elementor/thumbs/ untouched during analysis, conversion and recovery. Savings exclude these cached files.
* Retry thumbnail path errors from Issues and check the results under Last retry.

### 1.2.0
One library-wide recovery ZIP, verified bulk removal, selected or full rollback, progress and retry support.

### 1.1.0
Staged analysis, visual review, persistent locks, selected commits, manual original removal and verified recovery ZIP rollback.

### 1.0.0
Initial local build with reversible conversion, background processing, diagnostics and GitHub update support.
