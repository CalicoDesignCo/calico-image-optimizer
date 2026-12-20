<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

// Old image URLs can reach WordPress only on hosts that forward missing image requests.
function probe_path($rel,$token) {
    $dir=dirname($rel);
    return ($dir==='.' ? '' : $dir.'/').'cio-test-'.$token.'.'.pathinfo($rel,PATHINFO_EXTENSION);
}
function probe_key($path) {
    return 'cio_route_'.hash('sha256',$path);
}
add_action('init',function() {
    $path=wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? ''),PHP_URL_PATH);
    if (!$path || !preg_match('/\.(?:jpe?g|png)$/iD',$path)) return;
    $rel=relative_url($path);
    if (!$rel || strpos($rel,'..')!==false || strpos($rel,"\0")!==false || file_exists(disk($rel))) return;
    if (preg_match('~(?:^|/)cio-test-([0-9a-f]{24})\.(?:jpe?g|png)$~iD',$rel,$m)) {
        if (!is_user_logged_in() || !current_user_can('manage_options') ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['cio_probe'] ?? '')),'cio_route_'.$m[1])) return;
        set_transient(probe_key($rel),get_current_user_id(),300);
        nocache_headers();
        wp_send_json_success($m[1]);
    }
    $map=get_option(map_key($rel));
    if (!empty($map['permanent']) && ($url=mapped_url($rel,$map))) {
        nocache_headers();
        if (wp_safe_redirect($url,302,'Calico Image Optimizer')) exit;
    }
},1);

function archive_items($r) {
    return array_filter($r['items'],static function($item){ return !empty($item['to']); });
}
function recovery_ready($id,$token) {
    $r=field($id,'result');
    ensure(!frozen($id) && !field($id,'stage') && !field($id,'pending') &&
        !empty($r['reclaim']) && $r['token']===$token,'Approve and optimize the current version first.');
    ensure(class_exists('ZipArchive'),'Enable the PHP ZIP extension for recovery.');
    ensure(!get_post_meta($id,'_wp_attachment_backup_sizes',true),'WordPress edit backups are present. Keep these originals.');
    validate_image($id,$r);
    return $r;
}
function export_zip($id,$token) {
    $r=recovery_ready($id,$token);
    $temp=tempnam(sys_get_temp_dir(),'cio-');
    ensure($temp,'Cannot create a temporary backup.');
    try {
        $zip=new \ZipArchive();
        ensure($zip->open($temp,\ZipArchive::OVERWRITE|\ZipArchive::CREATE)===true,'Cannot create ZIP.');
        foreach (archive_items($r) as $rel=>$item) {
            ensure($zip->addFile(disk($rel),'originals/'.$rel),'Cannot add original to backup.');
        }
        $zip->addFromString('attachment.json',wp_json_encode(['id'=>$id,'token'=>$token,'mime'=>get_post_mime_type($id),
            'metadata'=>wp_get_attachment_metadata($id,true),'items'=>archive_items($r)],JSON_PRETTY_PRINT));
        $closed=$zip->close();
        clearstatcache(true,$temp);
        ensure($closed && filesize($temp)>0,'Backup could not be completed.');
        ensure(filesize($temp)<=wp_max_upload_size(),'Backup exceeds the upload limit. Raise the limit before deleting.');
        // Multiple downloads of this exact version are valid. Store hashes, never trust paths from a ZIP.
        $hashes=(array)(field($id,'archive_hash') ?: []);
        $hashes[]=hash_file('sha256',$temp);
        store_field($id,'archive_hash',array_values(array_unique($hashes)));
        return $temp;
    } catch (\Throwable $e) {
        wp_delete_file($temp);
        throw $e;
    }
}
function verify_zip($id,$r,$path) {
    ensure(class_exists('ZipArchive') && is_file($path) &&
        in_array(hash_file('sha256',$path),(array)field($id,'archive_hash'),true),'Select the unmodified recovery ZIP for this exact image and version.');
    $zip=new \ZipArchive();
    ensure($zip->open($path,\ZipArchive::CHECKCONS)===true,'Cannot open recovery ZIP.');
    foreach (archive_items($r) as $rel=>$item) {
        $stream=$zip->getStream('originals/'.$rel);
        ensure($stream,'Backup entry missing.');
        $hash=hash_init('sha256');
        $size=hash_update_stream($hash,$stream);
        fclose($stream);
        ensure($size===$item['size'] && hash_final($hash)===$item['hash'],'Backup failed integrity check.');
    }
    return $zip;
}

function set_attachment($id,$meta,$mime) {
    update_post_meta($id,'_wp_attached_file',wp_slash($meta['file']));
    update_post_meta($id,'_wp_attachment_metadata',wp_slash($meta));
    $post=wp_update_post(['ID'=>$id,'post_mime_type'=>$mime],true);
    clean_post_cache($id);
    ensure(!is_wp_error($post) && get_post_mime_type($id)===$mime &&
        get_post_meta($id,'_wp_attached_file',true)===$meta['file'] && wp_get_attachment_metadata($id,true)===$meta,
        'Attachment metadata could not be updated. Use recovery.');
}
function native_meta($r,$meta) {
    $full=$r['items'][$r['main']];
    $folder=dirname($r['main'])==='.' ? '' : dirname($r['main']).'/';
    $meta['file']=$full['to'];
    $meta['width']=$full['width'];
    $meta['height']=$full['height'];
    $meta['filesize']=$full['bytes'];
    unset($meta['original_image']);
    foreach (array_keys($meta['sizes'] ?? []) as $key) {
        $item=$r['items'][$folder.$meta['sizes'][$key]['file']] ?? [];
        if (empty($item['to'])) continue;
        $meta['sizes'][$key]=array_merge($meta['sizes'][$key],[
            'file'=>wp_basename($item['to']),'width'=>$item['width'],'height'=>$item['height'],
            'mime-type'=>$item['mime'],'filesize'=>$item['bytes']
        ]);
    }
    return $meta;
}

function check_ownership($id,$r) {
    global $wpdb;
    $base=wp_get_upload_dir()['baseurl'];
    ensure(wp_parse_url($base,PHP_URL_HOST)===wp_parse_url(home_url(),PHP_URL_HOST)
        && wp_get_attachment_url($id)===$base.'/'.$r['main'],'Offloaded or filtered URLs require original retention.');
    foreach (archive_items($r) as $rel=>$item) {
        $file=disk($rel);
        ensure(wp_normalize_path(realpath($file))===wp_normalize_path($file)
            && is_writable(dirname($file)) && is_writable($file),'Only writable, local files are supported.');
        $like='%'.$wpdb->esc_like(wp_basename($rel)).'%';
        $others=$wpdb->get_results($wpdb->prepare("SELECT post_id,meta_value FROM $wpdb->postmeta
            WHERE post_id<>%d AND meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_wp_attachment_backup_sizes')
            AND meta_value LIKE %s",$id,$like));
        ensure(!$wpdb->last_error,'Unable to verify file ownership.');
        foreach ($others as $other) {
            $path=get_post_meta($other->post_id,'_wp_attached_file',true);
            ensure(dirname((string)$path)!==dirname($rel) || ($path!==$rel &&
                strpos($other->meta_value,'"'.wp_basename($rel).'"')===false),'Another attachment references this file. Keep originals.');
        }
        ensure((int)get_transient(probe_key(probe_path($rel,$r['token'])))===get_current_user_id(),
            'The old URL test failed or expired. Keep originals until missing image requests reach WordPress.');
    }
}

// Restore from a fixed server-side inventory. Never extract arbitrary archive paths.
function rollback($id,$zip) {
    $journal=field($id,'recovery');
    $r=field($id,'result');
    ensure($journal && !field($id,'locked'),'No unlocked recovery available.');
    $meta=wp_get_attachment_metadata($id,true);
    ensure($meta===$journal['old'] || $meta===$journal['new'],'The attachment was edited after conversion. Resolve the conflict first.');
    foreach (archive_items($r) as $rel=>$item) {
        $file=disk($rel);
        ensure(!is_link($file) && wp_normalize_path(realpath(dirname($file)))===wp_normalize_path(dirname($file)),
            'Restore directory is missing or changed.');
        if (file_exists($file)) {
            ensure(hash_file('sha256',$file)===$item['hash'],'A different file now occupies an original path. Nothing will be overwritten.');
            continue;
        }
        $stream=$zip->getStream('originals/'.$rel);
        ensure($stream,'Recovery file not found.');
        $temp=dirname($file).'/.cio-'.wp_generate_uuid4().'.tmp';
        $out=@fopen($temp,'xb');
        ensure($out,'Could not write original. Check free space and permissions.');
        try {
            $written=stream_copy_to_stream($stream,$out);
        } finally { fclose($stream); fclose($out); }
        if ($written!==$item['size'] || hash_file('sha256',$temp)!==$item['hash']
            || file_exists($file) || !@rename($temp,$file)) {
            wp_delete_file($temp);
            throw new \RuntimeException('Restored file verification failed. Free space and retry.');
        }
        touch($file,$item['mtime']);
        clearstatcache(true,$file);
    }
    set_attachment($id,$journal['old'],$journal['mime']);
    map_result($id,$r);
    store_field($id,'retained',$r['source']);
    store_field($id,'reclaim',$r['reclaim']);
    delete_post_meta($id,'_cio_recovered');
    delete_post_meta($id,'_cio_recovery');
    invalidate();
}
function manual_delete($id,$token,$path) {
    $r=recovery_ready($id,$token);
    $zip=verify_zip($id,$r,$path);
    check_ownership($id,$r);
    $old=wp_get_attachment_metadata($id,true);
    $new=native_meta($r,$old);
    $mime=get_post_mime_type($id);
    $journal=compact('old','new','mime','token');
    ensure(metadata_key($id)===$r['stamp'],'Attachment changed before deletion. Reanalyze.');
    store_field($id,'recovery',$journal);
    try {
        map_result($id,$r,true);
        set_attachment($id,$new,$r['items'][$r['main']]['mime']);
        foreach (archive_items($r) as $rel=>$item) {
            $file=disk($rel);
            ensure(!is_link($file) && hash_file('sha256',$file)===$item['hash'] &&
                hash_file('sha256',disk($item['to']))===$item['digest'],'Files changed before removal.');
            wp_delete_file_from_directory($file,wp_get_upload_dir()['basedir']);
            clearstatcache(true,$file);
            ensure(!file_exists($file),'Could not remove a file. Check permissions.');
        }
        store_field($id,'retained',$r['source']-$r['reclaim']);
        store_field($id,'recovered',$r['reclaim']);
        delete_post_meta($id,'_cio_reclaim');
        invalidate();
    } catch (\Throwable $e) {
        rollback($id,$zip);
        throw new \RuntimeException('Deletion stopped and rolled back. '.$e->getMessage());
    } finally { $zip->close(); }
}
function recover($id,$token,$path) {
    $r=field($id,'result');
    ensure(!field($id,'locked') && field($id,'recovery') && $r['token']===$token,'No matching recovery.');
    $zip=verify_zip($id,$r,$path);
    try { rollback($id,$zip); } finally { $zip->close(); }
}
