<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/_db.php';
require_once __DIR__ . '/../api/_ui.php';
$user = require_login();
$pdo  = db();

// Devices the user can see (same visibility rule as the dashboard).
if (!empty($user['is_admin'])) {
    $dev_rows = $pdo->query(
        'SELECT d.device_id, d.friendly_name, d.location, l.location_name
           FROM ed_energy_devices d
           LEFT JOIN locations l ON l.location_id = d.location
          ORDER BY d.friendly_name'
    )->fetchAll();
} else {
    $st = $pdo->prepare(
        'SELECT d.device_id, d.friendly_name, d.location, l.location_name
           FROM ed_energy_devices d
           LEFT JOIN locations l ON l.location_id = d.location
          WHERE d.owner_user_id = ?
          ORDER BY d.friendly_name'
    );
    $st->execute([$user['id']]);
    $dev_rows = $st->fetchAll();
}
$selected = $_GET['device_id'] ?? ($dev_rows[0]['device_id'] ?? '');
// Only a device from the visibility list above may be selected. The readings
// API re-checks access, but this page also reads device meta (relay state,
// channel count) for $selected directly, so an arbitrary ?device_id= would
// expose another account's device.
if (!in_array($selected, array_column($dev_rows, 'device_id'), true)) {
    $selected = $dev_rows[0]['device_id'] ?? '';
}

// A multi-meter device stores each meter under the same device_id with a
// different `channel`, so a report must be scoped to ONE meter — they are
// separate cumulative counters, and mixing them makes the kWh figures
// meaningless. The device picker switches client-side, so hand JS the channel
// count for every device. Guarded: a DB without migration 010 reports 1.
$channel_counts = [];
try {
    foreach ($pdo->query('SELECT device_id, channel_count FROM ed_device_meta') as $m) {
        $channel_counts[$m['device_id']] = max(1, (int)$m['channel_count']);
    }
} catch (Throwable $e) {
    $channel_counts = [];
}

// "Today" and the current month, computed in IST so the default ranges line
// up with how readings are bucketed server-side.
$today_ist = date('Y-m-d');
$month_ist = date('Y-m');
?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>AC Energy Meter — reports</title>
<meta name="theme-color" content="#f6fbf2" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#101510" media="(prefers-color-scheme: dark)">
<link rel="stylesheet" href="/dashboard/assets/style.css?v=10">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
<script src="/dashboard/assets/theme.js?v=1"></script>
<style>
  .report-controls .month-pick { display: none; }
  .report-controls .month-pick.show { display: flex; }
  #report-empty { color: var(--on-surface-variant); padding: 2rem 0; text-align: center; }
  @media (max-width: 640px) {
    .report-controls .month-pick.show { width: 100%; }
    .report-controls input[type=month] { width: 100%; }
  }
</style>
</head><body>

<header class="topbar">
  <div class="brand"><span class="logo"><?= ui_icon('chart') ?></span>Reports</div>
  <div class="user">
    <span class="who">Signed in as <b><?= h($user['username']) ?></b></span>
    <a href="/dashboard/<?= $selected ? '?device_id=' . urlencode($selected) : '' ?>"><?= ui_icon('home') ?>Dashboard</a>
    <?php if (!empty($user['is_admin'])): ?>
      <a href="/admin/"><?= ui_icon('shield') ?>Admin</a>
    <?php endif; ?>
    <?= ui_app_link('Android app') ?>
    <a href="/api/logout.php"><?= ui_icon('logout') ?>Sign out</a>
  </div>
</header>

<?php if (!$dev_rows): ?>
<main class="container">
  <div class="card empty">
    <p>You don't have any devices bound to your account yet.</p>
  </div>
</main>
<?php else: ?>
<main class="container">
  <div class="card controls report-controls">
    <label>Device
      <select id="device-select">
        <?php foreach ($dev_rows as $d): ?>
          <option value="<?= h($d['device_id']) ?>"
            <?= $d['device_id'] === $selected ? 'selected' : '' ?>>
            <?= h($d['friendly_name']) ?>
            <?php if (!empty($d['location_name'])) echo ' — ' . h($d['location_name']); ?>
          </option>
        <?php endforeach; ?>
      </select>
    </label>
    <label id="channel-wrap" hidden>Meter
      <select id="channel-select"></select>
    </label>
    <div class="range-buttons" role="group" aria-label="Report">
      <button type="button" data-mode="weekly" class="on">Weekly</button>
      <button type="button" data-mode="monthly">Monthly</button>
    </div>
    <label class="month-pick">Month
      <input type="month" id="month-input" value="<?= h($month_ist) ?>"
             max="<?= h($month_ist) ?>">
    </label>
  </div>

  <!-- Period total + one chip per day, above the chart. -->
  <section class="card" id="totals-card" hidden>
    <div class="totals-head">
      <h2 class="sec"><span class="badge tint-primary"><?= ui_icon('bolt') ?></span><span class="t">Total</span></h2>
      <div class="grand-total"><b id="grand-total">—</b> <i>kWh</i></div>
    </div>
    <p class="muted">Each chip is that day's start&rarr;end meter difference, in its line's colour. Chips sum to the Total.</p>
    <div class="day-chips" id="report-summary"></div>
  </section>

  <section class="card">
    <h2 class="sec"><span class="badge tint-tertiary"><?= ui_icon('chart') ?></span>
      <span class="t" id="report-title">Weekly — hourly kWh by day</span><span class="cap">kWh / hour</span></h2>
    <p class="muted" id="report-sub">Each line is one day; compare the hour-by-hour kWh across days.</p>
    <div class="chart-box"><canvas id="report-chart"></canvas></div>
    <div id="report-empty" hidden>No readings in this range.</div>
  </section>
</main>

<script>
let DEVICE_ID = <?= json_encode($selected) ?>;
const CHANNEL_COUNTS = <?= json_encode($channel_counts, JSON_UNESCAPED_SLASHES) ?>;
let CHANNEL = 1;

const chWrap = document.getElementById('channel-wrap');
const chSel  = document.getElementById('channel-select');

// Rebuild the meter picker for whichever device is selected. Hidden entirely
// for single-meter devices so the common case stays uncluttered.
function syncChannelPicker() {
  const n = Math.max(1, CHANNEL_COUNTS[DEVICE_ID] || 1);
  chSel.innerHTML = '';
  for (let i = 1; i <= n; i++) {
    const o = document.createElement('option');
    o.value = String(i);
    o.textContent = 'Meter ' + i;
    chSel.appendChild(o);
  }
  // Deliberately NO "All meters" option here, unlike the dashboard. This chart
  // already draws one series per DAY, so folding several meters in would either
  // multiply the lines into an unreadable overlap or silently sum meters that
  // measure different loads. One meter at a time, picked explicitly.
  CHANNEL = 1;
  chSel.value = '1';
  chWrap.hidden = n < 2;
}

const TODAY_IST = <?= json_encode($today_ist) ?>;   // YYYY-MM-DD (IST)

const MONTHS = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const pad = n => String(n).padStart(2, '0');

// Plain calendar-date math (UTC-based to dodge browser-TZ/DST drift). Inputs
// and outputs are "YYYY-MM-DD" strings interpreted as IST wall dates.
function addDays(ymd, n) {
  const [y, m, d] = ymd.split('-').map(Number);
  const dt = new Date(Date.UTC(y, m - 1, d) + n * 86400000);
  return dt.getUTCFullYear() + '-' + pad(dt.getUTCMonth() + 1) + '-' + pad(dt.getUTCDate());
}
function dayLabel(ymd) {           // "2026-06-24" -> "24-Jun"
  const [y, m, d] = ymd.split('-').map(Number);
  return pad(d) + '-' + MONTHS[m - 1];
}
function colorFor(i, n) {          // evenly-spaced hues, distinct per day; lighter on dark
  const hue  = Math.round((i * 360) / Math.max(1, n));
  const dark = window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches;
  return dark ? `hsl(${hue}, 70%, 68%)` : `hsl(${hue}, 65%, 42%)`;
}

// Day-wise totals below the chart: colour dot + day + that day's total kWh,
// plus a period total. Day order/colours match the chart datasets.
//
// Each day's total is its start->end meter difference from the daily aggregate
// (`dayTotals`), NOT the sum of the hourly buckets that draw the chart lines.
// The daily aggregate spans each day to the NEXT day's first reading, so the
// overnight gap is charged to the earlier day and the per-day chips sum exactly
// to the whole-period total. Falls back to the hourly sum only if a day is
// missing from the daily fetch.
//
// The grand total is the whole-period start->end difference (`rangeTotal`, one
// MAX-MIN over the range), so it matches the dashboard exactly and equals the
// sum of the per-day chips. Falls back to the per-day sum when unavailable.
function renderSummary(days, byDay, dayTotals, rangeTotal) {
  const el   = document.getElementById('report-summary');
  const card = document.getElementById('totals-card');
  el.innerHTML = '';
  card.hidden = !days.length;
  if (!days.length) return;
  const dayTotal = day => dayTotals.has(day)
    ? dayTotals.get(day)
    : Object.values(byDay.get(day)).reduce((a, v) => a + (v || 0), 0);
  days.forEach((day, i) => {
    const total = dayTotal(day);
    const chip = document.createElement('span');
    chip.className = 'day-chip';
    const dot = document.createElement('span');
    dot.className = 'dot';
    dot.style.background = colorFor(i, days.length);
    chip.appendChild(dot);
    chip.insertAdjacentHTML('beforeend', `<b>${dayLabel(day)}</b> ${total.toFixed(2)}`);
    el.appendChild(chip);
  });
  const grand = (typeof rangeTotal === 'number')
    ? rangeTotal
    : days.reduce((a, day) => a + dayTotal(day), 0);
  document.getElementById('grand-total').textContent = grand.toFixed(2);
}

let mode = 'weekly';
let chart = null;

// Matches the 640px breakpoint the stylesheet reflows at.
const narrowScreen = () => window.innerWidth < 640;

function currentRange() {
  if (mode === 'weekly') {
    const from = addDays(TODAY_IST, -6) + 'T00:00:00';   // last 7 days incl. today
    const to   = TODAY_IST + 'T23:59:59';
    return { from, to, title: 'Weekly — hourly kWh by day',
             sub: `Last 7 days (incl. today): ${dayLabel(addDays(TODAY_IST,-6))} – ${dayLabel(TODAY_IST)}` };
  }
  const month = document.getElementById('month-input').value || TODAY_IST.slice(0, 7);
  const [y, m] = month.split('-').map(Number);
  const lastDay = new Date(Date.UTC(y, m, 0)).getUTCDate();
  const from = `${month}-01T00:00:00`;
  const to   = `${month}-${pad(lastDay)}T23:59:59`;
  return { from, to, title: `Monthly — hourly kWh by day`,
           sub: `${MONTHS[m - 1]} ${y} — one line per day` };
}

async function load() {
  const R = currentRange();
  document.getElementById('report-title').textContent = R.title;
  document.getElementById('report-sub').textContent   = R.sub;

  // Always exactly one meter — the picker offers no combined option, because
  // this chart's series are already DAYS.
  const url = `/api/readings.php?device_id=${encodeURIComponent(DEVICE_ID)}&channel=${CHANNEL}` +
              `&aggregate=hourly&from=${encodeURIComponent(R.from)}&to=${encodeURIComponent(R.to)}`;
  let j;
  try {
    j = await (await fetch(url, { credentials: 'same-origin' })).json();
  } catch (e) { j = { ok: false, error: 'network' }; }
  if (!j.ok) { alert('Error: ' + (j.error || 'failed to load')); return; }

  // Reshape hourly points into one series per IST calendar day.
  // p.t is an ISO string with the +05:30 offset, e.g. 2026-06-24T10:00:00+05:30.
  // Slice the wall-clock fields directly so bucketing is IST regardless of the
  // viewer's browser time zone.
  const byDay = new Map();                       // "YYYY-MM-DD" -> {hour: kwh}
  for (const p of j.points) {
    const day  = p.t.slice(0, 10);
    const hour = parseInt(p.t.slice(11, 13), 10);
    if (Number.isNaN(hour)) continue;
    if (!byDay.has(day)) byDay.set(day, {});
    byDay.get(day)[hour] = (byDay.get(day)[hour] || 0) + (p.kwh || 0);
  }

  const days = [...byDay.keys()].sort();
  const empty = days.length === 0;
  document.getElementById('report-empty').hidden = !empty;

  const datasets = days.map((day, i) => {
    const hours = byDay.get(day);
    const data = Object.keys(hours)
      .map(Number).sort((a, b) => a - b)
      .map(h => ({ x: h, y: Math.round(hours[h] * 1000) / 1000 }));
    const c = colorFor(i, days.length);
    return { label: dayLabel(day), data, borderColor: c, backgroundColor: c,
             tension: 0.25, borderWidth: 2, pointRadius: 2 };
  });

  // Per-day + grand totals use each day's start->end meter difference (one
  // MAX-MIN per day) rather than the sum of hourly buckets, so they line up
  // with the dashboard. Pull the daily aggregate for that; the hourly series
  // above still drives the chart lines.
  const dailyUrl = `/api/readings.php?device_id=${encodeURIComponent(DEVICE_ID)}&channel=${CHANNEL}` +
                   `&aggregate=daily&from=${encodeURIComponent(R.from)}&to=${encodeURIComponent(R.to)}`;
  const dayTotals = new Map();                   // "YYYY-MM-DD" -> kWh (start->end)
  let rangeTotal = null;                          // whole-period start->end kWh
  try {
    const dj = await (await fetch(dailyUrl, { credentials: 'same-origin' })).json();
    if (dj.ok) {
      for (const p of dj.points) dayTotals.set(p.t.slice(0, 10), p.kwh || 0);
      if (typeof dj.total_kwh === 'number') rangeTotal = dj.total_kwh;
    }
  } catch (e) { /* fall back to the hourly sum in renderSummary */ }

  renderSummary(days, byDay, dayTotals, rangeTotal);

  // Tear down any existing chart on this canvas before (re)drawing. Two things
  // were breaking the chart when switching device/range:
  //   1. a leftover chart bound to the canvas -> Chart.js "Canvas is already in
  //      use" and the new one never renders (chips still update);
  //   2. toggling the canvas's display none/'' -> Chart.js's resize observer
  //      re-measured it to zero and the freshly-drawn chart vanished ("appears
  //      then hides").
  // So: destroy any instance (getChart catches one the `chart` var lost track
  // of), never touch the canvas display, and just clear it when there's nothing.
  if (chart) { chart.destroy(); chart = null; }
  const stray = Chart.getChart('report-chart');
  if (stray) stray.destroy();
  const canvas = document.getElementById('report-chart');
  // The wrapper carries a fixed height, so collapse it when there is nothing to
  // draw rather than leaving a tall blank box above the empty-state message.
  // Note the ordering below: it is un-hidden BEFORE the chart is constructed, so
  // Chart.js never measures a zero-sized canvas (see (2) above).
  const wrap = canvas.parentElement;
  if (empty) {
    canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
    wrap.hidden = true;
    return;
  }
  wrap.hidden = false;
  MeterTheme.applyChartDefaults();
  chart = new Chart(canvas.getContext('2d'), {
    type: 'line',
    data: { datasets },
    options: {
      // Height comes from the .chart-box parent (see style.css) so the chart
      // doesn't collapse to a short strip on a phone.
      responsive: true, maintainAspectRatio: false, animation: false,
      interaction: { mode: 'nearest', intersect: false },
      scales: {
        x: {
          // Span the full day 00:00–24:00 so the final hour (23:00 bucket)
          // isn't clipped against the right edge.
          type: 'linear', min: 0, max: 24,
          title: { display: true, text: 'Hour of day (IST)' },
          grid: { display: false }, border: { display: false },
          // 25 hour labels overprint each other on a phone. Keep the hourly
          // grid but let Chart.js thin the labels to what actually fits.
          ticks: { stepSize: 1, autoSkip: true, maxRotation: 0,
                   maxTicksLimit: narrowScreen() ? 7 : 13,
                   callback: v => pad(v) + ':00' },
        },
        y: { beginAtZero: true, border: { display: false }, title: { display: true, text: 'kWh' } },
      },
      plugins: {
        // The day/colour/total summary below the chart serves as the legend.
        legend: { display: false },
        tooltip: {
          callbacks: {
            title: items => items.length ? pad(items[0].parsed.x) + ':00' : '',
            label: ctx => `${ctx.dataset.label}: ${ctx.parsed.y} kWh`,
          },
        },
      },
    },
  });
}

document.querySelectorAll('.range-buttons button').forEach(b => {
  b.addEventListener('click', () => {
    document.querySelectorAll('.range-buttons button').forEach(x => x.classList.remove('on'));
    b.classList.add('on');
    mode = b.dataset.mode;
    document.querySelector('.month-pick').classList.toggle('show', mode === 'monthly');
    load();
  });
});
document.getElementById('device-select').addEventListener('change', e => {
  DEVICE_ID = e.target.value;
  syncChannelPicker();   // meter count differs per device
  load();
});
chSel.addEventListener('change', () => {
  CHANNEL = parseInt(chSel.value, 10) || 1;
  load();
});
document.getElementById('month-input').addEventListener('change', () => {
  if (mode === 'monthly') load();
});

// The tick budget above is decided when the chart is built, so rebuild it when
// the viewport crosses the phone/desktop breakpoint (debounced — a rotation
// fires a burst of resize events).
(function rebuildOnBreakpointChange(){
  let wasNarrow = narrowScreen(), timer = null;
  window.addEventListener('resize', () => {
    const isNarrow = narrowScreen();
    if (isNarrow === wasNarrow) return;
    wasNarrow = isNarrow;
    clearTimeout(timer);
    timer = setTimeout(load, 250);
  });
})();

syncChannelPicker();
load();
// Line colours and chart text follow the light / dark theme.
MeterTheme.onSchemeChange(load);
</script>
<?php endif; ?>
</body></html>
