<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

// Only 1.1+ commits carry the reviewed token and the inventory for safe deletion.
function bulk_candidate($id,$mode,$token='') {
    if (!current_user_can('manage_options') || !current_user_can('edit_post',$id)
        || get_post_type($id)!=='attachment' || get_post_status($id)==='trash'
        || field($id,'locked') || field($id,'excluded')) return false;
    $r=field($id,'result');
    if (empty($r['token']) || empty($r['reclaim']) || empty($r['items']) || !empty($r['errors'])
        || ($token!=='' && $token!==$r['token'])) return false;
    if ($mode==='rollback') {
        $journal=field($id,'recovery');
        if (!$journal || $journal['token']!==$r['token']) return false;
    } elseif (!current_user_can('delete_post',$id) || field($id,'recovery') || field($id,'pending')
        || field($id,'stage') || field($id,'error') || get_post_meta($id,'_wp_attachment_backup_sizes',true)
        || !in_array(get_post_mime_type($id),['image/jpeg','image/png'],true)) return false;
    return $r;
}

function bulk_list($cursor,$ceiling) {
    global $wpdb;
    if (!$ceiling) $ceiling=(int)$wpdb->get_var("SELECT MAX(ID) FROM $wpdb->posts WHERE post_type='attachment'");
    $ids=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT p.ID FROM $wpdb->posts p
        JOIN $wpdb->postmeta m ON m.post_id=p.ID WHERE p.post_type='attachment' AND p.post_status='inherit'
        AND m.meta_key='_cio_reclaim' AND p.ID>%d AND p.ID<=%d ORDER BY p.ID LIMIT 50",$cursor,$ceiling));
    ensure(!$wpdb->last_error,'Could not list reviewed attachments.');
    $rows=[];
    if ($ids) update_meta_cache('post',$ids);
    foreach ($ids as $id) {
        $r=bulk_candidate((int)$id,'delete');
        if ($r) $rows[]=['id'=>(int)$id,'token'=>$r['token'],'bytes'=>$r['reclaim']];
    }
    return ['rows'=>$rows,'cursor'=>count($ids)===50 ? (int)end($ids) : 0,'ceiling'=>$ceiling];
}

function bulk_check($mode,$entries) {
    ensure(is_array($entries) && count($entries)>0 && count($entries)<=40,'Invalid recovery inventory.');
    $rows=[];
    foreach ($entries as $entry) {
        $id=absint($entry['id'] ?? 0);
        $token=$entry['token'] ?? '';
        ensure($id && is_string($token) && preg_match('/^[a-f0-9]{24}$/D',$token),'Invalid version.');
        $r=bulk_candidate($id,$mode,$token);
        if (!$r) continue;
        ensure(in_array($entry['digest'] ?? '',(array)field($id,'archive_hash'),true),"Backup verification failed for #$id.");
        $routes=[];
        if ($mode==='delete') {
            foreach (archive_items($r) as $rel=>$item) {
                $routes[]=add_query_arg('cio_probe',wp_create_nonce('cio_route_'.$token),public_file(probe_path($rel,$token)));
            }
        }
        $rows[]=['id'=>$id,'title'=>wp_strip_all_tags(get_the_title($id)),'bytes'=>$r['reclaim'],
            'routes'=>array_values(array_unique($routes))];
    }
    return $rows;
}

function bulk_apply($id,$token,$mode,$path) {
    ensure(in_array($mode,['delete','rollback'],true) && preg_match('/^[a-f0-9]{24}$/D',$token),'Invalid operation.');
    return with_image($id,static function() use ($id,$token,$mode,$path) {
        // The scan, download and confirmation may have been hours apart.
        $r=bulk_candidate($id,$mode,$token);
        if (!$r) return ['skipped'=>true];
        if ($mode==='delete') manual_delete($id,$token,$path);
        else recover($id,$token,$path);
        return ['skipped'=>false,'bytes'=>$r['reclaim']];
    });
}

add_action('wp_ajax_cio_library',function() {
    if (!current_user_can('manage_options') || $_SERVER['REQUEST_METHOD']!=='POST') wp_send_json_error('Administrator access required.',403);
    check_ajax_referer('cio_library','nonce');
    try {
        ensure(class_exists('ZipArchive'),'Enable PHP ZIP to manage backups.');
        $cmd=sanitize_key($_POST['cmd'] ?? '');
        $id=absint($_POST['id'] ?? 0);
        $token=sanitize_key($_POST['token'] ?? '');
        $mode=sanitize_key($_POST['mode'] ?? '');
        if ($cmd==='list') {
            $out=bulk_list(absint($_POST['cursor'] ?? 0),absint($_POST['ceiling'] ?? 0));
        } elseif ($cmd==='export') {
            authorize($id);
            $temp=with_image($id,static function() use ($id,$token) {
                ensure($token && bulk_candidate($id,'delete',$token),'Image eligibility changed. Refresh the list.');
                return export_zip($id,$token);
            });
            try {
                nocache_headers();
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="calico-'.$id.'-'.$token.'.zip"');
                header('Content-Length: '.filesize($temp));
                header('X-Calico-Digest: '.hash_file('sha256',$temp));
                readfile($temp);
            } finally { wp_delete_file($temp); }
            exit;
        } elseif ($cmd==='check' && in_array($mode,['delete','rollback'],true)) {
            $out=bulk_check($mode,json_decode(wp_unslash($_POST['entries'] ?? ''),true));
        } elseif ($cmd==='apply') {
            $path=$_FILES['archive']['tmp_name'] ?? '';
            ensure($path && is_uploaded_file($path) && empty($_FILES['archive']['error']),'Upload failed. Check upload limits.');
            ensure($id && ($_POST['confirmed'] ?? '')===$mode && wp_verify_nonce(sanitize_text_field($_POST['approval'] ?? ''),'cio_library_'.$mode),'Confirmation required.');
            $out=bulk_apply($id,$token,$mode,$path);
        } else throw new \RuntimeException('Unknown recovery operation.');
        wp_send_json_success($out);
    } catch (\Throwable $e) {
        wp_send_json_error($e instanceof \RuntimeException ? $e->getMessage() : 'Request failed. Check server logs and refresh to confirm image status.');
    }
});

function bulk_panel() {
    ?>
    <section id="cio-library" data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
        data-nonce="<?php echo esc_attr(wp_create_nonce('cio_library')); ?>"
        data-delete="<?php echo esc_attr(wp_create_nonce('cio_library_delete')); ?>"
        data-rollback="<?php echo esc_attr(wp_create_nonce('cio_library_rollback')); ?>">
        <div class="cio-line"><h2>Bulk originals &amp; recovery</h2><button type="button" class="button" data-scan>Find eligible images</button></div>
        <p>Across all pages and filters. Includes bulk and automatic optimizations. Only optimized versions with recovery data qualify. Locked, excluded, queued and newly staged images are skipped.</p>
        <?php if (!class_exists('ZipArchive')) echo '<p class="cio-warning">PHP ZIP is required for backup and recovery.</p>'; ?>
        <div class="cio-split">
          <div><strong>1. Save one recovery ZIP</strong>
            <p data-summary>Find images to see how much space you can reclaim.</p>
            <button type="button" class="button button-primary" data-export disabled>Download recovery ZIP</button>
          </div>
          <div><strong>2. Verify a saved ZIP</strong>
            <p>Choose the original, unopened bulk ZIP. Keep a safe copy off this site for rollback.</p>
            <input type="file" data-file accept=".zip" aria-label="Bulk recovery ZIP">
            <div class="cio-buttons"><button type="button" class="button" data-mode="delete">Check for deletion</button>
            <button type="button" class="button" data-mode="rollback">Check for rollback</button></div>
          </div>
        </div>
        <div data-plan hidden>
          <p data-count></p>
          <label data-pick>Restore <select aria-label="Images to roll back"></select></label>
          <details><summary>View matching images</summary><ol></ol></details>
          <p data-warning></p>
          <label><input type="checkbox" data-confirm> <span data-label></span></label>
          <button type="button" class="button" data-apply disabled></button>
        </div>
        <progress hidden value="0" max="1"></progress>
        <p role="status" data-status aria-live="polite"></p>
        <button type="button" class="button" data-stop hidden>Stop after current image</button>
        <a href="<?php echo esc_url(bin_url()); ?>" hidden data-refresh>Refresh media bin and totals</a>
        <noscript>Enable JavaScript for bulk backup and recovery.</noscript>
    </section>
    <?php
}
