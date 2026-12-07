'use strict';

// Pinoyflux dashboard. Talks to api.php (same MySQL tables and ESP-01S protocol as the original system).

const API = 'api.php';
const POLL_MS = 2000;            // status refresh
const CHART_SAMPLES = 30;        // saved readings shown in the overview chart
const LOGS_PAGE = 25;            // rows per page in the data log
const SAMPLE_SEC = 180;          // must match SAMPLE_INTERVAL in the Arduino sketch
const STALE_SEC = SAMPLE_SEC + 60;   // a reading older than this counts as "no data"
const ONLINE_SEC = 15;           // the ESP-01S is offline after this many seconds of silence

const KEYS = ['pm1', 'pm25', 'pm10', 'eco2', 'tvoc', 'temperature', 'humidity'];

/*
  Limits. "danger" and "warn" must match the Arduino sketch (AirMonitor.ino) and LIMITS in api.php.
  "low" = below the comfortable range (information only).
*/
const LIMITS = {
  pm1:         { label: 'PM1.0',       unit: 'µg/m³', warn: 25,   danger: 35,   low: null, dec: 1 },
  pm25:        { label: 'PM2.5',       unit: 'µg/m³', warn: 35,   danger: 55,   low: null, dec: 1 },
  pm10:        { label: 'PM10',        unit: 'µg/m³', warn: 100,  danger: 150,  low: null, dec: 1 },
  eco2:        { label: 'eCO2',        unit: 'ppm',   warn: 1000, danger: 2000, low: null, dec: 0 },
  tvoc:        { label: 'TVOC',        unit: 'ppb',   warn: 660,  danger: 2200, low: null, dec: 0 },
  temperature: { label: 'Temperature', unit: '°C',    warn: 30,   danger: 35,   low: 18,   dec: 1 },
  humidity:    { label: 'Humidity',    unit: '% RH',  warn: 70,   danger: 85,   low: 30,   dec: 0 },
};

const ADVICE = {
  pm1:  { warn: 'Fine particles are rising. Improve ventilation.',
          danger: 'Fine particle level is dangerous. Stop the source, ventilate and wear a mask.' },
  pm25: { warn: 'PM2.5 is above the comfortable range. Turn on extraction or open a window.',
          danger: 'PM2.5 is dangerous. Pause soldering, ventilate and wear a mask.' },
  pm10: { warn: 'Dust level is rising. Ventilate and clean the work area.',
          danger: 'Dust level is dangerous. Stop work, ventilate and wear a mask.' },
  eco2: { warn: 'CO2 is building up. Open a door or window.',
          danger: 'Ventilation is poor. Ventilate the room now.' },
  tvoc: { warn: 'Solder fumes or VOCs detected. Use fume extraction and ventilate.',
          danger: 'High fume level. Stop soldering, ventilate and step away until it clears.' },
  temperature: { warn: 'The workstation is getting warm. Take a break and ventilate.',
          danger: 'Temperature is too high. Stop work and cool the area down.',
          low: 'Temperature is low. Check the workspace heating.' },
  humidity: { warn: 'Humidity is high. Watch for condensation on boards and tools.',
          danger: 'Humidity is too high. Ventilate or dehumidify.',
          low: 'The air is very dry. Static discharge can damage electronics.' },
};

const ALARM_BITS = [[1, 'PM1.0'], [2, 'PM2.5'], [4, 'PM10'], [8, 'eCO2'], [16, 'TVOC'], [32, 'Temperature'], [64, 'Humidity']];

// Chart scale per sensor: [step, minimum ceiling]
const CHART_SCALE = {
  pm1: [10, 40], pm25: [20, 60], pm10: [50, 160], eco2: [500, 2200], tvoc: [500, 2400], temperature: [10, 40], humidity: [10, 100],
};
const METRIC_META = {};
KEYS.forEach((k) => {
  METRIC_META[k] = {
    label: LIMITS[k].label, unit: LIMITS[k].unit, decimals: LIMITS[k].dec,
    step: CHART_SCALE[k][0], minCeiling: CHART_SCALE[k][1],
  };
});

const state = {
  S: null,                  // last status from api.php
  stats: null,
  samples: [],              // saved readings for the overview chart (oldest first)
  overviewMetric: 'pm25',
  analyticsMetric: 'pm25',
  analytics: null,
  logsOffset: 0,
  logsTotal: 0,
  activePage: 'overview',
  incidentActive: 0,
  lastLogAt: null,
  thresholds: KEYS.map((k) => ({
    metric: k, label: LIMITS[k].label, unit: LIMITS[k].unit,
    warning_max: LIMITS[k].warn, critical_max: LIMITS[k].danger, warning_min: null, critical_min: null,
  })),
};

// ---------- helpers ----------
const byId = (id) => document.getElementById(id);
const setText = (id, t) => { const el = byId(id); if (el) el.textContent = t; };
const num = (v) => (v === null || v === undefined || v === '' ? null : parseFloat(v));
const fmt = (v, d = 1) => (v === null || v === undefined || !Number.isFinite(v) ? '--' : v.toFixed(d));
const fmtDT = (s) => (s ? String(s).replace('T', ' ') : '--');
const fmtShortTime = (s) => (s ? String(s).slice(11, 16) : '--');

function fmtDur(sec) {
  if (sec === null || sec === undefined || !Number.isFinite(sec)) return '--';
  sec = Math.max(0, Math.round(sec));
  const d = Math.floor(sec / 86400), h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60), s = sec % 60;
  if (d) return `${d} d ${h} h`;
  if (h) return `${h} h ${m} min`;
  if (m) return `${m} min ${s} s`;
  return `${s} s`;
}

function escapeHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function level(key, v) {
  if (v === null || v === undefined) return 'na';
  const L = LIMITS[key];
  if (v >= L.danger) return 'danger';
  if (v >= L.warn) return 'warn';
  if (L.low !== null && v < L.low) return 'low';
  return 'ok';
}

const RANK = { ok: 1, low: 2, warn: 3, danger: 4 };

// Worst level of all sensors ('low' counts as normal for the headline)
function worstLevel(lv) {
  let w = null;
  KEYS.forEach((k) => {
    if (lv[k] === 'na') return;
    const l = lv[k] === 'low' ? 'ok' : lv[k];
    if (w === null || RANK[l] > RANK[w]) w = l;
  });
  return w === null ? 'na' : w;
}

function readVals(o) {
  const v = {};
  KEYS.forEach((k) => { v[k] = num(o ? o[k] : null); });
  return v;
}

function alarmNames(mask) {
  return ALARM_BITS.filter((b) => mask & b[0]).map((b) => b[1]).join(', ');
}

let toastTimer = null;
function setToast(msg) {
  setText('action-note', msg);
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => setText('action-note', ''), 7000);
}

function showConnection(title, detail, tone = '') {
  const bar = byId('status-bar');
  if (bar) {
    bar.classList.toggle('warn', tone === 'warn');
    bar.classList.toggle('critical', tone === 'critical');
  }
  setText('status-text', title);
  setText('status-detail', detail);
}

// ---------- API ----------
function authCheck(r) {
  if (r.status === 401) {
    window.location.href = 'login.php';
    throw new Error('login required');
  }
}

async function apiGet(params) {
  const r = await fetch(`${API}?${new URLSearchParams(params)}`, { cache: 'no-store', credentials: 'same-origin' });
  authCheck(r);
  if (!r.ok) throw new Error(`HTTP ${r.status}`);
  return r.json();
}

async function apiPost(params) {
  const r = await fetch(API, { method: 'POST', credentials: 'same-origin', body: new URLSearchParams(params) });
  authCheck(r);
  const data = await r.json().catch(() => ({}));
  if (!r.ok) throw new Error(data.error || `HTTP ${r.status}`);
  return data;
}

function confirmAction({ title, message, confirmLabel = 'Confirm', tone = 'btn-warn' }) {
  const dlg = byId('confirm-dialog');
  if (!dlg || typeof dlg.showModal !== 'function') {
    return Promise.resolve(window.confirm(message));
  }
  byId('confirm-dialog-title').textContent = title;
  byId('confirm-dialog-message').textContent = message;
  const okBtn = byId('confirm-dialog-ok');
  okBtn.textContent = confirmLabel;
  okBtn.className = tone;
  dlg.returnValue = '';

  return new Promise((resolve) => {
    const onCancel = (e) => {
      if (typeof PinoyMotion !== 'undefined' && typeof PinoyMotion.closeTopLayerDialog === 'function') {
        e.preventDefault();
        PinoyMotion.closeTopLayerDialog(dlg, 'cancel');
      }
    };
    const onClose = () => {
      dlg.removeEventListener('cancel', onCancel);
      const accepted = dlg.returnValue === 'confirm';
      dlg.returnValue = '';
      resolve(accepted);
    };
    dlg.addEventListener('cancel', onCancel);
    dlg.addEventListener('close', onClose, { once: true });
    dlg.showModal();
  });
}

// ---------- clock ----------
function updateClock() {
  setText('clock', new Date().toLocaleString());
}

// ---------- chart (unchanged from the original console) ----------
function renderWaveChart({
  pathId,
  areaId = null,
  scaleId = null,
  titleId = null,
  yMaxId = null,
  yMidId = null,
  warnLineId = null,
  critLineId = null,
  legendId = null,
  echartsId = null,
  echartsEmptyId = null,
  fallbackFrameId = null,
  labels = [],
  emptyMessage = 'Waiting for sensor telemetry…',
  metricKey = 'pm25',
  unitOverride = null,
  values = [],
  latestVal = null,
}) {
  const wave = byId(pathId);
  if (!wave) return;
  const meta = METRIC_META[metricKey] || METRIC_META.pm25;
  const unit = unitOverride || meta.unit;
  const thresh = state.thresholds.find((row) => row.metric === metricKey) || null;
  const threshMaxes = [];
  if (thresh && typeof thresh.warning_max === 'number' && Number.isFinite(thresh.warning_max)) {
    threshMaxes.push(thresh.warning_max);
  }
  if (thresh && typeof thresh.critical_max === 'number' && Number.isFinite(thresh.critical_max)) {
    threshMaxes.push(thresh.critical_max);
  }

  const nums = values.filter((v) => typeof v === 'number' && Number.isFinite(v));
  const rawMax = Math.max(
    meta.minCeiling,
    ...(nums.length ? nums : [0]),
    ...(threshMaxes.length ? [Math.max(...threshMaxes) * 1.1] : []),
  );
  const ceiling = Math.ceil(rawMax / meta.step) * meta.step;

  let drawing = false;
  const coords = [];
  const points = values.map((val, i) => {
    if (val === null || val === undefined || !Number.isFinite(val)) {
      drawing = false;
      return '';
    }
    const cmd = drawing ? 'L' : 'M';
    drawing = true;
    const x = (i * 600) / Math.max(1, values.length - 1);
    const y = 105 - (Math.max(0, Math.min(ceiling, val)) / ceiling) * 90;
    coords.push({ x, y });
    return `${cmd}${x.toFixed(1)} ${y.toFixed(1)}`;
  });
  let d = points.join(' ').trim();
  if (!d) d = 'M0 105 L600 105';
  else if (values.length === 1 && typeof latestVal === 'number') {
    const clamped = Math.max(0, Math.min(ceiling, latestVal));
    d += ' L600 ' + (105 - (clamped / ceiling) * 90).toFixed(1);
  }
  wave.setAttribute('d', d);

  if (areaId && byId(areaId)) {
    if (coords.length >= 2) {
      const first = coords[0];
      const last = coords[coords.length - 1];
      byId(areaId).setAttribute(
        'd',
        `${d} L${last.x.toFixed(1)} 105 L${first.x.toFixed(1)} 105 Z`,
      );
    } else {
      byId(areaId).setAttribute('d', '');
    }
  }

  const setThresholdLine = (lineId, val) => {
    const line = lineId ? byId(lineId) : null;
    if (!line) return;
    if (typeof val === 'number' && Number.isFinite(val) && val >= 0 && val <= ceiling) {
      const y = (105 - (val / ceiling) * 90).toFixed(1);
      line.setAttribute('y1', y);
      line.setAttribute('y2', y);
      if (typeof line.removeAttribute === 'function') line.removeAttribute('hidden');
      if (line.style) line.style.display = '';
    } else {
      line.setAttribute('hidden', '');
      if (line.style) line.style.display = 'none';
    }
  };
  setThresholdLine(warnLineId, thresh?.warning_max ?? null);
  setThresholdLine(critLineId, thresh?.critical_max ?? null);

  if (legendId && byId(legendId)) {
    const legendItems = [];
    if (thresh && typeof thresh.warning_max === 'number' && Number.isFinite(thresh.warning_max)) {
      legendItems.push(
        `<span class="legend-item"><span class="legend-dash warn" aria-hidden="true"></span>Warn ${escapeHtml(thresh.warning_max)} ${escapeHtml(unit)}</span>`,
      );
    }
    if (thresh && typeof thresh.critical_max === 'number' && Number.isFinite(thresh.critical_max)) {
      legendItems.push(
        `<span class="legend-item"><span class="legend-dash crit" aria-hidden="true"></span>Crit ${escapeHtml(thresh.critical_max)} ${escapeHtml(unit)}</span>`,
      );
    }
    byId(legendId).innerHTML = legendItems.join('');
  }

  if (yMaxId && byId(yMaxId)) byId(yMaxId).textContent = String(ceiling);
  if (yMidId && byId(yMidId)) byId(yMidId).textContent = String(Math.round(ceiling / 2));
  if (scaleId && byId(scaleId)) byId(scaleId).textContent = `0–${ceiling} ${unit}`;
  if (titleId && byId(titleId)) {
    byId(titleId).textContent = `Last ${values.length} ${meta.label} samples; latest ${latestVal ?? 'unavailable'}. Scale 0 to ${ceiling} ${unit}.`;
  }

  if (echartsId && typeof PinoyCharts !== 'undefined' && PinoyCharts.isAvailable()) {
    PinoyCharts.render({
      containerId: echartsId,
      emptyId: echartsEmptyId,
      fallbackFrameId,
      metricLabel: meta.label,
      unit,
      labels,
      values,
      ceiling,
      threshold: thresh,
      decimals: meta.decimals,
      emptyMessage,
    });
  }
}


// =====================================================
// STATUS (refreshed every 2 seconds)
// =====================================================

async function pollOnce() {
  try {
    const d = await apiGet({ action: 'status' });
    const st = d.status;
    const S = {
      desired: st.desired_mode,
      state: st.device_state,
      changedAt: st.state_changed_at,
      seenAgo: num(st.seen_ago),
      buzOn: Number(st.buzzer_on) === 1,
      buzCmd: Number(st.buzzer_cmd),
      pwrOn: Number(st.pwr_on),
      pwrCmd: Number(st.pwr_cmd),
      alarm: Number(st.alarm_mask),
      fanLevel: Number(st.fan_level),
      fanPct: Number(st.fan_pct),
      led: st.led_state,
      fanCmd: Number(st.fan_cmd),
      ledCmd: st.led_cmd,
      liveAge: num(d.live.age),
      liveAt: d.live.updated_at,
      vals: readVals(d.live),
      check: readVals(d.check),
      checkSeq: Number(d.check.seq),
      checkAt: { P: d.check.pms_at, G: d.check.sgp_at, D: d.check.dht_at },
    };
    S.online = S.seenAgo !== null && S.seenAgo <= ONLINE_SEC;
    S.hasData = KEYS.some((k) => S.vals[k] !== null);
    S.stale = !S.hasData || !S.online || S.state !== 'AUTO' || S.liveAge === null || S.liveAge > STALE_SEC;
    S.levels = {};
    KEYS.forEach((k) => { S.levels[k] = S.stale ? 'na' : level(k, S.vals[k]); });
    state.S = S;
    state.stats = d.stats;

    // a new reading was saved: refresh the chart
    const lastAt = d.stats ? d.stats.last_at : null;
    if (lastAt !== state.lastLogAt) {
      state.lastLogAt = lastAt;
      loadChartSamples();
    }
    renderAll();
  } catch (e) {
    if (e.message === 'login required') return;
    state.S = null;
    renderOffline();
  }
}

let pollCount = 0;
let polling = false;

// One status update now (used after a command, so the buttons react at once)
async function refresh() {
  if (polling) return;
  polling = true;
  try { await pollOnce(); } finally { polling = false; }
}

// The normal loop: one status update every POLL_MS
async function pollLoop() {
  await refresh();
  pollCount += 1;
  if (state.activePage === 'sleep' && pollCount % 4 === 0) loadSleepLog();
  if (state.activePage === 'auto' && pollCount % 4 === 0) loadAutoLog();
  setTimeout(pollLoop, POLL_MS);
}

function renderOffline() {
  showConnection('Server not reachable', 'Cannot reach api.php. Check that Apache and MySQL are running.', 'critical');
  const esp = byId('esp-badge');
  if (esp) { esp.className = 'badge badge-warn'; esp.textContent = 'ESP: UNKNOWN'; }
  setText('mode-info', 'Cannot reach api.php. Check that Apache and MySQL are running.');
}

function renderAll() {
  renderBadges();
  renderOverview();
  renderAutoPage();
  renderMaint();
  renderSleep();
  renderSettings();
}

function renderBadges() {
  const S = state.S;
  const pending = S.desired !== S.state;

  const mb = byId('mode-badge');
  if (mb) {
    mb.textContent = `MODE: ${S.state}${pending ? ' → ' + S.desired : ''}`;
    mb.className = 'badge ' + (S.state === 'AUTO' ? 'badge-ok' : S.state === 'MAINTENANCE' ? 'badge-warn' : 'badge-neutral');
  }
  const eb = byId('esp-badge');
  if (eb) {
    eb.textContent = S.online ? 'ESP: ONLINE' : 'ESP: OFFLINE';
    eb.className = 'badge ' + (S.online ? 'badge-ok' : 'badge-warn');
  }
  const ab = byId('alarm-badge');
  if (ab) {
    const active = S.alarm > 0 && S.online && S.state === 'AUTO';
    ab.textContent = active ? `ALARM: ${alarmNames(S.alarm).toUpperCase()}` : 'ALARM: NONE';
    ab.className = 'badge ' + (active ? 'badge-danger' : 'badge-neutral');
  }
  setText('updated', S.liveAge !== null && S.hasData ? `Last reading ${fmtDur(S.liveAge)} ago` : 'No reading yet');
  setText('side-esp', S.online ? 'Online' : 'Offline');
  setText('side-seen', S.seenAgo === null ? '--' : `${fmtDur(S.seenAgo)} ago`);
  setText('side-readings', state.stats ? String(state.stats.total) : '0');

  // headline status bar
  const names = alarmNames(S.alarm);
  const worst = worstLevel(S.levels);
  if (!S.online) showConnection('ESP-01S offline', 'Commands run when it reconnects. Check the WiFi and its power supply.', 'warn');
  else if (S.state === 'SLEEP') showConnection('Device asleep', 'Sensors and fan are off. Wake it from the Sleep page to resume monitoring.', 'warn');
  else if (S.state === 'MAINTENANCE') showConnection('Maintenance mode', 'Automatic monitoring and alarms are paused.', 'warn');
  else if (S.alarm > 0 && S.buzOn) showConnection('Danger level', `The buzzer is sounding for: ${names}.`, 'critical');
  else if (worst === 'danger') showConnection('Danger level', 'A reading is at danger level. Follow the recommendations.', 'critical');
  else if (worst === 'warn') showConnection('Warning', 'One or more readings are above the comfortable range.', 'warn');
  else if (S.stale) showConnection('Waiting for data', 'The next reading arrives within a few minutes.', '');
  else showConnection('System normal', 'All readings are within the safe range.', '');
}

// ---------- overview ----------
const CELL_SCALE_FALLBACK = 100;

function updateCell(key, v, lv) {
  const cell = byId(`cell-${key}`);
  const meter = byId(`meter-${key}`);
  setText(`val-${key}`, fmt(v, LIMITS[key].dec));
  if (cell) {
    cell.classList.remove('nominal', 'warn', 'critical');
    if (v !== null && lv !== 'na') {
      cell.classList.add(lv === 'danger' ? 'critical' : lv === 'warn' ? 'warn' : 'nominal');
    }
  }
  if (meter && meter.style) {
    const max = (LIMITS[key].danger || CELL_SCALE_FALLBACK) * 1.2;
    const ratio = v === null ? 0 : Math.max(0.04, Math.min(1, v / max));
    meter.style.transform = `scaleX(${ratio.toFixed(3)})`;
  }
}

const FAN_LABEL = { 1: 'SLOW', 2: 'MEDIUM', 3: 'FAST' };
const FAN_SPIN = { 1: '2.4s', 2: '1.1s', 3: '0.45s' };
const FAN_WHY = { 1: 'PM and gas readings are low.', 2: 'A PM or gas reading is above normal.', 3: 'A reading is at danger level.' };
const LED_INFO = {
  G: ['g', 'GREEN', 'Air quality is normal.'],
  Y: ['y', 'YELLOW', 'A reading is above the comfortable range (warning).'],
  R: ['r', 'RED', 'A dangerous level was detected.'],
  O: ['o', 'OFF', 'Waiting for the first reading.'],
};

function renderOverview() {
  const S = state.S;
  const ro = document.querySelectorAll('.readout');
  ro.forEach((el) => el.classList.toggle('is-stale', S.stale));
  KEYS.forEach((k) => updateCell(k, S.vals[k], S.levels[k]));

  // ribbon
  const pending = S.desired !== S.state;
  setText('mode-val', S.state);
  setText('mode-note', pending ? `Switching to ${S.desired}…` : `Since ${fmtDT(S.changedAt)}`);
  if (S.online && S.state === 'AUTO' && S.liveAge !== null && S.hasData) {
    const next = SAMPLE_SEC - S.liveAge;
    setText('next-reading', next > 0 ? fmtDur(next) : 'Reading…');
  } else {
    setText('next-reading', '--');
  }
  setText('last-reading-note', `Last reading: ${S.liveAge !== null && S.hasData ? fmtDur(S.liveAge) + ' ago' : '--'}`);
  setText('log-count', state.stats ? String(state.stats.total) : '0');
  setText('last-log', `Last log: ${state.stats && state.stats.last_at ? fmtDT(state.stats.last_at) : '--'}`);
  setText('incident-count', String(state.incidentActive));
  setText('incident-note', state.incidentActive ? 'Readings at warning or danger level' : 'No active incidents');

  // mode panel
  document.querySelectorAll('[data-quick-mode]').forEach((b) => {
    const m = b.dataset.quickMode;
    b.classList.toggle('active', m === S.state);
    b.setAttribute('aria-pressed', String(m === S.state));
  });
  setText('mode-pending', pending ? `→ ${S.desired}` : '');
  const where = { AUTO: 'in AUTO mode', MAINTENANCE: 'in MAINTENANCE mode', SLEEP: 'asleep' };
  let info;
  if (!S.online) info = 'The ESP-01S is offline. Commands run when it reconnects.';
  else if (pending) info = `Switching to ${S.desired}…`;
  else info = `The device is ${where[S.state]} since ${fmtDT(S.changedAt)}.`;
  setText('mode-info', info);

  renderRecommendations('overview-recommendations');
  renderOutputs();
}

function renderRecommendations(targetId) {
  const box = byId(targetId);
  if (!box) return;
  const S = state.S;
  let msg = null;
  if (!S.online) msg = 'The ESP-01S is offline. Check the WiFi and its power supply.';
  else if (S.state === 'SLEEP') msg = 'The Arduino is asleep, so there are no live readings.';
  else if (S.state === 'MAINTENANCE') msg = 'Maintenance mode: automatic monitoring and alarms are paused.';
  else if (S.stale) msg = 'Waiting for new sensor data…';
  if (msg) { box.innerHTML = `<p class="empty-state">${escapeHtml(msg)}</p>`; return; }

  const items = [];
  KEYS.forEach((k) => {
    const lv = S.levels[k];
    if (lv === 'warn' || lv === 'danger' || lv === 'low') {
      const L = LIMITS[k];
      const sev = lv === 'danger' ? 'critical' : lv === 'warn' ? 'warning' : '';
      items.push(`<div class="rec-item ${sev}"><strong>${escapeHtml(L.label)} · ${fmt(S.vals[k], L.dec)} ${escapeHtml(L.unit)} · ${lv.toUpperCase()}</strong>` +
        `<div>${escapeHtml(ADVICE[k][lv])}</div></div>`);
    }
  });
  box.innerHTML = items.length
    ? items.join('')
    : '<p class="empty-state">All readings are within the safe range. No action needed.</p>';
}

function renderOutputs() {
  const S = state.S;

  // fan
  let title = 'OFF', text = 'The fan is off.';
  const lvl = S.fanLevel;
  if (!S.online) { title = 'UNKNOWN'; text = 'The device is offline.'; }
  else if (S.state === 'SLEEP') text = 'The Arduino is asleep, so the fan is off.';
  else if (S.state === 'MAINTENANCE') {
    if (lvl > 0) { title = 'MANUAL ' + FAN_LABEL[lvl]; text = 'Maintenance mode: running a manual test.'; }
    else text = 'Maintenance mode: the fan is off.';
  } else if (lvl > 0) {
    title = FAN_LABEL[lvl];
    text = FAN_WHY[lvl];
  }
  setText('fan-title', title);
  setText('fan-text', text);

  // LED
  let info = LED_INFO[S.led] || LED_INFO.O;
  if (!S.online) info = ['o', 'UNKNOWN', 'The device is offline.'];
  else if (S.state === 'SLEEP') info = ['o', 'OFF', 'The Arduino is asleep, so the LED is off.'];
  else if (S.state === 'MAINTENANCE') {
    info = S.led === 'O' ? ['o', 'OFF', 'Maintenance mode: the LED is switched off.']
      : [info[0], 'MANUAL ' + info[1], 'Maintenance mode: switched on for a manual test.'];
  }
  const dot = byId('led-dot');
  if (dot) dot.className = 'led-dot ' + info[0];
  setText('led-title', info[1]);
  setText('led-text', info[2]);

  // buzzer
  let bt = 'STANDBY', btx = 'Sounds when a reading reaches the danger level.';
  if (!S.online) { bt = 'UNKNOWN'; btx = 'The device is offline.'; }
  else if (S.state === 'SLEEP') { bt = 'OFF'; btx = 'The Arduino is asleep, so the buzzer is off.'; }
  else if (S.state === 'MAINTENANCE') { bt = S.buzOn ? 'MANUAL ON' : 'OFF'; btx = 'Maintenance mode: the buzzer follows the manual control.'; }
  else if (S.buzOn) { bt = 'ALARM'; btx = 'Sounding for: ' + (alarmNames(S.alarm) || 'a dangerous reading') + '.'; }
  setText('buz-title', bt);
  setText('buz-text', btx);

  // sensors
  const v = S.vals;
  const parts = [
    ['PMS7003', v.pm1 !== null || v.pm25 !== null || v.pm10 !== null],
    ['SGP30', v.tvoc !== null || v.eco2 !== null],
    ['DHT22', v.temperature !== null || v.humidity !== null],
  ];
  if (S.stale) {
    setText('st-summary', '--');
    setText('st-detail', 'PMS7003 · SGP30 · DHT22');
  } else {
    const okCount = parts.filter((p) => p[1]).length;
    setText('st-summary', `${okCount} of 3 working`);
    setText('st-detail', parts.map((p) => `${p[0]} ${p[1] ? 'ok' : 'no data'}`).join(' · '));
  }
}

// ---------- overview chart ----------
async function loadChartSamples() {
  try {
    const d = await apiGet({ action: 'log', limit: CHART_SAMPLES, offset: 0 });
    state.samples = d.rows.slice().reverse();
    renderOverviewChart();
  } catch (e) { /* keep the old chart */ }
}

function renderOverviewChart() {
  const key = METRIC_META[state.overviewMetric] ? state.overviewMetric : 'pm25';
  const meta = METRIC_META[key];
  const recent = state.samples.slice(-CHART_SAMPLES);
  const values = recent.map((s) => num(s[key]));
  const nums = values.filter((x) => x !== null);
  const latestVal = nums.length ? nums[nums.length - 1] : null;

  setText('overview-chart-heading', `${meta.label} Recent Trend`);
  setText('chart-avg-prefix', `Avg ${meta.label}:`);
  setText('chart-avg-unit', meta.unit);
  setText('average-pm', nums.length ? (nums.reduce((a, b) => a + b, 0) / nums.length).toFixed(meta.decimals) : '--');
  setText('sample-count', String(recent.length));
  document.querySelectorAll('[data-overview-metric]').forEach((btn) => {
    btn.setAttribute('aria-pressed', String(btn.dataset.overviewMetric === key));
  });

  renderWaveChart({
    pathId: 'wave', areaId: 'wave-area', scaleId: 'chart-scale', titleId: 'chart-title',
    yMaxId: 'chart-y-max', yMidId: 'chart-y-mid', warnLineId: 'wave-warn-line', critLineId: 'wave-crit-line',
    legendId: 'overview-chart-legend', echartsId: 'overview-echarts', echartsEmptyId: 'overview-echarts-empty',
    fallbackFrameId: 'overview-chart-fallback',
    labels: recent.map((s) => fmtShortTime(s.t)),
    emptyMessage: 'Waiting for the first saved reading…',
    metricKey: key, unitOverride: meta.unit, values, latestVal,
  });
  setText('chart-start-time', recent.length ? fmtShortTime(recent[0].t) : 'Older');
  setText('chart-end-time', recent.length ? fmtShortTime(recent[recent.length - 1].t) : 'Latest');
}

// ---------- AUTO page ----------
function renderAutoPage() {
  const S = state.S;
  const pending = S.desired !== S.state;
  let status = S.state === 'AUTO' ? (S.online ? 'ACTIVE' : 'OFFLINE') : S.state;
  if (pending && S.desired === 'AUTO') status = 'STARTING…';
  setText('auto-status-val', status);
  setText('auto-since', `Since: ${fmtDT(S.changedAt)}`);
  setText('auto-fan-val', S.state === 'SLEEP' ? 'OFF' : (S.fanLevel > 0 ? `${FAN_LABEL[S.fanLevel]} ${S.fanPct}%` : 'OFF'));
  setText('auto-fan-note', S.online ? 'Reported by the Arduino' : 'Device offline');
  setText('auto-last-log', state.stats && state.stats.last_at ? fmtDT(state.stats.last_at) : '--');
  setText('auto-total-logs', `${state.stats ? state.stats.total : 0} saved readings`);
  const b = byId('btn-enter-auto');
  if (b) b.disabled = S.state === 'AUTO' && !pending;
  if (state.activePage === 'auto') renderRecommendations('auto-recommendations');
}

async function loadAutoLog() {
  try {
    const rows = await apiGet({ action: 'autolog' });
    byId('auto-tbody').innerHTML = rows.length ? rows.map((r) => {
      const open = r.end_time === null;
      const date = String(r.start_time).slice(0, 10);
      const start = String(r.start_time).slice(11, 19);
      const end = open ? '--' : (String(r.end_time).slice(0, 10) === date ? String(r.end_time).slice(11, 19) : fmtDT(r.end_time));
      const dur = open ? `${fmtDur(Number(r.ongoing))} (running now)` : fmtDur(Number(r.duration_sec));
      return `<tr><td>${date}</td><td>${start}</td><td>${end}</td><td class="num">${dur}</td></tr>`;
    }).join('') : '<tr><td colspan="4" class="empty-cell">No AUTO periods yet.</td></tr>';
  } catch (e) { /* keep the old table */ }
}

function logRowHtml(r) {
  const cells = KEYS.map((k) => {
    const v = num(r[k]);
    const lv = level(k, v);
    const cls = lv === 'warn' ? 'lv-warn' : lv === 'danger' ? 'lv-danger' : lv === 'low' ? 'lv-low' : '';
    return `<td class="num ${cls}">${fmt(v, LIMITS[k].dec)}</td>`;
  }).join('');
  return `<tr><td>${escapeHtml(fmtDT(r.t))}</td>${cells}</tr>`;
}

async function loadRecentLogs() {
  try {
    const d = await apiGet({ action: 'log', limit: 15, offset: 0 });
    byId('auto-logs-tbody').innerHTML = d.rows.length
      ? d.rows.map(logRowHtml).join('')
      : '<tr><td colspan="8" class="empty-cell">No readings saved yet.</td></tr>';
  } catch (e) { /* keep the old table */ }
}

// ---------- maintenance ----------
const TESTS = {
  P: { keys: ['pm1', 'pm25', 'pm10'] },
  G: { keys: ['eco2', 'tvoc'] },
  D: { keys: ['temperature', 'humidity'] },
};
const BIT = { P: 1, G: 2, D: 4 };
let waitSeq = null, waitSensor = null, waitUntil = 0;

function renderMaint() {
  const S = state.S;
  const inMaint = S.state === 'MAINTENANCE' && S.online;
  const box = byId('maint-controls');
  if (box) box.classList.toggle('maint-locked', !inMaint);
  const banner = byId('maint-banner');
  if (banner) {
    banner.className = 'info-banner' + (inMaint ? '' : ' warn');
    banner.textContent = inMaint
      ? 'Maintenance mode is active. Sensors are switched off until you turn them on or test them.'
      : (S.online ? 'Controls are locked. Switch to MAINTENANCE mode to use them.' : 'The ESP-01S is offline, so the controls are locked.');
  }
  const pending = S.desired !== S.state;
  const enter = byId('btn-enter-maint');
  const ret = byId('btn-return-auto');
  if (enter) { enter.disabled = !S.online || (S.state === 'MAINTENANCE' && !pending); }
  if (ret) { ret.disabled = !S.online || (S.state === 'AUTO' && !pending); }

  Object.keys(TESTS).forEach((id) => {
    const keys = TESTS[id].keys;
    const at = S.checkAt[id];
    const got = keys.filter((k) => S.check[k] !== null).length;
    let text = 'Not tested', cls = 'badge-neutral';
    if (at) {
      if (got === keys.length) { text = 'Working'; cls = 'badge-ok'; }
      else if (got > 0) { text = 'Partial'; cls = 'badge-warn'; }
      else { text = 'No data'; cls = 'badge-danger'; }
    }
    const res = byId('res-' + id);
    if (res) { res.textContent = text; res.className = 'badge ' + cls; }
    const val = byId('val-' + id);
    if (val) {
      val.innerHTML = at
        ? keys.map((k) => `${escapeHtml(LIMITS[k].label)}: <strong>${fmt(S.check[k], LIMITS[k].dec)}</strong> ${escapeHtml(LIMITS[k].unit)}`).join('<br />')
        : '--';
    }
    setText('at-' + id, at ? 'Tested ' + fmtDT(at) : 'Not tested yet');

    const bit = BIT[id], on = (S.pwrOn & bit) !== 0, wantOn = (S.pwrCmd & bit) !== 0;
    setText('pw-' + id, wantOn !== on ? 'Switching…' : (on ? 'Power on' : 'Power off'));
    const pb = document.querySelector(`[data-power="${id}"]`);
    if (pb) {
      pb.classList.toggle('is-on', wantOn);
      pb.setAttribute('aria-checked', String(wantOn));
    }
  });
  updateTestButtons();

  // buzzer
  const switching = S.buzCmd !== (S.buzOn ? 1 : 0);
  setText('buz-state', switching ? 'Switching…' : (S.buzOn ? 'ON' : 'OFF'));
  byId('btn-buz-on').classList.toggle('active', S.buzCmd === 1);
  byId('btn-buz-off').classList.toggle('active', S.buzCmd !== 1);

  // fan
  const fanNow = S.fanLevel, fanWant = S.fanCmd;
  const buzzLimit = S.buzOn && fanWant > 0 && fanWant < 3;      // the buzzer shares the fan's timer
  if (buzzLimit) setText('fan-state', `${FAN_LABEL[fanNow] || 'OFF'} (buzzer on)`);
  else if (fanWant !== fanNow) setText('fan-state', 'Switching…');
  else setText('fan-state', fanNow ? FAN_LABEL[fanNow] : 'OFF');
  setText('fan-note', buzzLimit ? 'While the buzzer is on, the fan can only be off or fast (they share a timer).' : '');
  document.querySelectorAll('[data-fan]').forEach((b) => b.classList.toggle('active', Number(b.dataset.fan) === fanWant));

  // LED
  const ledNow = S.led, ledWant = S.ledCmd;
  if (ledWant !== ledNow) setText('led-state', 'Switching…');
  else setText('led-state', (LED_INFO[ledNow] || LED_INFO.O)[1]);
  document.querySelectorAll('[data-led]').forEach((b) => b.classList.toggle('active', b.dataset.led === ledWant));
}

function updateTestButtons() {
  const S = state.S;
  const waiting = waitSeq !== null && S.checkSeq < waitSeq && Date.now() < waitUntil;
  if (!waiting && waitSeq !== null && S.checkSeq < waitSeq) setText('check-info', 'No answer from the device. Try again.');
  if (!waiting) waitSeq = null;
  document.querySelectorAll('[data-test]').forEach((b) => {
    b.disabled = waiting;
    const all = b.dataset.test === 'A';
    b.textContent = waiting && waitSensor === b.dataset.test ? 'Testing…' : (all ? 'Test all sensors' : 'Test');
  });
}

// ---------- sleep ----------
function renderSleep() {
  const S = state.S;
  const asleep = S.state === 'SLEEP';
  const goingToSleep = S.desired === 'SLEEP' && !asleep;
  const waking = asleep && S.desired !== 'SLEEP';
  setText('sleep-state', asleep ? 'ASLEEP' : 'AWAKE');
  let since = `Last change: ${fmtDT(S.changedAt)}`;
  if (goingToSleep) since = 'Going to sleep…';
  else if (waking) since = 'Waking up…';
  setText('sleep-since', since);
  setText('sleep-esp-status', S.online ? 'ONLINE' : 'OFFLINE');
  setText('sleep-esp-time', S.seenAgo === null ? 'Last seen: --' : `Last seen: ${fmtDur(S.seenAgo)} ago`);
  setText('sleep-last-pm', `${fmt(S.vals.pm25, 1)} / ${fmt(S.vals.tvoc, 0)}`);
  setText('sleep-last-th', `${fmt(S.vals.temperature, 1)} °C / ${fmt(S.vals.humidity, 0)} %`);
  const sb = byId('btn-sleep-cmd'), wb = byId('btn-wake-cmd');
  if (sb) sb.disabled = asleep || S.desired === 'SLEEP';
  if (wb) wb.disabled = !asleep && S.desired !== 'SLEEP';
}

async function loadSleepLog() {
  try {
    const rows = await apiGet({ action: 'sleeplog' });
    byId('sleep-tbody').innerHTML = rows.length ? rows.map((r) => {
      const open = r.wake_time === null;
      const dur = open ? `${fmtDur(Number(r.ongoing))} (sleeping now)` : fmtDur(Number(r.duration_sec));
      return `<tr><td>${escapeHtml(fmtDT(r.sleep_start))}</td><td>${open ? '--' : escapeHtml(fmtDT(r.wake_time))}</td>` +
        `<td class="num">${dur}</td><td>${open ? '<span class="badge badge-warn">ASLEEP</span>' : '<span class="badge badge-ok">WOKE UP</span>'}</td></tr>`;
    }).join('') : '<tr><td colspan="4" class="empty-cell">No sleep periods yet.</td></tr>';
  } catch (e) { /* keep the old table */ }
}

// ---------- settings ----------
function renderSettings() {
  const S = state.S;
  setText('set-esp', S.online ? 'ONLINE' : 'OFFLINE');
  setText('set-esp-seen', S.seenAgo === null ? 'Last seen: --' : `Last seen: ${fmtDur(S.seenAgo)} ago`);
  setText('set-mode', S.state);
  setText('set-mode-since', `Since: ${fmtDT(S.changedAt)}`);
  setText('set-readings', state.stats ? String(state.stats.total) : '0');
  setText('set-last-reading', `Last: ${state.stats && state.stats.last_at ? fmtDT(state.stats.last_at) : '--'}`);
}

function fillLimitsTable() {
  const body = byId('limits-tbody');
  if (!body) return;
  body.innerHTML = KEYS.map((k) => {
    const L = LIMITS[k];
    return `<tr><td>${escapeHtml(L.label)} (${escapeHtml(L.unit)})</td><td class="num">${L.warn}</td><td class="num">${L.danger}</td>` +
      `<td class="num">${L.low === null ? '--' : L.low}</td></tr>`;
  }).join('');
}

// =====================================================
// DATA LOGS, CSV AND PDF
// =====================================================

async function loadLogs() {
  const from = byId('logs-from').value;
  const to = byId('logs-to').value;
  try {
    const d = await apiGet({ action: 'log', limit: LOGS_PAGE, offset: state.logsOffset, from, to });
    const total = Number(d.total);
    state.logsTotal = total;
    byId('logs-tbody').innerHTML = d.rows.length
      ? d.rows.map(logRowHtml).join('')
      : '<tr><td colspan="8" class="empty-cell">No readings match the current filter.</td></tr>';
    const first = total ? state.logsOffset + 1 : 0;
    const last = Math.min(state.logsOffset + LOGS_PAGE, total);
    setText('logs-page-info', `Showing ${first}–${last} of ${total}`);
    setText('logs-total-label', `${total} records`);
    byId('logs-prev-btn').disabled = state.logsOffset === 0;
    byId('logs-next-btn').disabled = state.logsOffset + LOGS_PAGE >= total;
  } catch (e) {
    if (e.message === 'login required') return;
    byId('logs-tbody').innerHTML = '<tr><td colspan="8" class="empty-cell">Could not load the log.</td></tr>';
  }
}

function pad2(n) { return String(n).padStart(2, '0'); }
function localDate(d) { return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`; }

async function fetchExport(from, to) {
  return apiGet({ action: 'export', from: from || '', to: to || '' });
}

function downloadBlob(text, filename, type) {
  const blob = new Blob([text], { type });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 2000);
}

async function downloadCsv(from, to, msgId) {
  if (from && to && from > to) { setText(msgId, 'The "From" date is after the "To" date.'); return; }
  setText(msgId, 'Preparing the CSV…');
  try {
    const d = await fetchExport(from, to);
    if (!d.rows.length) { setText(msgId, 'There are no readings in this date range.'); return; }
    const head = ['Date & time', ...KEYS.map((k) => `${LIMITS[k].label} (${LIMITS[k].unit})`)];
    const lines = [head.join(',')];
    d.rows.forEach((r) => {
      lines.push([fmtDT(r.t), ...KEYS.map((k) => (r[k] === null ? '' : r[k]))].join(','));
    });
    downloadBlob('\ufeff' + lines.join('\r\n'), `pinoyflux_sensor-log_${localDate(new Date())}.csv`, 'text/csv;charset=utf-8');
    setText(msgId, `CSV created with ${d.rows.length} readings.`);
  } catch (e) {
    if (e.message !== 'login required') setText(msgId, 'Could not create the CSV.');
  }
}

const PDF_TEXT = { warn: [194, 116, 0], danger: [217, 45, 51], low: [43, 125, 224] };

function buildPdf(d, from, to) {
  const { jsPDF } = window.jspdf;
  const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });
  const W = doc.internal.pageSize.getWidth();
  const H = doc.internal.pageSize.getHeight();
  const rows = d.rows;
  const total = Number(d.total);
  const user = (document.querySelector('meta[name="pf-user"]') || {}).content || '';
  const decs = KEYS.map((k) => LIMITS[k].dec);

  const data = rows.map((r) => KEYS.map((k) => num(r[k])));
  const levels = data.map((row) => row.map((v, i) => level(KEYS[i], v)));

  // header
  doc.setFillColor(24, 24, 27);
  doc.rect(0, 0, W, 24, 'F');
  doc.setFillColor(52, 211, 153);
  doc.rect(0, 24, W, 1.2, 'F');
  doc.setTextColor(255, 255, 255);
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(18);
  doc.text('Pinoyflux', 14, 12);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(10);
  doc.text('Sensor data log report - Workstation air quality monitor', 14, 19);

  // report info
  const rangeText = (from || to) ? `${from || 'first reading'}  to  ${to || 'last reading'}` : 'All dates';
  const count = rows.length + (total > rows.length ? `  (newest ${rows.length} of ${total})` : '');
  doc.setTextColor(40, 50, 70);
  doc.setFontSize(10);
  let y = 34;
  doc.text(`Date range: ${rangeText}`, 14, y);
  doc.text(`Readings in this report: ${count}`, 14, y + 6);
  doc.text(`Generated: ${new Date().toLocaleString()}${user ? '  by  ' + user : ''}`, 14, y + 12);
  doc.text(`First reading: ${fmtDT(rows[0].t)}`, 150, y);
  doc.text(`Last reading: ${fmtDT(rows[rows.length - 1].t)}`, 150, y + 6);

  // summary table
  y += 22;
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(12);
  doc.text('Summary', 14, y);
  const sumBody = KEYS.map((k, i) => {
    const L = LIMITS[k];
    const vals = data.map((r) => r[i]).filter((v) => v !== null);
    const name = `${L.label} (${L.unit})`;
    const lim = [fmt(L.warn, decs[i]), fmt(L.danger, decs[i])];
    if (!vals.length) return [name, '--', '--', '--', lim[0], lim[1], '0', '0'];
    const avg = vals.reduce((a, b) => a + b, 0) / vals.length;
    const warn = vals.filter((v) => level(k, v) === 'warn').length;
    const dang = vals.filter((v) => level(k, v) === 'danger').length;
    return [name, fmt(Math.min(...vals), decs[i]), fmt(avg, decs[i]), fmt(Math.max(...vals), decs[i]), lim[0], lim[1], String(warn), String(dang)];
  });
  doc.autoTable({
    startY: y + 3,
    head: [['Sensor', 'Min', 'Average', 'Max', 'Warning at', 'Danger at', 'Warning readings', 'Danger readings']],
    body: sumBody,
    theme: 'grid',
    styles: { fontSize: 9, cellPadding: 2, textColor: [40, 50, 70], lineColor: [211, 220, 236] },
    headStyles: { fillColor: [24, 24, 27], textColor: 255 },
    columnStyles: { 0: { cellWidth: 52 } },
    margin: { left: 14, right: 14, top: 16, bottom: 16 },
    didParseCell: (h) => {
      if (h.section !== 'body' || Number(h.cell.raw) <= 0) return;
      if (h.column.index === 6) { h.cell.styles.textColor = PDF_TEXT.warn; h.cell.styles.fontStyle = 'bold'; }
      if (h.column.index === 7) { h.cell.styles.textColor = PDF_TEXT.danger; h.cell.styles.fontStyle = 'bold'; }
    },
  });

  // readings table
  y = doc.lastAutoTable.finalY + 10;
  if (y > H - 50) { doc.addPage(); y = 20; }
  doc.setFont('helvetica', 'bold');
  doc.setFontSize(12);
  doc.setTextColor(40, 50, 70);
  doc.text('Readings', 14, y);
  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8.5);
  doc.setTextColor(110, 120, 140);
  doc.text('Orange = warning level, red = danger level, blue = below the comfortable range (same limits as the dashboard).', 14, y + 5);

  const colStyles = { 0: { cellWidth: 44, halign: 'left' } };
  for (let i = 1; i <= KEYS.length; i++) colStyles[i] = { halign: 'right' };
  doc.autoTable({
    startY: y + 8,
    head: [['Date & time', ...KEYS.map((k) => `${LIMITS[k].label}\n(${LIMITS[k].unit})`)]],
    body: rows.map((r, ri) => [fmtDT(r.t), ...data[ri].map((v, i) => fmt(v, decs[i]))]),
    theme: 'striped',
    styles: { fontSize: 8.5, cellPadding: 1.8, textColor: [40, 50, 70] },
    headStyles: { fillColor: [24, 24, 27], textColor: 255, halign: 'right' },
    alternateRowStyles: { fillColor: [244, 247, 252] },
    columnStyles: colStyles,
    margin: { left: 14, right: 14, top: 16, bottom: 16 },
    didParseCell: (h) => {
      if (h.section === 'head' && h.column.index === 0) h.cell.styles.halign = 'left';
      if (h.section !== 'body' || h.column.index === 0) return;
      const lv = levels[h.row.index][h.column.index - 1];
      if (lv === 'danger' || lv === 'warn') { h.cell.styles.textColor = PDF_TEXT[lv]; h.cell.styles.fontStyle = 'bold'; }
      else if (lv === 'low') h.cell.styles.textColor = PDF_TEXT.low;
    },
  });

  // footer on every page
  const pages = doc.getNumberOfPages();
  for (let i = 1; i <= pages; i++) {
    doc.setPage(i);
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(8);
    doc.setTextColor(120, 130, 150);
    doc.text('Pinoyflux - sensor data log', 14, H - 7);
    doc.text(`Page ${i} of ${pages}`, W - 14, H - 7, { align: 'right' });
  }
  doc.save(`pinoyflux_sensor-log_${localDate(new Date())}.pdf`);
}

async function downloadPdf(from, to, msgId) {
  if (!window.jspdf || !window.jspdf.jsPDF || !window.jspdf.jsPDF.API.autoTable) {
    setText(msgId, 'The PDF library could not be loaded. Check the internet connection and reload the page.');
    return;
  }
  if (from && to && from > to) { setText(msgId, 'The "From" date is after the "To" date.'); return; }
  setText(msgId, 'Preparing the report…');
  try {
    const d = await fetchExport(from, to);
    if (!d.rows.length) { setText(msgId, 'There are no readings in this date range.'); return; }
    buildPdf(d, from, to);
    setText(msgId, `PDF created with ${d.rows.length} readings.`);
  } catch (e) {
    if (e.message !== 'login required') setText(msgId, 'Could not create the PDF.');
  }
}

// =====================================================
// ANALYTICS
// =====================================================

function ymd(v) { return v ? String(v).replace('T', ' ') : ''; }

async function loadAnalytics() {
  const params = {
    action: 'analytics',
    granularity: byId('analytics-granularity').value,
    from: byId('analytics-from').value,
    to: byId('analytics-to').value,
    compareFrom: byId('analytics-compare-from').value,
    compareTo: byId('analytics-compare-to').value,
  };
  setText('analytics-summary-banner', 'Computing…');
  try {
    state.analytics = await apiGet(params);
    renderAnalytics();
  } catch (e) {
    if (e.message !== 'login required') setText('analytics-summary-banner', 'Could not compute the analytics.');
  }
}

function renderAnalytics() {
  const d = state.analytics;
  if (!d) return;
  const s = d.summary;
  setText('analytics-summary-banner',
    d.samples
      ? `Analyzed ${d.samples} saved readings from ${ymd(d.from)} to ${ymd(d.to)} (${d.granularity} buckets).`
      : 'No saved readings in this period.');
  setText('an-pm', `${fmt(s.pm25.avg, 1)} / ${fmt(s.pm25.max, 1)}`);
  setText('an-pm-min', `Min: ${fmt(s.pm25.min, 1)} µg/m³`);
  setText('an-tvoc', `${fmt(s.tvoc.avg, 0)} / ${fmt(s.tvoc.max, 0)}`);
  setText('an-tvoc-min', `Min: ${fmt(s.tvoc.min, 0)} ppb`);
  setText('an-temp', `${fmt(s.temperature.avg, 1)} °C`);
  setText('an-temp-range', `Range: ${fmt(s.temperature.min, 1)} – ${fmt(s.temperature.max, 1)} °C`);
  setText('an-gaps', String(d.gaps.count));
  setText('an-max-gap', `Longest gap: ${d.gaps.maxSeconds ? fmtDur(d.gaps.maxSeconds) : '--'}`);

  // comparison
  const panel = byId('analytics-compare-panel');
  if (panel) panel.hidden = !d.comparison;
  if (d.comparison) {
    const c = d.comparison;
    setText('analytics-compare-meta', `Baseline: ${ymd(c.from)} to ${ymd(c.to)} · ${c.samples} readings`);
    [['pm25', 'cmp-pm25', 1], ['tvoc', 'cmp-tvoc', 0], ['temperature', 'cmp-temperature', 1], ['humidity', 'cmp-humidity', 0]].forEach(([k, id, dec]) => {
      const dv = c.delta[k];
      setText(id, dv === null ? '--' : `${dv > 0 ? '+' : ''}${dv.toFixed(dec)} ${LIMITS[k].unit}`);
      setText(`${id}-base`, `Baseline avg: ${fmt(c.summary[k].avg, dec)} ${LIMITS[k].unit}`);
    });
  }

  renderAnalyticsChart();

  // exceedances
  byId('analytics-exceed-tbody').innerHTML = d.samples
    ? KEYS.map((k) => {
      const e = d.exceed[k];
      return `<tr><td>${escapeHtml(e.label)}</td><td class="num ${e.warnCount ? 'lv-warn' : ''}">${e.warnCount}</td>` +
        `<td class="num ${e.dangerCount ? 'lv-danger' : ''}">${e.dangerCount}</td><td class="num">${e.warnMinutes}</td><td class="num">${e.dangerMinutes}</td></tr>`;
    }).join('')
    : '<tr><td colspan="5" class="empty-cell">Not enough data.</td></tr>';

  // correlations
  byId('analytics-corr-tbody').innerHTML = d.samples
    ? d.corr.map((c) => `<tr><td>${escapeHtml(c.label)}</td><td class="num">${c.pairs}</td>` +
      `<td class="num">${c.r === null ? '--' : c.r.toFixed(3)}</td><td>${escapeHtml(c.text)}</td></tr>`).join('')
    : '<tr><td colspan="4" class="empty-cell">Not enough data.</td></tr>';
}

function renderAnalyticsChart() {
  const d = state.analytics;
  const key = METRIC_META[state.analyticsMetric] ? state.analyticsMetric : 'pm25';
  const meta = METRIC_META[key];
  const series = d ? d.series : [];
  const values = series.map((b) => num(b[`${key}Avg`]));
  const nums = values.filter((x) => x !== null);
  const latestVal = nums.length ? nums[nums.length - 1] : null;
  const labels = series.map((b) => (d.granularity === 'daily' ? b.bucket : b.bucket.slice(5)));

  setText('analytics-chart-heading', `Aggregated ${meta.label} Trend`);
  setText('analytics-chart-meta', `${series.length} buckets`);
  document.querySelectorAll('[data-analytics-metric]').forEach((btn) => {
    btn.setAttribute('aria-pressed', String(btn.dataset.analyticsMetric === key));
  });
  renderWaveChart({
    pathId: 'analytics-wave', areaId: 'analytics-area', scaleId: 'analytics-scale-label',
    yMaxId: 'analytics-y-max', yMidId: 'analytics-y-mid', warnLineId: 'analytics-warn-line', critLineId: 'analytics-crit-line',
    legendId: 'analytics-chart-legend', echartsId: 'analytics-echarts', echartsEmptyId: 'analytics-echarts-empty',
    fallbackFrameId: 'analytics-chart-fallback',
    labels, emptyMessage: 'No saved readings in this period.',
    metricKey: key, unitOverride: meta.unit, values, latestVal,
  });
  setText('analytics-start-label', labels.length ? labels[0] : 'Start');
  setText('analytics-end-label', labels.length ? labels[labels.length - 1] : 'End');
}

// =====================================================
// INCIDENTS
// =====================================================

async function loadIncidents() {
  const filter = byId('alerts-status-filter').value;
  try {
    const d = await apiGet({ action: 'incidents', days: 30 });
    let list = d.incidents;
    updateIncidentBadge(list);
    if (filter === 'active') list = list.filter((i) => i.active);
    if (filter === 'danger') list = list.filter((i) => i.severity === 'danger');
    byId('alerts-tbody').innerHTML = list.length ? list.map((i) => {
      const dec = LIMITS[i.key] ? LIMITS[i.key].dec : 1;
      const sev = i.severity === 'danger' ? '<span class="badge badge-danger">DANGER</span>' : '<span class="badge badge-warn">WARNING</span>';
      const st = i.active ? '<span class="badge badge-danger">ACTIVE</span>' : '<span class="badge badge-neutral">ENDED</span>';
      return `<tr><td>${escapeHtml(fmtDT(i.start))}</td><td>${sev}</td><td>${escapeHtml(i.label)}</td>` +
        `<td class="num">${fmt(i.peak, dec)} ${escapeHtml(i.unit)}</td><td>${i.active ? '--' : escapeHtml(fmtDT(i.end))}</td>` +
        `<td class="num">${fmtDur(i.duration)}</td><td class="num">${i.count}</td><td>${st}</td></tr>`;
    }).join('') : '<tr><td colspan="8" class="empty-cell">No incidents found.</td></tr>';
  } catch (e) {
    if (e.message === 'login required') return;
    byId('alerts-tbody').innerHTML = '<tr><td colspan="8" class="empty-cell">Could not load the incidents.</td></tr>';
  }
}

function updateIncidentBadge(list) {
  state.incidentActive = list.filter((i) => i.active).length;
  const badge = byId('nav-alert-badge');
  if (badge) {
    badge.textContent = String(state.incidentActive);
    badge.hidden = state.incidentActive === 0;
  }
}

async function loadIncidentBadge() {
  try {
    const d = await apiGet({ action: 'incidents', days: 2 });
    updateIncidentBadge(d.incidents);
  } catch (e) { /* ignore */ }
}

// =====================================================
// COMMANDS AND BUTTONS
// =====================================================

async function requestMode(m) {
  if (m === 'SLEEP') {
    const ok = await confirmAction({
      title: 'Send the device to sleep?',
      message: 'The sensors and the fan switch off and no new readings are taken until you wake it up.',
      confirmLabel: 'Send to sleep',
    });
    if (!ok) return;
  }
  try {
    await apiPost({ action: 'mode', value: m });
    setToast(`${m} mode requested. The device switches within a few seconds.`);
  } catch (e) {
    setToast('Could not send the command.');
  }
  refresh();
}

function sendSimple(params, okMsg) {
  return apiPost(params).then(() => { if (okMsg) setToast(okMsg); refresh(); }).catch(() => setToast('Could not send the command.'));
}

function bindHandlers() {
  document.querySelectorAll('[data-overview-metric]').forEach((b) => b.addEventListener('click', () => {
    state.overviewMetric = b.dataset.overviewMetric;
    renderOverviewChart();
  }));
  document.querySelectorAll('[data-analytics-metric]').forEach((b) => b.addEventListener('click', () => {
    state.analyticsMetric = b.dataset.analyticsMetric;
    renderAnalyticsChart();
  }));

  document.querySelectorAll('[data-quick-mode]').forEach((b) => b.addEventListener('click', () => requestMode(b.dataset.quickMode)));
  byId('btn-enter-auto').addEventListener('click', () => requestMode('AUTO'));
  byId('btn-enter-maint').addEventListener('click', () => requestMode('MAINTENANCE'));
  byId('btn-return-auto').addEventListener('click', () => requestMode('AUTO'));
  byId('btn-sleep-cmd').addEventListener('click', () => requestMode('SLEEP'));
  byId('btn-wake-cmd').addEventListener('click', () => requestMode('AUTO'));

  // maintenance
  document.querySelectorAll('[data-test]').forEach((b) => b.addEventListener('click', async () => {
    try {
      const r = await apiPost({ action: 'read', sensor: b.dataset.test });
      waitSeq = Number(r.seq);
      waitSensor = b.dataset.test;
      waitUntil = Date.now() + 20000;
      setText('check-info', '');
      if (state.S) updateTestButtons();
    } catch (e) { /* the next refresh shows the real state */ }
  }));
  document.querySelectorAll('[data-power]').forEach((b) => b.addEventListener('click', () => {
    const id = b.dataset.power;
    const turnOn = (state.S.pwrCmd & BIT[id]) === 0;
    sendSimple({ action: 'power', sensor: id, value: turnOn ? 1 : 0 });
  }));
  byId('btn-buz-on').addEventListener('click', () => sendSimple({ action: 'buzzer', value: 1 }));
  byId('btn-buz-off').addEventListener('click', () => sendSimple({ action: 'buzzer', value: 0 }));
  document.querySelectorAll('[data-fan]').forEach((b) => b.addEventListener('click', () => sendSimple({ action: 'fan', value: b.dataset.fan })));
  document.querySelectorAll('[data-led]').forEach((b) => b.addEventListener('click', () => sendSimple({ action: 'led', value: b.dataset.led })));

  // refresh buttons
  byId('refresh-auto-btn').addEventListener('click', loadAutoLog);
  byId('refresh-auto-logs-btn').addEventListener('click', loadRecentLogs);
  byId('refresh-sleep-btn').addEventListener('click', loadSleepLog);
  byId('refresh-alerts-btn').addEventListener('click', loadIncidents);
  byId('alerts-status-filter').addEventListener('change', loadIncidents);

  // logs
  byId('logs-apply-btn').addEventListener('click', () => { state.logsOffset = 0; loadLogs(); });
  byId('logs-clear-btn').addEventListener('click', () => {
    byId('logs-from').value = ''; byId('logs-to').value = ''; state.logsOffset = 0; loadLogs();
  });
  byId('logs-prev-btn').addEventListener('click', () => { state.logsOffset = Math.max(0, state.logsOffset - LOGS_PAGE); loadLogs(); });
  byId('logs-next-btn').addEventListener('click', () => { state.logsOffset += LOGS_PAGE; loadLogs(); });
  byId('logs-export-csv').addEventListener('click', () => downloadCsv(byId('logs-from').value.slice(0, 10), byId('logs-to').value.slice(0, 10), 'logs-msg'));
  byId('logs-export-pdf').addEventListener('click', () => downloadPdf(byId('logs-from').value.slice(0, 10), byId('logs-to').value.slice(0, 10), 'logs-msg'));

  // analytics
  byId('analytics-run-btn').addEventListener('click', loadAnalytics);
  byId('analytics-clear-compare').addEventListener('click', () => {
    byId('analytics-compare-from').value = ''; byId('analytics-compare-to').value = '';
    if (state.analytics) loadAnalytics();
  });

  // reports
  byId('btn-pdf').addEventListener('click', () => downloadPdf(byId('pdf-from').value, byId('pdf-to').value, 'pdf-msg'));
  byId('btn-csv').addEventListener('click', () => downloadCsv(byId('pdf-from').value, byId('pdf-to').value, 'pdf-msg'));
  document.querySelectorAll('[data-pdf-days]').forEach((b) => b.addEventListener('click', () => {
    const days = Number(b.dataset.pdfDays);
    if (!days) { byId('pdf-from').value = ''; byId('pdf-to').value = ''; return; }
    const start = new Date();
    start.setDate(start.getDate() - (days - 1));
    byId('pdf-from').value = localDate(start);
    byId('pdf-to').value = localDate(new Date());
  }));

  // settings: change password
  byId('change-password-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    setText('cp-msg', '');
    try {
      await apiPost({ action: 'changepw', current: byId('cp-current').value, new: byId('cp-new').value });
      byId('cp-current').value = '';
      byId('cp-new').value = '';
      setText('cp-msg', 'Password updated.');
    } catch (err) {
      setText('cp-msg', err.message || 'Could not update the password.');
    }
  });
}

// =====================================================
// START (called by navigation.js) AND PAGE ACTIVATION
// =====================================================

let monitoringStarted = false;

function startMonitoring() {
  if (monitoringStarted) return;
  monitoringStarted = true;
  fillLimitsTable();
  bindHandlers();
  updateClock();
  setInterval(updateClock, 1000);
  pollLoop();
  loadChartSamples();
  loadIncidentBadge();
  setInterval(loadIncidentBadge, 60000);
  setInterval(() => { if (state.activePage === 'overview') loadChartSamples(); }, 60000);
  setInterval(() => { if (state.activePage === 'logs' && state.logsOffset === 0) loadLogs(); }, 30000);
}

function onPageActivated(name) {
  state.activePage = name;
  if (name === 'overview') loadChartSamples();
  if (name === 'auto') { loadAutoLog(); loadRecentLogs(); if (state.S) renderRecommendations('auto-recommendations'); }
  if (name === 'sleep') loadSleepLog();
  if (name === 'logs') { state.logsOffset = 0; loadLogs(); }
  if (name === 'alerts') loadIncidents();
  if (name === 'analytics' && !state.analytics) loadAnalytics();
}
