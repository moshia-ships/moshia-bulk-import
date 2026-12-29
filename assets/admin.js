/**
 * Moshia — Admin Scripts
 *
 * 1. Preview table: select-all, live SKU recalculation, and live button count (B11, B15).
 * 2. Settings screen: provider-specific field visibility and custom model input toggle (B17).
 * 3. Chunked auto-continuing product import + Action Scheduler live progress poller
 *    with lock-safe fallback when WP-Cron is inactive (B13, B22, B27).
 */
(function () {
    'use strict';

    // ── 1. Preview table: select-all, live SKU recalculation, accurate count
    var previewTable = document.getElementById('mosh-preview-table');
    var selectAll    = document.getElementById('mosh-select-all');
    var importBtn    = document.getElementById('mosh-import-submit');

    function padNumber(num, width) {
        var s = String(num);
        while (s.length < width) {
            s = '0' + s;
        }
        return s;
    }

    function refreshPreviewSkusAndCount() {
        if (!previewTable) {
            return;
        }
        var prefix   = previewTable.getAttribute('data-sku-prefix') || 'PAI';
        var pad      = parseInt(previewTable.getAttribute('data-sku-pad') || '4', 10);
        var next     = parseInt(previewTable.getAttribute('data-sku-start') || '1', 10);
        var maxBatch = parseInt(previewTable.getAttribute('data-max-batch') || '10', 10);
        var count    = 0;

        var checkboxes = previewTable.querySelectorAll('.mosh-row-checkbox');
        checkboxes.forEach(function (cb) {
            var row     = cb.closest('tr');
            var skuCell = row ? row.querySelector('.mosh-col-sku') : null;
            if (cb.checked && count < maxBatch) {
                count++;
                if (skuCell) {
                    skuCell.textContent = prefix + '-' + padNumber(next, pad);
                }
                next++;
            } else if (skuCell) {
                skuCell.textContent = '';
            }
        });

        if (importBtn) {
            var tpl = importBtn.getAttribute('data-label-template') || 'Import %d Products as Drafts';
            importBtn.textContent = tpl.replace('%d', String(count));
            importBtn.disabled = count === 0;
        }
    }

    if (previewTable) {
        previewTable.addEventListener('change', function (e) {
            if (e.target && e.target.classList.contains('mosh-row-checkbox')) {
                refreshPreviewSkusAndCount();
            }
        });
        refreshPreviewSkusAndCount();
    }

    if (selectAll && previewTable) {
        selectAll.addEventListener('change', function () {
            previewTable.querySelectorAll('.mosh-row-checkbox').forEach(function (cb) {
                if (!cb.disabled) {
                    cb.checked = selectAll.checked;
                }
            });
            refreshPreviewSkusAndCount();
        });
    }

    // ── 2. Settings screen: provider rows, custom model toggle, and Test API Connection
    var providerSelect = document.getElementById('mosh_ai_provider');
    var testBtn        = document.getElementById('mosh-test-connection');
    var testResult     = document.getElementById('mosh-test-result');

    function syncProviderRows() {
        if (!providerSelect) {
            return;
        }
        var active = providerSelect.value;
        document.querySelectorAll('tr.mosh-provider-row').forEach(function (row) {
            var show = row.classList.contains('mosh-provider-' + active);
            row.classList.toggle('mosh-hidden', !show);
        });
        if (testResult) {
            testResult.textContent = '';
            testResult.className   = 'mosh-test-result';
        }
    }

    if (providerSelect) {
        providerSelect.addEventListener('change', syncProviderRows);
        syncProviderRows();
    }

    document.querySelectorAll('.mosh-model-select').forEach(function (sel) {
        function syncCustom() {
            var targetId = sel.getAttribute('data-custom-target');
            var wrap     = targetId ? document.getElementById(targetId + '_wrap') : null;
            if (wrap) {
                wrap.classList.toggle('mosh-hidden', sel.value !== '__custom__');
            }
        }
        sel.addEventListener('change', syncCustom);
        syncCustom();
    });

    if (testBtn && testResult && typeof moshSettingsData !== 'undefined') {
        testBtn.addEventListener('click', function () {
            var provider = providerSelect ? providerSelect.value : 'gemini';
            var modelSel = document.getElementById('mosh_model_' + provider);
            var customEl = document.getElementById('mosh_model_' + provider + '_custom');
            var keyId    = provider === 'openai'
                ? 'mosh_openai_api_key'
                : (provider === 'claude' ? 'mosh_anthropic_api_key' : 'mosh_gemini_api_key');
            var keyEl    = document.getElementById(keyId);

            testBtn.disabled       = true;
            testResult.className   = 'mosh-test-result';
            testResult.textContent = (moshSettingsData.i18n && moshSettingsData.i18n.testing) || 'Testing connection…';

            var form = new FormData();
            form.append('action', 'mosh_test_connection');
            form.append('nonce', moshSettingsData.nonce);
            form.append('provider', provider);
            form.append('model', modelSel ? modelSel.value : '');
            form.append('custom_model', customEl ? customEl.value : '');
            form.append('api_key', keyEl ? keyEl.value : '');

            fetch(moshSettingsData.ajaxUrl, { method: 'POST', body: form })
                .then(function (r) { return r.json(); })
                .catch(function () { return { success: false, data: { message: (moshSettingsData.i18n && moshSettingsData.i18n.failed) || 'Connection test failed.' } }; })
                .then(function (payload) {
                    testBtn.disabled = false;
                    var msg = (payload && payload.data && payload.data.message)
                        ? payload.data.message
                        : ((moshSettingsData.i18n && moshSettingsData.i18n.failed) || 'Connection test failed.');
                    testResult.textContent = msg;
                    testResult.className   = 'mosh-test-result ' + (payload && payload.success ? 'is-ok' : 'is-error');
                });
        });
    }

    // ── 3. Import progress + Action Scheduler live progress poller
    if (typeof moshData === 'undefined') {
        return;
    }

    var i18n             = moshData.i18n || {};
    var queue            = Array.isArray(moshData.queue) ? moshData.queue.slice() : [];
    var remainingImports = parseInt(moshData.remainingImports || 0, 10);
    var hasAS            = Boolean(moshData.hasAS);
    var forceRegen       = Boolean(moshData.force);

    var fill        = document.getElementById('mosh-progress-fill');
    var text        = document.getElementById('mosh-progress-text');
    var btn         = document.getElementById('mosh-view-drafts');
    var chunkNotice = document.getElementById('mosh-chunk-notice');
    var chunkStatus = document.getElementById('mosh-chunk-status');
    var summaryText = document.getElementById('mosh-report-summary-text');
    var reportTbody = document.getElementById('mosh-report-tbody');

    function showDoneButton() {
        if (btn) {
            btn.classList.remove('mosh-hidden');
        }
    }

    function appendReportRow(r) {
        if (!reportTbody) {
            return;
        }
        var tr = document.createElement('tr');
        tr.className = r.outcome === 'created'
            ? 'mosh-outcome-success'
            : (r.outcome === 'failed' ? 'mosh-outcome-error' : 'mosh-outcome-skipped');

        function cell(val) {
            var td = document.createElement('td');
            td.textContent = val;
            return td;
        }

        tr.appendChild(cell(String(r.line_number || '')));
        tr.appendChild(cell(r.name || ''));
        tr.appendChild(cell(r.sku || ''));

        var tdBadge = document.createElement('td');
        var badge   = document.createElement('span');
        badge.className   = 'mosh-badge mosh-badge-' + (r.outcome || 'skipped');
        badge.textContent = r.outcome_lbl || r.outcome || '';
        tdBadge.appendChild(badge);
        tr.appendChild(tdBadge);

        tr.appendChild(cell(r.reason_lbl || ''));

        var tdAction = document.createElement('td');
        if (r.edit_url) {
            var a = document.createElement('a');
            a.href        = r.edit_url;
            a.textContent = i18n.edit || 'Edit';
            tdAction.appendChild(a);
        }
        tr.appendChild(tdAction);

        reportTbody.appendChild(tr);
    }

    function updateSummary(created, skipped, failed) {
        if (!summaryText) {
            return;
        }
        var tpl = i18n.summaryTpl || 'Import complete: %1$d created, %2$d skipped, %3$d failed';
        summaryText.textContent = tpl
            .replace('%1$d', String(created))
            .replace('%2$d', String(skipped))
            .replace('%3$d', String(failed));
    }

    function runNextImportChunk() {
        if (remainingImports <= 0) {
            if (chunkNotice) {
                chunkNotice.classList.add('mosh-hidden');
            }
            startProgressMonitor();
            return;
        }

        if (chunkStatus) {
            chunkStatus.textContent = (i18n.importingChunk || 'Importing next batch…') + ' (' + remainingImports + ' ' + (i18n.importRemaining || 'remaining') + ')';
        }

        var form = new FormData();
        form.append('action', 'mosh_import_chunk');
        form.append('nonce', moshData.importNonce);

        fetch(moshData.ajaxUrl, { method: 'POST', body: form })
            .then(function (res) { return res.json(); })
            .catch(function () { return { success: false }; })
            .then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    startProgressMonitor();
                    return;
                }
                var d = payload.data;
                if (Array.isArray(d.rows)) {
                    d.rows.forEach(appendReportRow);
                }
                if (Array.isArray(d.queued_ids)) {
                    d.queued_ids.forEach(function (id) {
                        if (queue.indexOf(id) === -1) {
                            queue.push(id);
                        }
                    });
                }
                updateSummary(d.created, d.skipped, d.failed);
                remainingImports = parseInt(d.remaining || 0, 10);

                if (remainingImports > 0) {
                    setTimeout(runNextImportChunk, 250);
                } else {
                    if (chunkNotice) {
                        chunkNotice.classList.add('mosh-hidden');
                    }
                    startProgressMonitor();
                }
            });
    }

    // ── Live AI progress monitor (polls Action Scheduler, with lock-safe fallback)
    var POLL_MS          = 3500;
    var STALL_THRESHOLD  = 2; // Consecutive unchanged polls before assisting one queued job.
    var lastCompleted    = -1;
    var stalledPolls     = 0;
    var assisting        = false;

    function renderProgress(status) {
        var total     = status.total || queue.length;
        var completed = status.completed || 0;
        var pct       = total > 0 ? Math.round((completed / total) * 100) : 100;

        if (fill) {
            fill.style.width = pct + '%';
        }

        if (!text) {
            return;
        }

        if (status.quota_hit && status.finished) {
            text.textContent = i18n.quotaStop || 'Daily quota reached.';
            showDoneButton();
            return;
        }

        if (status.finished) {
            var msg = status.done + ' ' + (i18n.of || 'of') + ' ' + total + ' ' + (i18n.generated || 'descriptions generated.');
            if (status.failed > 0) {
                msg += ' ' + status.failed + ' ' + (i18n.failed || 'failed.');
            }
            text.textContent = msg;
            showDoneButton();
            return;
        }

        var live = (i18n.generating || 'Generating…') + ' ' + completed + ' ' + (i18n.of || 'of') + ' ' + total;
        if (status.retrying > 0) {
            live += ' (' + status.retrying + ' ' + (i18n.retrying || 'retrying') + ')';
        }
        text.textContent = live;
    }

    function assistOne(productId) {
        if (assisting || !productId) {
            return;
        }
        assisting = true;

        var form = new FormData();
        form.append('action', 'mosh_generate_one');
        form.append('nonce', moshData.generateNonce);
        form.append('product_id', String(productId));
        if (forceRegen) {
            form.append('force', '1');
        }
        queue.forEach(function (id) {
            form.append('batch_ids[]', String(id));
        });

        fetch(moshData.ajaxUrl, { method: 'POST', body: form })
            .then(function (r) { return r.json(); })
            .catch(function () { return null; })
            .then(function () {
                assisting = false;
                stalledPolls = 0;
                pollStatus();
            });
    }

    function pollStatus() {
        if (queue.length === 0) {
            showDoneButton();
            return;
        }

        var form = new FormData();
        form.append('action', 'mosh_poll_progress');
        form.append('nonce', moshData.pollNonce);
        queue.forEach(function (id) {
            form.append('product_ids[]', String(id));
        });

        fetch(moshData.ajaxUrl, { method: 'POST', body: form })
            .then(function (r) { return r.json(); })
            .catch(function () { return null; })
            .then(function (payload) {
                if (!payload || !payload.success || !payload.data) {
                    setTimeout(pollStatus, POLL_MS);
                    return;
                }

                var status = payload.data;
                renderProgress(status);

                if (status.finished) {
                    return;
                }

                if (status.completed === lastCompleted) {
                    stalledPolls++;
                } else {
                    lastCompleted = status.completed;
                    stalledPolls  = 0;
                }

                // If Action Scheduler is absent, or WP-Cron hasn't picked up the job
                // after STALL_THRESHOLD polls (common on localhost), nudge one item safely.
                if (status.next_queued && (!hasAS || stalledPolls >= STALL_THRESHOLD)) {
                    assistOne(status.next_queued);
                    return;
                }

                setTimeout(pollStatus, POLL_MS);
            });
    }

    function startProgressMonitor() {
        if (queue.length === 0) {
            showDoneButton();
            return;
        }
        pollStatus();
    }

    if (remainingImports > 0) {
        runNextImportChunk();
    } else if (queue.length > 0) {
        startProgressMonitor();
    }
})();