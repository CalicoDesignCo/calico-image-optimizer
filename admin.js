(() => {
  const bin = document.querySelector('.cio');
  if (!bin) return;
  const settings=bin.querySelector('#cio-settings');
  if (settings) {
    const auto=settings.elements.auto, optimize=settings.elements.auto_commit;
    const sync=()=>{
      if (optimize.checked) auto.checked=true;
      auto.disabled=optimize.checked;
    };
    sync();
    settings.addEventListener('change',()=>{
      sync();
      settings.querySelector('[data-saved]').textContent='Unsaved changes · Choose Save settings to apply';
    });
  }
  const boxes = () => [...bin.querySelectorAll('input[form="cio-batch"]')];
  const all = bin.querySelector('[data-all]');
  const batch = bin.querySelector('[data-batch]');
  function update() {
    const selected = boxes();
    const n = selected.filter(input => input.checked).length;
    batch.disabled = !n;
    batch.textContent = n ? 'Approve & Optimize Selected (' + n + ')' : 'Approve & Optimize Selected';
    all.checked = n > 0 && n === selected.length;
    all.indeterminate = n > 0 && n < selected.length;
    all.disabled = !selected.length;
  }
  all.addEventListener('change', () => {
    boxes().forEach(input => input.checked = all.checked);
    update();
  });
  bin.addEventListener('change', update);
  update();
  const feedback = bin.querySelector('.cio-feedback');
  function nextPreview(card) {
    const cards = [...bin.querySelectorAll('article')];
    const next = cards.slice(cards.indexOf(card)+1).find(c => c.querySelector('[data-open]'));
    if (next) next.querySelector('[data-open]').click();
    else feedback.textContent = 'End of this page. Select any images you want to optimize.';
  }
  bin.addEventListener('click', async event => {
      const target = event.target;
      const modal = target.closest('dialog');
      if (target.matches('[data-close]')) modal.close();
      if (target.matches('[data-next]')) {
        modal.close();
        nextPreview(target.closest('article'));
      }
      if (target.matches('[data-lock]')) target.closest('article').querySelector('input[name=job][value=lock]').form.requestSubmit();
      const button = target.closest('[data-open]');
      if (!button) return;
      const dialog = document.getElementById(button.dataset.open);
      const review = dialog.querySelector('[data-review]');
      const status = dialog.querySelector('.cio-load');
      review.disabled = true;
      dialog.showModal();
      try {
        await Promise.all([...dialog.querySelectorAll('img')].map(async img => {
          img.src = img.dataset.full;
          await img.decode();
          if (!img.naturalWidth) throw Error();
        }));
        status.textContent = 'Both images loaded. Optimization keeps the originals.';
        review.disabled = review.hasAttribute('data-scanning');
      } catch { status.textContent = 'Both images must load before review. Check the images or analyze again.'; }
  });
  bin.addEventListener('submit', async event => {
      const form = event.target;
      const job = form.querySelector('input[name=job]')?.value;
      if (job==='optimize_batch') {
        const count=boxes().filter(i=>i.checked).length;
        if (!count || !confirm('Approve & Optimize '+count+' selected images? Originals will be kept.')) event.preventDefault();
        return;
      }
      if (['lock','unlock'].includes(job)) {
        event.preventDefault();
        const card = form.closest('article');
        const modal = card.querySelector('dialog[open]');
        const status = modal?.querySelector('.cio-load') || feedback;
        const data = new FormData(form);
        data.append('inline','1');
        form.querySelector('button').disabled = true;
        try {
          const response = await fetch(form.getAttribute('action'), {method:'POST',body:data});
          const result = await response.json();
          if (!result.success) throw Error(result.data);
          const tpl = document.createElement('template');
          tpl.innerHTML = result.data;
          const next = tpl.content.querySelector('article');
          if (!next) throw Error('Refresh the media bin.');
          modal?.close();
          card.replaceWith(next);
          feedback.textContent = 'Image ' + job + 'ed.';
          update();
          next.querySelector('button')?.focus({preventScroll:true});
        } catch(err) {
          status.textContent = err.message || 'Refresh to check image status.';
          form.querySelector('button').disabled = false;
        }
        return;
      }
      if (!form.matches('[data-routes]')) return;
      event.preventDefault();
      if (!confirm('Delete these original files from the server? Keep the recovery ZIP to undo this.')) return;
      const status = form.querySelector('[role=status]');
      const button = form.querySelector('button');
      button.disabled = true;
      status.textContent = 'Testing redirects for old image links…';
      try {
        for (const url of JSON.parse(form.dataset.routes)) {
          const response = await fetch(url, {cache:'no-store', credentials:'same-origin'});
          if (!response.ok || !(await response.json()).success) throw Error();
        }
        status.textContent = 'Verifying backup…';
        form.submit();
      } catch {
        status.textContent = 'Old URLs cannot be verified on this host. Originals kept.';
        button.disabled = false;
      }
  });
})();
