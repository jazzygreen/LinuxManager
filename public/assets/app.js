// Tiny bit of progressive enhancement; every page works without it.
(function () {
  // Confirm dialogs for destructive buttons.
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-confirm]');
    if (b && !window.confirm(b.dataset.confirm)) ev.preventDefault();
  });

  // Checkbox that enables a button (shutdown).
  document.querySelectorAll('[data-enables]').forEach(function (cb) {
    var btn = document.getElementById(cb.dataset.enables);
    cb.addEventListener('change', function () { btn.disabled = !cb.checked; });
  });

  // Editable row tables: add from <template>, remove row.
  document.querySelectorAll('table.edit').forEach(function (table) {
    var form = table.closest('form');
    var tpl = document.getElementById(table.dataset.template);
    var add = form.querySelector('[data-add]');
    var next = table.querySelectorAll('tr').length; // header counts; indexes only need to be unique
    if (add && tpl) add.addEventListener('click', function () {
      var html = tpl.innerHTML.replace(/__i__/g, 'n' + (next++));
      var tbody = table.tBodies[0] || table;
      tbody.insertAdjacentHTML('beforeend', html);
      var first = tbody.lastElementChild.querySelector('input:not([type=hidden]):not([type=checkbox])');
      if (first) first.focus();
    });
  });
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-remove]');
    if (b) b.closest('tr').remove();
  });

  // Create-pool: disks already in use are only selectable with Force ticked.
  var cp = document.getElementById('createpool');
  if (cp) {
    var force = cp.querySelector('input[name=force]');
    var sync = function () { cp.querySelectorAll('input[data-busy]').forEach(function (i) { i.disabled = !force.checked; if (i.disabled) i.checked = false; }); };
    force.addEventListener('change', sync); sync();
  }

  // Live consoles: <pre data-poll=url data-state=badgeId data-running=0|1 [data-reload=url] [data-interval=ms]>.
  // Polls while running; when a job flips running→idle and data-reload is set, reloads so stats refresh.
  document.querySelectorAll('pre[data-poll]').forEach(function (logEl) {
    var wasRunning = logEl.dataset.running === '1';
    var stateEl = document.getElementById(logEl.dataset.state);
    var every = parseInt(logEl.dataset.interval || '1000', 10);
    var scrollDown = function () { logEl.scrollTop = logEl.scrollHeight; };
    scrollDown();
    var poll = function () {
      fetch(logEl.dataset.poll, { cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
        var atBottom = logEl.scrollHeight - logEl.scrollTop - logEl.clientHeight < 40;
        if (logEl.textContent !== (d.log || '')) { logEl.textContent = d.log || '(no output yet)'; if (atBottom) scrollDown(); }
        if (stateEl && logEl.dataset.reload) { stateEl.textContent = d.running ? 'running' : 'idle'; stateEl.className = 'badge ' + (d.running ? 'warn' : 'muted'); }
        if (wasRunning && !d.running && logEl.dataset.reload) { window.location.replace(logEl.dataset.reload); return; }
        wasRunning = d.running;
        setTimeout(poll, d.running ? every : 5000);
      }).catch(function () { setTimeout(poll, 3000); });
    };
    setTimeout(poll, wasRunning ? Math.min(every, 800) : 5000);
  });

  // <input type=file data-fill=textareaId>: load a local text file into a textarea (no upload needed).
  document.querySelectorAll('input[type=file][data-fill]').forEach(function (inp) {
    inp.addEventListener('change', function () {
      var f = inp.files[0], ta = document.getElementById(inp.dataset.fill);
      if (!f || !ta) return;
      f.text().then(function (t) { ta.value = t; ta.focus(); });
    });
  });

  // Network page: grey out static fields when DHCP is ticked.
  document.querySelectorAll('[data-dhcp-row]').forEach(function (row) {
    var cb = row.querySelector('input[type=checkbox][name^="dhcp"]');
    var sync = function () { row.classList.toggle('is-dhcp', cb.checked); row.querySelectorAll('[data-static]').forEach(function (i) { i.disabled = cb.checked; }); };
    cb.addEventListener('change', sync); sync();
  });
  // Re-enable disabled fields before submit so the row still posts (server ignores them for DHCP rows).
  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function () { f.querySelectorAll('[data-static]:disabled').forEach(function (i) { i.disabled = false; }); });
  });
})();
