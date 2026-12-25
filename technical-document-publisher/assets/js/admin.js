(function () {
  'use strict';
  const C = window.TDPUB;
  if (!C) return;
  const T = (key, fallback) => C.i18n[key] || fallback;
  async function api(path, opt = {}, retry = true) {
    // WordPress answers in the site language unless a request asks for the user's own.
    const response = await fetch(C.rest + path + ((C.rest + path).includes('?') ? '&' : '?') + '_locale=user', {
      ...opt, credentials: 'same-origin', cache: 'no-store',
      headers: { Accept: 'application/json', ...opt.headers, 'X-WP-Nonce': C.nonce }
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
      throw new Error(T('expired', 'Session expired. Sign in again and reload this page.'));
    }
    if (!response.ok || !data) throw new Error(data?.message || T('unexpected', 'The server gave an unexpected answer. Check the list of recent imports before trying again.') + ' (' + response.status + ')');
    C.nonce = response.headers.get('X-WP-Nonce') || C.nonce;
    return data;
  }
  const el = key => document.getElementById('tdp-' + key);
  const form = document.getElementById('tdpub-import');
  if (form) {
    const status = el('status'), pick = el('pick'), input = el('file'), zone = el('drop');
    const bar = el('progress'), stop = el('cancel'), again = el('retry');
    let file = null, busy = false, reading = null;
    const show = (node, on) => { if (node) node.hidden = !on; };
    function say(t, cls = '') {
      status.className = 'tdp-status ' + cls;
      status.textContent = t;
    }
    function select(files, media = null) {
      file = null;
      el('att').value = '';
      el('picked').textContent = '';
      say('');
      show(again, false);
      if (!files || files.length !== 1) return say(T('one', 'Choose one file at a time.'), 'err');
      const f = files[0];
      if (!/\.(docx|pdf)$/i.test(f.name)) return say(T('type', 'Choose a DOCX or PDF file.'), 'err');
      if (!media && (!f.size || f.size > C.maxBytes)) return say(T('size', 'File empty or larger than the upload limit.'), 'err');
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
    if (stop) stop.addEventListener('click', () => { if (reading) reading.cancel(); });
    if (again) again.addEventListener('click', () => start());
    const stages = ['validating', 'reading', 'extracting', 'sections', 'preparing', 'checking'];
    function stage(name, part = 0) {
      const text = T(name, name);
      if (bar) {
        bar.max = stages.length;
        bar.value = stages.indexOf(name) + part;
      }
      if (status.textContent !== text) say(text); // one announcement for each stage, not for each page
    }
    async function checksum(blob) {
      if (!window.crypto?.subtle) return '';
      const hash = await window.crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
      return Array.from(new Uint8Array(hash), b => b.toString(16).padStart(2, '0')).join('');
    }
    // The server has checked and stored the PDF. Read it here, then hand over text, structure and pictures.
    async function readHere(job, path) {
      const headers = { 'X-TDPUB-Token': job.token };
      const json = body => ({ method: 'POST', headers: { ...headers, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
      let result, sha;
      try {
        if (!window.TDPUBPdf || !C.pdf) throw Object.assign(new Error(), { code: 'WORKER_MISSING' });
        let blob = file;
        if (!blob) {
          const response = await fetch(C.rest + path + '/source', { credentials: 'same-origin', cache: 'no-store', headers: { ...headers, 'X-WP-Nonce': C.nonce } });
          if (!response.ok) throw Object.assign(new Error(), { code: 'READ_FAILED' });
          blob = await response.blob();
        }
        stage('reading');
        reading = window.TDPUBPdf.convertFile(blob, C.pdf, { progress: (name, done, total) => stage(name, total ? done / total : 0) });
        show(stop, true);
        result = await reading.promise;
        sha = await checksum(blob);
      } catch (e) {
        return api(path + '/failure', json({ code: e.code || 'READ_FAILED' }));
      } finally {
        reading = null;
        show(stop, false);
      }
      stage('preparing');
      for (const image of result.images) {
        await api(path + '/image?name=' + encodeURIComponent(image.name), { method: 'POST', headers: { ...headers, 'Content-Type': 'image/png' }, body: image.data });
      }
      stage('checking');
      return api(path + '/result', json({ sha256: sha, ir: result.ir }));
    }
    async function start() {
      if (busy) return;
      const fd = new FormData();
      if (file) fd.append('file', file);
      else if (el('att').value) fd.append('attachment_id', el('att').value);
      else return say(T('first', 'Choose a Word or PDF file first.'), 'err');
      if (C.pdf && file && /\.pdf$/i.test(file.name) && !(window.TDPUBPdf && window.TDPUBPdf.supported())) return say(T('unsupported', 'This browser cannot read PDF files.'), 'err');
      for (const k of ['lang','fam','category','classification']) {
        if (el(k)) fd.append(k === 'fam' ? 'family_id' : k, el(k).value);
      }
      busy = true;
      const controls = Array.from(form.elements).filter(c => !c.disabled);
      controls.forEach(c => { c.disabled = true; });
      form.setAttribute('aria-busy','true');
      show(again, false);
      show(bar, true);
      stage('validating');
      let id;
      try {
        let job = await api('/imports', { method:'POST', body:fd });
        id = Number(job.id);
        if (!Number.isSafeInteger(id) || id < 1) throw new Error(T('unexpected', 'Missing import ID. Check import history.'));
        const path = '/imports/' + id;
        if (job.status === 'waiting') job = await readHere(job, path);
        for (let i = 0; i < 400; i++) {
          if (job.status === 'succeeded') {
            say(C.i18n.succeeded, 'ok');
            link(job.edit_url, C.i18n.open);
            link(job.preview_url, T('preview', 'Preview'));
            return;
          }
          if (['failed','cancelled'].includes(job.status)) throw new Error(job.status === 'cancelled' ? T('cancelled', 'Cancelled.') : [C.i18n.failed, job.message].filter(Boolean).join(': '));
          say((job.status === 'running' ? C.i18n.running : C.i18n.queued) + ' #' + id);
          await new Promise(resolve => setTimeout(resolve, i ? 2500 : 300));
          job = i === 0 && job.status === 'queued' ? await api(path + '/run', {method:'POST'}) : await api(path);
        }
        throw new Error(T('slow', 'This is taking long. Check the list of recent imports.'));
      } catch (e) {
        say((id ? '#' + id + ' ' : '') + e.message, 'err');
        show(again, true);
      } finally {
        show(bar, false);
        controls.forEach(c => { c.disabled = false; });
        form.setAttribute('aria-busy','false');
        busy = false;
      }
    }
  }
  // WordPress shows only "Publishing failed" when its own Publish button is refused. Add the reason.
  if (document.getElementById('tdp-headings')) {
    document.addEventListener('DOMContentLoaded', function () {
      window.wp?.apiFetch?.use((options, next) => next(options).catch((error) => {
        if (error?.code === 'tdpub_headings') window.wp.data.dispatch('core/notices').createErrorNotice(error.message, { id: 'tdpub-headings' });
        throw error;
      }));
    });
  }
  var pub = document.getElementById('tdp-publish');
  if (pub) {
    pub.addEventListener('click', function () {
      const version = document.querySelector('input[name="tdpub_version"]');
      // The server publishes the saved draft, so corrections that are still only on the screen would be lost.
      const editor = window.wp?.data?.select('core/editor');
      if (editor?.isEditedPostDirty?.()) {
        document.getElementById('tdp-publish-status').textContent = C.i18n.unsaved;
        return;
      }
      if (version && version.value !== pub.dataset.version) {
        document.getElementById('tdp-publish-status').textContent = C.i18n.saveFirst;
        version.focus();
        return;
      }
      const headings = document.getElementById('tdp-headings');
      if (headings && !headings.checked) {
        document.getElementById('tdp-publish-status').textContent = C.i18n.headings;
        headings.focus();
        return;
      }
      if (!window.confirm(C.i18n.confirm)) return;
      var out = document.getElementById('tdp-publish-status'); out.textContent = C.i18n.publishing; pub.disabled = true;
      api('/documents/' + pub.dataset.id + '/publish', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ headings_checked: !!headings, headings_epoch: Number((document.getElementById('tdp-headings-epoch') || {}).value || 0) }) }).then(function () { out.textContent = C.i18n.published; setTimeout(function () { location.reload(); }, 800); })
        .catch(function (e) { out.textContent = e.message; pub.disabled = false; });
    });
  }
})();
