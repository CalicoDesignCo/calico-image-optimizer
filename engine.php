<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

function source_file($relative) {
    if (!is_string($relative) || !preg_match('~\.(?:jpe?g|png)$~iD',$relative)
        || preg_match('~[\\\\:\x00-\x1f]|(?:^|/)\.\.?(?:/|$)~',$relative)) return false;
    $root = realpath(wp_get_upload_dir()['basedir']);
    if (!$root) return false;
    $path = realpath($root.'/'.$relative);
    return $path && strpos($path,$root.DIRECTORY_SEPARATOR)===0 && is_file($path) ? $path : false;
}

function key_for($relative,$path) {
    return hash('sha256',$relative.'|'.filemtime($path).'|'.filesize($path));
}
function subpath($key,$format) {
    return 'calico-images/'.substr($key,0,2).'/'.$key.'.'.$format;
}
function remove_copies($names) {
    $root = wp_get_upload_dir()['basedir'];
    foreach ($names as $name) {
        if (preg_match('~^calico-images/[a-f0-9]{2}/[a-f0-9]{64}\.(webp|avif)$~D',$name)) {
            wp_delete_file_from_directory($root.'/'.$name,$root.'/calico-images');
        }
    }
}
function supported($format) {
    return wp_image_editor_supports(['mime_type'=>'image/'.$format]);
}

function encode($file,$target,$format,$quality,$width) {
    $mime = 'image/'.$format;
    $editor = wp_get_image_editor($file,['output_mime_type'=>$mime]);
    if (is_wp_error($editor)) return -1;
    if ($editor->get_size()['width'] > $width && is_wp_error($editor->resize($width,null,false))) return -1;
    if (is_wp_error($editor->set_quality($quality)) || !wp_mkdir_p(dirname($target))) return -1;
    $temp = dirname($target).'/'.wp_generate_uuid4().'.'.$format;
    // Core may reset quality when switching the output MIME during save.
    $override = static function($default,$type) use ($mime,$quality) {
        return $type===$mime ? $quality : $default;
    };
    add_filter('wp_editor_set_quality',$override,PHP_INT_MAX,2);
    try {
        $saved = $editor->save($temp,$mime);
        clearstatcache(true,$temp);
        if (is_wp_error($saved) || !is_file($temp) || !filesize($temp)
            || wp_get_image_mime($temp)!==$mime || !wp_getimagesize($temp)) return -1;
        $bytes = filesize($temp);
        if ($bytes >= filesize($file)) return 0;
        if (!@rename($temp,$target)) return -1;
        clearstatcache(true,$target);
        return $bytes;
    } finally {
        remove_filter('wp_editor_set_quality',$override,PHP_INT_MAX);
        if (is_file($temp)) wp_delete_file($temp);
    }
}

