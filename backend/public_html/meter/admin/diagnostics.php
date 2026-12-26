<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/_db.php';
require_once __DIR__ . '/../api/_ui.php';
require_admin();
$pdo = db();

// Remote troubleshooting view of ed_device_diag_log (migration 016): what one
// device reported with each upload, plus the hourly RTC drift samples.

$devices = $pdo->query(
    'SELECT device_id, friendly_name FROM ed_energy_devices ORDER BY friendly_name'
)->fetchAll();
$device_id = (string)($_GET['device_id'] ?? '');
if (!in_array($device_id, array_column($devices, 'device_id'), true)) {
    $device_id = $devices[0]['device_id'] ?? '';
}
$days = (int)($_GET['days'] ?? 7);
if (!in_array($days, [1, 7, 30, 90], true)) $days = 7;
$since = date('Y-m-d H:i:s', time() - $days * 86400);

// reason => [text, tone, what to do]
const RESET_TEXT = [
    'power_on'      => ['Power restored', 'info', 'Power came back, or the reset button was pressed.'],
    'nightly'       => ['Nightly restart', 'info', 'Planned.'],
    'factory_reset' => ['Factory reset', 'info', 'Requested from the app.'],
    'software'      => ['Software restart', 'info', ''],
    'ext'           => ['External reset', 'info', ''],
    'brownout'      => ['Low voltage', 'bad', 'The 3.3 V supply dipped. Check the 5 V module and the 220 µF capacitor at the ESP32.'],
    'panic'         => ['Crash', 'bad', 'Firmware crash. If it repeats, note the time and firmware version.'],
    'task_wdt'      => ['Froze (watchdog)', 'bad', 'A task stopped responding and the watchdog restarted it.'],
    'int_wdt'       => ['Froze (watchdog)', 'bad', 'The chip stopped responding and the watchdog restarted it.'],
    'other_wdt'     => ['Froze (watchdog)', 'bad', 'The watchdog restarted it.'],
    'heap'          => ['Low memory', 'bad', 'Free memory ran low, so it restarted itself. Look for a falling line in the memory chart.'],
    'stuck_wifi'    => ['Connected but could not upload', 'bad', 'Wi-Fi was up but uploads failed for 30 minutes. Check the internet at the site.'],
    'stuck_ble'     => ['Bluetooth stopped', 'bad', 'Bluetooth stopped responding for 12 hours.'],
];
const RTC_TEXT = [
    'ok'        => ['OK', 'good', ''],
    'not_found' => ['Not found', 'bad', 'The DS1307 does not answer. Check SDA (GPIO13) and SCL (GPIO32) wiring, its 5 V supply and the two 4.7 kΩ pull-ups to 3.3 V.'],
    'stopped'   => ['Stopped', 'bad', 'The DS1307 answers but its clock is not running. Check the crystal and the coin cell.'],
    'bad_time'  => ['Wrong time', 'bad', 'The clock is more than 5 minutes off. It is corrected at the next internet time sync; if this returns, replace the module.'],
];
const WIFI_TEXT = [
    2 => 'signal lost during sign-in', 8 => 'disconnected', 15 => 'wrong password?', 200 => 'router signal lost',
    201 => 'network not found', 202 => 'router refused', 204 => 'wrong password?', 205 => 'connection failed',
    210 => 'security type not supported', 211 => 'security too weak',
];

$table_missing = false;
$rows = $boots = $drift = [];
$latest = $meta = null;
if ($device_id !== '') {
    try {
        $st = $pdo->prepare('SELECT * FROM ed_device_diag_log WHERE device_id = ? ORDER BY sampled_at DESC, id DESC LIMIT 1');
        $st->execute([$device_id]);
        $latest = $st->fetch() ?: null;
        $st = $pdo->prepare('SELECT * FROM ed_device_diag_log WHERE device_id = ? AND sampled_at >= ? ORDER BY sampled_at, id');
        $st->execute([$device_id, $since]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        $table_missing = true;
    }
    try {
        $st = $pdo->prepare('SELECT coincell_mv, rtc_drift_sec, rtc_drift_at FROM ed_device_meta WHERE device_id = ?');
        $st->execute([$device_id]);
        $meta = $st->fetch() ?: null;
        $st = $pdo->prepare('SELECT measured_at, drift_sec, coincell_mv FROM ed_rtc_drift_log WHERE device_id = ? AND measured_at >= ? ORDER BY measured_at');
        $st->execute([$device_id, $since]);
        $drift = $st->fetchAll();
    } catch (Throwable $e) { /* pre-006/009 database: no RTC history */ }
}

// One entry per boot seen in the range. The restart happened uptime_sec before
// that boot's first upload. A gap in boot_id means boots that never uploaded.
$prev_boot = null;
foreach ($rows as $r) {
    $bid = (int)$r['boot_id'];
    if ($prev_boot === $bid) continue;
    $at = strtotime($r['sampled_at']) - (int)$r['uptime_sec'];
    // The first boot seen may have started before the range: not a restart in it.
    if ($at >= strtotime($since)) {
        $boots[] = $r + ['at' => $at, 'missed' => $prev_boot !== null ? max(0, $bid - $prev_boot - 1) : 0];
    }
    $prev_boot = $bid;
}
$faults = count(array_filter($boots, static fn($b) => (RESET_TEXT[$b['reset_reason']][1] ?? '') === 'bad'));

// Chart points: at most ~600, each the LOWEST value of its slice, so a short dip
// is never averaged away.
$heap = [];
foreach (array_chunk($rows, max(1, (int)ceil(count($rows) / 600))) as $c) {
    $heap[] = ['t' => str_replace(' ', 'T', $c[0]['sampled_at']),
               'f' => min(array_map('intval', array_column($c, 'heap_free'))),
               'l' => min(array_map('intval', array_column($c, 'heap_largest'))),
               'm' => min(array_map('intval', array_column($c, 'heap_min')))];
}
$rtc_points = array_map(static fn($d) => [
    't' => str_replace(' ', 'T', $d['measured_at']), 'd' => (int)$d['drift_sec'],
    'c' => $d['coincell_mv'] !== null ? (int)$d['coincell_mv'] / 1000 : null,
], $drift);

// Online / offline periods, worked out from when each reading arrived.
$online = [];
if ($latest) {
    try {
        $online = device_online_periods($pdo, $device_id, strtotime($since), time());
    } catch (Throwable $e) { /* the rest of the page still works */ }
}
$secs = ['on' => 0, 'off' => 0, 'none' => 0];
foreach ($online as [$a, $b, $state]) $secs[$state] += $b - $a;
$outages = array_reverse(array_filter($online, static fn($p) => $p[2] !== 'on'));
$online_points = array_map(static fn($p) => [
    'a' => date('Y-m-d\TH:i:s', $p[0]), 'b' => date('Y-m-d\TH:i:s', $p[1]), 's' => $p[2],
], $online);

$kb  = static fn($b): string => number_format((int)$b / 1024, 1);
$dur = static function (int $s): string {
    if ($s < 3600)  return max(1, intdiv($s, 60)) . ' min';
    if ($s < 86400) return intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min';
    return intdiv($s, 86400) . ' d ' . intdiv($s % 86400, 3600) . ' h';
};
$json = static fn($v): string => json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
$rtc  = $latest ? (RTC_TEXT[$latest['rtc_status']] ?? ['Unknown', 'info', '']) : null;
$why  = $latest ? (RESET_TEXT[$latest['reset_reason']] ?? ['Unknown', 'info', '']) : null;
$coin = $meta && $meta['coincell_mv'] !== null ? (int)$meta['coincell_mv'] : null;
?>
<!doctype html><html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>AC Energy Meter — diagnostics</title>
<meta name="theme-color" content="#f6fbf2" media="(prefers-color-scheme: light)">
<meta name="theme-color" content="#101510" media="(prefers-color-scheme: dark)">
<link rel="stylesheet" href="/dashboard/assets/style.css?v=10">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-date-fns@3.0.0/dist/chartjs-adapter-date-fns.bundle.min.js"></script>
<script src="/dashboard/assets/theme.js?v=1"></script>
<style>
  .bad  { color: var(--error); font-weight: 600; }
  .good { color: var(--primary); font-weight: 600; }
  .facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 0.9rem 1.5rem; margin: 0; }
  .facts dt { font-size: 0.8rem; font-weight: 600; color: var(--on-surface-variant); }
  .facts dd { margin: 0.1rem 0 0; }
  .advice { margin: 0.9rem 0 0; padding: 0.6rem 0.9rem; border-radius: var(--r-sm); background: var(--warn-container); color: var(--on-surface); font-size: 0.92rem; }
  .sub { margin: 1.1rem 0 0.4rem; font-size: 0.92rem; font-weight: 600; }
  .range-buttons a { display: inline-flex; align-items: center; justify-content: center; min-height: 40px; padding: 0 1rem;
                     border-left: 1px solid var(--outline); color: var(--on-surface); font-size: 0.875rem; font-weight: 500; }
  .range-buttons a:first-child { border-left: 0; }
  .range-buttons a.on { background: var(--secondary-container); color: var(--on-secondary-container); font-weight: 600; }
  .log { max-height: 420px; overflow: auto; }
  .log th, .log td { white-space: nowrap; }
  .log thead th { position: sticky; top: 0; }
  @media (max-width: 640px) { .range-buttons a { flex: 1 1 0; padding: 0 0.3rem; } }
</style>
</head><body>
<header class="topbar">
  <div class="brand"><span class="logo"><?= ui_icon('gauge') ?></span>Admin <small>diagnostics</small></div>
  <div class="user">
    <a href="/admin/"><?= ui_icon('shield') ?>Overview</a>
    <a href="/admin/devices.php"><?= ui_icon('device') ?>Devices</a>
    <?= ui_app_link('Android app') ?>
    <a href="/api/logout.php"><?= ui_icon('logout') ?>Sign out</a>
  </div>
</header>
<main class="container">
  <form class="card controls" method="get">
    <label>Device
      <select name="device_id" onchange="this.form.submit()">
        <?php foreach ($devices as $d): ?>
          <option value="<?= h($d['device_id']) ?>" <?= $d['device_id'] === $device_id ? 'selected' : '' ?>><?= h($d['friendly_name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <input type="hidden" name="days" value="<?= $days ?>">
    <div class="range-buttons" role="group" aria-label="Range">
      <?php foreach ([1 => '24 h', 7 => '7 days', 30 => '30 days', 90 => '90 days'] as $n => $label): ?>
        <a href="?device_id=<?= urlencode($device_id) ?>&amp;days=<?= $n ?>" class="<?= $n === $days ? 'on' : '' ?>"><?= $label ?></a>
      <?php endforeach; ?>
    </div>
  </form>

<?php if ($table_missing): ?>
  <div class="card empty"><p>The diagnostics table does not exist yet. Run <code>016_device_diag_log.sql</code> in phpMyAdmin.</p></div>
<?php elseif (!$latest): ?>
  <div class="card empty"><p>No diagnostics from this device yet. They arrive with each upload from WROOM firmware 2.5.0 or later.</p></div>
<?php else: ?>
  <section class="card">
    <h2 class="sec"><span class="badge tint-primary"><?= ui_icon('gauge') ?></span><span class="t">Latest report</span>
      <span class="cap"><?= h($latest['sampled_at']) ?></span></h2>
    <dl class="facts">
      <div><dt>Running for</dt><dd><?= h($dur((int)$latest['uptime_sec'])) ?></dd></div>
      <div><dt>Last restart</dt><dd class="<?= $why[1] ?>"><?= h($why[0]) ?></dd></div>
      <div><dt>Free memory</dt><dd><?= $kb($latest['heap_free']) ?> KB (lowest <?= $kb($latest['heap_min']) ?> KB)</dd></div>
      <div><dt>Firmware</dt><dd><?= h($latest['fw_version']) ?></dd></div>
      <div><dt>Wi-Fi signal</dt><dd><?= $latest['rssi_dbm'] !== null ? (int)$latest['rssi_dbm'] . ' dBm' : '—' ?></dd></div>
      <div><dt>Wi-Fi connection failures</dt><dd><?= number_format((int)$latest['wifi_fail']) ?><?php if ((int)$latest['wifi_fail'] > 0): ?>
        (last: <?= h(WIFI_TEXT[(int)$latest['wifi_reason']] ?? 'other') ?>, code <?= (int)$latest['wifi_reason'] ?>)<?php endif; ?></dd></div>
      <div><dt>Failed uploads</dt><dd><?= number_format((int)$latest['post_fail']) ?></dd></div>
      <div><dt>PZEM failed reads</dt><dd><?= number_format((int)$latest['pzem_fail']) ?></dd></div>
      <div><dt>PZEM impossible replies</dt><dd><?= number_format((int)$latest['pzem_reject']) ?></dd></div>
      <div><dt>PZEM link reopened</dt><dd><?= number_format((int)$latest['pzem_reopen']) ?></dd></div>
    </dl>
    <?php if ($why[1] === 'bad' && $why[2]): ?><p class="advice"><?= h($why[2]) ?></p><?php endif; ?>
    <p class="muted" style="margin:0.9rem 0 0">Failure counts start again from zero at every restart.</p>
  </section>

  <section class="card">
    <h2 class="sec"><span class="badge tint-primary"><?= ui_icon('chart') ?></span><span class="t">Wi-Fi connection</span></h2>
    <?php if ($online): ?>
    <dl class="facts">
      <div><dt>Online</dt><dd><?= $secs['on'] ? h($dur($secs['on'])) : '—' ?><?php if ($secs['on'] + $secs['off'] > 0): ?>
        <span class="muted">(<?= number_format(floor(1000 * $secs['on'] / ($secs['on'] + $secs['off'])) / 10, 1) ?>% of running time)</span><?php endif; ?></dd></div>
      <div><dt>Offline</dt><dd><?= $secs['off'] ? h($dur($secs['off'])) : 'None' ?></dd></div>
      <div><dt>No readings</dt><dd><?= $secs['none'] ? h($dur($secs['none'])) : 'None' ?></dd></div>
    </dl>
    <div class="chart-box" style="height:170px;margin-top:0.9rem"><canvas id="c-online" role="img" aria-label="Online and offline periods over time; the periods are also listed below"></canvas></div>
    <p class="muted" style="margin:0.7rem 0">Offline: the meter was running but its readings could not reach the server (Wi-Fi, internet or server down).
      No readings: it was switched off, or it is offline now and has not caught up yet.
      Times are accurate to about one logging interval, and gaps under <?= intdiv(ONLINE_LATE_SEC, 60) ?> minutes are not shown.</p>
    <?php if ($outages): ?>
    <div class="log" style="max-height:260px"><table class="grid">
      <thead><tr><th>From</th><th>To</th><th>Length</th><th>State</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($outages, 0, 100) as [$a, $b, $state]): ?>
        <tr><td class="mono"><?= h(date('Y-m-d H:i', $a)) ?></td><td class="mono"><?= h(date('Y-m-d H:i', $b)) ?></td>
          <td><?= h($dur($b - $a)) ?></td><td class="<?= $state === 'off' ? 'bad' : '' ?>"><?= $state === 'off' ? 'Offline' : 'No readings' ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
    <?php else: ?><p class="muted">No reports in this range.</p><?php endif; ?>
  </section>

  <section class="card">
    <h2 class="sec"><span class="badge tint-secondary"><?= ui_icon('clock') ?></span><span class="t">RTC (DS1307)</span></h2>
    <dl class="facts">
      <div><dt>Status</dt><dd class="<?= $rtc[1] ?>"><?= h($rtc[0]) ?></dd></div>
      <div><dt>Kept time through the last restart</dt><dd class="<?= $latest['rtc_status'] === 'not_found' ? '' : ((int)$latest['rtc_lost'] ? 'bad' : 'good') ?>"><?=
        $latest['rtc_status'] === 'not_found' ? '—' : ((int)$latest['rtc_lost'] ? 'No' : 'Yes') ?></dd></div>
      <div><dt>Coin cell</dt><dd class="<?= $coin !== null && $coin < 2500 ? 'bad' : '' ?>"><?= $coin !== null ? number_format($coin / 1000, 2) . ' V' . ($coin < 2500 ? ' (low)' : '') : '—' ?></dd></div>
      <div><dt>Last measured drift</dt><dd><?= $meta && $meta['rtc_drift_sec'] !== null
        ? sprintf('%+d s', (int)$meta['rtc_drift_sec']) . ' <span class="muted">at ' . h((string)$meta['rtc_drift_at']) . '</span>' : '—' ?></dd></div>
    </dl>
    <?php if ($rtc[2]): ?><p class="advice"><?= h($rtc[2]) ?></p>
    <?php elseif ((int)$latest['rtc_lost']): ?><p class="advice">The clock had stopped when the device last started, so it lost the time while the power was off. Check that the coin cell is seated, and replace it if it is flat.</p><?php endif; ?>
    <?php if ($rtc_points): ?>
      <p class="sub">Clock drift at each time sync (seconds, + = fast)</p>
      <div class="chart-box" style="height:180px"><canvas id="c-drift"></canvas></div>
      <p class="sub">Coin cell (V)</p>
      <div class="chart-box" style="height:180px"><canvas id="c-coin"></canvas></div>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2 class="sec"><span class="badge tint-primary"><?= ui_icon('chart') ?></span><span class="t">Memory</span><span class="cap">KB</span></h2>
    <p class="muted">Free memory falling steadily between restarts means a leak. Steady free memory with a shrinking largest block means fragmentation.</p>
    <?php if ($heap): ?><div class="chart-box sm"><canvas id="c-heap"></canvas></div>
    <?php else: ?><p class="muted">No reports in this range.</p><?php endif; ?>
  </section>

  <section class="card scroll-x">
    <h2 class="sec"><span class="badge tint-tertiary"><?= ui_icon('bolt') ?></span><span class="t">Restarts</span>
      <span class="cap"><?= count($boots) ?> in range, <?= $faults ?> fault<?= $faults === 1 ? '' : 's' ?></span></h2>
    <?php if ($boots): ?>
    <table class="grid">
      <thead><tr><th>Started</th><th>Reason</th><th>RTC kept time</th><th>Boot</th></tr></thead>
      <tbody>
      <?php foreach (array_slice(array_reverse($boots), 0, 100) as $b): $t = RESET_TEXT[$b['reset_reason']] ?? ['Unknown', 'info', '']; ?>
        <tr>
          <td class="mono"><?= h(date('Y-m-d H:i', $b['at'])) ?></td>
          <td class="<?= $t[1] ?>" title="<?= h($t[2]) ?>"><?= h($t[0]) ?><?php if ($b['missed']): ?>
            <span class="muted">+ <?= (int)$b['missed'] ?> earlier restart<?= $b['missed'] > 1 ? 's' : '' ?> without an upload</span><?php endif; ?></td>
          <td><?= $b['rtc_status'] === 'not_found' ? '—' : ((int)$b['rtc_lost'] ? '<span class="bad">No</span>' : 'Yes') ?></td>
          <td class="mono"><?= (int)$b['boot_id'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?><p class="muted">No restarts in this range.</p><?php endif; ?>
  </section>

  <section class="card">
    <h2 class="sec"><span class="badge tint-secondary"><?= ui_icon('list') ?></span><span class="t">Reports</span>
      <span class="cap">latest <?= min(100, count($rows)) ?> of <?= number_format(count($rows)) ?></span></h2>
    <div class="log"><table class="grid">
      <thead><tr><th>When</th><th>Boot</th><th>Uptime</th><th>Free KB</th><th>Largest KB</th><th>Lowest KB</th><th>Signal</th>
        <th>Wi-Fi fail</th><th>Upload fail</th><th>PZEM fail</th><th>Impossible</th><th>Reopened</th><th>RTC</th></tr></thead>
      <tbody>
      <?php foreach (array_reverse(array_slice($rows, -100)) as $r): $rt = RTC_TEXT[$r['rtc_status']] ?? ['—', '', '']; ?>
        <tr>
          <td class="mono"><?= h($r['sampled_at']) ?></td><td class="mono"><?= (int)$r['boot_id'] ?></td>
          <td><?= h($dur((int)$r['uptime_sec'])) ?></td>
          <td class="mono"><?= $kb($r['heap_free']) ?></td><td class="mono"><?= $kb($r['heap_largest']) ?></td><td class="mono"><?= $kb($r['heap_min']) ?></td>
          <td class="mono"><?= $r['rssi_dbm'] !== null ? (int)$r['rssi_dbm'] : '—' ?></td>
          <td class="mono"><?= (int)$r['wifi_fail'] ?></td><td class="mono"><?= (int)$r['post_fail'] ?></td>
          <td class="mono"><?= (int)$r['pzem_fail'] ?></td><td class="mono"><?= (int)$r['pzem_reject'] ?></td><td class="mono"><?= (int)$r['pzem_reopen'] ?></td>
          <td class="<?= $rt[1] === 'bad' ? 'bad' : '' ?>"><?= h($rt[0]) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <p class="muted">Reports are kept for <?= DIAG_KEEP_DAYS ?> days.</p>

<script>
const HEAP = <?= $json($heap) ?>;
const RTC  = <?= $json($rtc_points) ?>;
const ONLINE = <?= $json($online_points) ?>;
let charts = [];
function draw(){
  charts.forEach(c => c.destroy()); charts = [];
  MeterTheme.applyChartDefaults();
  const css = MeterTheme.cssVar;
  const make = (id, sets, zero, legend) => {
    const el = document.getElementById(id);
    if (!el) return;
    charts.push(new Chart(el, { type: 'line', data: { datasets: sets },
      options: { responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'index', intersect: false },
        scales: { x: { type: 'time', time: { tooltipFormat: 'PPp', unit: <?= $days > 1 ? "'day'" : "'hour'" ?>, displayFormats: { day: 'd MMM' } }, grid: { display: false }, border: { display: false },
                       ticks: { maxRotation: 0, autoSkipPadding: 14 } },
                  y: { beginAtZero: zero, border: { display: false } } },
        plugins: { legend: { display: legend, position: 'bottom',
                   labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, pointStyle: 'circle' } } } } }));
  };
  // One lane per state, so the state is readable without telling colours apart.
  const lanes = { on: 'Online', off: 'Offline', none: 'No readings' };
  const laneColor = { on: css('--primary'), off: css('--error'), none: css('--outline') };
  const el = document.getElementById('c-online');
  if (el) {
    const when = t => new Date(t).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    charts.push(new Chart(el, { type: 'bar',
      data: { labels: Object.values(lanes), datasets: [{
        data: ONLINE.map(p => ({ x: [+new Date(p.a), +new Date(p.b)], y: lanes[p.s] })),
        backgroundColor: ONLINE.map(p => laneColor[p.s]),
        barThickness: 18, minBarLength: 3, borderRadius: 3, borderSkipped: false }] },
      options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, animation: false,
        interaction: { mode: 'nearest', axis: 'xy', intersect: true },
        scales: { x: { type: 'time', time: { unit: ONLINE.length && new Date(ONLINE[ONLINE.length - 1].b) - new Date(ONLINE[0].a) > 3 * 864e5 ? 'day' : 'hour',
                                             displayFormats: { day: 'd MMM' } },
                       min: ONLINE.length ? +new Date(ONLINE[0].a) : undefined,
                       max: ONLINE.length ? +new Date(ONLINE[ONLINE.length - 1].b) : undefined,
                       grid: { display: false }, border: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 14 } },
                  y: { type: 'category', border: { display: false } } },
        plugins: { legend: { display: false }, tooltip: { displayColors: false, callbacks: {
          title: i => i.length ? i[0].raw.y : '', label: i => when(i.raw.x[0]) + ' – ' + when(i.raw.x[1]) } } } } }));
  }
  const line = (label, data, color) => ({ label, data, borderColor: color, backgroundColor: color,
    borderWidth: 2, pointRadius: data.length > 60 ? 0 : 2, pointHitRadius: 8, tension: 0, spanGaps: true });
  const kb = k => HEAP.map(p => ({ x: p.t, y: +(p[k] / 1024).toFixed(1) }));
  make('c-heap', [line('Free', kb('f'), css('--primary')), line('Largest block', kb('l'), css('--ch3')),
                  line('Lowest since restart', kb('m'), css('--tertiary'))], true, true);
  make('c-drift', [line('Drift (s)', RTC.map(p => ({ x: p.t, y: p.d })), css('--ch3'))], false, false);
  make('c-coin', [line('Coin cell (V)', RTC.map(p => ({ x: p.t, y: p.c })), css('--primary'))], false, false);
}
draw();
MeterTheme.onSchemeChange(draw);
</script>
<?php endif; ?>
</main>
</body></html>
