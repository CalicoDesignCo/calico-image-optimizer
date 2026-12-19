<?php
/**
 * Plugin Name: Calico Image Optimizer
 * Description: Local WebP and optional AVIF conversion, responsive delivery and reversible Media Library optimization.
 * Version: 1.2.0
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
require_once __DIR__.'/delivery.php';
require_once __DIR__.'/review.php';
require_once __DIR__.'/recovery.php';
require_once __DIR__.'/admin.php';
require_once __DIR__.'/bulk.php';

function settings() {
    return get_option('cio_settings', []) + [
        'quality'=>82, 'width'=>2560, 'auto'=>true, 'avif'=>false,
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
function queue($id) {
    if (frozen($id) || !in_array(get_post_mime_type($id), ['image/jpeg','image/png'], true)
        || get_post_meta($id,'_cio_excluded',true)) return;
    update_post_meta($id, '_cio_pending', wp_generate_uuid4());
    schedule();
}
add_filter('wp_generate_attachment_metadata', function($meta,$id) {
    if (settings()['auto'] && !empty($meta['file'])) queue($id);
    return $meta;
}, 100, 2);

function start_scan() {
    update_option('cio_scan', ['cursor'=>0,'count'=>0], false);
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
                if (!$id) delete_option('cio_scan');
            }
            if (!$id) break;
            $token = get_post_meta($id,'_cio_pending',true);
            $attempts = (int)get_post_meta($id,'_cio_attempts',true);
            update_post_meta($id,'_cio_attempts',$attempts+1);
            try {
                if ($attempts >= 2) throw new \RuntimeException('Interrupted twice. Check memory limits and retry.');
                if (!frozen($id) && get_post_type($id)==='attachment') {
                    with_image($id, function() use ($id) { optimize($id); });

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
                update_option('cio_scan',['cursor'=>$id,'count'=>$scan['count']+1],false);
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
