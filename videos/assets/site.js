// Small enhancements, plus the record of what's been watched on this device.
(function () {
  'use strict';

  // ---- What's been watched, kept in this browser -------------------------
  var KEY = 'vl-progress';
  var VL = window.VL = {
    all: function () {
      try { return JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (e) { return {}; }
    },
    get: function (id) { return VL.all()[id] || null; },
    save: function (id, rec) {
      var all = VL.all();
      rec.at = Date.now();
      all[id] = Object.assign(all[id] || {}, rec);
      var ids = Object.keys(all);
      if (ids.length > 300) {
        ids.sort(function (a, b) { return (all[a].at || 0) - (all[b].at || 0); });
        ids.slice(0, ids.length - 300).forEach(function (k) { delete all[k]; });
      }
      try { localStorage.setItem(KEY, JSON.stringify(all)); } catch (e) { /* storage full or blocked */ }
    },
    isDone: function (rec) { return !!(rec && rec.done); },
    fraction: function (rec) { return rec && rec.d ? Math.max(0, Math.min(1, rec.t / rec.d)) : 0; },
    clock: function (s) {
      s = Math.max(0, Math.floor(s || 0));
      var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), sec = s % 60;
      return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(sec).padStart(2, '0');
    }
  };

  // Sort menus apply as soon as a choice is made.
  document.querySelectorAll('select[data-autosubmit]').forEach(function (s) {
    s.addEventListener('change', function () { s.form.submit(); });
  });

  // Press "/" to jump to the search box.
  document.addEventListener('keydown', function (e) {
    if (e.key !== '/' || e.metaKey || e.ctrlKey || e.altKey) return;
    var t = e.target;
    if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) return;
    var box = document.getElementById('q-top');
    if (box) { e.preventDefault(); box.focus(); box.select(); }
  });

  // Admin: keep a multi-step sync going until every poster is in.
  var cont = document.querySelector('form[data-autocontinue]');
  if (cont) { setTimeout(function () { cont.submit(); }, 800); }
})();

// Title page (owner): mark a title as watched or not, as in the book library.
(function () {
  'use strict';
  document.querySelectorAll('[data-watch-toggle]').forEach(function (box) {
    var btn = box.querySelector('button');
    if (!btn || !window.fetch) return;
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var done = box.getAttribute('data-done') === '1';
      btn.disabled = true;
      fetch('watched.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Video-Library': '1' },
        body: JSON.stringify({ t: box.getAttribute('data-id'), watched: !done, how: 'manual' })
      }).then(function (r) {
        if (!r.ok) throw new Error('save failed');
        location.reload();
      }).catch(function () {
        btn.disabled = false;
        btn.textContent = 'Couldn\u2019t save \u2014 try again';
      });
    });
  });
})();
