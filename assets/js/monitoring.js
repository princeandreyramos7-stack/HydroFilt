/**
 * HydroFilt – Real-Time Monitoring
 * File: assets/js/monitoring.js
 *
 * Polls /api/latest_reading.php every HydroFilt.refreshMs milliseconds.
 * Updates sensor card values, status badges, status dots, countdown timer,
 * and relative timestamp — without a page reload.
 *
 * Requires window.HydroFilt config injected by dashboard.php / monitoring.php:
 *   window.HydroFilt = {
 *     apiUrl:    '...',
 *     refreshMs: 10000,
 *     thresholds: { ph_min, ph_max, turbidity_before_max, temp_min, temp_max }
 *   };
 *
 * Response shape accepted (latest_reading.php):
 *   { success: true, reading: { ph, turbidity_before,
 *     temperature, tds, filtration_status, wifi_status, gsm_status,
 *     recorded_at, last_seen_at, device_name, device_online } }
 *
 *   Also accepts { success: true, data: { ... } } as fallback alias.
 */

(function () {
    'use strict';

    // ── Config ────────────────────────────────────────────────────────────
    var cfg        = window.HydroFilt || {};
    if (!cfg.apiUrl) return;

    var refreshMs  = Math.max(5000, cfg.refreshMs || 10000);
    var t          = cfg.thresholds || {};
    var countdown  = Math.floor(refreshMs / 1000);
    var countdownEl = null;
    var polling     = false;

    // ── DOM helpers ───────────────────────────────────────────────────────
    function el(id) { return document.getElementById(id); }

    function setText(id, text) {
        var e = el(id);
        if (e) e.textContent = text;
    }

    function setHtml(id, html) {
        var e = el(id);
        if (e) e.innerHTML = html;
    }

    function setCardClass(id, newCls) {
        var e = el(id);
        if (!e) return;
        e.className = e.className
            .replace(/\bhf-card-sensor--(normal|alert|warning|unknown)\b/g, '')
            .trim() + ' ' + newCls;
    }

    // ── Status badge helpers (3-tier) ─────────────────────────────────────
    function statusBadge(val, min, max) {
        if (val === null || val === undefined)
            return '<span class="badge bg-secondary"><i class="bi bi-dash-circle me-1"></i>NO DATA</span>';
        if (val >= min && val <= max)
            return '<span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>NORMAL</span>';
        return '<span class="badge bg-danger"><i class="bi bi-exclamation-triangle me-1"></i>ABNORMAL</span>';
    }

    function cardClass(val, min, max) {
        if (val === null || val === undefined) return 'hf-card-sensor--unknown';
        if (val >= min && val <= max) return 'hf-card-sensor--normal';
        var range  = max - min;
        var excess = Math.max(0, val - max, min - val);
        return (range > 0 && excess / range > 0.2)
            ? 'hf-card-sensor--alert'
            : 'hf-card-sensor--warning';
    }

    // ── Timestamp formatters ──────────────────────────────────────────────
    function fmtAbsolute(iso) {
        if (!iso) return '—';
        try {
            var d = new Date(iso.replace(' ', 'T'));
            return d.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' })
                 + ' '
                 + d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        } catch (e) { return iso; }
    }

    function fmtRelative(iso) {
        if (!iso) return '';
        try {
            var diff = Math.floor((Date.now() - new Date(iso.replace(' ', 'T')).getTime()) / 1000);
            if (diff < 5)   return '(just now)';
            if (diff < 60)  return '(' + diff + 's ago)';
            if (diff < 3600) return '(' + Math.floor(diff / 60) + 'm ago)';
            return '(' + Math.floor(diff / 3600) + 'h ago)';
        } catch (e) { return ''; }
    }

    // ── Quality block update ──────────────────────────────────────────────
    function updateQualityBlock(ph, tBef, temp) {
        var hasReading = [ph, tBef, temp].some(function (value) {
            return value !== null && value !== undefined;
        });
        var issues = [];
        if (ph   !== null && (ph   < t.ph_min || ph   > t.ph_max))               issues.push('pH is outside acceptable range');
        if (tBef !== null && tBef > t.turbidity_before_max)                       issues.push('Turbidity exceeds threshold');
        if (temp !== null && (temp < t.temp_min || temp > t.temp_max))             issues.push('Temperature is outside monitored range');

        var block = el('hf-quality-block');
        var inner = el('hf-quality-issues');
        var icon = el('hf-quality-icon');
        if (!block || !inner) return;

        if (!hasReading) {
            block.className = block.className.replace(/hf-quality-status--(ok|warn|crit|unknown)/g, '') + ' hf-quality-status--unknown';
            if (icon) icon.className = 'bi bi-dash-circle fs-2 flex-shrink-0';
            inner.innerHTML = '<strong>Water quality status unavailable</strong>'
                + '<div class="small mt-1">A status will appear after a current sensor reading is received.</div>';
        } else if (issues.length === 0) {
            block.className = block.className.replace(/hf-quality-status--(ok|warn|crit|unknown)/g, '') + ' hf-quality-status--ok';
            if (icon) icon.className = 'bi bi-check-circle-fill fs-2 flex-shrink-0';
            inner.innerHTML = '<strong>Within Configured Monitoring Range</strong>'
                + '<div class="small mt-1">pH, turbidity and temperature are within configured thresholds. TDS is not classified.</div>';
        } else {
            block.className = block.className.replace(/hf-quality-status--(ok|warn|crit|unknown)/g, '') + ' hf-quality-status--warn';
            if (icon) icon.className = 'bi bi-exclamation-triangle-fill fs-2 flex-shrink-0';
            var li = issues.map(function (i) { return '<li class="text-danger small">' + i + '</li>'; }).join('');
            inner.innerHTML = '<strong>' + issues.length + ' parameter' + (issues.length > 1 ? 's' : '')
                + ' outside threshold</strong><ul class="mb-0 ps-3 mt-1">' + li + '</ul>';
        }
    }

    // ── Main poll function ────────────────────────────────────────────────
    function poll() {
        if (polling) return;
        polling = true;

        fetch(cfg.apiUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        })
        .then(function (resp) {
            if (!resp.ok) throw new Error('HTTP ' + resp.status);
            return resp.json();
        })
        .then(function (json) {
            // Hide connection error
            var errEl = el('hf-connection-error');
            if (errEl) errEl.classList.add('d-none');

            if (!json.success) {
                setText('hf-tds-value', 'No Data');
                if (errEl && !el('hf-no-data-notice')) errEl.classList.remove('d-none');
                setText('hf-last-update', 'No data');
                setText('hf-last-update-relative', '');
                return;
            }

            // Accept both 'reading' and 'data' response keys
            // Refresh cards and printed range labels together after an administrator saves limits.
            if (json.thresholds && Object.keys(t).some(function (key) {
                return Number(t[key]) !== Number(json.thresholds[key]);
            })) {
                window.location.reload();
                return;
            }
            var r = json.reading || json.data;
            if (!r) {
                setText('hf-tds-value', 'No Data');
                // No data yet
                var ndEl = el('hf-no-data-notice');
                if (ndEl) ndEl.classList.remove('d-none');
                if (!ndEl && errEl) errEl.classList.remove('d-none');
                setText('hf-last-update', 'No data');
                setText('hf-last-update-relative', '');
                return;
            }

            // Hide no-data notice
            var ndEl = el('hf-no-data-notice');
            if (ndEl) ndEl.classList.add('d-none');

            var online = typeof r.device_online === 'boolean'
                ? r.device_online
                : Boolean(r.last_seen_at
                    && (Date.now() - new Date(r.last_seen_at.replace(' ', 'T')).getTime()) < 120000);
            var ph   = online && r.ph                !== null && r.ph                !== undefined ? parseFloat(r.ph)                : null;
            var tBef = online && r.turbidity_before  !== null && r.turbidity_before  !== undefined ? parseFloat(r.turbidity_before)  : null;
            var temp = online && r.temperature       !== null && r.temperature       !== undefined ? parseFloat(r.temperature)       : null;
            var pumpOn = (r.filtration_status === 'on' || r.filtration_status === 'running');
            var tds = online && r.tds !== null && r.tds !== undefined ? Number(r.tds) : null;
            setText('hf-tds-value', tds !== null && Number.isFinite(tds) ? tds.toFixed(2) : 'No Data');

            // ── pH card ───────────────────────────────────────────────
            setText('hf-ph-value',         ph !== null ? ph.toFixed(2) : '—');
            setHtml('hf-ph-status',        statusBadge(ph, t.ph_min, t.ph_max));
            setCardClass('hf-card-ph',     cardClass(ph,   t.ph_min, t.ph_max));

            // ── Turbidity card ────────────────────────────────────────
            setText('hf-turb-before-value',     tBef !== null ? tBef.toFixed(1) : '—');
            setHtml('hf-turb-before-status',    statusBadge(tBef, 0, t.turbidity_before_max));
            setCardClass('hf-card-turb-before', cardClass(tBef,   0, t.turbidity_before_max));

            // ── Temperature card ──────────────────────────────────────
            setText('hf-temp-value',       temp !== null ? temp.toFixed(1) : '—');
            setHtml('hf-temp-status',      statusBadge(temp, t.temp_min, t.temp_max));
            setCardClass('hf-card-temp',   cardClass(temp,   t.temp_min, t.temp_max));

            // ── Pump / filtration ─────────────────────────────────────
            setText('hf-pump-value', pumpOn ? 'RUNNING' : (r.filtration_status ? 'OFF' : '—'));

            // ── Timestamps ────────────────────────────────────────────
            setText('hf-last-update', fmtAbsolute(r.recorded_at));
            setText('hf-last-update-relative', fmtRelative(r.recorded_at));

            // ── Device / Wi-Fi / GSM status indicators ────────────────
            // Live Monitoring intentionally uses one consolidated offline banner.
            if (!ndEl && errEl) errEl.classList.toggle('d-none', online);



            // ── LIVE indicator ────────────────────────────────────────
            var liveEl = el('hf-live-indicator');
            if (liveEl) {
                liveEl.className = liveEl.className
                    .replace(/\bbg-(danger|secondary)\b/g, '')
                    .trim() + ' ' + (online ? 'bg-danger' : 'bg-secondary');
                var dotInner = liveEl.querySelector('.hf-dot');
                if (dotInner) {
                    dotInner.className = 'hf-dot ' + (online ? 'hf-dot--red' : 'hf-dot--gray');
                    dotInner.style.animation = online ? 'hfPulse 1.2s infinite' : '';
                }
            }

            // ── Quality block ─────────────────────────────────────────
            updateQualityBlock(ph, tBef, temp);

            // Dashboard-specific elements (present on dashboard.php)
            setText('hf-dash-ph',        ph   !== null ? ph.toFixed(2)   + ' pH'   : '—');
            setText('hf-dash-turb',      tBef !== null ? tBef.toFixed(1) + ' NTU'  : '—');
            setText('hf-dash-temp',      temp !== null ? temp.toFixed(1) + ' °C'   : '—');
        })
        .catch(function () {
            setText('hf-tds-value', 'No Data');
            var errEl = el('hf-connection-error');
            if (errEl) errEl.classList.remove('d-none');
            var ndEl = el('hf-no-data-notice');
            if (ndEl) ndEl.classList.add('d-none');
        })
        .finally(function () {
            polling = false;
            countdown = Math.floor(refreshMs / 1000);
            countdownEl = countdownEl || el('hf-refresh-countdown');
            if (countdownEl) countdownEl.textContent = 'Refreshes in ' + countdown + 's';
        });
    }

    // ── Countdown ticker (updates every second) ───────────────────────────
    function tick() {
        if (polling) return;
        countdown -= 1;
        if (countdown <= 0) {
            countdown = 0;
            poll();
        }
        countdownEl = countdownEl || el('hf-refresh-countdown');
        if (countdownEl) {
            countdownEl.textContent = 'Refreshes in ' + countdown + 's';
        }
    }

    // ── Start ─────────────────────────────────────────────────────────────
    setTimeout(poll, 1000);           // immediate first poll
    setInterval(tick, 1000);          // countdown ticker every second

})();
