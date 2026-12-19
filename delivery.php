<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

function relative_url($url) {
    $base = rtrim(wp_get_upload_dir()['baseurl'],'/').'/';
    foreach ([$base,wp_make_link_relative($base),preg_replace('~^https?:~','',$base)] as $prefix) {
        if ($prefix && strpos($url,$prefix)===0) return rawurldecode(substr($url,strlen($prefix)));
    }
    return false;
}

function optimized_url($url) {
    if (!is_string($url) || !preg_match('~\.(?:jpe?g|png)$~iD',$url)) return $url;
    $relative = relative_url($url);
    if (!$relative) return $url;
    $mapping = get_option(map_key($relative));
    if ($mapping) {
        $dest = mapped_url($relative,$mapping);
        return $dest ?: $url;
    }
    $file = source_file($relative);
    if (!$file) return $url;
    $key = key_for($relative,$file);
    $uploads = wp_get_upload_dir();
    foreach (settings()['avif'] ? ['avif','webp'] : ['webp'] as $format) {
        $name = subpath($key,$format);
        $local = $uploads['basedir'].'/'.$name;
        if (is_file($local) && filesize($local)>0 && filesize($local)<filesize($file)) {
            return $uploads['baseurl'].'/'.$name.'?v='.filemtime($local);
        }
    }
    return $url;
}

function rewrite_set($set) {
    if (stripos($set,'data:')!==false) return $set;
    $out = [];
    $changed = false;
    foreach (explode(',',$set) as $item) {
        $parts = preg_split('/\s+/',trim($item),2);
        $new = optimized_url($parts[0]);
        if ($new!==$parts[0]) $changed=true;
        $descriptor = $parts[1] ?? '';
        if ($new!==$parts[0] && preg_match('/^\d+w$/D',$descriptor)) {
            $path = wp_get_upload_dir()['basedir'].'/'.relative_url(explode('?',$new)[0]);
            $size = wp_getimagesize($path);
            if ($size) $descriptor = $size[0].'w';
        }
        $out[$descriptor ?: count($out)] = trim($new.' '.$descriptor);
    }
    return $changed ? implode(', ', $out) : $set;
}

function css_urls($css) {
    return preg_replace_callback('~url\(\s*(["\']?)([^"\'()\s]+)\1\s*\)~i',function($m) {
        $new = optimized_url($m[2]);
        return $new===$m[2] ? $m[0] : 'url("'.esc_url_raw($new).'")';
    },$css) ?? $css;
}

// Keep Elementor's relative font and asset references in their original directory.
function stylesheet($url) {
    $rel = relative_url(explode('?',$url)[0]);
    if (!$rel || !preg_match('~^elementor/css/(post-[0-9]+|global|custom-frontend)\.css$~D',$rel,$m)) return $url;
    $uploads = wp_get_upload_dir();
    $path = $uploads['basedir'].'/'.$rel;
    if (!is_readable($path) || is_link($path) || filesize($path)>3000000) return $url;
    $name = 'elementor/css/cio-'.$m[1].'.css';
    $dest = $uploads['basedir'].'/'.$name;
    $stamp = substr(hash('sha256',$url.filemtime($path).filesize($path).get_option('cio_generation')),0,20);
    $marker = '/* cio '.$stamp.' */';
    if (!is_file($dest) || file_get_contents($dest,false,null,0,strlen($marker))!==$marker) {
        $raw = file_get_contents($path);
        if (!$raw) return $url;
        $converted = css_urls($raw);
        if ($converted===$raw) return $url;
        $temp = dirname($dest).'/cio-'.wp_generate_uuid4().'.css';
        $content = $marker."\n".$converted;
        if (file_put_contents($temp,$content,LOCK_EX)!==strlen($content) || !@rename($temp,$dest)) {
            if (file_exists($temp)) wp_delete_file($temp);
            return $url;
        }
    }
    return $uploads['baseurl'].'/'.$name.'?v='.$stamp;
}

function render($html) {
    if (!is_string($html) || !preg_match('/^\s*</',$html) || strlen($html)>10000000) return $html;
    $opts = settings();
    if (!$opts['serve']) return $html;
    $tags = new \WP_HTML_Tag_Processor($html);
    $hero = false;
    $priority_set = preg_match('~<img\b[^>]*\bfetchpriority\s*=\s*["\']?high\b~i',$html);
    while ($tags->next_tag()) {
        $tag = $tags->get_tag();
        if ($opts['backgrounds']) {
            $style = $tags->get_attribute('style');
            if (is_string($style) && stripos($style,'url(')!==false) {
                $new = css_urls($style);
                if ($new!==$style) $tags->set_attribute('style',$new);
            }
            if ($tag==='STYLE' && method_exists($tags,'set_modifiable_text')) {
                $css = $tags->get_modifiable_text();
                $new = css_urls($css);
                if ($new!==$css) $tags->set_modifiable_text($new);
            }
            foreach (['data-bg','data-background-image'] as $attr) {
                $old = $tags->get_attribute($attr);
                if (is_string($old) && ($new=optimized_url($old))!==$old) $tags->set_attribute($attr,$new);
            }
        }
        $preload = $tag==='LINK' && $tags->get_attribute('as')==='image';
        if ($tag!=='IMG' && !$preload && $tag!=='SOURCE') continue;
        if ($tag!=='IMG' && $tags->get_attribute('type')) continue;
        foreach ($preload ? ['href'] : ($tag==='IMG' ? ['src','data-src','data-lazy-src'] : []) as $attr) {
            $old = $tags->get_attribute($attr);
            if (is_string($old) && ($new=optimized_url($old))!==$old) $tags->set_attribute($attr,$new);
        }
        if ($tag==='IMG' && !$tags->get_attribute('srcset') && !$tags->get_attribute('data-src')
            && preg_match('/\bwp-image-(\d+)\b/',(string)$tags->get_attribute('class'),$match)) {
            $id = (int)$match[1];
            if (optimized_url(wp_get_attachment_url($id))===$tags->get_attribute('src')) {
                $set = wp_get_attachment_image_srcset($id,'full');
                if ($set) {
                    $tags->set_attribute('srcset',$set);
                    if (!$tags->get_attribute('sizes')) $tags->set_attribute('sizes',wp_get_attachment_image_sizes($id,'full') ?: '100vw');
                }
            }
        }
        foreach ($preload ? ['imagesrcset'] : ['srcset','data-srcset','data-lazy-srcset'] as $attr) {
            $set = $tags->get_attribute($attr);
            if (is_string($set) && ($new=rewrite_set($set))!==$set) $tags->set_attribute($attr,$new);
        }
        if ($tag==='IMG' && $tags->get_attribute('fetchpriority')==='high') $hero=true;
        if ($tag!=='IMG' || !$opts['loading'] || $tags->get_attribute('loading') || $tags->get_attribute('fetchpriority')
            || $tags->get_attribute('data-src') || $tags->get_attribute('data-lazy-src')) continue;
        $area = (int)$tags->get_attribute('width')*(int)$tags->get_attribute('height');
        if (!$hero && !$priority_set && $area>=50000) {
            $tags->set_attribute('fetchpriority','high');
            $tags->set_attribute('loading','eager');
            $hero=true;
        } elseif ($hero && $area && wp_lazy_loading_enabled('img','calico-image-optimizer')) {
            $tags->set_attribute('loading','lazy');
        }
    }
    return $tags->get_updated_html();
}

add_filter('template_include',function($template) {
    if (!settings()['serve'] || is_admin() || is_feed() || is_preview() || is_customize_preview()
        || wp_doing_ajax() || wp_is_json_request() || isset($_GET['elementor-preview'])) return $template;
    if (settings()['backgrounds']) add_filter('style_loader_src',__NAMESPACE__.'\stylesheet',99);
    ob_start(function($html,$phase) {
        if (!($phase & PHP_OUTPUT_HANDLER_START) || !($phase & PHP_OUTPUT_HANDLER_FINAL)
            || ($phase & PHP_OUTPUT_HANDLER_CLEAN)) return $html;
        foreach (headers_list() as $header) {
            if (stripos($header,'Content-Type:')===0 && stripos($header,'text/html')===false) return $html;
        }
        try { return render($html); } catch (\Throwable $e) { return $html; }
    });
    return $template;
},PHP_INT_MAX);
