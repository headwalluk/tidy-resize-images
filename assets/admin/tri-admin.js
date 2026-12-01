/**
 * Tidy Resize Images — admin behaviour.
 *
 * Modules:
 *   - Tab navigation for the .tidy-resize-images-settings page (hash-based)
 *   - Bulk runner for the .tidy-resize-images-bulk page (AJAX loop)
 *
 * Each module is scoped to its wrap selector so it only activates on the
 * intended page.
 */
(function () {
  'use strict';

  // Links marked .tidy-resize-images-confirm ask before following; data-confirm holds the question.
  document.addEventListener('click', function (event) {
    const link = event.target.closest ? event.target.closest('a.tidy-resize-images-confirm') : null;
    if (link && !window.confirm(link.dataset.confirm || '')) {
      event.preventDefault();
    }
  });

  document.addEventListener('DOMContentLoaded', function () {
    initTabs(document.querySelector('.tidy-resize-images-settings'));
    initBytePresets(document.querySelector('.tidy-resize-images-settings'));
    initBulk(document.querySelector('.tidy-resize-images-bulk'));
    initTrashBulk(document.querySelector('.tidy-resize-images-trash'));
  });

  // ===== Settings tabs ===================================================

  // Format a byte count with 1024-based units, matching WordPress's size_format().
  function formatBytes(byteCount) {
    let result = byteCount + ' B';

    if (byteCount >= 1024 * 1024 * 1024) {
      result = trimZero(byteCount / 1024 / 1024 / 1024) + ' GB';
    } else if (byteCount >= 1024 * 1024) {
      result = trimZero(byteCount / 1024 / 1024) + ' MB';
    } else if (byteCount >= 1024) {
      result = trimZero(byteCount / 1024) + ' KB';
    } else {
      // Under 1 KB: whole bytes.
    }

    return result;
  }

  function trimZero(value) {
    return value.toFixed(1).replace(/\.0$/, '');
  }

  function initTabs(wrap) {
    if (!wrap) {
      return;
    }

    const tabs = wrap.querySelectorAll('.nav-tab');
    const panels = wrap.querySelectorAll('.tidy-resize-images-tab-panel');

    if (0 === tabs.length || 0 === panels.length) {
      return;
    }

    const defaultTab = tabs[0].dataset.tab;

    function activateTab(tabName) {
      tabs.forEach(function (tab) {
        tab.classList.remove('nav-tab-active');
      });
      const navTab = wrap.querySelector('[data-tab="' + tabName + '"]');
      if (navTab) {
        navTab.classList.add('nav-tab-active');
      }

      panels.forEach(function (panel) {
        panel.hidden = true;
        panel.classList.remove('tidy-resize-images-tab-active');
      });
      const panel = wrap.querySelector('#' + tabName + '-panel');
      if (panel) {
        panel.hidden = false;
        panel.classList.add('tidy-resize-images-tab-active');
      }
    }

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function (event) {
        event.preventDefault();
        const tabName = tab.dataset.tab;
        window.location.hash = tabName;
        activateTab(tabName);
      });
    });

    window.addEventListener('hashchange', function () {
      const tabName = window.location.hash.substring(1) || defaultTab;
      activateTab(tabName);
    });

    // --- Preserve the active tab across a Settings API save -------------
    // The form POSTs to options.php, which redirects back to the
    // server-side _wp_http_referer — the URL hash (#format) never reaches
    // the server, so without help the operator always lands back on the
    // default tab. On submit we stash the active tab as a query param on
    // the referer; on the way back we adopt it as the hash and tidy the
    // one-shot params out of the URL.
    const validTabs = Array.prototype.map.call(tabs, function (tab) {
      return tab.dataset.tab;
    });

    function withQueryParam(url, key, value) {
      const hashIdx = url.indexOf('#');
      const hash = hashIdx >= 0 ? url.slice(hashIdx) : '';
      const base = hashIdx >= 0 ? url.slice(0, hashIdx) : url;
      const qIdx = base.indexOf('?');
      const path = qIdx >= 0 ? base.slice(0, qIdx) : base;
      const params = new URLSearchParams(qIdx >= 0 ? base.slice(qIdx + 1) : '');
      params.set(key, value);
      return path + '?' + params.toString() + hash;
    }

    const form = wrap.querySelector('form');
    if (form) {
      form.addEventListener('submit', function () {
        const activeNav = wrap.querySelector('.nav-tab-active');
        const active = activeNav ? activeNav.dataset.tab : defaultTab;
        const referer = form.querySelector('input[name="_wp_http_referer"]');
        if (referer && active) {
          referer.value = withQueryParam(referer.value, '_tri_tab', active);
        }
      });
    }

    const requestedTab = new URLSearchParams(window.location.search).get('_tri_tab');
    const savedTab = validTabs.indexOf(requestedTab) >= 0 ? requestedTab : '';

    const initial = savedTab || window.location.hash.substring(1) || defaultTab;
    activateTab(initial);

    if (savedTab) {
      window.location.hash = savedTab;

      // Drop the one-shot params so the URL settles to the clean,
      // shareable .../page=...#<tab> form. The "Settings saved" notice was
      // already rendered server-side, so removing settings-updated here is
      // purely cosmetic.
      const cleaned = new URLSearchParams(window.location.search);
      cleaned.delete('_tri_tab');
      cleaned.delete('settings-updated');
      const qs = cleaned.toString();
      window.history.replaceState(
        null,
        '',
        window.location.pathname + (qs ? '?' + qs : '') + window.location.hash
      );
    }
  }

  // ===== Max-file-size presets ===========================================

  function initBytePresets(wrap) {
    if (!wrap) {
      return;
    }

    const buttons = wrap.querySelectorAll('.tidy-resize-images-byte-preset');
    if (!buttons.length) {
      return;
    }

    const humanEl = wrap.querySelector('.tidy-resize-images-bytes-human');

    function refreshHuman(input) {
      if (humanEl && input) {
        const byteCount = parseInt(input.value, 10);
        if (!isNaN(byteCount)) {
          humanEl.textContent = formatBytes(byteCount);
        }
      }
    }

    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        const input = btn.dataset.target ? document.getElementById(btn.dataset.target) : null;
        if (input) {
          // Populate only — do not submit the (single, all-tabs) form.
          input.value = btn.dataset.bytes;
          refreshHuman(input);
        }
      });
    });

    // Keep the hint in sync while the operator types a custom value too.
    const target = buttons[0].dataset.target ? document.getElementById(buttons[0].dataset.target) : null;
    if (target) {
      target.addEventListener('input', function () {
        refreshHuman(target);
      });
    }
  }

  // ===== Bulk runner =====================================================

  function initBulk(wrap) {
    if (!wrap || 'undefined' === typeof window.triBulk) {
      return;
    }

    const startButtons = wrap.querySelectorAll('.tidy-resize-images-bulk-start');
    const stopBtn = wrap.querySelector('.tidy-resize-images-bulk-stop');
    const statusLine = wrap.querySelector('.tidy-resize-images-bulk-status-line');
    const bar = wrap.querySelector('.tidy-resize-images-bulk-bar');
    const candidateCountEl = wrap.querySelector('.tidy-resize-images-bulk-candidate-count');
    const examinedEl = wrap.querySelector('.tidy-resize-images-bulk-examined');
    const changedEl = wrap.querySelector('.tidy-resize-images-bulk-changed');
    const skippedEl = wrap.querySelector('.tidy-resize-images-bulk-skipped');
    const erroredEl = wrap.querySelector('.tidy-resize-images-bulk-errored');
    const savedEl = wrap.querySelector('.tidy-resize-images-bulk-saved');
    const logBody = wrap.querySelector('.tidy-resize-images-bulk-log tbody');

    const totalCandidates = parseInt(candidateCountEl ? candidateCountEl.textContent : '0', 10) || 0;

    const totals = { examined: 0, changed: 0, skipped: 0, errored: 0, bytes: 0 };
    const LOG_CAP = 200;
    let isStopped = false;
    let isRunning = false;
    let batchNum = 0;
    // >0 for a capped "trial" live run — stop after this many examined.
    let runCap = 0;

    function setStatus(text, busy) {
      if (!statusLine) {
        return;
      }
      statusLine.textContent = text;
      if (busy) {
        statusLine.appendChild(document.createTextNode(' '));
        const spinner = document.createElement('span');
        spinner.className = 'spinner is-active';
        // WP's .spinner default float/margin makes it sit awkwardly inline; flatten.
        spinner.style.float = 'none';
        spinner.style.margin = '0';
        spinner.style.verticalAlign = 'middle';
        statusLine.appendChild(spinner);
      }
    }

    function setRunning(isNowRunning) {
      isRunning = isNowRunning;
      startButtons.forEach(function (btn) {
        btn.disabled = isNowRunning || 0 === totalCandidates;
      });
      if (stopBtn) {
        stopBtn.disabled = !isNowRunning;
      }
    }

    function renderTotals() {
      if (examinedEl) examinedEl.textContent = String(totals.examined);
      if (changedEl) changedEl.textContent = String(totals.changed);
      if (skippedEl) skippedEl.textContent = String(totals.skipped);
      if (erroredEl) erroredEl.textContent = String(totals.errored);
      if (savedEl) savedEl.textContent = formatBytes(totals.bytes);
    }

    function updateBar() {
      // A trial run's denominator is its cap, so the bar fills to 100%
      // when the trial's slice is done rather than creeping to a few
      // percent of the whole library.
      const target = runCap > 0 ? Math.min(runCap, totalCandidates) : totalCandidates;
      if (!bar || 0 === target) {
        return;
      }
      const pct = Math.min(100, Math.round((totals.examined / target) * 100));
      bar.style.width = pct + '%';
    }

    function appendLog(entries) {
      if (!logBody || !entries || !entries.length) {
        return;
      }
      const fragment = document.createDocumentFragment();
      entries.forEach(function (entry) {
        const tr = document.createElement('tr');
        tr.innerHTML =
          '<td>' +
          escapeHtml(String(entry.id)) +
          '</td>' +
          '<td>' +
          escapeHtml(entry.title || '') +
          '</td>' +
          '<td>' +
          actionBadge(entry.action) +
          derivativesBadge(entry.derivatives_renamed) +
          '</td>' +
          '<td><code>' +
          escapeHtml(entry.reason || '') +
          '</code></td>' +
          '<td>' +
          (entry.savings_bytes ? formatBytes(entry.savings_bytes) : '') +
          '</td>';
        fragment.appendChild(tr);
      });
      logBody.appendChild(fragment);

      // Cap visible rows. Long runs (10k+ candidates) would otherwise
      // grow the DOM unbounded and chug the browser. The summary
      // counters and per-attachment _tri_processing_log meta carry the
      // durable record; this table is a recent-activity tail.
      while (logBody.children.length > LOG_CAP) {
        logBody.removeChild(logBody.firstChild);
      }
    }

    function derivativesBadge(count) {
      const derivativeCount = parseInt(count, 10) || 0;
      if (derivativeCount <= 0) {
        return '';
      }
      return ' <span class="tidy-resize-images-derivative-badge">+' + derivativeCount + ' deriv</span>';
    }

    function actionBadge(action) {
      const knownActions = ['committed', 'planned', 'skipped', 'discarded', 'errored'];
      const actionClass = knownActions.indexOf(action) >= 0 ? ' tidy-resize-images-action-' + action : '';
      return '<strong class="tidy-resize-images-action' + actionClass + '">' + escapeHtml(action || '') + '</strong>';
    }

    function escapeHtml(str) {
      return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    }

    function step(cursor, isDryRun) {
      // Shrink the final batch of a trial so we land exactly on the cap
      // instead of overshooting by up to a batch.
      const stepSize = window.triBulk.stepSize || 5;
      let limit = stepSize;
      if (runCap > 0) {
        limit = Math.max(1, Math.min(stepSize, runCap - totals.examined));
      }

      const formData = new FormData();
      formData.append('action', 'tri_bulk_step');
      formData.append('nonce', window.triBulk.nonce);
      formData.append('cursor', String(cursor));
      formData.append('limit', String(limit));
      if (isDryRun) {
        formData.append('dry_run', '1');
      }

      batchNum += 1;
      setStatus(window.triBulk.i18n.processing + ' (batch ' + batchNum + ')', true);

      return fetch(window.triBulk.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
        .then(function (res) {
          return res.json();
        })
        .then(function (json) {
          if (!json || !json.success) {
            setStatus(window.triBulk.i18n.errored + ' ' + (json && json.data && json.data.message ? json.data.message : ''));
            setRunning(false);
            return;
          }

          const data = json.data;
          totals.examined += data.attachments_examined;
          totals.changed += data.attachments_changed;
          totals.skipped += data.attachments_skipped;
          totals.errored += data.attachments_errored;
          totals.bytes += data.bytes_saved;

          renderTotals();
          updateBar();
          appendLog(data.log);

          if (isStopped) {
            setStatus(window.triBulk.i18n.stopped);
            setRunning(false);
            return;
          }

          if (runCap > 0 && totals.examined >= runCap) {
            setStatus(window.triBulk.i18n.trialDone || window.triBulk.i18n.done);
            if (bar) bar.style.width = '100%';
            setRunning(false);
            return;
          }

          if (data.done) {
            setStatus(window.triBulk.i18n.done);
            if (bar) bar.style.width = '100%';
            setRunning(false);
            return;
          }

          return step(data.last_cursor, isDryRun);
        })
        .catch(function (error) {
          setStatus(window.triBulk.i18n.errored + ' ' + (error && error.message ? error.message : ''));
          setRunning(false);
        });
    }

    startButtons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (isRunning) {
          return;
        }
        const mode = btn.dataset.mode;
        const cap = parseInt(btn.dataset.cap, 10) || 0;
        if ('live' === mode && !window.confirm(window.triBulk.i18n.confirmLive)) {
          return;
        }
        if ('trial' === mode && !window.confirm(window.triBulk.i18n.confirmTrial.replace('%d', String(cap)))) {
          return;
        }

        totals.examined = 0;
        totals.changed = 0;
        totals.skipped = 0;
        totals.errored = 0;
        totals.bytes = 0;
        renderTotals();
        if (bar) bar.style.width = '0%';
        if (logBody) logBody.innerHTML = '';
        isStopped = false;
        batchNum = 0;
        runCap = cap;
        setRunning(true);
        setStatus(window.triBulk.i18n.starting, true);

        step(0, 'dry' === mode);
      });
    });

    if (stopBtn) {
      stopBtn.addEventListener('click', function () {
        if (!isRunning) return;
        isStopped = true;
        setStatus(window.triBulk.i18n.processing + ' (' + window.triBulk.i18n.stopped.replace(/\.$/, '') + '…)');
      });
    }
  }

  // ===== Trash bulk restore ==============================================

  function initTrashBulk(wrap) {
    if (!wrap || 'undefined' === typeof window.triTrash) {
      return;
    }

    const selectAllCheckbox = wrap.querySelector('.tidy-resize-images-trash-cb-all');
    const buttons = wrap.querySelectorAll('.tidy-resize-images-trash-bulk-restore');
    const statusEl = wrap.querySelector('.tidy-resize-images-trash-bulk-status');
    const progress = wrap.querySelector('.tidy-resize-images-trash-bulk-progress');
    const bar = wrap.querySelector('.tidy-resize-images-trash-bulk-bar');

    if (!buttons.length) {
      return;
    }

    let isRunning = false;

    function rowBoxes() {
      return Array.prototype.slice.call(wrap.querySelectorAll('.tidy-resize-images-trash-cb'));
    }

    function selectedIds() {
      return rowBoxes()
        .filter(function (checkbox) {
          return checkbox.checked;
        })
        .map(function (checkbox) {
          return parseInt(checkbox.value, 10);
        })
        .filter(function (id) {
          return id > 0;
        });
    }

    function refreshButtons() {
      const disabled = isRunning || 0 === selectedIds().length;
      buttons.forEach(function (btn) {
        btn.disabled = disabled;
      });
    }

    function setStatus(text, busy) {
      if (!statusEl) {
        return;
      }
      statusEl.textContent = text;
      if (busy) {
        statusEl.appendChild(document.createTextNode(' '));
        const spinner = document.createElement('span');
        spinner.className = 'spinner is-active';
        spinner.style.float = 'none';
        spinner.style.margin = '0';
        spinner.style.verticalAlign = 'middle';
        statusEl.appendChild(spinner);
      }
    }

    function finish(restored, failed) {
      const url = new URL(window.location.href);
      url.searchParams.set('tri_notice', 'bulk_restored');
      url.searchParams.set('tri_restored', String(restored));
      url.searchParams.set('tri_failed', String(failed));
      window.location.href = url.toString();
    }

    function runBatches(ids, isProtecting) {
      const batchSize = window.triTrash.batchSize || 5;
      const total = ids.length;
      let index = 0;
      let restored = 0;
      let failed = 0;

      if (progress) progress.hidden = false;
      if (bar) bar.style.width = '0%';

      function next() {
        if (index >= total) {
          finish(restored, failed);
          return;
        }

        const batch = ids.slice(index, index + batchSize);
        const formData = new FormData();
        formData.append('action', 'tri_trash_bulk_restore');
        formData.append('nonce', window.triTrash.nonce);
        formData.append('protect', isProtecting ? '1' : '0');
        batch.forEach(function (id) {
          formData.append('ids[]', String(id));
        });

        setStatus(window.triTrash.i18n.restoring + ' ' + index + ' / ' + total, true);

        return fetch(window.triTrash.ajaxUrl, { method: 'POST', body: formData, credentials: 'same-origin' })
          .then(function (res) {
            return res.json();
          })
          .then(function (json) {
            if (!json || !json.success) {
              failed += batch.length;
            } else {
              restored += json.data.restored;
              failed += json.data.failed;
            }
            index += batch.length;
            if (bar) bar.style.width = Math.min(100, Math.round((index / total) * 100)) + '%';
            return next();
          })
          .catch(function () {
            // Network / parse failure — count the whole batch as failed and
            // keep going so one bad batch doesn't strand the rest.
            failed += batch.length;
            index += batch.length;
            return next();
          });
      }

      next();
    }

    if (selectAllCheckbox) {
      selectAllCheckbox.addEventListener('change', function () {
        rowBoxes().forEach(function (checkbox) {
          checkbox.checked = selectAllCheckbox.checked;
        });
        refreshButtons();
      });
    }

    wrap.addEventListener('change', function (event) {
      if (event.target && event.target.classList && event.target.classList.contains('tidy-resize-images-trash-cb')) {
        refreshButtons();
        if (selectAllCheckbox) {
          const all = rowBoxes();
          selectAllCheckbox.checked = all.length > 0 && all.every(function (checkbox) {
            return checkbox.checked;
          });
        }
      }
    });

    buttons.forEach(function (btn) {
      btn.addEventListener('click', function () {
        if (isRunning) {
          return;
        }
        const ids = selectedIds();
        if (!ids.length) {
          setStatus(window.triTrash.i18n.none, false);
          return;
        }
        const isProtecting = '1' === btn.dataset.protect;
        const template = isProtecting ? window.triTrash.i18n.confirmRestoreProtect : window.triTrash.i18n.confirmRestore;
        if (!window.confirm(template.replace('%1$d', String(ids.length)).replace('%d', String(ids.length)))) {
          return;
        }

        isRunning = true;
        refreshButtons();
        if (selectAllCheckbox) selectAllCheckbox.disabled = true;
        rowBoxes().forEach(function (checkbox) {
          checkbox.disabled = true;
        });

        runBatches(ids, isProtecting);
      });
    });

    refreshButtons();
  }
})();
