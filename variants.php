<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

// These derivatives are disposable. Never mix them with originals or ZIP inventories.
function crop_sources($id) {
    $meta=wp_get_attachment_metadata($id,true);
    if (is_link(disk('elementor/thumbs')) || is_link(disk('elementor'))) return [];
    $stem=pathinfo($meta['file'] ?? '',PATHINFO_FILENAME);
    if (!$stem || !preg_match('~^[\pL\pN _.-]+$~uD',$stem) || strpos($stem,'..')!==false) return [];
    $prefix='elementor/thumbs/'.$stem.'-';
    $valid=static function($path) use ($prefix) {
        return is_string($path) && strpos($path,$prefix)===0 &&
            preg_match('~^[a-z0-9]{24,64}\.(?:jpe?g|png)$~iD',substr($path,strlen($prefix)));
    };
    $paths=[];
    foreach ($meta['sizes'] ?? [] as $key=>$size) {
        if (preg_match('~^elementor_custom_[0-9]+x[0-9]+$~D',$key) && $valid($size['file'] ?? null))
            $paths[$size['file']]=true;
    }
    // Elementor may retain several hashes for the same size, only the latest in metadata.
    if ($paths) {
        $folder=disk('elementor/thumbs/');
        $root=realpath(disk(''));
        if ($root && realpath($folder)=== $root.DIRECTORY_SEPARATOR.'elementor'.DIRECTORY_SEPARATOR.'thumbs') {
            foreach (glob($folder.$stem.'-*',GLOB_NOSORT) ?: [] as $path) {
                $rel='elementor/thumbs/'.basename($path);
                if ($valid($rel)) $paths[$rel]=true;
                if (count($paths)>=24) break;
            }
        }
    }
    return array_keys($paths);
}

function crop_candidate($id) {
    if (frozen($id) || field($id,'pending') || field($id,'error') || field($id,'stage')
        || get_post_type($id)!=='attachment' || get_post_field('post_status',$id)!=='inherit') return false;
    $r=field($id,'result');
    if (empty($r['token']) || ($r['main'] ?? '')!==get_post_meta($id,'_wp_attached_file',true)) return false;
    return $r;
}
function clear_crops($id,$keep=[]) {
    $remove=[];
    foreach ((array)field($id,'crops') as $rel=>$name) {
        if (!is_string($name) || !preg_match('~^calico-images/[a-f0-9]{2}/[a-f0-9]{64}\.webp$~D',$name)
            || ($keep[$rel] ?? '')===$name) continue;
        $key='cio_crop_'.hash('sha256',$rel);
        $old=get_option($key);
        if (($old['id'] ?? 0)==$id && ($old['to'] ?? '')===$name) delete_option($key);
        $remove[]=$name;
    }
    remove_copies($remove);
    if (!$keep) delete_post_meta($id,'_cio_crops');
}
function prepare_crops($id,$token) {
    $r=crop_candidate($id);
    if (!$r || $r['token']!==$token) return 0;
    $main=source_file($r['main']);
    if (!$main || hash_file('sha256',$main)!==($r['items'][$r['main']]['hash'] ?? '')) return 0;
    $keep=[];
    if (is_link(disk('calico-images'))) return 0;
    foreach (crop_sources($id) as $rel) {
        $src=source_file($rel);
        if (!$src || is_link(disk($rel)) || !is_readable($src) || filesize($src)>16000000) continue;
        $info=wp_getimagesize($src);
        if (!$info || !in_array($info['mime'],['image/jpeg','image/png'],true) || $info[0]*$info[1]>12000000) continue;
        if ($info['mime']==='image/png' && strpos((string)file_get_contents($src,false,null,0,4096),'acTL')!==false) continue;
        $key='cio_crop_'.hash('sha256',$rel);
        $old=get_option($key);
        if ($old && $old['id']!=$id) continue;
        $to=subpath(hash('sha256',$id.'|'.$token.'|'.key_for($rel,$src)),'webp');
        if (is_link(dirname(disk($to))) || is_link(disk($to))) continue;
        if (!is_file(disk($to)) && encode($src,disk($to),'webp',$r['quality'],$info[0])<=0) continue;
        if (filesize(disk($to))>=filesize($src)) continue;
        $keep[$rel]=$to;
        update_option($key,['id'=>(int)$id,'to'=>$to,'mtime'=>filemtime($src),'size'=>filesize($src)],false);
    }
    clear_crops($id,$keep);
    if ($keep) store_field($id,'crops',$keep);
    return count($keep);
}
function crop_refresh($id) {
    $r=crop_candidate($id);
    if (!$r || !crop_sources($id)) return;
    try {
        with_image($id,static function() use ($id,$r) { prepare_crops($id,$r['token']); });
    } catch (\Throwable $e) {
        // Background derivatives are optional. Always retain the original URL on failure.
        return;
    }
    invalidate();
}
add_action('cio_refresh_crops',__NAMESPACE__.'\crop_refresh');
add_filter('wp_update_attachment_metadata',static function($meta,$id) {
    if (!empty($meta['sizes']) && field($id,'result') && !frozen($id)
        && $meta['sizes']!==(wp_get_attachment_metadata($id,true)['sizes'] ?? [])) {
        foreach ($meta['sizes'] as $key=>$size) {
            if (strpos($key,'elementor_custom_')===0 && !wp_next_scheduled('cio_refresh_crops',[$id])) {
                wp_schedule_single_event(time()+30,'cio_refresh_crops',[$id]);
                break;
            }
        }
    }
    return $meta;
},100,2);
