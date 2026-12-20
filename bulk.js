(() => {
  'use strict';
  const panel = document.querySelector('#cio-library');
  if (!panel) return;
  const el = selector => panel.querySelector(selector);
  const scan = el('[data-scan]'), save = el('[data-export]'), input = el('[data-file]');
  const progress = el('progress'), status = el('[data-status]'), stop = el('[data-stop]');
  const plan = el('[data-plan]'), agree = el('[data-confirm]'), apply = el('[data-apply]');
  const pick = el('select'), refresh = el('[data-refresh]');
  const fmt = n => n >= 1048576 ? (n/1048576).toFixed(1)+' MB' : Math.ceil(n/1024)+' KB';
  const total = rows => rows.reduce((sum,r) => sum + r.bytes,0);
  const requireOK = (ok, msg='Invalid or damaged bulk ZIP. Choose the unchanged download.') => {
    if (!ok) throw Error(msg);
  };
  let eligible=[], matches=[], mode='', running=false, stopped=false, verifiedFile=null;
  function resetPlan() {
    plan.hidden=true;
    agree.checked=false;
    matches=[];
    verifiedFile=null;
  }
  function notify(text, value, max) {
    status.textContent=text;
    progress.hidden=!max;
    if (max) { progress.max=max; progress.value=value; }
  }
  function checkStop() {
    requireOK(!stopped, 'Stopped. No further images will be processed.');
  }
  async function run(work) {
    if (running) return;
    stopped=false;
    running=true;
    status.classList.remove('cio-warning');
    stop.hidden=false;
    panel.querySelectorAll('input,select,button:not([data-stop])').forEach(b=>b.disabled=true);
    try {
      requireOK(window.crypto?.subtle, 'Open WordPress over HTTPS to verify backup files.');
      await work();
    } catch(e) {
      status.classList.add('cio-warning');
      notify(e.name==='AbortError'?'Canceled.':e.message);
    } finally {
      stop.hidden=true;
      running=false;
      panel.querySelectorAll('input,select,button').forEach(b=>b.disabled=false);
      apply.disabled=!agree.checked || !matches.length;
      save.disabled=!eligible.length;
    }
  }
  stop.onclick=()=>{ stopped=true; stop.disabled=true; };
  async function request(cmd, fields={}) {
    const body = new FormData();
    const data = {action:'cio_library',nonce:panel.dataset.nonce,cmd,...fields};
    for (const [key,value] of Object.entries(data)) {
      if (value instanceof Blob) body.append(key,value,'attachment.zip');
      else body.append(key,value);
    }
    const response=await fetch(panel.dataset.endpoint,{method:'POST',credentials:'same-origin',body});
    if (cmd==='export' && response.ok && response.headers.get('content-type')?.startsWith('application/zip')) {
      const bytes=new Uint8Array(await response.arrayBuffer());
      requireOK(await sha(bytes)===response.headers.get('X-Calico-Digest'),'Download integrity check failed for #'+fields.id);
      return bytes;
    }
    const result=await response.json().catch(()=>null);
    requireOK(result?.success,typeof result?.data==='string'?result.data:'WordPress request failed. Check upload limits or refresh your session.');
    return result.data;
  }
  async function sha(bytes) {
    return [...new Uint8Array(await crypto.subtle.digest('SHA-256',bytes))].map(n=>n.toString(16).padStart(2,'0')).join('');
  }

  // Store each existing, independently recoverable ZIP as-is. ZIP64 extends the
  // directory when the aggregate passes 4 GiB or 65,534 entries.
  const crcTable=Uint32Array.from({length:256},(_,v)=>{
    for(let i=0;i<8;i++) v=(v&1)?(v>>>1)^0xedb88320:v>>>1;
    return v;
  });
  function crc32(bytes) {
    let crc=0xffffffff;
    for(let i=0;i<bytes.length;i++) crc=crcTable[(crc^bytes[i])&255]^(crc>>>8);
    return (crc^0xffffffff)>>>0;
  }
  const U32=0xffffffff;
  function record(length) {
    const bytes=new Uint8Array(length), view=new DataView(bytes.buffer);
    let pos=0;
    return {
      bytes,
      u16(v){view.setUint16(pos,v,true);pos+=2;return this;},
      u32(v){view.setUint32(pos,v,true);pos+=4;return this;},
      u64(v){return this.u32(v).u32(Math.floor(v/4294967296));},
      append(v){bytes.set(v,pos);pos+=v.length;return this;}
    };
  }
  function header(row,central=false) {
    const name=new TextEncoder().encode('calico-'+row.id+'-'+row.token+'.zip');
    const big=central && row.offset>=U32;
    const h=record((central?46:30)+name.length+(big?12:0));
    if (central) h.u32(0x02014b50).u16(45);
    else h.u32(0x04034b50);
    h.u16(big?45:20).u16(0).u16(0).u16(0).u16(33).u32(row.crc).u32(row.size).u32(row.size)
      .u16(name.length).u16(big?12:0);
    if (central) h.u16(0).u16(0).u16(0).u32(0).u32(big?U32:row.offset);
    h.append(name);
    if (big) h.u16(1).u16(8).u64(row.offset);
    return h.bytes;
  }
  function footer(rows,offset) {
    const parts=rows.map(r=>header(r,true));
    const length=parts.reduce((s,b)=>s+b.length,0), n=rows.length;
    if (offset>=U32 || length>=U32 || n>=65535) {
      parts.push(record(56).u32(0x06064b50).u64(44).u16(45).u16(45).u32(0).u32(0)
        .u64(n).u64(n).u64(length).u64(offset).bytes);
      parts.push(record(20).u32(0x07064b50).u32(0).u64(offset+length).u32(1).bytes);
    }
    parts.push(record(22).u32(0x06054b50).u16(0).u16(0).u16(Math.min(n,65535))
      .u16(Math.min(n,65535)).u32(Math.min(length,U32)).u32(Math.min(offset,U32)).u16(0).bytes);
    return new Blob(parts);
  }
  async function download() {
    resetPlan();
    const filename='calico-recovery-'+location.hostname+'-'+new Date().toISOString().slice(0,10)+'-'+Date.now()+'.zip';
    // Stream directly to the chosen disk on supporting browsers.
    const handle=window.showSaveFilePicker ? await window.showSaveFilePicker({
      suggestedName:filename,types:[{description:'ZIP archive',accept:{'application/zip':['.zip']}}]
    }):null;
    const stream=handle ? await handle.createWritable() : null;
    const parts=[], rows=[];
    const write=async part=>{if(stream) await stream.write(part); else parts.push(new Blob([part]));};
    let offset=0;
    try {
      for (const {id,token} of eligible) {
        checkStop();
        notify('Backing up #'+id+' · '+rows.length+' of '+eligible.length,rows.length,eligible.length);
        const data=await request('export',{id,token});
        requireOK(data.length>0 && data.length<U32,'Individual backup too large for #'+id);
        const row={id,token,size:data.length,crc:crc32(data),offset};
        const prefix=header(row);
        await write(prefix);
        await write(data);
        offset+=prefix.length+data.length;
        rows.push(row);
      }
      checkStop();
      await write(footer(rows,offset));
      if (stream) await stream.close();
      else {
        const link=document.createElement('a');
        link.href=URL.createObjectURL(new Blob(parts,{type:'application/zip'}));
        link.download=filename;
        link.click();
        setTimeout(()=>URL.revokeObjectURL(link.href),120000);
      }
      notify('One ZIP prepared for '+rows.length+' images. Save it safely, then select it for verification. No originals removed.');
    } catch(e) {
      if(stream) await stream.abort().catch(()=>{});
      throw e;
    }
  }
  async function bytes(file,start,length) {
    requireOK(start+length<=file.size);
    return new Uint8Array(await file.slice(start,start+length).arrayBuffer());
  }
  const equal=(a,b)=>a.length===b.length && a.every((v,i)=>v===b[i]);
  async function readArchive(file) {
    const rows=[], seen=new Set();
    let offset=0;
    while(offset<file.size) {
      checkStop();
      notify('Verifying saved ZIP · '+rows.length+' images checked',offset,file.size);
      const fixed=await bytes(file,offset,30), view=new DataView(fixed.buffer);
      if(view.getUint32(0,true)===0x02014b50) break;
      requireOK(view.getUint32(0,true)===0x04034b50);
      const len=view.getUint16(26,true), size=view.getUint32(18,true);
      requireOK(len<=60 && size>0 && size<U32);
      const prefix=await bytes(file,offset,30+len);
      const name=new TextDecoder().decode(prefix.slice(30));
      const match=/^calico-([1-9][0-9]*)-([a-f0-9]{24})\.zip$/.exec(name);
      requireOK(match && !seen.has(match[1]),'Select a Calico bulk recovery ZIP, not an individual image backup.');
      seen.add(match[1]);
      const row={id:Number(match[1]),token:match[2],offset,size,crc:view.getUint32(14,true),start:offset+prefix.length};
      requireOK(Number.isSafeInteger(row.id) && equal(prefix,header(row)));
      const data=await bytes(file,row.start,size);
      requireOK(crc32(data)===row.crc);
      row.digest=await sha(data);
      rows.push(row);
      offset=row.start+size;
    }
    requireOK(rows.length);
    const end=footer(rows,offset);
    requireOK(file.size===offset+end.size && equal(await bytes(file,offset,end.size),new Uint8Array(await end.arrayBuffer())));
    return rows;
  }
  scan.onclick=()=>run(async()=>{
    eligible=[];
    resetPlan();
    el('[data-summary]').textContent='Checking the entire media library…';
    let cursor=0,ceiling=0;
    const rows=[];
    do {
      checkStop();
      const page=await request('list',{cursor,ceiling});
      rows.push(...page.rows);
      cursor=page.cursor;
      ceiling=page.ceiling;
      notify(rows.length+' eligible so far…');
    } while(cursor);
    eligible=rows;
    el('[data-summary]').textContent=rows.length+' eligible images · '+fmt(total(rows))+' of originals.';
    notify(rows.length?'Only the versions in this list will be included.':'No eligible images. Approve and optimize previews first.');
  });
  save.onclick=()=>run(download);
  input.onchange=()=>{resetPlan();notify('');};
  async function verify(operation) {
    resetPlan();
    mode=operation;
    const file=input.files[0];
    requireOK(file,'Select a saved bulk recovery ZIP first.');
    const rows=await readArchive(file);
    const found=[];
    for (let i=0;i<rows.length;i+=40) {
      checkStop();
      notify('Checking current versions…',i,rows.length);
      const group=rows.slice(i,i+40);
      const entries=group.map(({id,token,digest})=>({id,token,digest}));
      const approved=await request('check',{mode,entries:JSON.stringify(entries)});
      for(const item of approved) found.push({...group.find(r=>r.id===item.id),...item});
    }
    requireOK(found.length,'No eligible matching versions. Check the site, locks and current image status.');
    verifiedFile=file;
    matches=found;
    const deleting=mode==='delete';
    el('[data-count]').textContent=matches.length+' matching images · '+fmt(total(matches))+' · '+(rows.length-matches.length)+' skipped.';
    el('[data-pick]').hidden=deleting;
    pick.replaceChildren(new Option('All matching images',''));
    const list=el('ol');
    list.replaceChildren();
    for (const item of matches) {
      const label='#'+item.id+' '+item.title+' · '+fmt(item.bytes);
      const li=document.createElement('li');
      li.textContent=label;
      list.append(li);
      if(!deleting) pick.add(new Option(label,String(item.id)));
    }
    el('[data-warning]').textContent=deleting
      ? 'Keep this ZIP off site and the plugin active for old links. Each image is processed separately. Stopping does not undo completed removals.'
      : 'Restores original files and metadata. Delivery settings stay unchanged. Allow enough free disk space.';
    el('[data-label]').textContent=deleting?'I visually checked the listed versions, saved this ZIP and want to delete the listed originals.':'I want to restore the selected originals.';
    apply.textContent=deleting?'Delete verified originals':'Roll back deletion';
    apply.classList.toggle('cio-danger',deleting);
    plan.hidden=false;
    notify('ZIP checked. Review the list before confirming.');
  }
  panel.querySelectorAll('[data-mode]').forEach(b=>b.onclick=()=>run(()=>verify(b.dataset.mode)));
  agree.onchange=()=>{apply.disabled=!agree.checked;};
  pick.onchange=()=>{agree.checked=false;apply.disabled=true;};
  apply.onclick=()=>run(async()=>{
    const rows=mode==='rollback' && pick.value ? matches.filter(r=>String(r.id)===pick.value) : matches;
    const file=verifiedFile;
    requireOK(agree.checked && rows.length && file && file===input.files[0],'Verify the ZIP again.');
    if (!confirm((mode==='delete'?'Delete originals for ':'Restore originals for ')+rows.length+' images ('+fmt(total(rows))+')?')) return;
    const errors=[];
    let completed=0,skipped=0,reclaimed=0;
    refresh.hidden=false;
    eligible=[];
    el('[data-summary]').textContent='Refresh the eligible list after this operation.';
    resetPlan();
    for (const row of rows) {
      if(stopped) break;
      const {id,token,start,size,routes}=row;
      notify('Processing #'+id+' · '+completed+' completed, '+skipped+' skipped, '+errors.length+' failed',completed+skipped+errors.length,rows.length);
      try {
        for (const url of routes) {
          const res=await fetch(url,{cache:'no-store',credentials:'same-origin'});
          requireOK(res.ok && (await res.json().catch(()=>null))?.data===token,'Old URL routing test failed.');
        }
        const result=await request('apply',{id,token,mode,confirmed:mode,approval:panel.dataset[mode],archive:file.slice(start,start+size,'application/zip')});
        if(result.skipped) skipped++;
        else {completed++;reclaimed+=result.bytes;}
      } catch(e) {
        errors.push('#'+id+' '+e.message);
        if(!navigator.onLine || errors.length>=5) break;
      }
    }
    const left=rows.length-completed-skipped-errors.length;
    notify(completed+' '+(mode==='delete'?'removed':'restored')+' ('+fmt(reclaimed)+') · '+skipped+' skipped · '+left+' not attempted · '+errors.length+' errors. '+errors.join(' ')+
      (errors.length || left?' Refresh to confirm status, then check the same ZIP to retry remaining images.':''));
    if(errors.length) status.classList.add('cio-warning');
  });
})();
