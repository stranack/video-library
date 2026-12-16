// Shows what's been watched on this device: the "Continue watching" shelf,
// progress beside each episode, and where the Play button starts.
(function () {
  'use strict';
  var VL = window.VL;
  if (!VL) return;
  var all = VL.all();

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  // Episode rows
  document.querySelectorAll('a.ep[data-video]').forEach(function (a) {
    var rec = all[a.getAttribute('data-video')];
    var slot = a.querySelector('[data-state]');
    if (!rec || !slot) return;
    if (VL.isDone(rec)) {
      slot.innerHTML = '<span class="ep-done">\u2713 Watched</span>';
    } else if (rec.t > 30) {
      var pct = Math.round(VL.fraction(rec) * 100);
      slot.innerHTML = '<span class="ep-meter" aria-hidden="true"><span style="width:' + pct + '%"></span></span>' + VL.clock(rec.t);
    }
  });

  // Title page: Play picks up where you left off.
  var play = document.querySelector('[data-play-next]');
  if (play) {
    var rows = Array.prototype.slice.call(document.querySelectorAll('a.ep[data-video]'));
    var latest = null, latestIdx = -1;
    rows.forEach(function (a, i) {
      var rec = all[a.getAttribute('data-video')];
      if (rec && (rec.t > 30 || rec.done) && (!latest || rec.at > latest.at)) { latest = rec; latestIdx = i; }
    });
    var label = play.querySelector('span');
    if (latest && !latest.done) {
      play.href = rows[latestIdx].href;
      label.textContent = 'Resume ' + (rows.length > 1 ? rows[latestIdx].querySelector('.ep-name').textContent : '') + ' at ' + VL.clock(latest.t);
    } else if (latest && latest.done && rows[latestIdx + 1]) {
      play.href = rows[latestIdx + 1].href;
      label.textContent = 'Play next: ' + rows[latestIdx + 1].querySelector('.ep-name').textContent;
    } else if (!rows.length) {
      var single = all[play.href.split('v=')[1]];
      if (single && !single.done && single.t > 30) {
        label.textContent = 'Resume at ' + VL.clock(single.t);
      }
    }
  }

  // Home: Continue watching, newest first, one video per title.
  var shelf = document.querySelector('[data-continue]');
  if (shelf) {
    var seen = {}, items = [];
    Object.keys(all).map(function (id) { return [id, all[id]]; })
      .filter(function (p) { return p[1].href && !p[1].done && p[1].t > 30; })
      .sort(function (a, b) { return b[1].at - a[1].at; })
      .forEach(function (p) {
        if (seen[p[1].title] || items.length >= 12) return;
        seen[p[1].title] = true;
        items.push(p);
      });
    if (items.length) {
      shelf.innerHTML = items.map(function (p) {
        var r = p[1], pct = Math.round(VL.fraction(r) * 100);
        var pic = r.poster
          ? '<img src="' + esc(r.poster) + '" alt="" loading="lazy">'
          : '<span class="blank tone-0" aria-hidden="true"><span class="blank-title">' + esc(r.name) + '</span><span class="blank-kind"></span></span>';
        return '<li class="card"><a href="' + esc(r.href) + '">' +
          '<span class="cover">' + pic + '</span>' +
          '<span class="card-title">' + esc(r.name) + '</span>' +
          (r.sub ? '<span class="card-author">' + esc(r.sub) + '</span>' : '') +
          '<span class="card-progress"><span class="card-meter" aria-hidden="true"><span style="width:' + pct + '%"></span></span>' + VL.clock(r.d - r.t) + ' left</span>' +
          '</a></li>';
      }).join('');
      document.getElementById('continue').hidden = false;
    }
  }
})();
