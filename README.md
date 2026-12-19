# Calico Image Optimizer 1.2.0

[Download the WordPress plugin ZIP](https://github.com/CalicoDesignCo/calico-image-optimizer/releases/latest/download/calico-image-optimizer.zip)

Requires WordPress 6.5+, PHP 7.4+ and local image processing. GPL-2.0-or-later.

Review local WebP or AVIF previews, lock attachments and decide what to commit. Originals are kept by default.

## Installation
Upload calico-image-optimizer.zip under Plugins > Add New, activate, then open Media > Image Optimizer. Use writable local uploads and GD or Imagick with WebP support. PHP ZipArchive is required for manual deletion and recovery. Test on staging first.

## Analyze and review
Analyze library or start with one card. New JPEG and PNG uploads are analyzed by default. Each WP-Cron batch processes up to four attachments. Refresh to check progress or run a batch manually. Previews take extra disk space. Reanalysis replaces the previous preview and clears its review. It does not change the committed version. Discard removes a preview. Quality defaults to 82 and maximum width to 2560 px. Fine text uses at least 92. AVIF is optional for modern browsers.

Compare the original and preview. Click to inspect at full size. Mark the current version visually checked. Commit individually or select reviewed images on the current page. Committing keeps all originals indefinitely. Use originals removes committed copies and returns to original delivery. A lock persists across scans and reloads until explicitly unlocked. Locks cover this plugin, not edits or deletions by WordPress or other tools.

## Bulk originals and recovery
In Media > Image Optimizer, use Find eligible images. This covers ALL pages regardless of search or filters. It requires committed versions with recovery inventories and skips locks, exclusions, queued work, issues, staged changes and removed originals. Version 1.1 commits qualify. Download recovery ZIP and keep it off site. Downloading never removes originals.

Select the saved bulk ZIP under Verify a saved ZIP. Choose Check for deletion. Inspect the matching list and size, confirm and choose Delete verified originals. Keep the browser tab open. Each attachment is independently verified against its saved version and backup, then processed. The plugin skips images locked or changed after verification. Stopping leaves completed operations in place. If interrupted, refresh and check the same ZIP again for remaining matches. Repeated failures pause the run. Keep the plugin active for old links and clear external caches.

For rollback, choose the same bulk ZIP and Check for rollback. Restore all matching attachments or one chosen attachment. No need to extract the download. It is an ordinary ZIP containing one separate recovery ZIP per image, also usable via that image's Rollback card after extraction. Preserve the unchanged bulk ZIP and WordPress database.

Requires HTTPS, JavaScript and PHP ZIP. The browser assembles one ZIP and uploads only one inner archive at a time. Each attachment backup including sizes must fit the server upload limit. Allow free space for downloads, independent backups and restoration. Browsers supporting the file save picker can stream to disk. Others need enough browser storage for the download. Very large libraries may require considerable time.

## Storage and recovery
Originals are never deleted on a schedule. To remove files from a committed attachment, expand Manual delete originals, download the recovery ZIP, keep it in secure independent storage and select the same unmodified ZIP for verification. Confirm the action. This individual option covers one image, including its replaced sizes and any unscaled source. Variants without a smaller replacement remain. The optimizer checks the archive, files, metadata, shared references and missing-file routing before removing originals. Edited attachments, offloaded files, missing PHP ZIP support, oversized backups or unsupported URL routing can prevent removal. Existing v1.0 copies must be analyzed, reviewed and committed again before manual deletion.

Rollback requires this site's attachment record and the exact matching recovery ZIP. Keep a full site backup too. Under Media > Image Optimizer > Rollback, unlock if needed, select the ZIP and choose Roll back deletion. The plugin restores the original bytes and WordPress attachment metadata. Your committed copies stay active. Use originals separately to stop serving them. Resolve any later edits, filename conflicts, disk errors or upload limits before retrying. Never delete the attachment to roll back.

Manual deletion promotes the smaller files to native WordPress media. Old local URLs depend on this plugin's redirects and missing requests reaching WordPress. Keep the plugin active, clear external caches and test direct links. Roll back before deactivation or migration. Saved links to a generated copy may stop working if that copy is later removed. Calico Page Cache is invalidated automatically.

## Compatibility
Only local JPEG and PNG uploads and registered sizes are analyzed. GIFs are skipped. Images over 50 megapixels are skipped by the encoder. Signed or transformed URLs, remote storage, JavaScript-injected markup, typed picture sources and third-party CSS may remain original. Elementor support covers local post, global and custom-frontend stylesheets and inline backgrounds. Avoid overlapping image rewriters. Keep generated cio- files in place. Do not remove them manually.

On sites supporting WordPress Abilities, administrator-only calico-images/stats and calico-images/optimize (analysis only) are available subject to client permissions. No deletion ability is exposed. Update checks contact api.github.com for CalicoDesignCo/calico-image-optimizer. No images are sent to GitHub. GitHub terms https://docs.github.com/en/site-policy/github-terms/github-terms-of-service and privacy https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

## Changelog
### 1.2.0
One library-wide recovery ZIP, verified bulk removal, selected or full rollback, progress and retry support.

### 1.1.0
Staged analysis, visual review, persistent locks, selected commits, manual original removal and verified recovery ZIP rollback.

### 1.0.0
Initial local build with reversible conversion, background processing, diagnostics and GitHub update support.

