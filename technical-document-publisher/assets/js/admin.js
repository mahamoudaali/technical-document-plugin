(function () {
  'use strict';
  var C = window.TDPUB; if (!C) return;
  function api(path, opt) {
    opt = opt || {}; opt.headers = Object.assign({ 'X-WP-Nonce': C.nonce }, opt.headers || {}); opt.credentials = 'same-origin';
    return fetch(C.rest + path, opt).then(function (r) { return r.json().then(function (j) { if (!r.ok) { var e = new Error(j.message || 'Error'); e.data = j; throw e; } return j; }); });
  }
  var form = document.getElementById('tdpub-import');
  if (form) {
    var status = document.getElementById('tdp-status');
    var pick = document.getElementById('tdp-pick');
    function say(t, cls) { status.className = 'tdp-status ' + (cls || ''); status.textContent = t; }
    if (pick && window.wp && wp.media) {
      pick.addEventListener('click', function () {
        var f = wp.media({ title: C.i18n.pick, library: { type: ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/pdf'] }, multiple: false });
        f.on('select', function () { var a = f.state().get('selection').first().toJSON(); document.getElementById('tdp-att').value = a.id; document.getElementById('tdp-picked').textContent = a.filename; });
        f.open();
      });
    }
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var fd = new FormData(), file = document.getElementById('tdp-file').files[0], att = document.getElementById('tdp-att').value;
      if (file) fd.append('file', file); else if (att) fd.append('attachment_id', att); else { say('Choose a Word or PDF file first.', 'err'); return; }
      ['lang', 'fam', 'category', 'classification'].forEach(function (k) { var el = document.getElementById('tdp-' + k); if (el) fd.append(k === 'fam' ? 'family_id' : k, el.value); });
      document.getElementById('tdp-go').disabled = true; say(C.i18n.queued);
      api('/imports', { method: 'POST', body: fd }).then(function (job) { poll(job.id, 0); }).catch(function (e) { say(e.message, 'err'); document.getElementById('tdp-go').disabled = false; });
    });
    function poll(id, n) {
      var kick = n === 1 ? api('/imports/' + id + '/run', { method: 'POST' }) : api('/imports/' + id);
      kick.then(function (j) {
        if (j.status === 'succeeded') { status.className = 'tdp-status ok'; status.textContent = C.i18n.succeeded + ' '; var a = document.createElement('a'); a.href = j.edit_url; a.textContent = C.i18n.open; status.appendChild(a); document.getElementById('tdp-go').disabled = false; }
        else if (j.status === 'failed' || j.status === 'cancelled') { say(C.i18n.failed + ': ' + (j.error_code || '') + ' ' + (j.message || ''), 'err'); document.getElementById('tdp-go').disabled = false; }
        else { say(j.status === 'running' ? C.i18n.running : C.i18n.queued); setTimeout(function () { poll(id, n + 1); }, n === 0 ? 300 : 2500); }
      }).catch(function (e) { say(e.message, 'err'); });
    }
  }
  var pub = document.getElementById('tdp-publish');
  if (pub) {
    pub.addEventListener('click', function () {
      if (!window.confirm(C.i18n.confirm)) return;
      var out = document.getElementById('tdp-publish-status'); out.textContent = C.i18n.publishing; pub.disabled = true;
      api('/documents/' + pub.dataset.id + '/publish', { method: 'POST' }).then(function () { out.textContent = C.i18n.published; setTimeout(function () { location.reload(); }, 800); })
        .catch(function (e) { out.textContent = e.message; pub.disabled = false; });
    });
  }
})();
