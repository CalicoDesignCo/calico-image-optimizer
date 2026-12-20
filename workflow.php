<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

function workflow_candidate($id) {
    if (!current_user_can('manage_options') || !current_user_can('edit_post',$id)
        || get_post_type($id)!=='attachment' || get_post_field('post_status',$id)!=='inherit'
        || !in_array(get_post_mime_type($id),['image/jpeg','image/png'],true)
        || frozen($id) || field($id,'pending') || field($id,'error')) return false;
    $r=field($id,'stage');
    if (empty($r['token']) || empty($r['files']) || !empty($r['errors'])) return false;
    return $r;
}

function workflow_list($mode,$cursor,$ceiling) {
    global $wpdb;
    if (!$ceiling) $ceiling=(int)$wpdb->get_var("SELECT MAX(ID) FROM $wpdb->posts WHERE post_type='attachment'");
    $meta=$mode==='crops' ? '_cio_result' : '_cio_stage';
    $ids=$wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM $wpdb->postmeta
        WHERE meta_key=%s AND post_id>%d AND post_id<=%d ORDER BY post_id LIMIT 60",$meta,$cursor,$ceiling));
    ensure(!$wpdb->last_error,'Unable to list previews.');
    $rows=[];
    if ($ids) update_meta_cache('post',$ids);
    foreach ($ids as $id) {
        if ($mode==='crops' && (!current_user_can('edit_post',$id) || !crop_sources($id))) continue;
        $r=$mode==='crops' ? crop_candidate($id) : workflow_candidate((int)$id);
        if ($r) $rows[]=['id'=>(int)$id,'token'=>$r['token']];
    }
    return ['rows'=>$rows,'cursor'=>count($ids)===60 ? (int)end($ids) : 0,'ceiling'=>$ceiling];
}

function workflow_apply($mode,$entries) {
    ensure(in_array($mode,['optimize','crops'],true) && is_array($entries) && $entries && count($entries)<=4,'Invalid selection.');
    $done=0;
    $failed=[];
    foreach ($entries as $entry) {
        $id=absint($entry['id'] ?? 0);
        $token=$entry['token'] ?? '';
        if (!$id || !is_string($token) || !preg_match('/^[a-f0-9]{24}$/D',$token) || !current_user_can('edit_post',$id)) continue;
        try {
            $done+=with_image($id,static function() use ($id,$mode,$token) {
                if ($mode==='crops') return prepare_crops($id,$token);
                $r=workflow_candidate($id);
                if (!$r || $r['token']!==$token) return 0;
                commit_preview($id,$r,'bulk');
                return 1;
            });
        } catch (\Throwable $e) { $failed[]=$id; }
    }
    if ($mode==='crops') invalidate();
    return compact('done','failed');
}

add_action('wp_ajax_cio_workflow',function() {
    if (!current_user_can('manage_options') || $_SERVER['REQUEST_METHOD']!=='POST') wp_send_json_error('Administrator access required.',403);
    check_ajax_referer('cio_workflow','nonce');
    try {
        $cmd=sanitize_key($_POST['cmd'] ?? '');
        if ($cmd==='progress') {
            $scan=get_option('cio_scan');
            $run=sanitize_key($_POST['run'] ?? '');
            if ($scan && $run && ($scan['run'] ?? '')===$run && !get_option('cio_lock')) tick();
            $s=stats();
            wp_send_json_success(['scan'=>$s['scan'],'pending'=>$s['pending'],'errors'=>$s['error'],
                'finished'=>$run && get_option('cio_finished')===$run]);
        }
        ensure(!get_option('cio_scan'),'Finish or stop the library scan first.');
        $mode=sanitize_key($_POST['mode'] ?? '');
        ensure(in_array($mode,['optimize','crops'],true),'Unknown action.');
        if ($cmd==='list') wp_send_json_success(workflow_list($mode,absint($_POST['cursor'] ?? 0),absint($_POST['ceiling'] ?? 0)));
        ensure($cmd==='apply' && ($_POST['confirmed'] ?? '')===$mode,'Confirmation required.');
        wp_send_json_success(workflow_apply($mode,json_decode(wp_unslash($_POST['entries'] ?? ''),true)));
    } catch (\Throwable $e) {
        wp_send_json_error($e instanceof \RuntimeException ? $e->getMessage() : 'Request failed. Refresh to check results.');
    }
});

function workflow_panel($s) {
    $scan=$s['scan'];
    $total=max(1,(int)($scan['total'] ?? $s['eligible']));
    $n=(int)($scan['count'] ?? 0);
    ?>
    <section id="cio-workflow" class="cio-head" data-endpoint="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
        data-nonce="<?php echo esc_attr(wp_create_nonce('cio_workflow')); ?>" data-run="<?php echo esc_attr($scan['run'] ?? ''); ?>">
        <?php if ($scan) { ?>
        <h2>Library scan</h2>
        <progress aria-label="Library scan" max="<?php echo $total; ?>" value="<?php echo $n; ?>"></progress>
        <p role="status"><?php echo "$n of $total processed"; ?></p>
        <p>Includes skipped images. You can leave this page and WordPress will continue in the background.</p>
        <?php } else { ?>
        <h2>Optimize the entire library</h2>
        <p>Across the entire library, including other pages and hidden search results. Lock images you want to leave out first. Only current, error-free previews with smaller copies qualify.</p>
        <div class="cio-buttons">
        <button type="button" class="button button-primary" data-work="optimize">Approve &amp; Optimize All Eligible Images</button>
        <button type="button" class="button" data-work="crops">Prepare Elementor thumbnails</button>
        <button type="button" class="button" data-halt hidden>Stop after batch</button></div>
        <p>Includes previously approved previews. Originals are kept. Prepare Elementor thumbnails to build separate WebP copies for already optimized images. Keep this tab open until the batch finishes.</p>
        <progress aria-label="Bulk optimization" hidden></progress><p role="status"></p>
        <?php } ?>
        <a href="<?php echo esc_url(bin_url(['view'=>'stage'])); ?>" data-results hidden>Refresh analyzed images</a>
    </section>
    <?php
}
