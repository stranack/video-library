// The watch page: streams from Dropbox, remembers your place, and moves on
// to the next episode.
(function () {
  'use strict';
  var box = document.querySelector('[data-player]');
  if (!box) return;
  var video = box.querySelector('video');
  var msg = box.querySelector('[data-msg]');
  var VL = window.VL;
  var id = box.getAttribute('data-video');
  var info = {
    title: box.getAttribute('data-title'),
    name: box.getAttribute('data-name'),
    sub: box.getAttribute('data-sub'),
    poster: box.getAttribute('data-poster'),
    href: location.pathname.split('/').pop() + location.search
  };
  var nextHref = box.getAttribute('data-next');
  var markedWatched = false;
  var triedFresh = false;
  var lastSaved = 0;
  var restoreAt = null;

  function show(html) { msg.innerHTML = html; msg.hidden = false; }
  function hide() { msg.hidden = true; }

  function load(fresh) {
    return fetch('stream.php?v=' + encodeURIComponent(id) + (fresh ? '&fresh=1' : ''), { credentials: 'same-origin' })
      .then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || 'failed'); return j; }); })
      .then(function (j) {
        video.src = j.url;
        video.play().catch(function () { /* the browser wants a tap first */ });
      })
      .catch(function (e) {
        show('<p>The video couldn’t be fetched from Dropbox.</p><p>' + (e.message || '') + '</p><p><a href="">Try again</a></p>');
      });
  }

  function save(force) {
    if (!VL || !video.duration || !isFinite(video.duration)) return;
    var now = Date.now();
    if (!force && now - lastSaved < 5000) return;
    lastSaved = now;
    var d = video.duration, t = video.currentTime;
    // Finished: the last 3%, or the last 90 seconds of anything over 20 minutes (end credits).
    var done = t >= d * 0.97 || (d >= 1200 && d - t < 90);
    VL.save(id, Object.assign({ t: done ? 0 : t, d: d, done: done || (VL.get(id) || {}).done && t < 30 }, info));
    // The owner finishing a title's last video marks the whole title watched, as the book reader does.
    if (done && !nextHref && !markedWatched && box.getAttribute('data-owner') === '1' && window.fetch) {
      markedWatched = true;
      fetch('watched.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-Video-Library': '1' },
        body: JSON.stringify({ t: box.getAttribute('data-title'), watched: true, how: 'end' })
      }).catch(function () { markedWatched = false; });
    }
  }

  video.addEventListener('loadedmetadata', function () {
    if (restoreAt !== null) {
      video.currentTime = restoreAt;
      restoreAt = null;
      return;
    }
    var rec = VL && VL.get(id);
    if (rec && !rec.done && rec.t > 30 && rec.t < video.duration - 30 && !/[?&]start=0/.test(location.search)) {
      video.currentTime = rec.t;
      show('<p>Picking up at ' + VL.clock(rec.t) + '.</p><p><button type="button" class="btn btn-quiet" data-restart>Start from the beginning</button></p>');
      msg.querySelector('[data-restart]').addEventListener('click', function () { video.currentTime = 0; hide(); video.play().catch(function () {}); });
      setTimeout(hide, 5000);
    }
  });
  video.addEventListener('timeupdate', function () { save(false); });
  video.addEventListener('pause', function () { save(true); });
  window.addEventListener('pagehide', function () { save(true); });

  video.addEventListener('error', function () {
    var err = video.error;
    // Links from Dropbox last four hours; after that, ask for a new one and carry on.
    if (!triedFresh && err && err.code !== 4) {
      triedFresh = true;
      restoreAt = video.currentTime || null;
      load(true);
      return;
    }
    if (!triedFresh && err && err.code === 4 && video.currentTime > 0) {
      triedFresh = true;
      restoreAt = video.currentTime;
      load(true);
      return;
    }
    var dbx = box.getAttribute('data-dropbox');
    show('<p>This browser can’t play this video.</p>' +
      '<p>The file may use a format browsers don’t support. Running the conversion script on it should fix that.</p>' +
      (dbx ? '<p><a href="' + dbx + '" target="_blank" rel="noopener">Open it in Dropbox instead</a></p>' : ''));
  });

  // At the end: the next episode, after a short countdown.
  var up = box.querySelector('[data-next-up]');
  video.addEventListener('ended', function () {
    save(true);
    if (!nextHref || !up) return;
    var left = 10, timer;
    var label = up.querySelector('[data-next-label]');
    var go = up.querySelector('[data-next-go]');
    go.href = nextHref;
    function tick() {
      label.textContent = box.getAttribute('data-next-name') + ' in ' + left + 's';
      if (left-- <= 0) { clearInterval(timer); location.href = nextHref; }
    }
    up.hidden = false;
    tick();
    timer = setInterval(tick, 1000);
    up.querySelector('[data-next-cancel]').onclick = function () { clearInterval(timer); up.hidden = true; };
  });

  // Keys: Space or K to pause, arrows to skip 10 seconds, F for full screen, N for next.
  document.addEventListener('keydown', function (e) {
    var t = e.target;
    if (e.metaKey || e.ctrlKey || e.altKey) return;
    if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.tagName === 'BUTTON' || t.isContentEditable)) return;
    if (t === video && (e.key === ' ' || e.key === 'ArrowLeft' || e.key === 'ArrowRight')) return; // the video's own controls handle these
    if (e.key === ' ' || e.key === 'k') { e.preventDefault(); video.paused ? video.play() : video.pause(); }
    else if (e.key === 'ArrowRight') { e.preventDefault(); video.currentTime = Math.min(video.duration || 0, video.currentTime + 10); }
    else if (e.key === 'ArrowLeft') { e.preventDefault(); video.currentTime = Math.max(0, video.currentTime - 10); }
    else if (e.key === 'f') {
      if (document.fullscreenElement) { document.exitFullscreen(); }
      else if (box.requestFullscreen) { box.requestFullscreen(); }
      else if (video.webkitEnterFullscreen) { video.webkitEnterFullscreen(); }
    }
    else if (e.key === 'n' && nextHref) { location.href = nextHref; }
  });

  load(false);
})();
