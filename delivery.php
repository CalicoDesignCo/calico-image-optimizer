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
    if (strpos($relative,'elementor/thumbs/')===0) {
        $crop=get_option('cio_crop_'.hash('sha256',$relative));
        if (!$crop || !source_file($relative) || is_link(disk($relative))) return $url;
        return mapped_url($relative,$crop) ?: $url;
    }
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

// Select an existing approved, uncropped size for JS-swapped navigation logos.
function logo_candidate($url,$target=300) {
    $rel=relative_url($url);
    if (!$rel) return $url;
    $map=get_option(map_key($rel));
    if (empty($map['id']) || !mapped_url($rel,$map)) return $url;
    $r=field($map['id'],'result');
    $src=$r['items'][$rel] ?? [];
    if (empty($src['w']) || empty($src['h'])) return $url;
    $width=$src['w'];
    $best=optimized_url($url);
    foreach ($r['items'] as $path=>$item) {
        if (empty($item['to']) || $item['role']!=='size' || empty($item['height'])
            || $item['width']<$target || $item['width']>=$width
            || abs($item['width']/$item['height']*$src['h']/$src['w']-1)>0.015) continue;
        $candidate=optimized_url(public_file($path));
        if ($candidate===public_file($path)) continue;
        $best=$candidate;
        $width=$item['width'];
    }
    return $best;
}

function slideshow_settings($tags,&$hero) {
    $raw=$tags->get_attribute('data-settings');
    if (!is_string($raw) || strpos($raw,'background_slideshow_gallery')===false) return;
    $data=json_decode($raw);
    if (!is_object($data) || empty($data->background_slideshow_gallery) || !is_array($data->background_slideshow_gallery)) return;
    $changed=false;
    foreach ($data->background_slideshow_gallery as $index=>$slide) {
        if (!is_object($slide) || !isset($slide->url) || !is_string($slide->url)) continue;
        $new=optimized_url($slide->url);
        if ($new===$slide->url) continue;
        $slide->url=$new;
        $changed=true;
        if ($index===0 && $hero===null && ($data->background_background ?? '')==='slideshow'
            && empty($data->background_slideshow_shuffle) && !$tags->has_class('elementor-hidden-desktop')
            && !$tags->has_class('elementor-hidden-mobile') && !$tags->has_class('elementor-hidden-tablet')) $hero=$new;
    }
    if ($changed) {
        $json=wp_json_encode($data,JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP);
        if ($json) $tags->set_attribute('data-settings',$json);
    }
}

function preload_slide($html,$url) {
    if (!$url || stripos($html,'data-cio-slide')!==false || !preg_match('~<head(?:\s[^>]*)?>~i',$html,$head,PREG_OFFSET_CAPTURE)) return $html;
    $offset=$head[0][1]+strlen($head[0][0]);
    if (preg_match('~<link\b[^>]*\brel=["\']preload["\'][^>]*>~i',$html) && strpos(substr($html,0,(int)stripos($html,'</head>')),esc_url($url))!==false) return $html;
    $link='<link rel="preload" as="image" fetchpriority="high" data-cio-slide href="'.esc_url($url).'">';
    return substr_replace($html,$link,$offset,0);
}

function render($html) {
    if (!is_string($html) || !preg_match('/^\s*</',$html) || strlen($html)>10000000) return $html;
    $opts = settings();
    if (!$opts['serve']) return $html;
    $tags = new \WP_HTML_Tag_Processor($html);
    $slide=null;
    $logo_pending=0;
    $logo_ids=['header-logo'];
    if (preg_match_all('~\bdata-logo-id=["\']([a-zA-Z0-9_-]+)["\']~',$html,$ids)) $logo_ids=array_merge($logo_ids,$ids[1]);
    $hero = false;
    $priority_set = preg_match('~<img\b[^>]*\bfetchpriority\s*=\s*["\']?high\b~i',$html);
    while ($tags->next_tag()) {
        $tag = $tags->get_tag();
        if ($tag==='HTML') $tags->set_attribute('data-cio-delivery','1.5');
        if ($logo_pending) $logo_pending--;
        if (in_array($tags->get_attribute('id'),$logo_ids,true)) $logo_pending=6;
        if ($tags->has_class('cdn-header-shell')) {
            foreach (['data-logo-before','data-logo-after'] as $key) {
                $old=$tags->get_attribute($key);
                if (is_string($old) && ($small=logo_candidate($old))!==$old) $tags->set_attribute($key,$small);
            }
        }
        $header_logo=$tag==='IMG' && ($logo_pending || $tags->has_class('custom-logo'));
        if ($tag==='IMG') $logo_pending=0;
        if ($opts['backgrounds']) {
            if ($tags->has_class('elementor-element')) slideshow_settings($tags,$slide);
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
        if ($header_logo && $tags->get_attribute('srcset') && strpos((string)$tags->get_attribute('src'),'/cio-')!==false) {
            $sizes=$tags->get_attribute('sizes');
            if (!$sizes || preg_match('~^\\(max-width: \\d+px\\) 100vw, \\d+px$~D',$sizes)) {
                $width=min(300,(int)$tags->get_attribute('width') ?: 300);
                $tags->set_attribute('sizes','(max-width: '.$width.'px) 100vw, '.$width.'px');
            }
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
    $updated=$tags->get_updated_html();
    return $opts['loading'] ? preload_slide($updated,$slide) : $updated;
}

function deliver_html($html) {
    if (!is_string($html) || stripos($html,'<html')===false && stripos($html,'<img')===false) return $html;
    try { return render($html); } catch (\Throwable $e) { return $html; }
}

function can_deliver() {
    return settings()['serve'] && !is_admin() && !is_feed() && !is_preview() && !is_customize_preview()
        && !wp_doing_ajax() && !wp_is_json_request() && !isset($_GET['elementor-preview']);
}

// Filter the exact public page entry before storage, including pre-warm requests.
// A rendered response is already ready for storage. Do not process it twice.
function cache_entry($entry) {
    if (!is_array($entry) || empty($entry['html']) || !is_string($entry['html']) || !settings()['serve']) return $entry;
    if (strpos($entry['html'],'data-cio-delivery="1.5"')===false)
        $entry['html']=deliver_html($entry['html']);
    return $entry;
}
add_action('template_redirect',static function() {
    if (!function_exists('Calico\PageCache\cache_key') || !function_exists('Calico\PageCache\current_device') || !can_deliver()) return;
    $key=\Calico\PageCache\cache_key(get_queried_object_id(),\Calico\PageCache\current_device());
    add_filter('pre_set_transient_'.$key,__NAMESPACE__.'\cache_entry',99);
},20);

add_filter('template_include',function($template) {
    if (!can_deliver()) return $template;
    if (settings()['backgrounds']) add_filter('style_loader_src',__NAMESPACE__.'\stylesheet',99);
    if (function_exists('wp_start_template_enhancement_output_buffer')) {
        add_filter('wp_template_enhancement_output_buffer',__NAMESPACE__.'\deliver_html',PHP_INT_MAX);
        if (wp_should_output_buffer_template_for_enhancement()) return $template;
        // Elementor can disable WordPress's enhancement buffer.
        remove_filter('wp_template_enhancement_output_buffer',__NAMESPACE__.'\deliver_html',PHP_INT_MAX);
    }
    ob_start(function($html,$phase) {
        if (!($phase & PHP_OUTPUT_HANDLER_START) || !($phase & PHP_OUTPUT_HANDLER_FINAL)
            || ($phase & PHP_OUTPUT_HANDLER_CLEAN)) return $html;
        foreach (headers_list() as $header) {
            if (stripos($header,'Content-Type:')===0 && stripos($header,'text/html')===false) return $html;
        }
        return deliver_html($html);
    });
    return $template;
},PHP_INT_MAX);
