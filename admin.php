<?php
namespace Calico\ImageOptimizer;
defined('ABSPATH') || exit;

function stats() {
    global $wpdb;
    $rows = $wpdb->get_results("SELECT meta_key, COUNT(*) AS amount, SUM(CAST(meta_value AS UNSIGNED)) AS total
        FROM $wpdb->postmeta WHERE meta_key IN ('_cio_saved','_cio_disk','_cio_source','_cio_retained','_cio_reclaim','_cio_recovered','_cio_preview_bytes','_cio_analysis_bytes','_cio_potential') GROUP BY meta_key",OBJECT_K);
    $data = [
        'eligible'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type='attachment' AND post_status='inherit' AND post_mime_type IN ('image/jpeg','image/png')"),
        'processed'=>(int)($rows['_cio_source']->amount ?? 0),
        'optimized'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key='_cio_saved' AND meta_value != '0'"),
        'scan'=>get_option('cio_scan',false),
        'webp'=>supported('webp'), 'avif'=>supported('avif'),
    ];
    foreach (['pending','error','excluded','locked','stage','reviewed','recovery'] as $field) {
        $data[$field]=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key=%s",'_cio_'.$field));
    }
    foreach (['saved','disk','source','retained','reclaim','recovered','preview_bytes','analysis_bytes','potential'] as $field) $data[$field]=(int)($rows['_cio_'.$field]->total ?? 0);
    $data['retained']=max(0,$data['source']-$data['recovered']);
    return $data;
}

add_action('wp_abilities_api_categories_init',function() {
    wp_register_ability_category('calico-images',['label'=>'Calico Images','description'=>'Local image optimization']);
});
add_action('wp_abilities_api_init',function() {
    foreach (['stats'=>'Read image optimization statistics','optimize'=>'Queue analysis for one attachment without committing changes'] as $key=>$label) {
        $read = $key==='stats';
        wp_register_ability('calico-images/'.$key,[
            'label'=>$label,'description'=>$label.'. Requires administrator access.','category'=>'calico-images',
            'input_schema'=>$read ? ['type'=>'object','properties'=>[],'additionalProperties'=>false] :
                ['type'=>'object','properties'=>['id'=>['type'=>'integer','minimum'=>1]],'required'=>['id'],'additionalProperties'=>false],
            'output_schema'=>['type'=>'object','additionalProperties'=>true],
            'permission_callback'=>function($input=[]) use ($read) {
                return current_user_can('manage_options') && ($read || current_user_can('edit_post',$input['id'] ?? 0));
            },
            'execute_callback'=>function($input=[]) use ($read) {
                if ($read) return stats();
                $id=$input['id'];
                if (get_post_type($id)!=='attachment' || !in_array(get_post_mime_type($id),['image/jpeg','image/png'],true)
                    || frozen($id)) return new \WP_Error('ineligible','Attachment unavailable or excluded.');
                queue($id);
                return ['queued'=>$id];
            },
            'meta'=>['show_in_rest'=>true,'annotations'=>['readonly'=>$read,'destructive'=>false,'idempotent'=>$read]]
        ]);
    }
});


add_action('admin_menu',function() {
    $page=add_media_page('Calico Image Optimizer','Image Optimizer','manage_options','calico-images',__NAMESPACE__.'\dashboard');
    add_action("load-$page",function() {
        wp_enqueue_style('cio',plugins_url('admin.css',__FILE__),[],'1.5.0');
        wp_enqueue_script('cio-workflow',plugins_url('workflow.js',__FILE__),[],'1.5.0',true);
        wp_enqueue_script('cio-bulk',plugins_url('bulk.js',__FILE__),[],'1.5.0',true);
        wp_enqueue_script('cio',plugins_url('admin.js',__FILE__),[],'1.5.0',true);
    });
});

function bin_url($args=[]) {
    return add_query_arg($args,admin_url('upload.php?page=calico-images'));
}
function controls($id) {
    if (!current_user_can('manage_options') || !current_user_can('edit_post',$id)) return '';
    if (!in_array(get_post_mime_type($id),['image/jpeg','image/png'],true) && !field($id,'recovery')) return '';
    $status=field($id,'locked') ? 'Locked' : (field($id,'recovery') ? 'Rollback available' :
        (field($id,'stage') ? 'Review' : (field($id,'result') ? 'Optimized' : 'Analyze')));
    return '<a href="'.esc_url(bin_url(['image'=>$id])).'">'.esc_html($status).'</a>';
}
add_filter('manage_media_columns',function($cols) {
    if (current_user_can('manage_options')) $cols['cio']='Calico Images';
    return $cols;
});
add_action('manage_media_custom_column',function($column,$id) {
    if ($column==='cio') echo controls($id);
},10,2);
add_filter('attachment_fields_to_edit',function($fields,$post) {
    if (in_array($post->post_mime_type,['image/png','image/jpeg'],true) || field($post->ID,'recovery')) {
        $html=controls($post->ID);
        if ($html) $fields['cio']=['label'=>'Calico Images','input'=>'html','html'=>$html];
    }
    return $fields;
},10,2);

function authorize($id) {
    ensure($id && current_user_can('manage_options') && current_user_can('edit_post',$id) &&
        get_post_type($id)==='attachment' && (in_array(get_post_mime_type($id),['image/jpeg','image/png'],true)
        || field($id,'recovery')),'An eligible attachment and administrator access are required.');
}
add_action('admin_post_cio_run',function() {
    if (!current_user_can('manage_options') || $_SERVER['REQUEST_METHOD']!=='POST') wp_die('Request denied.');
    check_admin_referer('cio_manage');
    $job=sanitize_key($_POST['job'] ?? '');
    $id=absint($_POST['id'] ?? 0);
    $token=sanitize_key($_POST['token'] ?? '');
    $messages=['scan'=>'Analysis started. Visitors still see the current versions.','stop'=>'Library scan stopped.',
        'tick'=>'Batch processed.','save'=>'Settings saved.', 'optimize'=>'Image optimized. Original kept.',
        'review'=>'Previous approval recorded. Choose Approve & Optimize when ready.','lock'=>'Locked until you unlock this image.',
        'unlock'=>'Image unlocked.','delete'=>'Originals removed. Keep your ZIP for rollback.',
        'rollback'=>'Original files and attachment metadata restored. Delivery settings are unchanged.',
        'restore'=>'Original delivery restored.','discard'=>'Preview discarded.','commit'=>'Optimized. Originals kept indefinitely.'];
    $message=$messages[$job] ?? 'Queued for analysis.';
    $error=false;
    try {
        if ($job==='save') {
            $opts=['quality'=>max(40,min(100,absint($_POST['quality'] ?? 82))),
                   'width'=>max(640,min(8192,absint($_POST['width'] ?? 2560)))];
            foreach (['auto','serve','avif','backgrounds','loading'] as $key) $opts[$key]=isset($_POST[$key]);
            $opts['auto_commit']=isset($_POST['auto_commit']);
            if ($opts['auto_commit']) $opts['auto']=true;
            update_option('cio_settings',$opts,true);
            invalidate();
        } elseif ($job==='scan') start_scan();
        elseif ($job==='stop') delete_option('cio_scan');
        elseif ($job==='tick') tick();
        elseif ($job==='retry_paths') $message=retry_paths($token).' images queued for preview only.';
        elseif ($job==='optimize_batch') {
            $chosen=(array)($_POST['chosen'] ?? []);
            ensure(count($chosen)>0 && count($chosen)<=12,'Select eligible images first.');
            $count=0;
            foreach ($chosen as $key=>$value) {
                $key=absint($key);
                authorize($key);
                with_image($key,function() use ($key,$value){ act($key,'optimize_selected',sanitize_key($value)); });
                $count++;
            }
            $message="$count images optimized. All originals kept.";
        } else {
            authorize($id);
            $temp=with_image($id,function() use ($id,$job,$token) {
                if ($job==='backup') return export_zip($id,$token);
                if (in_array($job,['delete','rollback'],true)) {
                    $path=$_FILES['archive']['tmp_name'] ?? '';
                    ensure($path && is_uploaded_file($path) && empty($_FILES['archive']['error']),'Choose the downloaded ZIP within the site upload limit.');
                    if ($job==='delete') {
                        ensure(current_user_can('delete_post',$id) && !empty($_POST['confirm']),'Confirm that you checked this image and saved its ZIP.');
                        manual_delete($id,$token,$path);
                    } else recover($id,$token,$path);
                } else act($id,$job,$token);
            });
            if ($job==='backup') {
                nocache_headers();
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="calico-'.$id.'-'.$token.'.zip"');
                header('Content-Length: '.filesize($temp));
                try { readfile($temp); } finally { wp_delete_file($temp); }
                exit;
            }
        }
    } catch (\Throwable $e) {
        $error=true;
        $message=(!empty($count) ? "$count optimized before stopping. " : '').
            ($e instanceof \RuntimeException ? $e->getMessage() : 'Operation stopped. Check the image status and server logs.');
    }
    if (!empty($_POST['inline']) && in_array($job,['review','lock','unlock'],true)) {
        if ($error) wp_send_json_error($message);
        ob_start();
        card($id);
        wp_send_json_success(ob_get_clean());
    }
    set_transient('cio_notice_'.get_current_user_id(),[$message,$error],60);
    $back=wp_get_referer();
    wp_safe_redirect($back && strpos($back,'page=calico-images')!==false ? $back : bin_url());
    exit;
});
function form_start($job,$id=0,$token='',$attrs='') {
    echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'" '.$attrs.'>';
    foreach (['action'=>'cio_run','job'=>$job,'id'=>$id,'token'=>$token] as $name=>$value)
        echo '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
    echo '<input type="hidden" name="_wpnonce" value="'.esc_attr(wp_create_nonce('cio_manage')).'">'.wp_referer_field(false);
}
function button($job,$label,$id=0,$token='',$primary=false) {
    form_start($job,$id,$token);
    echo '<button class="button '.($primary?'button-primary':'').'">'.esc_html($label).'</button></form>';
}
function amount($bytes) {
    return $bytes ? size_format($bytes,1) : '0 B';
}
function review_dialog($id,$r) {
    $item=$r['items'][$r['main']];
    if (empty($item['to'])) {
        foreach ($r['items'] as $rel=>$candidate) if (!empty($candidate['bytes'])) { $item=$candidate; break; }
    } else $rel=$r['main'];
    ?>
    <button type="button" class="button button-primary" data-open="review-<?php echo (int)$id; ?>">Compare</button>
    <dialog id="review-<?php echo (int)$id; ?>" class="cio-compare" aria-label="Compare original and preview">
    <div class="cio-line"><h2><?php echo esc_html(get_the_title($id)); ?></h2><button type="button" class="button" data-close>Close</button></div>
    <p>Check details, text and transparency. Click either image for a full-size view.</p>
    <div class="cio-pair">
    <?php foreach (['Original'=>[$rel,$item['size'],$item['w'],$item['h']],'Preview'=>[$item['to'],$item['bytes'],$item['width'],$item['height']]] as $label=>$v) {
        $url=esc_url(public_file($v[0]));
        echo '<div><b>'.esc_html($label.' · '.amount($v[1]).' · '.$v[2].' × '.$v[3]).'</b><a href="'.$url.'" target="_blank" rel="noopener"><img alt="'.esc_attr($label).'" data-full="'.$url.'"></a></div>';
    } ?>
    </div>
    <p class="cio-load" role="status">Loading both images…</p>
    <?php form_start('optimize',$id,$r['token']); ?>
    <?php if (get_option('cio_scan')) echo '<p>Finish the scan to optimize this preview.</p>'; ?>
    <div class="cio-buttons"><button class="button button-primary" disabled data-review <?php if (get_option('cio_scan')) echo 'data-scanning'; ?>>Approve &amp; Optimize</button>
    <button class="button" type="button" data-next>Skip to next</button>
    <button type="button" class="button" data-lock>Lock image</button></div></form>
    </dialog>
    <?php
}
function storage_actions($id,$r,$recovery) {
    if (empty($r['reclaim'])) {
        echo '<p>Keep originals. A complete smaller replacement or a new analysis is required for deletion.</p>';
        return;
    }
    $token=$r['token'];
    echo '<details><summary>'.($recovery?'Roll back from ZIP':'Manual delete originals').'</summary>';
    if (!class_exists('ZipArchive')) {
        echo '<p>Enable PHP ZIP to continue.</p></details>'; return;
    }
    $attrs='enctype="multipart/form-data"';
    if (!$recovery) {
        echo '<p>Keep forever is the default. To remove '.esc_html(amount($r['reclaim'])).', save the ZIP off-site. Without it, exact recovery is impossible. Keep this plugin active for old URL redirects.</p>';
        button('backup','Download recovery ZIP',$id,$token);
        $routes=[];
        foreach (archive_items($r) as $rel=>$item) {
            $routes[]=add_query_arg('cio_probe',wp_create_nonce('cio_route_'.$token),public_file(probe_path($rel,$token)));
        }
        $attrs.=' data-routes="'.esc_attr(wp_json_encode(array_values(array_unique($routes)))).'"';
    }
    form_start($recovery?'rollback':'delete',$id,$token,$attrs);
    if ($recovery) echo '<p>Upload the original ZIP. This restores the files and WordPress metadata, keeping the current delivery settings.</p>';
    echo '<label>Recovery ZIP for #'.(int)$id.'<input type="file" name="archive" accept=".zip" required></label>';
    if (!$recovery) echo '<label><input type="checkbox" required name="confirm"> I checked this version and saved the ZIP. Delete only the verified originals.</label>';
    echo '<button class="button '.($recovery?'':'cio-danger').'">'.($recovery?'Roll back deletion':'Verify ZIP and delete originals').'</button><p role="status"></p></form></details>';
}

function card($id) {
    $stage=field($id,'stage');
    $active=field($id,'result');
    $locked=field($id,'locked');
    $recovery=field($id,'recovery');
    $pending=field($id,'pending');
    $excluded=field($id,'excluded');
    $reviewed=$stage && field($id,'reviewed')===$stage['token'];
    $error=field($id,'error');
    $state=$recovery ? 'Recovery ZIP required' : ($pending ? 'Queued' : ($excluded ? 'Excluded' :
        ($error ? 'Needs attention' : ($stage ? ($reviewed ? 'Reviewed' : ($stage['files']?'Check preview':'No smaller copy')) :
        ($active?'Optimized · originals kept':'Original')))));
    if ($reviewed && field($id,'bulk_approved')===$stage['token']) $state='Bulk approved';
    if (!$stage && $active && !$recovery && !$pending && !$error && !$excluded) {
        if (($active['approval'] ?? '')==='automatic') $state='Auto-optimized · originals kept';
        if (($active['approval'] ?? '')==='bulk') $state='Bulk optimized · originals kept';
    }
    $r=$stage ?: $active;
    $thumb=wp_get_attachment_image_url($id,'medium') ?: wp_get_attachment_url($id);
    ?>
    <article data-id="<?php echo (int)$id; ?>">
    <div class="cio-thumb"><img loading="lazy" alt="" src="<?php echo esc_url($thumb); ?>">
    <?php if ($stage && !get_option('cio_scan') && workflow_candidate($id)) { ?>
    <label><input type="checkbox" form="cio-batch" name="chosen[<?php echo (int)$id; ?>]" value="<?php echo esc_attr($stage['token']); ?>"> Select</label>
    <?php } ?></div>
    <div class="cio-inner">
    <small><?php echo esc_html(($locked?'Locked · ':'').$state); ?></small>
    <h3><?php echo esc_html(get_the_title($id) ?: 'Image #'.$id); ?></h3>
    <p><?php echo esc_html('#'.$id.' · '.wp_basename((string)get_post_meta($id,'_wp_attached_file',true))); ?></p>
    <?php if ($r) echo '<p>'.esc_html(amount($r['source']).' source · '.amount($r['disk']).' copies · Q'.$r['quality']).'<br>'.esc_html(amount($r['saved']).' smaller across sizes').'</p>';
    if ($error) echo '<p class="cio-warning">'.esc_html($error).'</p>';
    echo '<div class="cio-buttons">';
    button($locked?'unlock':'lock',$locked?'Unlock':'Lock',$id);
    if (!$locked && !$recovery) {
        if ($excluded) button('include','Include and analyze',$id);
        elseif (!$pending) {
            if ($stage && $stage['files'] && !$error) {
                review_dialog($id,$stage);
                if (!get_option('cio_scan') && workflow_candidate($id)) button('optimize','Approve & Optimize',$id,$stage['token'],true);
            }
            button('analyze','Analyze',$id);
            button('detail','Fine text',$id);
            if ($stage) button('discard','Discard preview',$id);
            elseif ($active) button('restore','Use originals',$id);
        }
    }
    echo '</div>';
    if ($locked) echo '<p>Optimizer changes are blocked until unlocked.</p>';
    if ($active && !$locked && !$pending && !$stage) storage_actions($id,$active,$recovery);
    echo '</div></article>';
}


function dashboard() {
    global $wpdb;
    $s=stats();
    $o=settings();
    $notice=get_transient('cio_notice_'.get_current_user_id());
    if ($notice) delete_transient('cio_notice_'.get_current_user_id());
    $filters=['all'=>'All images','stage'=>'Analyzed','locked'=>'Locked','result'=>'Optimized','recovery'=>'Rollback','error'=>'Issues'];
    $retry_ids=wp_parse_id_list(get_option('cio_last_retry',[]));
    if ($s['reviewed']) $filters['reviewed']='Previously approved';
    if ($retry_ids) $filters['retry']='Last retry';
    $view=sanitize_key($_GET['view'] ?? 'all');
    if (!isset($filters[$view])) $view='all';
    $search=sanitize_text_field(wp_unslash($_GET['find'] ?? ''));
    $focus=absint($_GET['image'] ?? 0);
    $page=max(1,absint($_GET['paged'] ?? 1));
    $has=static function($key) use ($wpdb) {
        return $wpdb->prepare("EXISTS (SELECT 1 FROM $wpdb->postmeta m WHERE m.post_id=p.ID AND m.meta_key=%s)",'_cio_'.$key);
    };
    $where=" FROM $wpdb->posts p WHERE p.post_type='attachment' AND p.post_status='inherit' AND (p.post_mime_type IN ('image/jpeg','image/png') OR ".$has('recovery').')';
    if ($view==='retry') $where.=' AND p.ID IN ('.implode(',',$retry_ids).')';
    elseif ($view!=='all') $where.=' AND '.$has($view);
    if ($focus) $where.=$wpdb->prepare(' AND p.ID=%d',$focus);
    if ($search!=='') {
        $like='%'.$wpdb->esc_like($search).'%';
        $where.=$wpdb->prepare(" AND (p.post_title LIKE %s OR p.ID=%d OR EXISTS (SELECT 1 FROM $wpdb->postmeta f WHERE f.post_id=p.ID AND f.meta_key='_wp_attached_file' AND f.meta_value LIKE %s))",$like,absint($search),$like);
    }
    $total=(int)$wpdb->get_var("SELECT COUNT(*)".$where);
    $pages=max(1,(int)ceil($total/12));
    $page=min($pages,$page);
    $ids=$wpdb->get_col("SELECT p.ID".$where.' ORDER BY p.ID DESC LIMIT 12 OFFSET '.(($page-1)*12));
    if ($ids) update_meta_cache('post',$ids);
    ?>
    <div class="wrap cio">
    <h1>Calico Image Optimizer</h1>
    <?php if ($notice) echo '<div class="notice '.($notice[1]?'notice-error':'notice-success').'"><p>'.esc_html($notice[0]).'</p></div>';
    if (!$s['webp']) echo '<div class="notice notice-error"><p>Enable WebP in GD or Imagick to analyze images.</p></div>'; ?>
    <section class="cio-settings">
    <?php form_start('save',0,'','id="cio-settings"'); ?>
    <div class="cio-line"><h2>Image settings</h2><span role="status" data-saved><?php echo $o['serve']?'Optimized delivery enabled':'Optimized delivery paused'; ?></span></div>
    <div class="cio-switches">
    <?php foreach ([
        'serve'=>['Serve Optimized Images','Show optimized copies to visitors. Turn off to use available originals without losing optimized copies.'],
        'auto_commit'=>['Automatically Optimize New Uploads','Approve and optimize future JPEG and PNG uploads without review. Originals are kept.']
    ] as $key=>$copy) { ?>
    <label class="cio-switch">
        <input type="checkbox" role="switch" aria-label="<?php echo esc_attr($copy[0]); ?>" name="<?php echo esc_attr($key); ?>" <?php checked($o[$key]); ?>>
        <span class="cio-track" aria-hidden="true"></span>
        <span class="cio-on" aria-hidden="true"></span>
        <strong><?php echo esc_html($copy[0]); ?></strong>
        <span class="cio-help"><?php echo esc_html($copy[1]); ?></span>
    </label>
    <?php } ?>
    </div>
    <?php if ($s['recovery']) echo '<p class="cio-warning">Removed originals must be restored from their recovery ZIP before they can be served again.</p>'; ?>
    <div class="cio-options">
    <?php foreach (['quality'=>['Quality',40,100],'width'=>['Maximum width (px)',640,8192]] as $key=>$range)
        printf('<label>%s <input name="%s" type="number" required min="%d" max="%d" value="%d"></label>',esc_html($range[0]),esc_attr($key),$range[1],$range[2],$o[$key]);
    foreach (['auto'=>'Analyze new uploads automatically','backgrounds'=>'Optimize CSS backgrounds','loading'=>'Prioritize large images and lazy-load later images','avif'=>'Prefer smaller AVIF copies'.(!$s['avif']?' (encoder unavailable)':'')] as $key=>$label)
        echo '<label><input type="checkbox" name="'.esc_attr($key).'" '.checked($o[$key],true,false).' '.disabled($key==='avif' && !$s['avif'],true,false).'> '.esc_html($label).'</label>'; ?>
    </div>
    <div class="cio-line"><span>Auto-optimization includes analysis. Quality and format changes apply to new previews.</span>
    <?php submit_button('Save settings','primary','submit',false); ?></div>
    </form></section>
    <section class="cio-head">
    <div class="cio-line"><h2>Image analysis</h2>
    <div class="cio-buttons"><?php
        if ($s['scan']) button('stop','Stop analysis');
        else button('scan','Analyze library',0,'',true);
        if ($s['pending'] || $s['scan']) button('tick','Run next batch');
    ?></div></div>
    <p>Analysis creates previews only. Compare individual previews, lock exceptions, or approve and optimize in bulk. Originals stay forever unless you manually delete them with a verified backup.</p>
    <?php if (!$s['scan'] && $s['pending']) { ?>
    <div id="cio-queue" data-total="<?php echo (int)$s['pending']; ?>">
    <progress aria-label="Individual analysis queue" max="<?php echo (int)$s['pending']; ?>" value="0"></progress>
    <p role="status"><?php echo (int)$s['pending']; ?> queued individually. WordPress processes up to four at a time.</p></div>
    <?php } ?>
    <div class="cio-metrics"><?php
    foreach (['Analyzed sources'=>$s['analysis_bytes'],'Preview storage'=>$s['preview_bytes'],'Originals kept'=>$s['retained'],'Optimized copies'=>$s['disk'],'Potential download savings'=>$s['saved'],'Ready to reclaim'=>$s['reclaim'],'Removed from disk'=>$s['recovered']] as $label=>$value)
        echo '<div>'.esc_html($label).'<b>'.esc_html(amount($value)).'</b></div>';
    ?></div>
    <p>Preview savings across all sizes <b><?php echo esc_html(amount($s['potential'])); ?></b>. Optimized totals count managed files. Removed bytes exclude any restored originals.</p>

    </section>
    <?php workflow_panel($s); bulk_panel(); ?>
    <div class="cio-line"><h2>Media bin · <?php echo (int)$total; ?></h2>
    <form method="get"><input type="hidden" name="page" value="calico-images"><input type="hidden" name="view" value="<?php echo esc_attr($view); ?>">
    <input aria-label="Search images" type="search" name="find" placeholder="Title, filename or ID" value="<?php echo esc_attr($search); ?>"><button class="button">Search</button></form></div>
    <nav><?php foreach ($filters as $key=>$label) echo '<a '.($key===$view?'aria-current="page"':'').' href="'.esc_url(bin_url(['view'=>$key])).'">'.esc_html($label).'</a>'; ?></nav>
    <?php
    if ($view==='error' && !$focus && $search==='' && !$s['scan'] && ($retry=path_error_ids())) {
        button('retry_paths','Retry '.count($retry).' thumbnail path errors',0,hash('sha256',implode(',',$retry)));
        echo '<p>Queue previews across all issue pages. Elementor manages its own cached crops.</p>';
    }
    form_start('optimize_batch',0,'','id="cio-batch"'); ?>
    <label><input type="checkbox" data-all> Select eligible images on this page</label>
    <button class="button button-primary" disabled data-batch>Approve &amp; Optimize Selected</button></form>
    <p class="cio-feedback" role="status"></p>
    <div class="cio-cards"><?php foreach ($ids as $id) card((int)$id); ?></div>
    <?php if (!$ids) echo '<p>No matching images. <a href="'.esc_url(bin_url()).'">View all images</a></p>';
    if ($pages>1) echo '<div class="tablenav">'.wp_kses_post(paginate_links(['base'=>add_query_arg('paged','%#%',bin_url(['view'=>$view,'find'=>$search])),'format'=>'','current'=>$page,'total'=>$pages])).'</div>';
    echo '</div>';
}
