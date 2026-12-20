<?php
/**
 * Plugin Name: Calico Image Optimizer
 * Description: Local WebP and optional AVIF conversion, responsive delivery and reversible Media Library optimization.
 * Version: 1.5.0
 * Author: Calico Design Co.
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Update URI: https://github.com/CalicoDesignCo/calico-image-optimizer
 * License: GPL-2.0-or-later
 */
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

require_once __DIR__.'/updater.php';
Updater::register(__FILE__);
require_once __DIR__.'/engine.php';
require_once __DIR__.'/variants.php';
require_once __DIR__.'/delivery.php';
require_once __DIR__.'/review.php';
require_once __DIR__.'/recovery.php';
require_once __DIR__.'/workflow.php';
require_once __DIR__.'/admin.php';
require_once __DIR__.'/bulk.php';

function settings() {
    return get_option('cio_settings', []) + [
        'quality'=>82, 'width'=>2560, 'auto'=>true, 'auto_commit'=>false, 'avif'=>false,
        'serve'=>true, 'backgrounds'=>true, 'loading'=>true
    ];
}

function invalidate() {
    update_option('cio_generation', wp_generate_uuid4(), true);
    if (function_exists('Calico\PageCache\clear_cache')) {
        \Calico\PageCache\clear_cache();
    }
    do_action('calico_images_changed');
}

function schedule() {
    if (!wp_next_scheduled('cio_tick')) {
        wp_schedule_single_event(time()+15, 'cio_tick');
    }
}
function queue($id,$new_upload=false) {
    if (frozen($id) || !in_array(get_post_mime_type($id), ['image/jpeg','image/png'], true)
        || get_post_meta($id,'_cio_excluded',true)) return;
    update_post_meta($id, '_cio_pending', ($new_upload ? 'upload-' : '').wp_generate_uuid4());
    schedule();
}
// New attachments only. Regenerating sizes on existing media never grants approval.
add_action('add_attachment',function($id) {
    $o=settings();
    if ($o['auto'] && $o['auto_commit'] && in_array(get_post_mime_type($id),['image/jpeg','image/png'],true))
        add_post_meta($id,'_cio_new_upload',time(),true);
});
add_filter('wp_generate_attachment_metadata', function($meta,$id,$context='') {
    $when=field($id,'new_upload');
    if ($when) delete_post_meta($id,'_cio_new_upload');
    $o=settings();
    if ($o['auto'] && !empty($meta['file']))
        queue($id,$context==='create' && $when && $when>=time()-3600 && $o['auto_commit']);
    return $meta;
}, 100, 3);

function start_scan() {
    global $wpdb;
    $row=$wpdb->get_row("SELECT COUNT(*) AS total, MAX(ID) AS ceiling FROM $wpdb->posts WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png')");
    update_option('cio_scan', ['cursor'=>0,'count'=>0,'total'=>(int)$row->total,'ceiling'=>(int)$row->ceiling,'run'=>wp_generate_uuid4()], false);
    schedule();
}
function next_id($after) {
    global $wpdb;
    return (int)$wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM $wpdb->posts WHERE ID > %d AND post_type='attachment' AND post_status='inherit'
         AND post_mime_type IN ('image/jpeg','image/png') ORDER BY ID LIMIT 1", $after));
}
function pending() {
    global $wpdb;
    return (int)$wpdb->get_var("SELECT post_id FROM $wpdb->postmeta WHERE meta_key='_cio_pending' ORDER BY meta_id LIMIT 1");
}

function retryable_path_error($id) {
    return field($id,'error')==='Unsupported thumbnail path.' && !frozen($id)
        && !field($id,'stage') && !field($id,'result') && !field($id,'reviewed')
        && get_post_field('post_status',$id)==='inherit' && get_post_type($id)==='attachment'
        && in_array(get_post_mime_type($id),['image/jpeg','image/png'],true);
}
function path_error_ids() {
    global $wpdb;
    $ids=$wpdb->get_col("SELECT DISTINCT post_id FROM $wpdb->postmeta
        WHERE meta_key='_cio_error' AND meta_value='Unsupported thumbnail path.' ORDER BY post_id");
    if ($ids) update_meta_cache('post',$ids);
    return array_values(array_filter(array_map('intval',$ids),static function($id) {
        return retryable_path_error($id) && !field($id,'pending') && current_user_can('edit_post',$id);
    }));
}
function retry_paths($token) {
    $ids=path_error_ids();
    ensure($ids && !get_option('cio_scan') && hash_equals(hash('sha256',implode(',',$ids)),$token),
        'The issue list changed or a scan is running. Refresh Issues first.');
    $queued=[];
    foreach ($ids as $id) {
        if (add_post_meta($id,'_cio_pending','path-'.wp_generate_uuid4(),true)) $queued[]=$id;
    }
    if ($queued) {
        update_option('cio_last_retry',$queued,false);
        schedule();
    }
    return count($queued);
}

function tick() {
    // A watchdog retries interrupted work. An option lock serializes cron and manual runs.
    $lock = get_option('cio_lock');
    if ($lock && (int)$lock < time()-600) delete_option('cio_lock');
    if (!add_option('cio_lock',time(),'',false)) { schedule(); return; }
    wp_schedule_single_event(time()+660, 'cio_watchdog');
    $start = microtime(true);
    try {
        for ($i=0; $i<4 && microtime(true)-$start<8; $i++) {
            $scan = get_option('cio_scan');
            $id = pending();
            $bulk = !$id && $scan;
            if ($bulk) {
                $id = next_id($scan['cursor']);
                if (!$id || $id>($scan['ceiling'] ?? PHP_INT_MAX)) {
                    if (!empty($scan['run'])) update_option('cio_finished',$scan['run'],false);
                    delete_option('cio_scan');
                    break;
                }
            }
            if (!$id) break;
            $token = get_post_meta($id,'_cio_pending',true);
            $attempts = (int)get_post_meta($id,'_cio_attempts',true);
            update_post_meta($id,'_cio_attempts',$attempts+1);
            try {
                if ($attempts >= 2) throw new \RuntimeException('Interrupted twice. Check memory limits and retry.');
                if (!frozen($id) && get_post_type($id)==='attachment') {
                    with_image($id, function() use ($id,$token) {
                        if (strpos((string)$token,'path-')===0 &&
                            (field($id,'pending')!==$token || !retryable_path_error($id))) return;
                        if ($token && field($id,'pending')!==$token) return;
                        $fresh=strpos((string)$token,'upload-')===0 && !field($id,'stage') && !field($id,'result');
                        optimize($id);
                        $o=settings();
                        if ($fresh && $o['auto'] && $o['auto_commit'] && field($id,'pending')===$token
                            && get_post_field('post_status',$id)==='inherit' && !frozen($id) && !field($id,'error')) {
                            $r=field($id,'stage');
                            if (!empty($r['files']) && delete_post_meta($id,'_cio_pending',$token))
                                commit_preview($id,$r,'automatic');
                        }
                    });

                }
            } catch (\Throwable $e) {
                update_post_meta($id,'_cio_error', $e instanceof \RuntimeException ? $e->getMessage() : 'Encoder failed. Check server logs.');
            }
            delete_post_meta($id,'_cio_attempts');
            if ($token) delete_post_meta($id,'_cio_pending',$token);
            if ($bulk) {
                wp_cache_delete('cio_scan','options');
            }
            if ($bulk && get_option('cio_scan') === $scan) {
                $scan['cursor']=$id;
                $scan['count']++;
                update_option('cio_scan',$scan,false);
            }
        }
    } finally {
        delete_option('cio_lock');
        wp_clear_scheduled_hook('cio_watchdog');
        if (pending() || get_option('cio_scan')) schedule();
    }
}
add_action('cio_tick',__NAMESPACE__.'\tick');
add_action('cio_watchdog',__NAMESPACE__.'\tick');
add_action('delete_attachment',function($id) {
    forget_attachment($id);
});
register_activation_hook(__FILE__,function() {
    invalidate();
    if (pending() || get_option('cio_scan')) schedule();
});
register_deactivation_hook(__FILE__,function() {
    wp_clear_scheduled_hook('cio_tick');
    wp_clear_scheduled_hook('cio_watchdog');
    invalidate();
});
