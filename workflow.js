(() => {
  const panel = document.querySelector('#cio-workflow');
  if (!panel) return;
  const bar = panel.querySelector('progress'), status = panel.querySelector('[role=status]');
  const refresh = panel.querySelector('[data-results]');
  const run = panel.dataset.run;
  const request = async (cmd, args) => {
    const response = await fetch(panel.dataset.endpoint, {method:'POST', credentials:'same-origin',
      body:new URLSearchParams({action:'cio_workflow', nonce:panel.dataset.nonce, cmd, ...args})});
    const result = await response.json();
    if (!result.success) throw Error(result.data || 'Refresh to check progress.');
    return result.data;
  };
  function show(n,total,label) {
    bar.hidden = false;
    bar.max = Math.max(1,total);
    bar.value = Math.min(n,bar.max);
    status.textContent = label + ' · ' + n + ' of ' + total + ' (' +
      (total ? Math.min(100,Math.floor(n*100/total)) : 100) + '%)';
  }
  async function scan() {
    try {
      const data = await request('progress',{run});
      if (data.scan && (data.scan.run || '')===run) {
        show(data.scan.count,data.scan.total ?? bar.max,'Processed');
        status.textContent += ' · ' + data.pending + ' individually queued · ' + data.errors + ' library issues';
        setTimeout(scan,2000);
        return;
      }
      if (data.finished) {
        bar.value=bar.max;
        status.textContent='Scan complete (100%) · ' + data.errors + ' library issues. Refresh for updated totals.';
      } else status.textContent='Scan stopped or changed. Refresh to check progress.';
    } catch {
      status.textContent='Live progress unavailable. WordPress can continue in the background. Refresh to reconnect.';
    }
    refresh.hidden=false;
    document.querySelectorAll('.cio-head input[value="stop"], .cio-head input[value="tick"]').forEach(i=>i.form.hidden=true);
  }
  if (panel.dataset.run || !panel.querySelector('[data-work]')) { scan(); return; }
  const queue=document.querySelector('#cio-queue');
  if (queue) {
    const gauge=queue.querySelector('progress'), message=queue.querySelector('[role=status]');
    let total=Number(queue.dataset.total);
    const poll=async()=>{
      try {
        const data=await request('progress',{run:''});
        total=Math.max(total,data.pending);
        gauge.max=total;
        gauge.value=total-data.pending;
        message.textContent=data.pending ? data.pending+' remaining · '+(total-data.pending)+' processed since opening this page' :
          'Queue finished. Refresh for updated previews and totals.';
        if (data.pending) setTimeout(poll,5000);
        else {
          const link=document.createElement('a');
          link.href=location.href;
          link.textContent='Refresh media bin';
          queue.append(link);
        }
      } catch { message.textContent='Refresh to check the queue.'; }
    };
    setTimeout(poll,5000);
  }
  const controls = [...panel.querySelectorAll('[data-work]')], stop = panel.querySelector('[data-halt]');
  let halted=false;
  stop.onclick=()=>{halted=true; stop.disabled=true;};
  controls.forEach(control=>control.onclick=async()=>{
    if (control.disabled) return;
    const mode=control.dataset.work, crops=mode==='crops';
    let cursor=0, ceiling=0, processed=0, done=0;
    const rows=[], failed=[];
    halted=false;
    controls.forEach(b=>b.disabled=true);
    stop.hidden=false;
    stop.disabled=false;
    bar.hidden=true;
    status.textContent=crops?'Finding optimized images with Elementor crops…':'Finding eligible previews on all pages…';
    try {
      do {
        const page=await request('list',{mode,cursor,ceiling});
        rows.push(...page.rows);
        cursor=page.cursor;
        ceiling=page.ceiling;
        if (halted) {status.textContent='Stopped. No changes made.';return;}
      } while(cursor);
      if (!rows.length) {status.textContent=crops?'No eligible Elementor crops.':'No eligible previews to optimize.';return;}
      const question=crops?'Prepare Elementor thumbnails for '+rows.length+' optimized images? Existing files and approvals stay unchanged.':'Approve & Optimize '+rows.length+' images across the entire library, including previously approved previews? Originals will be kept.';
      if (!confirm(question)) {status.textContent='Canceled. No changes made.';return;}
      refresh.hidden=false;
      refresh.textContent='View optimized images';
      const url=new URL(refresh.href);
      url.searchParams.set('view','result');
      refresh.href=url.href;
      const label=crops?'WebP thumbnails':'Optimized';
      while (processed<rows.length && !halted) {
        show(processed,rows.length,'Optimizing');
        const entries=rows.slice(processed,processed+(crops?2:4));
        const result=await request('apply',{mode,confirmed:mode,entries:JSON.stringify(entries)});
        processed+=entries.length;
        done+=result.done;
        failed.push(...result.failed);
      }
      show(processed,rows.length,halted && processed<rows.length?'Stopped':'Finished');
      status.textContent+=' · '+label+' '+done+(crops?'':' · Skipped '+(processed-done-failed.length))+
        (failed.length?' · Check images '+failed.map(id=>'#'+id).join(', '):'');
    } catch(err) {
      status.textContent='Stopped. '+done+' confirmed. Refresh before retrying. '+err.message;
    } finally {
      controls.forEach(b=>b.disabled=false);
      stop.hidden=true;
    }
  });
})();
