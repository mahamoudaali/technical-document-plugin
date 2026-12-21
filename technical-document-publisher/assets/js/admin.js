(function () {
  'use strict';
  const C = window.TDPUB;
  if (!C) return;
  async function api(path, opt = {}, retry = true) {
    const response = await fetch(C.rest + path, {
      ...opt, credentials: 'same-origin', cache: 'no-store',
      headers: { 'X-WP-Nonce': C.nonce }
    });
    const data = await response.json().catch(() => null);
    if (response.status === 403 && data?.code === 'rest_cookie_invalid_nonce') {
      // Only replay a request WordPress rejected before dispatch.
      if (retry && C.refresh) {
        const refresh = await fetch(C.refresh, { credentials: 'same-origin', cache: 'no-store' });
        const nonce = (await refresh.text()).trim();
        if (refresh.ok && /^[a-z0-9]{10}$/i.test(nonce)) {
          C.nonce = nonce;
          return api(path, opt, false);
        }
      }
      throw new Error('Session expired. Sign in again and reload this page.');
    }
    if (!response.ok || !data) throw new Error(data?.message || 'Unexpected server response (' + response.status + '). Check import history before retrying.');
    C.nonce = response.headers.get('X-WP-Nonce') || C.nonce;
    return data;
  }
  const el = key => document.getElementById('tdp-' + key);
  const form = document.getElementById('tdpub-import');
  if (form) {
    const status = el('status'), pick = el('pick'), input = el('file'), zone = el('drop');
    let file = null, busy = false;
    function say(t, cls = '') {
      status.className = 'tdp-status ' + cls;
      status.textContent = t;
    }
    function select(files, media = null) {
      file = null;
      el('att').value = '';
      el('picked').textContent = '';
      say('');
      if (!files || files.length !== 1) return say('Choose one file at a time.', 'err');
      const f = files[0];
      if (!/\.(docx|pdf)$/i.test(f.name)) return say('Choose a DOCX or PDF file.', 'err');
      if (!media && (!f.size || f.size > C.maxBytes)) return say('File empty or larger than the upload limit.', 'err');
      if (media) el('att').value = media.id;
      else file = f;
      el('picked').textContent = f.name;
      return true;
    }
    input.addEventListener('change', () => select(input.files));
    if (pick && window.wp && wp.media) {
      pick.addEventListener('click', () => {
        const frame = wp.media({ title: C.i18n.pick, library: { type: ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/pdf'] }, multiple: false });
        frame.on('select', () => {
          const a = frame.state().get('selection').first().toJSON();
          input.value = '';
          select([{ name: a.filename }], a);
        });
        frame.open();
      });
    }
    zone.addEventListener('dragover', e => {
      e.preventDefault();
      if (!busy) zone.classList.add('active');
    });
    zone.addEventListener('dragleave', () => zone.classList.remove('active'));
    zone.addEventListener('drop', e => {
      e.preventDefault();
      zone.classList.remove('active');
      if (busy) return;
      input.value = '';
      if (select(e.dataTransfer.files)) start();
    });
    form.addEventListener('submit', e => { e.preventDefault(); start(); });
    function link(url, label) {
      if (!url) return;
      const a = document.createElement('a');
      a.href = url;
      if (!['http:', 'https:'].includes(a.protocol)) return;
      a.textContent = label;
      status.appendChild(a);
    }
    async function start() {
      if (busy) return;
      const fd = new FormData();
      if (file) fd.append('file', file);
      else if (el('att').value) fd.append('attachment_id', el('att').value);
      else return say('Choose a Word or PDF file first.', 'err');
      for (const k of ['lang','fam','category','classification']) {
        if (el(k)) fd.append(k === 'fam' ? 'family_id' : k, el(k).value);
      }
      busy = true;
      const controls = Array.from(form.elements).filter(c => !c.disabled);
      controls.forEach(c => { c.disabled = true; });
      form.setAttribute('aria-busy','true');
      say(C.i18n.queued);
      let id;
      try {
        let job = await api('/imports', { method:'POST', body:fd });
        id = Number(job.id);
        if (!Number.isSafeInteger(id) || id < 1) throw new Error('Missing import ID. Check import history.');
        const path = '/imports/' + id;
        for (let i = 0; i < 400; i++) {
          if (job.status === 'succeeded') {
            say(C.i18n.succeeded, 'ok');
            link(job.edit_url, C.i18n.open);
            link(job.preview_url, 'Preview');
            return;
          }
          if (['failed','cancelled'].includes(job.status)) throw new Error([C.i18n.failed,job.error_code,job.message].filter(Boolean).join(' '));
          say((job.status === 'running' ? C.i18n.running : C.i18n.queued) + ' #' + id);
          await new Promise(resolve => setTimeout(resolve, i ? 2500 : 300));
          job = i === 0 && job.status === 'queued' ? await api(path + '/run', {method:'POST'}) : await api(path);
        }
        throw new Error('Check import history for completion.');
      } catch (e) {
        say((id ? '#' + id + ' ' : '') + e.message, 'err');
      } finally {
        controls.forEach(c => { c.disabled = false; });
        form.setAttribute('aria-busy','false');
        busy = false;
      }
    }
  }
  const finder = document.getElementById('tdp-find');
  if (finder) finder.addEventListener('input', () => {
    document.querySelectorAll('.tdp-choice').forEach(label => {
      label.style.display = label.textContent.toLowerCase().includes(finder.value.toLowerCase()) ? 'block' : 'none';
    });
  });
  const result = document.getElementById('tdp-review-result');
  if (!result) return;
  const panel = result.closest('.tdpub-admin');
  const save = document.getElementById('tdp-save-review');
  const data = window.wp?.data;
  if (save && data?.dispatch('core/editor')?.savePost) {
    save.hidden = false;
    save.addEventListener('click', async () => {
      save.disabled = true;
      result.textContent = 'Saving…';
      try {
        await data.dispatch('core/editor').savePost();
        const editor = data.select('core/editor');
        if (!editor.didPostSaveRequestSucceed() || editor.isEditedPostDirty()) {
          throw new Error('Review the editor warnings and save again.');
        }
        location.reload();
      } catch (error) {
        result.textContent = error.message;
        save.disabled = false;
      }
    });
  }
  let dirty = false;
  const markDirty = event => { if (event.target.name) dirty = true; };
  panel.addEventListener('change', markDirty);
  panel.addEventListener('input', markDirty);
  panel.querySelectorAll('.tdp-transition, #tdp-publish').forEach(button => {
    button.addEventListener('click', async () => {
      const editor = window.wp?.data?.select('core/editor');
      if (dirty || editor?.isEditedPostDirty() || editor?.isSavingPost()) {
        result.textContent = 'Save your changes, then reload the page to review the saved edition.';
        return;
      }
      const op = button.dataset.op || 'publish';
      if (!window.confirm(op === 'publish' ? C.i18n.confirm : button.textContent.trim() + '?')) return;
      button.disabled = true;
      result.textContent = 'Saving…';
      try {
        await api('/documents/' + button.dataset.id + '/' + op, {method: 'POST'});
        location.reload();
      } catch (error) {
        result.textContent = error.message;
        button.disabled = false;
      }
    });
  });
})();
