<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

function ensure($ok,$message) {
    if (!$ok) throw new \RuntimeException($message);
}
function field($id,$key) {
    return get_post_meta($id,'_cio_'.$key,true);
}
function store_field($id,$key,$value) {
    update_post_meta($id,'_cio_'.$key,wp_slash($value));
    ensure(field($id,$key)==$value,'Could not save image state. Check the database.');
}
function frozen($id) {
    return field($id,'locked') || field($id,'excluded') || field($id,'recovery');
}
function with_image($id,$fn) {
    $name='cio_busy_'.$id;
    $old=get_option($name);
    if ($old && (int)$old < time()-1800) delete_option($name);
    ensure(add_option($name,time(),'',false),'This image is being processed. Retry when it finishes.');
    try {
        wp_cache_delete($id,'post_meta');
        return $fn();
    } finally {
        delete_option($name);
    }
}

function disk($relative) {
    return wp_get_upload_dir()['basedir'].'/'.$relative;
}
function public_file($relative) {
    return wp_get_upload_dir()['baseurl'].'/'.implode('/',array_map('rawurlencode',explode('/',$relative)));
}
function map_key($relative) {
    return 'cio_map_'.hash('sha256',$relative);
}
function mapped_url($relative,$mapping) {
    $target=disk($mapping['to']);
    if (!is_file($target) || !filesize($target)) return false;
    $src=disk($relative);
    if (is_file($src) && ($mapping['size']!==filesize($src) || $mapping['mtime']!==filemtime($src))) return false;
    if (!is_file($src) && empty($mapping['permanent'])) return false;
    return public_file($mapping['to']).'?v='.filemtime($target);
}

function map_result($id,$r,$permanent=false) {
    foreach ($r['items'] as $rel=>$item) {
        if (empty($item['to'])) continue;
        $name=map_key($rel);
        if (!$permanent && $item['role']==='unscaled') {
            $previous=get_option($name);
            if (($previous['id'] ?? 0)==$id) delete_option($name);
            continue;
        }
        $map=['id'=>(int)$id,'size'=>$item['size'],'mtime'=>$item['mtime'],'to'=>$item['to'],'permanent'=>$permanent];
        update_option($name,$map,false);
        ensure(get_option($name)===$map,'Could not save an image URL mapping.');
    }
}
function unmap($id,$r) {
    foreach ($r['items'] ?? [] as $rel=>$item) {
        $key=map_key($rel);
        $current=get_option($key);
        if (($current['id'] ?? 0)==$id && ($current['to'] ?? null)===($item['to'] ?? '')) delete_option($key);
    }
}
function clean_generated($r) {
    foreach ($r['files'] ?? [] as $name) {
        if (preg_match('~(?:^|/)cio-[0-9]+-[a-f0-9]{24}(?:-[0-9]+x[0-9]+-[0-9]+)?\.(webp|avif)$~D',$name)
            && strpos($name,'..')===false && !is_link(disk($name))) {
            wp_delete_file_from_directory(disk($name),wp_get_upload_dir()['basedir']);
        }
    }
    remove_copies($r['files'] ?? []);
}
function discard($id) {
    clean_generated(field($id,'stage'));
    foreach (['stage','reviewed','bulk_approved','pending','new_upload','attempts','error','preview_bytes','analysis_bytes','potential'] as $key)
        delete_post_meta($id,'_cio_'.$key);
}
function forget_attachment($id) {
    clear_crops($id);
    wp_clear_scheduled_hook('cio_refresh_crops',[$id]);
    discard($id);
    $r=field($id,'result');
    if ($r) {
        unmap($id,$r);
        clean_generated($r);
    }
    foreach (['result','disk','source','saved','reclaim','recovered','archive_hash','retained'] as $key)
        delete_post_meta($id,'_cio_'.$key);
    if ($r) invalidate();
}
function restore($id) {
    ensure(!frozen($id),'Unlock the image or use its recovery ZIP first.');
    forget_attachment($id);
}
function metadata_key($id) {
    return hash('sha256',serialize([get_post_meta($id,'_wp_attached_file',true),
        wp_get_attachment_metadata($id,true),get_post_mime_type($id)]));
}
function original_paths($meta) {
    $main=$meta['file'];
    $dir=dirname($main)==='.' ? '' : dirname($main).'/';
    $paths=[$main=>'full'];
    foreach ($meta['sizes'] ?? [] as $name=>$s) {
        // Elementor owns these regenerable crops outside the attachment's date folder.
        // Handle them separately from originals, savings and recovery.
        if (preg_match('~^elementor_custom_[0-9]+x[0-9]+$~D',$name) &&
            preg_match('~^elementor/thumbs/[^./\\\\:%?#\x00-\x1f][^/\\\\:%?#\x00-\x1f]*\.(?:jpe?g|png)$~iD',$s['file'] ?? '')) continue;
        if (!empty($s['file']) && preg_match('/\.(jpe?g|png)$/iD',$s['file'])) {
            ensure(wp_basename($s['file'])===$s['file'],'Unsupported thumbnail path.');
            $paths[$dir.$s['file']]='size';
        }
    }
    if (!empty($meta['original_image'])) {
        ensure(wp_basename($meta['original_image'])===$meta['original_image'],'Unsupported original path.');
        $original=$dir.$meta['original_image'];
        if (!isset($paths[$original])) $paths[$original]='unscaled';
    }
    return $paths;
}

function optimize($id) {
    if (frozen($id)) return;
    $meta=wp_get_attachment_metadata($id,true);
    ensure(!empty($meta['file']) && $meta['file']===get_post_meta($id,'_wp_attached_file',true),'Missing or inconsistent attachment metadata.');
    ensure(supported('webp'),'WebP encoding unavailable.');
    $options=settings();
    $quality=field($id,'detail') ? max(92,$options['quality']) : $options['quality'];
    $formats=$options['avif'] && supported('avif') ? ['webp','avif'] : ['webp'];
    $token=bin2hex(random_bytes(12));
    $dir=dirname($meta['file'])==='.' ? '' : dirname($meta['file']).'/';
    $base=$dir.'cio-'.$id.'-'.$token;
    $files=$items=[];
    $disk=$source=$saved=$reclaim=$errors=0;
    $stamp=metadata_key($id);
    $n=0;
    try {
        foreach (original_paths($meta) as $rel=>$role) {
            $file=source_file($rel);
            $info=$file ? wp_getimagesize($file) : false;
            if (!$info || !in_array($info['mime'],['image/jpeg','image/png'],true)
                || is_link(disk($rel)) || !is_readable($file)) { $errors++; continue; }
            $item=['role'=>$role,'size'=>filesize($file),'mtime'=>filemtime($file),'hash'=>hash_file('sha256',$file),
                'w'=>$info[0],'h'=>$info[1]];
            $source+=$item['size'];
            if ($role==='unscaled') {
                $items[$rel]=$item;
                continue;
            }
            if ($info[0]*$info[1]>50000000 || ($info['mime']==='image/png' &&
                strpos((string)file_get_contents($file,false,null,0,4096),'acTL')!==false)) {
                $errors++; $items[$rel]=$item; continue;
            }
            $best=$item['size'];
            $name=$base.($role==='full' ? '' : '-'.$info[0].'x'.$info[1].'-'.(++$n));
            foreach ($formats as $format) {
                $to=$name.'.'.$format;
                $bytes=encode($file,disk($to),$format,$quality,$options['width']);
                if ($bytes<0) { $errors++; continue; }
                if (!$bytes) continue;
                if ($bytes>=$best) { clean_generated(['files'=>[$to]]); continue; }
                if (isset($item['to'])) clean_generated(['files'=>[$item['to']]]);
                $best=$bytes;
                $item['to']=$to;
            }
            if (isset($item['to'])) {
                $files[]=$item['to'];
                $target=disk($item['to']);
                $out=wp_getimagesize($target);
                $item+=['bytes'=>$best,'digest'=>hash_file('sha256',$target),'width'=>$out[0],'height'=>$out[1],'mime'=>$out['mime']];
                $disk+=$best;
                $saved+=$item['size']-$best;
                $reclaim+=$item['size'];
            }
            $items[$rel]=$item;
        }
        ensure($stamp===metadata_key($id),'Image changed during analysis. Analyze again.');
        $main=$meta['file'];
        if ($errors || empty($items[$main]['to']) || get_post_meta($id,'_wp_attachment_backup_sizes',true)) $reclaim=0;
        elseif (!empty($meta['original_image'])) {
            foreach ($items as $path=>&$item) {
                if ($item['role']==='unscaled') {
                    $item['to']=$items[$main]['to'];
                    $item['digest']=$items[$main]['digest'];
                    $reclaim+=$item['size'];
                }
            }
            unset($item);
        }
        $r=compact('main','token','stamp','files','items','disk','source','saved','quality','errors','reclaim');
        $r['date']=time();
        $previous=field($id,'stage');
        store_field($id,'stage',$r);
    } catch (\Throwable $e) {
        clean_generated(['files'=>$files]);
        throw $e;
    }
    clean_generated($previous);
    delete_post_meta($id,'_cio_reviewed');
    delete_post_meta($id,'_cio_bulk_approved');
    delete_post_meta($id,'_cio_error');
    store_field($id,'preview_bytes',$disk);
    store_field($id,'analysis_bytes',$source);
    store_field($id,'potential',$saved);
    if ($errors) store_field($id,'error',"$errors unavailable or failed variants. Check files and encoders.");
}

function validate_image($id,$r) {
    ensure(!empty($r['files']) && !$r['errors'] && metadata_key($id)===$r['stamp'],'Image changed or incomplete. Analyze it again.');
    foreach ($r['items'] as $rel=>$item) {
        $file=source_file($rel);
        ensure($file && !is_link(disk($rel)) && filemtime($file)===$item['mtime'] &&
            hash_file('sha256',$file)===$item['hash'],'Original changed. Analyze again.');
        if (!isset($item['to'])) continue;
        $dest=disk($item['to']);
        ensure(is_file($dest) && !is_link($dest) && hash_file('sha256',$dest)===$item['digest']
            && wp_getimagesize($dest),'Preview missing or changed. Analyze again.');
        $map=get_option(map_key($rel));
        ensure(!$map || $map['id']==$id,'Another attachment is using this file.');
    }
}

function act($id,$job,$token='') {
    if ($job==='unlock') { delete_post_meta($id,'_cio_locked'); return; }
    ensure(!field($id,'locked'),'Unlock the image first.');
    if ($job==='lock') {
        store_field($id,'locked',1);
        delete_post_meta($id,'_cio_pending');
        return;
    }
    ensure(!field($id,'recovery'),'Use the backup ZIP to roll back first.');
    if ($job==='include') delete_post_meta($id,'_cio_excluded');
    ensure(!frozen($id),'This image is excluded.');
    if ($job==='restore') { restore($id); return; }
    if ($job==='discard') { discard($id); return; }
    if (in_array($job,['analyze','detail','include'],true)) {
        if ($job==='detail') store_field($id,'detail',1);
        elseif ($job==='analyze') delete_post_meta($id,'_cio_detail');
        queue($id);
        return;
    }
    $r=field($id,'stage');
    ensure($r && !$r['errors'] && $r['files'] && $token===$r['token'] && !field($id,'pending'),'Review the current preview first.');
    ensure(!field($id,'error'),'Analysis reported an error. Analyze again.');
    if ($job==='optimize' || $job==='optimize_selected') {
        ensure(!get_option('cio_scan') && workflow_candidate($id),'Preview unavailable. Finish any library scan and refresh.');
        commit_preview($id,$r,$job==='optimize_selected' ? 'bulk' : 'individual');
        return;
    }
    if ($job==='review') {
        delete_post_meta($id,'_cio_bulk_approved');
        store_field($id,'reviewed',$token);
        return;
    }
    ensure($job==='commit' && field($id,'reviewed')===$token,'Approve this preview before committing.');
    commit_preview($id,$r,field($id,'bulk_approved')===$token ? 'bulk' : 'visual');
}

function commit_preview($id,$r,$method) {
    ensure(!frozen($id) && !field($id,'pending') && !field($id,'error') &&
        (field($id,'stage')['token'] ?? '')===$r['token'],'Preview unavailable or changed.');
    $r['approval']=$method;
    validate_image($id,$r);
    $old=field($id,'result');
    try {
        map_result($id,$r);
        store_field($id,'result',$r);
    } catch (\Throwable $e) {
        unmap($id,$r);
        if (!empty($old['items'])) map_result($id,$old);
        throw $e;
    }
    // Once committed, this version must never be discarded as a preview.
    delete_post_meta($id,'_cio_stage');
    foreach (['disk','source','saved','reclaim'] as $k) store_field($id,$k,$r[$k]);
    store_field($id,'retained',$r['source']);
    foreach (['reviewed','bulk_approved','preview_bytes','analysis_bytes','potential','archive_hash'] as $k) delete_post_meta($id,'_cio_'.$k);
    clear_crops($id);
    if (crop_sources($id)) wp_schedule_single_event(time()+10,'cio_refresh_crops',[$id]);
    if ($old) {
        unmap($id,$old);
        clean_generated($old);
    }
    invalidate();
}
