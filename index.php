<?php
require __DIR__ . '/auth.php';
$user = require_login();   // not logged in -> login.php
?>
<!doctype html>
<html lang="en">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <meta name="pf-user" content="<?= h($user['username']) ?>" />
    <title>Overview | Pinoyflux</title>
    <link rel="icon" href="data:," />
    <link rel="stylesheet" href="style.css" />
  </head>
  <body>
    <a href="#page-title" class="skip-link visually-hidden">Skip to main content</a>
    <div id="sidebar-scrim" class="sidebar-scrim" hidden></div>

    <div id="dashboard" class="app-shell">
      <aside class="sidebar" id="sidebar" aria-label="Application">
        <div class="sidebar-brand">
          <svg
            class="brand-mark"
            width="28"
            height="28"
            viewBox="0 0 28 28"
            fill="none"
            aria-hidden="true"
          >
            <rect x="1.5" y="1.5" width="25" height="25" rx="7" fill="rgba(255,255,255,0.05)" stroke="rgba(255,255,255,0.16)" stroke-width="1.35" />
            <path d="M6.5 19H12V9H21.5" stroke="#f4f4f6" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" />
            <circle cx="6.5" cy="19" r="2.1" fill="#f4f4f6" />
            <circle cx="21.5" cy="9" r="2.1" fill="#34d399" />
            <circle cx="17" cy="19" r="1.9" stroke="#8b8b97" stroke-width="1.35" />
          </svg>
          <div>
            <div class="brand-title">Pinoy<span>flux</span></div>
            <div class="brand-device">WORKSTATION GUARD</div>
          </div>
        </div>

        <nav class="side-nav" aria-label="Primary">
          <div id="nav-active-pill" class="nav-active-pill" aria-hidden="true"></div>

          <div class="nav-group-label">Monitoring</div>
          <a href="#overview" data-page-link="overview" aria-current="page">
            <span class="nav-item-main"><i data-lucide="layout-dashboard" aria-hidden="true"></i>Overview</span>
          </a>
          <a href="#auto" data-page-link="auto">
            <span class="nav-item-main"><i data-lucide="cpu" aria-hidden="true"></i>AUTO Mode</span>
          </a>
          <a href="#maintenance" data-page-link="maintenance">
            <span class="nav-item-main"><i data-lucide="wrench" aria-hidden="true"></i>Maintenance</span>
          </a>
          <a href="#sleep" data-page-link="sleep">
            <span class="nav-item-main"><i data-lucide="moon" aria-hidden="true"></i>Sleep &amp; Wake</span>
          </a>

          <div class="nav-group-label">Data</div>
          <a href="#logs" data-page-link="logs">
            <span class="nav-item-main"><i data-lucide="database" aria-hidden="true"></i>Data Logs</span>
          </a>
          <a href="#analytics" data-page-link="analytics">
            <span class="nav-item-main"><i data-lucide="bar-chart-3" aria-hidden="true"></i>Analytics</span>
          </a>
          <a href="#alerts" data-page-link="alerts">
            <span class="nav-item-main"><i data-lucide="alert-triangle" aria-hidden="true"></i>Incidents</span>
            <span id="nav-alert-badge" class="nav-badge" hidden>0</span>
          </a>
          <a href="#reports" data-page-link="reports">
            <span class="nav-item-main"><i data-lucide="file-text" aria-hidden="true"></i>Reports</span>
          </a>

          <div class="nav-group-label">System</div>
          <a href="#settings" data-page-link="settings">
            <span class="nav-item-main"><i data-lucide="settings" aria-hidden="true"></i>Settings</span>
          </a>
          <a href="logout.php" id="logout-btn" class="side-nav-action">
            <span class="nav-item-main"><i data-lucide="log-out" aria-hidden="true"></i>Sign out</span>
          </a>
        </nav>

        <div class="sidebar-footer">
          <div class="db-mini-status">
            <div><span>ESP-01S</span> <strong id="side-esp">--</strong></div>
            <div><span>Last seen</span> <strong id="side-seen">--</strong></div>
            <div><span>Saved logs</span> <strong id="side-readings">0</strong></div>
          </div>
          <div class="account-box" id="auth-mini">
            <span class="account-avatar" aria-hidden="true"><i data-lucide="user" class="icon-sm"></i></span>
            <div class="account-meta">
              <span class="account-name"><?= h($user['username']) ?></span>
              <span class="account-role">Signed in</span>
            </div>
          </div>
        </div>
      </aside>

      <div class="workspace">
        <header class="topbar">
          <div class="topbar-left">
            <button type="button" id="mobile-nav-toggle" class="btn-sm mobile-only" aria-label="Toggle navigation menu" aria-expanded="false" aria-controls="sidebar">
              <i data-lucide="menu" class="icon-sm" aria-hidden="true"></i>
              Menu
            </button>
            <h1 id="page-title" class="page-title" tabindex="-1">Overview</h1>
            <div class="topbar-meta-group">
              <span id="mode-badge" class="badge badge-cyan">MODE: UNKNOWN</span>
              <span id="esp-badge" class="badge badge-warn">ESP: OFFLINE</span>
              <span id="alarm-badge" class="badge badge-neutral">ALARM: NONE</span>
            </div>
          </div>
          <div class="topbar-right">
            <span id="updated" class="mono-dim">Waiting for the device</span>
            <span id="clock" class="mono-dim"></span>
          </div>
        </header>

        <main class="workspace-body">
          <section class="status-bar" id="status-bar" aria-live="polite" aria-atomic="true">
            <div class="status-main">
              <span id="status-dot" class="status-dot" aria-hidden="true"></span>
              <strong id="status-text">Starting</strong>
              <span id="status-detail">Connecting to the Pinoyflux server.</span>
            </div>
            <p id="action-note" class="action-toast" role="status"></p>
          </section>

          <!-- 1. OVERVIEW -->
          <section id="page-overview" class="page-view" data-page="overview" aria-label="Overview">
            <div class="instrument-deck">
              <div class="readout" aria-label="Live sensor measurements">
                <div class="cell" id="cell-pm25">
                  <div class="cell-head">
                    <div class="k">PM2.5 Particulate</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="wind" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-pm25">--</span> <small>µg/m³</small></div>
                  <p>PMS7003 · fine particles</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-pm25" class="sensor-meter-fill"></div></div>
                </div>
                <div class="cell" id="cell-tvoc">
                  <div class="cell-head">
                    <div class="k">TVOC Gas</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="flame" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-tvoc">--</span> <small>ppb</small></div>
                  <p>SGP30 · volatile organic compounds</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-tvoc" class="sensor-meter-fill"></div></div>
                </div>
                <div class="cell" id="cell-temperature">
                  <div class="cell-head">
                    <div class="k">Temperature</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="thermometer" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-temperature">--</span> <small>°C</small></div>
                  <p>DHT22 · workstation air</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-temperature" class="sensor-meter-fill"></div></div>
                </div>
                <div class="cell" id="cell-humidity">
                  <div class="cell-head">
                    <div class="k">Humidity</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="droplets" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-humidity">--</span> <small>% RH</small></div>
                  <p>DHT22 · relative humidity</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-humidity" class="sensor-meter-fill"></div></div>
                </div>
              </div>
              <div class="readout readout-sub" aria-label="More sensor measurements">
                <div class="cell" id="cell-pm1">
                  <div class="cell-head">
                    <div class="k">PM1.0 Particulate</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="wind" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-pm1">--</span> <small>µg/m³</small></div>
                  <p>PMS7003 · ultra-fine particles</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-pm1" class="sensor-meter-fill"></div></div>
                </div>
                <div class="cell" id="cell-pm10">
                  <div class="cell-head">
                    <div class="k">PM10 Dust</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="wind" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-pm10">--</span> <small>µg/m³</small></div>
                  <p>PMS7003 · coarse dust</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-pm10" class="sensor-meter-fill"></div></div>
                </div>
                <div class="cell" id="cell-eco2">
                  <div class="cell-head">
                    <div class="k">eCO2</div>
                    <span class="cell-icon" aria-hidden="true"><i data-lucide="cloud" class="icon-sm"></i></span>
                  </div>
                  <div class="v"><span id="val-eco2">--</span> <small>ppm</small></div>
                  <p>SGP30 · estimated CO2</p>
                  <div class="sensor-meter" aria-hidden="true"><div id="meter-eco2" class="sensor-meter-fill"></div></div>
                </div>
              </div>

              <div class="instrument-ribbon">
                <div class="ribbon-item">
                  <span class="k">Operating Mode</span>
                  <strong id="mode-val">--</strong>
                  <small id="mode-note">Waiting for the device</small>
                </div>
                <div class="ribbon-item">
                  <span class="k">Next Reading</span>
                  <strong id="next-reading">--</strong>
                  <small id="last-reading-note">Last reading: --</small>
                </div>
                <div class="ribbon-item">
                  <span class="k">Saved 3-Minute Logs</span>
                  <strong id="log-count">0</strong>
                  <small id="last-log">Last log: --</small>
                </div>
                <div class="ribbon-item">
                  <span class="k">Active Incidents</span>
                  <strong id="incident-count">0</strong>
                  <small id="incident-note">Warning or danger readings</small>
                </div>
              </div>
            </div>

            <div class="split-asymmetric">
              <div class="panel">
                <div class="section-heading">
                  <h2 id="overview-chart-heading">PM2.5 Recent Trend</h2>
                  <div class="inline-controls">
                    <div class="metric-switcher" role="group" aria-label="Select overview trend metric">
                      <button type="button" data-overview-metric="pm25" aria-pressed="true">PM2.5</button>
                      <button type="button" data-overview-metric="pm1" aria-pressed="false">PM1</button>
                      <button type="button" data-overview-metric="pm10" aria-pressed="false">PM10</button>
                      <button type="button" data-overview-metric="tvoc" aria-pressed="false">TVOC</button>
                      <button type="button" data-overview-metric="eco2" aria-pressed="false">eCO2</button>
                      <button type="button" data-overview-metric="temperature" aria-pressed="false">Temp</button>
                      <button type="button" data-overview-metric="humidity" aria-pressed="false">Humidity</button>
                    </div>
                    <span id="chart-scale" class="mono-dim">0–100 µg/m³</span>
                  </div>
                </div>

                <div class="echarts-box" id="overview-echarts-box">
                  <div id="overview-echarts" class="echarts-canvas" role="img" aria-label="Recent sensor trend chart"></div>
                  <div id="overview-echarts-empty" class="echarts-empty">Waiting for the first saved reading…</div>
                </div>

                <div class="chart-frame" id="overview-chart-fallback">
                  <div class="chart-yaxis" aria-hidden="true">
                    <span id="chart-y-max">100</span>
                    <span id="chart-y-mid">50</span>
                    <span>0</span>
                  </div>
                  <svg class="waveform" id="overview-chart-svg" viewBox="0 0 600 120" role="img" aria-labelledby="chart-title" preserveAspectRatio="none">
                    <title id="chart-title">PM2.5 trend</title>
                    <path class="chart-grid" d="M0 15H600 M0 60H600 M0 105H600" />
                    <line id="wave-warn-line" class="chart-thresh-warn" x1="0" x2="600" y1="105" y2="105" hidden />
                    <line id="wave-crit-line" class="chart-thresh-crit" x1="0" x2="600" y1="105" y2="105" hidden />
                    <path id="wave-area" class="chart-area" d="" />
                    <path id="wave" d="M0 105L600 105" />
                  </svg>
                </div>

                <div class="chart-labels" id="overview-chart-labels">
                  <span id="chart-start-time" class="axis-edge-fallback">Older</span>
                  <span id="sample-count-label">
                    Samples: <strong id="sample-count">0</strong> · <span id="chart-avg-prefix">Avg PM2.5:</span>
                    <strong id="average-pm">--</strong> <span id="chart-avg-unit">µg/m³</span>
                  </span>
                  <span id="overview-chart-legend" class="chart-legend"></span>
                  <span id="chart-end-time" class="axis-edge-fallback">Latest</span>
                </div>
              </div>

              <div class="panel">
                <div class="section-heading">
                  <h2>Operating Mode</h2>
                  <span id="mode-pending" class="mono-dim">--</span>
                </div>
                <div class="btn-row" role="group" aria-label="Operating mode">
                  <button type="button" class="btn-mode" data-quick-mode="AUTO">AUTO Mode</button>
                  <button type="button" class="btn-mode" data-quick-mode="MAINTENANCE">Maintenance</button>
                  <button type="button" class="btn-mode btn-warn" data-quick-mode="SLEEP">Sleep</button>
                </div>
                <p id="mode-info" class="hint" style="margin-top: 0.85rem">Waiting for the device…</p>
                <div style="margin-top: 1.15rem; padding-top: 1rem; border-top: 1px solid var(--border-subtle)">
                  <h3>Active Recommendations</h3>
                  <div id="overview-recommendations" class="rec-list">
                    <p class="empty-state">Waiting for sensor readings.</p>
                  </div>
                </div>
              </div>
            </div>

            <div class="panel">
              <div class="section-heading">
                <h2>Outputs &amp; Sensor Health</h2>
                <span class="mono-dim">Reported by the Arduino</span>
              </div>
              <div class="kpi-strip" style="margin-top: 0">
                <div class="kpi-box">
                  <span class="k">Exhaust Fan</span>
                  <strong id="fan-title">--</strong>
                  <small id="fan-text">Waiting for the device</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Status LED</span>
                  <strong><span id="led-dot" class="led-dot o" aria-hidden="true"></span><span id="led-title">--</span></strong>
                  <small id="led-text">Waiting for the device</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Buzzer</span>
                  <strong id="buz-title">--</strong>
                  <small id="buz-text">Sounds at danger level</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Sensors</span>
                  <strong id="st-summary">--</strong>
                  <small id="st-detail">PMS7003 · SGP30 · DHT22</small>
                </div>
              </div>
            </div>
          </section>

          <!-- 2. AUTO MODE -->
          <section id="page-auto" class="page-view" data-page="auto" aria-label="AUTO Mode" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Automatic Operation &amp; 3-Minute Logging</h2>
                <button type="button" id="btn-enter-auto" class="btn-sm btn-primary">Activate AUTO Mode</button>
              </div>
              <p class="hint">
                In AUTO mode the Arduino warms the sensors for 30 seconds, takes a reading, picks the fan speed and LED colour,
                sounds the buzzer at danger level, saves the reading, and then sleeps until the next one, every
                <strong>180 seconds (3 minutes)</strong>. If the server is unreachable the reading is kept on the SD card
                and sent later.
              </p>
              <div class="kpi-strip">
                <div class="kpi-box">
                  <span class="k">AUTO Status</span>
                  <strong id="auto-status-val">--</strong>
                  <small id="auto-since">Since: --</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Reading Interval</span>
                  <strong>180s (3 min)</strong>
                  <small>Set in the Arduino sketch</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Extractor Fan</span>
                  <strong id="auto-fan-val">--</strong>
                  <small id="auto-fan-note">Reported by the Arduino</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Last Saved Log</span>
                  <strong id="auto-last-log">--</strong>
                  <small id="auto-total-logs">0 saved readings</small>
                </div>
              </div>
            </div>

            <div class="panel">
              <div class="section-heading">
                <h2>Current Recommendations</h2>
                <span class="mono-dim">From the last reading</span>
              </div>
              <div id="auto-recommendations" class="rec-list">
                <p class="empty-state">Waiting for sensor readings.</p>
              </div>
            </div>

            <div class="two-col">
              <div class="panel">
                <div class="section-heading">
                  <h2>AUTO Sessions</h2>
                  <button type="button" id="refresh-auto-btn" class="btn-sm"><i data-lucide="refresh-cw" class="icon-sm" aria-hidden="true"></i>Refresh</button>
                </div>
                <div class="table-wrap" tabindex="0" role="region" aria-label="AUTO mode sessions">
                  <table class="data-table">
                    <thead>
                      <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Start</th>
                        <th scope="col">End</th>
                        <th scope="col" class="num">Duration</th>
                      </tr>
                    </thead>
                    <tbody id="auto-tbody">
                      <tr><td colspan="4" class="empty-cell">No AUTO periods yet.</td></tr>
                    </tbody>
                  </table>
                </div>
              </div>

              <div class="panel">
                <div class="section-heading"><h2>Fan &amp; LED Rules</h2></div>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Fan and LED rules">
                  <table class="data-table">
                    <thead>
                      <tr><th scope="col">Situation</th><th scope="col">Fan</th><th scope="col">LED</th></tr>
                    </thead>
                    <tbody>
                      <tr><td>All readings normal</td><td>SLOW (35%)</td><td>Green</td></tr>
                      <tr><td>Temperature or humidity in warning</td><td>SLOW (35%)</td><td>Yellow</td></tr>
                      <tr><td>A PM or gas reading in warning</td><td>MEDIUM (65%)</td><td>Yellow</td></tr>
                      <tr><td>Any reading at danger level</td><td>FAST (100%) + buzzer</td><td>Red</td></tr>
                      <tr><td>Sensors gave no data</td><td>MEDIUM (65%)</td><td>Off</td></tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>

            <div class="panel">
              <div class="section-heading">
                <h2>Recent 3-Minute Logs</h2>
                <button type="button" id="refresh-auto-logs-btn" class="btn-sm"><i data-lucide="refresh-cw" class="icon-sm" aria-hidden="true"></i>Refresh</button>
              </div>
              <div class="table-wrap" tabindex="0" role="region" aria-label="Recent logs">
                <table class="data-table">
                  <thead>
                    <tr>
                      <th scope="col">Date &amp; Time</th>
                      <th scope="col" class="num">PM1.0</th>
                      <th scope="col" class="num">PM2.5</th>
                      <th scope="col" class="num">PM10</th>
                      <th scope="col" class="num">eCO2</th>
                      <th scope="col" class="num">TVOC</th>
                      <th scope="col" class="num">Temp</th>
                      <th scope="col" class="num">Humidity</th>
                    </tr>
                  </thead>
                  <tbody id="auto-logs-tbody">
                    <tr><td colspan="8" class="empty-cell">No readings saved yet.</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </section>

          <!-- 3. MAINTENANCE -->
          <section id="page-maintenance" class="page-view" data-page="maintenance" aria-label="Maintenance" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Maintenance Mode</h2>
                <div class="inline-controls">
                  <button type="button" id="btn-enter-maint" class="btn-sm btn-primary">Enter Maintenance Mode</button>
                  <button type="button" id="btn-return-auto" class="btn-sm">Return to AUTO</button>
                </div>
              </div>
              <div id="maint-banner" class="info-banner warn">
                Controls are locked. Switch to MAINTENANCE mode to use them.
              </div>
            </div>

            <div id="maint-controls">
              <div class="panel">
                <div class="section-heading">
                  <h2>Sensors</h2>
                  <button type="button" class="btn-sm btn-primary" data-test="A">Test all sensors</button>
                </div>
                <p class="hint">
                  Switch each sensor on or off, or test it for a fresh reading. In MAINTENANCE mode all sensors start
                  switched off to save power.
                </p>
                <p id="check-info" class="hint"></p>
                <div class="ctrl-grid">
                <article class="ctrl-card">
                  <header class="ctrl-card-head">
                    <div class="ctrl-title">
                      <span class="ctrl-icon" aria-hidden="true"><i data-lucide="wind" class="icon-sm"></i></span>
                      <div><strong>PMS7003</strong><small>PM1.0 · PM2.5 · PM10</small></div>
                    </div>
                    <span id="res-P" class="badge badge-neutral">Not tested</span>
                  </header>
                  <div id="val-P" class="st-values mono-dim">--</div>
                  <small id="at-P" class="mono-dim">Not tested yet</small>
                  <footer class="ctrl-card-foot">
                    <button type="button" class="switch" role="switch" aria-checked="false" data-power="P" aria-label="PMS7003 power">
                      <span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>
                      <span class="switch-label" id="pw-P">Power off</span>
                    </button>
                    <button type="button" class="btn-sm btn-primary" data-test="P">Test</button>
                  </footer>
                </article>
                <article class="ctrl-card">
                  <header class="ctrl-card-head">
                    <div class="ctrl-title">
                      <span class="ctrl-icon" aria-hidden="true"><i data-lucide="flame" class="icon-sm"></i></span>
                      <div><strong>SGP30</strong><small>eCO2 · TVOC</small></div>
                    </div>
                    <span id="res-G" class="badge badge-neutral">Not tested</span>
                  </header>
                  <div id="val-G" class="st-values mono-dim">--</div>
                  <small id="at-G" class="mono-dim">Not tested yet</small>
                  <footer class="ctrl-card-foot">
                    <button type="button" class="switch" role="switch" aria-checked="false" data-power="G" aria-label="SGP30 power">
                      <span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>
                      <span class="switch-label" id="pw-G">Power off</span>
                    </button>
                    <button type="button" class="btn-sm btn-primary" data-test="G">Test</button>
                  </footer>
                </article>
                <article class="ctrl-card">
                  <header class="ctrl-card-head">
                    <div class="ctrl-title">
                      <span class="ctrl-icon" aria-hidden="true"><i data-lucide="thermometer" class="icon-sm"></i></span>
                      <div><strong>DHT22</strong><small>Temperature · Humidity</small></div>
                    </div>
                    <span id="res-D" class="badge badge-neutral">Not tested</span>
                  </header>
                  <div id="val-D" class="st-values mono-dim">--</div>
                  <small id="at-D" class="mono-dim">Not tested yet</small>
                  <footer class="ctrl-card-foot">
                    <button type="button" class="switch" role="switch" aria-checked="false" data-power="D" aria-label="DHT22 power">
                      <span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>
                      <span class="switch-label" id="pw-D">Power off</span>
                    </button>
                    <button type="button" class="btn-sm btn-primary" data-test="D">Test</button>
                  </footer>
                </article>
                </div>
              </div>

              <div class="panel">
                <div class="section-heading">
                  <h2>Actuators</h2>
                  <span class="mono-dim">Manual test of the outputs</span>
                </div>
                <div class="ctrl-grid">
                  <article class="ctrl-card">
                    <header class="ctrl-card-head">
                      <div class="ctrl-title">
                        <span class="ctrl-icon" aria-hidden="true"><i data-lucide="bell" class="icon-sm"></i></span>
                        <div><strong>Buzzer</strong><small>Alarm sounder</small></div>
                      </div>
                      <span id="buz-state" class="badge badge-neutral">--</span>
                    </header>
                    <div class="segmented" role="group" aria-label="Buzzer">
                      <button type="button" class="seg-btn" id="btn-buz-off">Off</button>
                      <button type="button" class="seg-btn" id="btn-buz-on">On</button>
                    </div>
                  </article>

                  <article class="ctrl-card">
                    <header class="ctrl-card-head">
                      <div class="ctrl-title">
                        <span class="ctrl-icon" aria-hidden="true"><i data-lucide="fan" class="icon-sm"></i></span>
                        <div><strong>Exhaust Fan Test</strong><small>12 V extractor fan</small></div>
                      </div>
                      <span id="fan-state" class="badge badge-neutral">--</span>
                    </header>
                    <div class="segmented" role="group" aria-label="Fan speed">
                      <button type="button" class="seg-btn" data-fan="0">Off</button>
                      <button type="button" class="seg-btn" data-fan="1">Slow</button>
                      <button type="button" class="seg-btn" data-fan="2">Medium</button>
                      <button type="button" class="seg-btn" data-fan="3">Fast</button>
                    </div>
                    <p id="fan-note" class="hint"></p>
                  </article>

                  <article class="ctrl-card">
                    <header class="ctrl-card-head">
                      <div class="ctrl-title">
                        <span class="ctrl-icon" aria-hidden="true"><i data-lucide="lightbulb" class="icon-sm"></i></span>
                        <div><strong>Status LED</strong><small>Red / green indicator</small></div>
                      </div>
                      <span id="led-state" class="badge badge-neutral">--</span>
                    </header>
                    <div class="segmented" role="group" aria-label="LED colour">
                      <button type="button" class="seg-btn" data-led="O"><span class="swatch o" aria-hidden="true"></span>Off</button>
                      <button type="button" class="seg-btn" data-led="G"><span class="swatch g" aria-hidden="true"></span>Green</button>
                      <button type="button" class="seg-btn" data-led="Y"><span class="swatch y" aria-hidden="true"></span>Yellow</button>
                      <button type="button" class="seg-btn" data-led="R"><span class="swatch r" aria-hidden="true"></span>Red</button>
                    </div>
                  </article>
                </div>
              </div>
            </div>
          </section>

          <!-- 4. SLEEP & WAKE -->
          <section id="page-sleep" class="page-view" data-page="sleep" aria-label="Sleep and Wake" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Low-Power Sleep &amp; Wake</h2>
                <div class="inline-controls">
                  <button type="button" id="btn-sleep-cmd" class="btn-sm btn-warn">Send to Sleep</button>
                  <button type="button" id="btn-wake-cmd" class="btn-sm btn-primary">Wake Up (to AUTO)</button>
                </div>
              </div>
              <p class="hint">
                In SLEEP mode the Arduino powers down the sensors and the fan, and stops taking readings. The ESP-01S stays
                online; a wake command makes it pulse the wake pin, and the Arduino returns to AUTO mode.
              </p>
              <div class="kpi-strip">
                <div class="kpi-box">
                  <span class="k">Device State</span>
                  <strong id="sleep-state">--</strong>
                  <small id="sleep-since">Last change: --</small>
                </div>
                <div class="kpi-box">
                  <span class="k">ESP-01S Link</span>
                  <strong id="sleep-esp-status">OFFLINE</strong>
                  <small id="sleep-esp-time">Last seen: --</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Last Known PM2.5 / TVOC</span>
                  <strong id="sleep-last-pm">-- / --</strong>
                  <small>No new readings while asleep</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Last Known Temp / Humidity</span>
                  <strong id="sleep-last-th">-- / --</strong>
                  <small>Last reading before sleep</small>
                </div>
              </div>
            </div>

            <div class="panel">
              <div class="section-heading">
                <h2>Sleep &amp; Wake History</h2>
                <button type="button" id="refresh-sleep-btn" class="btn-sm"><i data-lucide="refresh-cw" class="icon-sm" aria-hidden="true"></i>Refresh</button>
              </div>
              <div class="table-wrap" tabindex="0" role="region" aria-label="Sleep and wake history">
                <table class="data-table">
                  <thead>
                    <tr>
                      <th scope="col">Sleep Start</th>
                      <th scope="col">Wake Time</th>
                      <th scope="col" class="num">Duration</th>
                      <th scope="col">Status</th>
                    </tr>
                  </thead>
                  <tbody id="sleep-tbody">
                    <tr><td colspan="4" class="empty-cell">No sleep periods yet.</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </section>

          <!-- 5. DATA LOGS -->
          <section id="page-logs" class="page-view" data-page="logs" aria-label="Data Logs" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Sensor Data Logs</h2>
                <span id="logs-total-label" class="mono-dim">0 records</span>
              </div>
              <search>
                <div class="filter-bar">
                  <div class="field">
                    <label for="logs-from">From</label>
                    <input type="datetime-local" id="logs-from" />
                  </div>
                  <div class="field">
                    <label for="logs-to">To</label>
                    <input type="datetime-local" id="logs-to" />
                  </div>
                  <div class="filter-actions">
                    <button type="button" id="logs-apply-btn" class="btn-sm btn-primary">Filter</button>
                    <button type="button" id="logs-clear-btn" class="btn-sm">Clear</button>
                    <button type="button" id="logs-export-csv" class="btn-sm"><i data-lucide="download" class="icon-sm" aria-hidden="true"></i>CSV</button>
                    <button type="button" id="logs-export-pdf" class="btn-sm"><i data-lucide="file-text" class="icon-sm" aria-hidden="true"></i>PDF</button>
                  </div>
                </div>
              </search>

              <div class="table-wrap" tabindex="0" role="region" aria-label="Sensor data logs table">
                <table class="data-table">
                  <thead>
                    <tr>
                      <th scope="col">Date &amp; Time</th>
                      <th scope="col" class="num">PM1.0 (<span class="unit">µg/m³</span>)</th>
                      <th scope="col" class="num">PM2.5 (<span class="unit">µg/m³</span>)</th>
                      <th scope="col" class="num">PM10 (<span class="unit">µg/m³</span>)</th>
                      <th scope="col" class="num">eCO2 (<span class="unit">ppm</span>)</th>
                      <th scope="col" class="num">TVOC (<span class="unit">ppb</span>)</th>
                      <th scope="col" class="num">Temp (<span class="unit">°C</span>)</th>
                      <th scope="col" class="num">Humidity (<span class="unit">% RH</span>)</th>
                    </tr>
                  </thead>
                  <tbody id="logs-tbody">
                    <tr><td colspan="8" class="empty-cell">No readings saved yet.</td></tr>
                  </tbody>
                </table>
              </div>

              <div class="table-pagination">
                <span id="logs-page-info" class="mono-dim">Showing 0–0 of 0</span>
                <div class="inline-controls">
                  <button type="button" id="logs-prev-btn" class="btn-sm" disabled>Newer</button>
                  <button type="button" id="logs-next-btn" class="btn-sm" disabled>Older</button>
                </div>
              </div>
              <p id="logs-msg" class="hint"></p>
            </div>
          </section>

          <!-- 6. ANALYTICS -->
          <section id="page-analytics" class="page-view" data-page="analytics" aria-label="Analytics" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Environmental Analytics</h2>
                <span class="mono-dim">Worked out from the saved 3-minute readings</span>
              </div>
              <search>
                <div class="filter-bar">
                  <div class="field">
                    <label for="analytics-granularity">Aggregation</label>
                    <select id="analytics-granularity">
                      <option value="hourly">Hourly</option>
                      <option value="daily">Daily</option>
                    </select>
                  </div>
                  <div class="field">
                    <label for="analytics-from">From</label>
                    <input type="datetime-local" id="analytics-from" />
                  </div>
                  <div class="field">
                    <label for="analytics-to">To</label>
                    <input type="datetime-local" id="analytics-to" />
                  </div>
                  <div class="filter-actions">
                    <button type="button" id="analytics-run-btn" class="btn-sm btn-primary">Compute</button>
                  </div>
                </div>
                <div class="compare-filter-row">
                  <div class="field">
                    <label for="analytics-compare-from">Compare Period From (Optional)</label>
                    <input type="datetime-local" id="analytics-compare-from" />
                  </div>
                  <div class="field">
                    <label for="analytics-compare-to">Compare Period To (Optional)</label>
                    <input type="datetime-local" id="analytics-compare-to" />
                  </div>
                  <div class="filter-actions">
                    <button type="button" id="analytics-clear-compare" class="btn-sm">Clear Comparison</button>
                  </div>
                </div>
              </search>
              <div id="analytics-summary-banner" class="info-banner">
                Choose a period and press Compute. Without dates, the last 48 hours (hourly) or 30 days (daily) are used.
              </div>
              <div class="kpi-strip" id="analytics-kpis">
                <div class="kpi-box">
                  <span class="k">PM2.5 Avg / Max</span>
                  <strong id="an-pm">--</strong>
                  <small id="an-pm-min">Min: --</small>
                </div>
                <div class="kpi-box">
                  <span class="k">TVOC Avg / Max</span>
                  <strong id="an-tvoc">--</strong>
                  <small id="an-tvoc-min">Min: --</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Temperature Avg</span>
                  <strong id="an-temp">--</strong>
                  <small id="an-temp-range">Range: --</small>
                </div>
                <div class="kpi-box">
                  <span class="k">Missing Readings (Gaps)</span>
                  <strong id="an-gaps">0</strong>
                  <small id="an-max-gap">Longest gap: --</small>
                </div>
              </div>
            </div>

            <div class="panel" id="analytics-compare-panel" hidden>
              <div class="section-heading">
                <h2>Comparison (Main Period vs. Baseline)</h2>
                <span id="analytics-compare-meta" class="mono-dim">--</span>
              </div>
              <div class="kpi-strip" style="margin-top: 0">
                <div class="kpi-box"><span class="k">PM2.5 Avg Change</span><strong id="cmp-pm25">--</strong><small id="cmp-pm25-base">Baseline: --</small></div>
                <div class="kpi-box"><span class="k">TVOC Avg Change</span><strong id="cmp-tvoc">--</strong><small id="cmp-tvoc-base">Baseline: --</small></div>
                <div class="kpi-box"><span class="k">Temperature Avg Change</span><strong id="cmp-temperature">--</strong><small id="cmp-temperature-base">Baseline: --</small></div>
                <div class="kpi-box"><span class="k">Humidity Avg Change</span><strong id="cmp-humidity">--</strong><small id="cmp-humidity-base">Baseline: --</small></div>
              </div>
            </div>

            <div class="panel">
              <div class="section-heading">
                <h2 id="analytics-chart-heading">Aggregated PM2.5 Trend</h2>
                <div class="inline-controls">
                  <div class="metric-switcher" role="group" aria-label="Select analytics trend metric">
                    <button type="button" data-analytics-metric="pm25" aria-pressed="true">PM2.5</button>
                    <button type="button" data-analytics-metric="pm1" aria-pressed="false">PM1</button>
                    <button type="button" data-analytics-metric="pm10" aria-pressed="false">PM10</button>
                    <button type="button" data-analytics-metric="tvoc" aria-pressed="false">TVOC</button>
                    <button type="button" data-analytics-metric="eco2" aria-pressed="false">eCO2</button>
                    <button type="button" data-analytics-metric="temperature" aria-pressed="false">Temp</button>
                    <button type="button" data-analytics-metric="humidity" aria-pressed="false">Humidity</button>
                  </div>
                  <span id="analytics-chart-meta" class="mono-dim">0 buckets</span>
                </div>
              </div>

              <div class="echarts-box" id="analytics-echarts-box">
                <div id="analytics-echarts" class="echarts-canvas" role="img" aria-label="Aggregated trend chart"></div>
                <div id="analytics-echarts-empty" class="echarts-empty">Press Compute to draw the saved readings…</div>
              </div>

              <div class="chart-frame" id="analytics-chart-fallback">
                <div class="chart-yaxis" aria-hidden="true">
                  <span id="analytics-y-max">100</span>
                  <span id="analytics-y-mid">50</span>
                  <span>0</span>
                </div>
                <svg class="waveform" viewBox="0 0 600 120" role="img" aria-label="Aggregated trend chart" preserveAspectRatio="none">
                  <path class="chart-grid" d="M0 15H600 M0 60H600 M0 105H600" />
                  <line id="analytics-warn-line" class="chart-thresh-warn" x1="0" x2="600" y1="105" y2="105" hidden />
                  <line id="analytics-crit-line" class="chart-thresh-crit" x1="0" x2="600" y1="105" y2="105" hidden />
                  <path id="analytics-area" class="chart-area" d="" />
                  <path id="analytics-wave" d="M0 105L600 105" />
                </svg>
              </div>

              <div class="chart-labels" id="analytics-chart-labels">
                <span id="analytics-start-label" class="axis-edge-fallback">Start</span>
                <span id="analytics-scale-label">0–100 µg/m³</span>
                <span id="analytics-chart-legend" class="chart-legend"></span>
                <span id="analytics-end-label" class="axis-edge-fallback">End</span>
              </div>
            </div>

            <div class="two-col">
              <div class="panel">
                <div class="section-heading"><h2>Limit Exceedances</h2></div>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Limit exceedances">
                  <table class="data-table">
                    <thead>
                      <tr>
                        <th scope="col">Sensor</th>
                        <th scope="col" class="num">Warning</th>
                        <th scope="col" class="num">Danger</th>
                        <th scope="col" class="num">Warn (min)</th>
                        <th scope="col" class="num">Danger (min)</th>
                      </tr>
                    </thead>
                    <tbody id="analytics-exceed-tbody">
                      <tr><td colspan="5" class="empty-cell">Not enough data.</td></tr>
                    </tbody>
                  </table>
                </div>
              </div>

              <div class="panel">
                <div class="section-heading"><h2>Sensor Correlations (Pearson r)</h2></div>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Sensor correlations">
                  <table class="data-table">
                    <thead>
                      <tr>
                        <th scope="col">Pair</th>
                        <th scope="col" class="num">Pairs</th>
                        <th scope="col" class="num">Pearson r</th>
                        <th scope="col">Meaning</th>
                      </tr>
                    </thead>
                    <tbody id="analytics-corr-tbody">
                      <tr><td colspan="4" class="empty-cell">Not enough data.</td></tr>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </section>

          <!-- 7. INCIDENTS -->
          <section id="page-alerts" class="page-view" data-page="alerts" aria-label="Incidents" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Incident History</h2>
                <div class="inline-controls">
                  <label for="alerts-status-filter" class="visually-hidden">Filter incidents</label>
                  <select id="alerts-status-filter">
                    <option value="all">All (last 30 days)</option>
                    <option value="active">Active now</option>
                    <option value="danger">Danger only</option>
                  </select>
                  <button type="button" id="refresh-alerts-btn" class="btn-sm"><i data-lucide="refresh-cw" class="icon-sm" aria-hidden="true"></i>Refresh</button>
                </div>
              </div>
              <p class="hint">
                An incident is a run of saved readings at warning or danger level for one sensor. They are worked out from the
                3-minute logs, using the same limits as the Arduino (listed under Settings).
              </p>
              <div class="table-wrap" tabindex="0" role="region" aria-label="Incident history table">
                <table class="data-table">
                  <thead>
                    <tr>
                      <th scope="col">Started</th>
                      <th scope="col">Severity</th>
                      <th scope="col">Sensor</th>
                      <th scope="col" class="num">Peak</th>
                      <th scope="col">Ended</th>
                      <th scope="col" class="num">Duration</th>
                      <th scope="col" class="num">Readings</th>
                      <th scope="col">Status</th>
                    </tr>
                  </thead>
                  <tbody id="alerts-tbody">
                    <tr><td colspan="8" class="empty-cell">No incidents found.</td></tr>
                  </tbody>
                </table>
              </div>
            </div>
          </section>

          <!-- 8. REPORTS -->
          <section id="page-reports" class="page-view" data-page="reports" aria-label="Reports" hidden>
            <div class="panel">
              <div class="section-heading">
                <h2>Sensor Data Report</h2>
                <span class="mono-dim">Newest 5000 readings of the period</span>
              </div>
              <p class="hint">
                Create a PDF with a summary table (min, average, max, warning and danger counts) and every reading, or download
                the readings as a CSV file for Excel. Leave both dates empty to include all readings.
              </p>
              <div class="filter-bar">
                <div class="field">
                  <label for="pdf-from">From</label>
                  <input type="date" id="pdf-from" />
                </div>
                <div class="field">
                  <label for="pdf-to">To</label>
                  <input type="date" id="pdf-to" />
                </div>
                <div class="filter-actions">
                  <button type="button" class="btn-sm" data-pdf-days="1">Today</button>
                  <button type="button" class="btn-sm" data-pdf-days="7">Last 7 days</button>
                  <button type="button" class="btn-sm" data-pdf-days="30">Last 30 days</button>
                  <button type="button" class="btn-sm" data-pdf-days="0">All dates</button>
                </div>
              </div>
              <div class="btn-row">
                <button type="button" id="btn-pdf" class="btn-sm btn-primary"><i data-lucide="file-text" class="icon-sm" aria-hidden="true"></i>Create PDF</button>
                <button type="button" id="btn-csv" class="btn-sm"><i data-lucide="download" class="icon-sm" aria-hidden="true"></i>Download CSV</button>
              </div>
              <p id="pdf-msg" class="hint" role="status"></p>
            </div>
          </section>

          <!-- 9. SETTINGS -->
          <section id="page-settings" class="page-view" data-page="settings" aria-label="Settings" hidden>
            <div class="two-col">
              <div class="panel">
                <div class="section-heading"><h2>Account</h2></div>
                <p class="hint">Signed in as <strong><?= h($user['username']) ?></strong>.</p>
                <form id="change-password-form" class="password-change-form">
                  <div class="field">
                    <label for="cp-current">Current Password</label>
                    <input type="password" id="cp-current" autocomplete="current-password" required />
                  </div>
                  <div class="field">
                    <label for="cp-new">New Password (min 8 chars)</label>
                    <input type="password" id="cp-new" autocomplete="new-password" minlength="8" maxlength="72" required />
                  </div>
                  <button type="submit" class="btn-sm btn-primary">Update Password</button>
                </form>
                <p id="cp-msg" class="hint" role="status"></p>
              </div>

              <div class="panel">
                <div class="section-heading"><h2>Device Connection</h2></div>
                <div class="kpi-strip" style="margin-top: 0">
                  <div class="kpi-box"><span class="k">ESP-01S</span><strong id="set-esp">--</strong><small id="set-esp-seen">Last seen: --</small></div>
                  <div class="kpi-box"><span class="k">Mode</span><strong id="set-mode">--</strong><small id="set-mode-since">Since: --</small></div>
                  <div class="kpi-box"><span class="k">Saved Readings</span><strong id="set-readings">0</strong><small id="set-last-reading">Last: --</small></div>
                </div>
                <p class="hint" style="margin-top: 0.85rem">
                  The ESP-01S contacts <code>device.php</code> every 2 seconds and saves logs through <code>insert.php</code>.
                  The key in <code>db.php</code> must match <code>API_KEY</code> in the ESP-01S sketch.
                </p>
              </div>
            </div>

            <div class="panel">
              <div class="section-heading">
                <h2>Sensor Limits</h2>
                <span class="mono-dim">Same limits as the Arduino sketch</span>
              </div>
              <p class="hint">
                Danger limits make the buzzer sound and the fan run fast. They are set in <code>AirMonitor.ino</code>
                (and <code>LIMITS</code> in <code>script.js</code>), so change them in both places.
              </p>
              <div class="table-wrap" tabindex="0" role="region" aria-label="Sensor limits">
                <table class="data-table">
                  <thead>
                    <tr>
                      <th scope="col">Sensor</th>
                      <th scope="col" class="num">Warning at</th>
                      <th scope="col" class="num">Danger at</th>
                      <th scope="col" class="num">Low below</th>
                    </tr>
                  </thead>
                  <tbody id="limits-tbody"></tbody>
                </table>
              </div>
            </div>
          </section>

          <footer class="app-footer">
            <span>Pinoyflux · Environmental Monitoring &amp; Control</span>
            <span>Local MySQL database</span>
          </footer>
        </main>
      </div>
    </div>

    <!-- Confirmation dialog -->
    <dialog id="confirm-dialog" class="confirm-dialog" aria-labelledby="confirm-dialog-title" aria-describedby="confirm-dialog-message">
      <div class="dialog-body">
        <h1 id="confirm-dialog-title">Confirm Action</h1>
        <p id="confirm-dialog-message">Are you sure you want to proceed?</p>
      </div>
      <form method="dialog" class="dialog-actions">
        <button type="submit" value="cancel" id="confirm-dialog-cancel" autofocus>Cancel</button>
        <button type="submit" value="confirm" id="confirm-dialog-ok" class="btn-warn">Confirm</button>
      </form>
    </dialog>

    <script src="lucide_min.js"></script>
    <script src="motion.js"></script>
    <script src="echarts_common_min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.31/jspdf.plugin.autotable.min.js"></script>
    <script src="motion-ui.js"></script>
    <script src="charts.js"></script>
    <script src="script.js"></script>
    <script src="navigation.js"></script>
  </body>
</html>
