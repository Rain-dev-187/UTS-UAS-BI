<?php
// Dasbor Bencana Indonesia — PHP + Tailwind (CDN) + Chart.js (CDN)
// Data: database SQLite bencana.db (dibangun dari data.csv oleh import_csv.php)

$dbFile = __DIR__ . '/bencana.db';
if (!file_exists($dbFile)) {
    die('Database bencana.db belum ada. Jalankan dulu: php import_csv.php');
}
$pdo = new PDO('sqlite:' . $dbFile);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Daftar unik untuk filter
$events = $pdo->query('SELECT DISTINCT event FROM bencana ORDER BY event')->fetchAll(PDO::FETCH_COLUMN);
$provinces = $pdo->query('SELECT DISTINCT province FROM bencana ORDER BY province')->fetchAll(PDO::FETCH_COLUMN);

// Filter dari form (GET)
$fEvent = $_GET['event'] ?? '';
$fProv  = $_GET['provinsi'] ?? '';
$fFrom  = $_GET['dari'] ?? '';
$fTo    = $_GET['sampai'] ?? '';

$where = [];
$params = [];
if ($fEvent !== '') { $where[] = 'event = ?';    $params[] = $fEvent; }
if ($fProv !== '')  { $where[] = 'province = ?'; $params[] = $fProv; }
if ($fFrom !== '')  { $where[] = 'tahun >= ?';   $params[] = (int)$fFrom; }
if ($fTo !== '')    { $where[] = 'tahun <= ?';   $params[] = (int)$fTo; }
$w = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

// Menjalankan query berparameter dan mengembalikan statement-nya.
function q($pdo, $sql, $params) {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st;
}

// Agregasi KPI
$row = q($pdo, "SELECT COUNT(*) AS events, COALESCE(SUM(deaths),0) AS deaths,
    COALESCE(SUM(injured),0) AS injured, COALESCE(SUM(affected),0) AS affected,
    COALESCE(SUM(houses_destroyed),0) + COALESCE(SUM(houses_damaged),0) AS houses
    FROM bencana$w", $params)->fetch(PDO::FETCH_ASSOC);
$kpi = ['events' => (int)$row['events'], 'deaths' => $row['deaths'], 'injured' => $row['injured'],
        'affected' => $row['affected'], 'houses' => $row['houses']];

$perYear = [];
foreach (q($pdo, "SELECT tahun, COUNT(*) AS c FROM bencana$w GROUP BY tahun ORDER BY tahun", $params) as $r) {
    $perYear[(int)$r['tahun']] = (int)$r['c'];
}
$perEvent = [];
foreach (q($pdo, "SELECT event, COUNT(*) AS c FROM bencana$w GROUP BY event ORDER BY c DESC", $params) as $r) {
    $perEvent[$r['event']] = (int)$r['c'];
}
$topProv = [];
foreach (q($pdo, "SELECT province, COUNT(*) AS c FROM bencana$w GROUP BY province ORDER BY c DESC LIMIT 10", $params) as $r) {
    $topProv[$r['province']] = (int)$r['c'];
}

// 10 kejadian dengan korban jiwa terbesar (sesuai filter)
$top = q($pdo, "SELECT date_ymd, event, province, district, deaths, injured, affected
    FROM bencana$w ORDER BY deaths DESC LIMIT 10", $params)->fetchAll(PDO::FETCH_ASSOC);

// Memformat angka dengan pemisah ribuan gaya Indonesia.
function fmt($n) { return number_format($n, 0, ',', '.'); }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Register Bencana Indonesia — Dasbor BI Kelompok 8</title>
<meta name="description" content="Dasbor Business Intelligence Kelompok 8: 17.878 kejadian bencana BNPB/DIBI 1815-2014, KPI, tren, jenis bencana, dan provinsi terbanyak.">
<meta property="og:title" content="Register Bencana Indonesia">
<meta property="og:description" content="17.878 kejadian bencana BNPB/DIBI 1815-2014 dalam satu dasbor offline.">
<meta property="og:type" content="website">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 100 100%27%3E%3Crect width=%27100%27 height=%27100%27 fill=%27%230a0f0b%27/%3E%3Cpath d=%27M12 72 L34 72 L44 34 L56 84 L66 50 L88 50%27 stroke=%27%23d8e04a%27 stroke-width=%277%27 fill=%27none%27/%3E%3C/svg%3E">
<style>
/* Hallmark · anti-slop · register arsip bencana · palet planet pikiran · Instrument Serif */
@font-face{font-family:"Instrument Serif";src:url("assets/InstrumentSerif-Regular.ttf") format("truetype");font-weight:400;font-style:normal;font-display:swap}
@font-face{font-family:"Instrument Serif";src:url("assets/InstrumentSerif-Italic.ttf") format("truetype");font-weight:400;font-style:italic;font-display:swap}
:root{
  --obsidian:#0a0f0b; --obsidian-2:#10150f; --obsidian-3:#171d15;
  --kapur:#d8e04a; --lime:#e2ee5e; --tembaga:#c47b4a;
  --putih-hangat:#f2efe4; --redup:#a8ad9c; --garis:#2c332a; --garis-terang:#454e40;
  --font:"Instrument Serif",Georgia,serif;
}
*{box-sizing:border-box}
html,body{overflow-x:clip}
body{margin:0;background:var(--obsidian);color:var(--putih-hangat);font-family:var(--font);font-size:19px;line-height:1.45}
::selection{background:var(--kapur);color:var(--obsidian)}
a{color:var(--kapur)}
:focus-visible{outline:2px solid var(--lime);outline-offset:3px}
.lembar{max-width:1240px;margin:0 auto;padding:0 clamp(18px,4vw,56px)}

/* Kepala register */
header{border-bottom:1px solid var(--garis-terang);padding:34px 0 0}
.kepala-atas{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;color:var(--redup);font-size:17px}
.kepala-atas .kanan{color:var(--tembaga)}
h1{font-size:clamp(44px,7.2vw,92px);line-height:.98;font-weight:400;margin:26px 0 0;overflow-wrap:break-word;min-width:0}
h1 em{color:var(--kapur)}
.angka-raksasa{display:flex;align-items:baseline;gap:clamp(14px,3vw,34px);flex-wrap:wrap;margin:10px 0 26px}
.angka-raksasa .nilai{font-size:clamp(72px,13vw,168px);line-height:.9;color:var(--kapur);letter-spacing:-.01em}
.angka-raksasa p{max-width:34ch;margin:0;color:var(--redup);font-size:20px}
.angka-raksasa p strong{color:var(--putih-hangat);font-weight:400;border-bottom:1px solid var(--tembaga)}

/* Filter sebagai strip arsip */
form.saring{display:grid;grid-template-columns:repeat(4,minmax(0,1fr)) auto;gap:0;border-top:1px solid var(--garis);border-bottom:1px solid var(--garis)}
form.saring label{display:block;padding:14px 18px 16px;border-right:1px solid var(--garis)}
form.saring label span{display:block;color:var(--redup);font-size:16px;margin-bottom:2px}
form.saring select,form.saring input{width:100%;background:transparent;border:0;color:var(--putih-hangat);font-family:var(--font);font-size:21px;padding:2px 0;border-bottom:1px solid transparent}
form.saring select option{background:var(--obsidian-2);color:var(--putih-hangat)}
form.saring select:hover,form.saring input:hover{border-bottom-color:var(--garis-terang)}
.tombol{display:flex;align-items:stretch}
.tombol button{background:var(--kapur);color:var(--obsidian);border:0;font-family:var(--font);font-size:21px;padding:0 30px;cursor:pointer;white-space:nowrap;transition:background-color .15s ease}
.tombol button:hover{background:var(--lime)}
.tombol button:active{transform:translateY(1px)}
.tombol button:disabled{opacity:.65;cursor:wait}
.tombol a{display:flex;align-items:center;padding:0 20px;color:var(--redup);text-decoration:none;border-left:1px solid var(--garis);white-space:nowrap}
.tombol a:hover{color:var(--putih-hangat)}

.ringkasan{color:var(--redup);font-size:19px;margin:18px 0 0}
.ringkasan strong{color:var(--kapur);font-weight:400}

/* KPI sebagai baris register, bukan kartu */
.kpi{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));border-top:1px solid var(--garis-terang);margin-top:26px}
.kpi div{padding:18px 18px 20px 0;border-right:1px solid var(--garis)}
.kpi div+div{padding-left:18px}
.kpi div:last-child{border-right:0}
.kpi .nilai{font-size:clamp(30px,3.4vw,46px);line-height:1.05}
.kpi .label{color:var(--redup);font-size:17px;margin-top:4px}
.kpi .sorot .nilai{color:var(--tembaga)}

/* Bagian grafik */
section{margin-top:52px}
.judul-bagian{display:flex;align-items:baseline;gap:18px;border-bottom:1px solid var(--garis-terang);padding-bottom:10px;margin-bottom:20px}
.judul-bagian .nomor{color:var(--tembaga);font-size:20px}
h2{font-size:clamp(28px,3.6vw,40px);font-weight:400;margin:0;line-height:1.1}
.judul-bagian p{margin:0 0 0 auto;color:var(--redup);font-size:17px;text-align:right}
.dua-kolom{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:clamp(24px,4vw,64px)}
.kanvas{position:relative}
canvas{max-width:100%}

/* Tabel buku besar */
.tabel-bungkus{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:19px}
th{text-align:left;color:var(--redup);font-weight:400;font-size:17px;padding:8px 14px 8px 0;border-bottom:1px solid var(--garis-terang);white-space:nowrap}
td{padding:11px 14px 11px 0;border-bottom:1px solid var(--garis);vertical-align:top}
tbody tr:hover td{background:var(--obsidian-2)}
td.angka,th.angka{text-align:right;padding-right:0;font-variant-numeric:tabular-nums}
td.utama{color:var(--kapur)}
.kosong{text-align:center;color:var(--redup);padding:34px 0}

footer{border-top:1px solid var(--garis-terang);margin-top:64px;padding:22px 0 44px;color:var(--redup);font-size:17px;display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap}
footer .tanda{color:var(--tembaga)}

@media (max-width:860px){
  form.saring{grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
  form.saring label{border-bottom:1px solid var(--garis)}
  .tombol{grid-column:1/-1}
  .tombol button{flex:1;padding:16px 0}
  .tombol a{padding:16px 20px}
  .kpi{grid-template-columns:repeat(2,minmax(0,1fr))}
  .kpi div{border-bottom:1px solid var(--garis);padding-left:0}
  .kpi div:nth-child(even){padding-left:18px;border-right:0}
  .dua-kolom{grid-template-columns:minmax(0,1fr)}
  .judul-bagian p{display:none}
}
@media (prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
</style>
<script src="assets/chart.js"></script>
</head>
<body>
<div class="lembar">

<header>
  <div class="kepala-atas">
    <span>Business Intelligence · Kelompok 8 · Kelas A1</span>
    <span class="kanan">Sumber BNPB/DIBI, 1815–2014</span>
  </div>
  <h1>Register bencana <em>Indonesia</em></h1>
  <div class="angka-raksasa">
    <span class="nilai"><?= fmt($kpi['events']) ?></span>
    <p>kejadian tercatat pada hasil saringan ini, dari <strong>17.878 kejadian</strong> dalam dataset bersih. Nilai dampak 0 dapat berarti tidak tercatat pada sumbernya.</p>
  </div>
</header>

<form class="saring" method="get" onsubmit="tombolProgres(this)">
  <label><span>Jenis bencana</span>
    <select name="event">
      <option value="">Semua jenis</option>
      <?php foreach ($events as $e): ?>
        <option value="<?= htmlspecialchars($e) ?>" <?= $fEvent === $e ? 'selected' : '' ?>><?= htmlspecialchars($e) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><span>Provinsi</span>
    <select name="provinsi">
      <option value="">Semua provinsi</option>
      <?php foreach ($provinces as $p): ?>
        <option value="<?= htmlspecialchars($p) ?>" <?= $fProv === $p ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><span>Tahun dari</span>
    <input type="number" name="dari" value="<?= htmlspecialchars($fFrom) ?>" placeholder="1815">
  </label>
  <label><span>Tahun sampai</span>
    <input type="number" name="sampai" value="<?= htmlspecialchars($fTo) ?>" placeholder="2014">
  </label>
  <div class="tombol">
    <button type="submit">Saring</button>
    <a href="index.php">Atur ulang</a>
  </div>
</form>

<p class="ringkasan" role="status">
  Menampilkan <?= fmt($kpi['events']) ?> kejadian
  <?= $fEvent !== '' ? 'jenis ' . htmlspecialchars($fEvent) : '' ?>
  <?= $fProv !== '' ? 'di ' . htmlspecialchars($fProv) : '' ?>
  <?= ($fFrom !== '' || $fTo !== '') ? 'tahun ' . htmlspecialchars($fFrom ?: '1815') . '–' . htmlspecialchars($fTo ?: '2014') : '' ?>.
  <?php if ($perEvent): $terbanyak = array_key_first($perEvent); ?>
    Jenis terbanyak pada hasil ini: <strong><?= htmlspecialchars($terbanyak) ?></strong> (<?= fmt($perEvent[$terbanyak]) ?> kejadian).
  <?php endif; ?>
</p>

<div class="kpi">
  <div><div class="nilai"><?= fmt($kpi['events']) ?></div><div class="label">total kejadian</div></div>
  <div class="sorot"><div class="nilai"><?= fmt($kpi['deaths']) ?></div><div class="label">meninggal</div></div>
  <div><div class="nilai"><?= fmt($kpi['injured']) ?></div><div class="label">luka-luka</div></div>
  <div><div class="nilai"><?= fmt($kpi['affected']) ?></div><div class="label">terdampak</div></div>
  <div><div class="nilai"><?= fmt($kpi['houses']) ?></div><div class="label">rumah rusak atau hancur</div></div>
</div>

<section>
  <div class="judul-bagian"><span class="nomor">01</span><h2>Tren per tahun</h2><p>garis kapur, tanpa titik</p></div>
  <div class="kanvas"><canvas id="chartYear" height="110"></canvas></div>
</section>

<div class="dua-kolom">
  <section>
    <div class="judul-bagian"><span class="nomor">02</span><h2>Per jenis bencana</h2></div>
    <div class="kanvas"><canvas id="chartEvent" height="300"></canvas></div>
  </section>
  <section>
    <div class="judul-bagian"><span class="nomor">03</span><h2>Sepuluh provinsi terbanyak</h2></div>
    <div class="kanvas"><canvas id="chartProv" height="300"></canvas></div>
  </section>
</div>

<section>
  <div class="judul-bagian"><span class="nomor">04</span><h2>Korban jiwa terbesar</h2><p>sepuluh kejadian, sesuai saringan</p></div>
  <div class="tabel-bungkus">
  <table>
    <thead>
      <tr><th>Tanggal</th><th>Jenis</th><th>Provinsi</th><th>Kab/Kota</th>
      <th class="angka">Meninggal</th><th class="angka">Luka</th><th class="angka">Terdampak</th></tr>
    </thead>
    <tbody>
    <?php foreach ($top as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['date_ymd']) ?></td>
        <td><?= htmlspecialchars($r['event']) ?></td>
        <td><?= htmlspecialchars($r['province']) ?></td>
        <td><?= htmlspecialchars($r['district'] ?? '') ?></td>
        <td class="angka utama"><?= fmt($r['deaths']) ?></td>
        <td class="angka"><?= fmt($r['injured']) ?></td>
        <td class="angka"><?= fmt($r['affected']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$top): ?>
      <tr><td colspan="7" class="kosong">Tidak ada kejadian yang cocok dengan saringan ini. Coba longgarkan rentang tahunnya.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>
</section>

<footer>
  <span>Sumber data BNPB/DIBI, dataset sesudah pembersihan 17.878 baris dan 26 kolom. Berjalan offline dari SQLite lokal.</span>
  <span class="tanda">Kelompok 8</span>
</footer>

</div>
<script>
// Mengubah tombol Saring menjadi penanda proses saat saringan dikirim.
function tombolProgres(form) {
  const tombol = form.querySelector('button[type="submit"]');
  if (tombol) { tombol.disabled = true; tombol.textContent = 'Menyaring...'; }
}
Chart.defaults.color = '#a8ad9c';
Chart.defaults.borderColor = 'rgba(69,78,64,.45)';
Chart.defaults.font.family = '"Instrument Serif", Georgia, serif';
Chart.defaults.font.size = 15;
const perYear  = <?= json_encode($perYear) ?>;
const perEvent = <?= json_encode($perEvent) ?>;
const topProv  = <?= json_encode($topProv) ?>;

// Palet planet pikiran diperluas seperlunya untuk kategori, tetap satu rumpun.
const palet = ['#d8e04a','#c47b4a','#e2ee5e','#8a9a5b','#a9714b','#5c6b4c','#e8e3c8','#7d8c6f','#b98a5e','#454e40','#cfd86a','#96684a','#6f7f5e','#d9c9a3','#55624e','#a8ad9c','#c9b458','#7a5c40','#93a267','#3c463a'];

new Chart(document.getElementById('chartYear'), {
  type: 'line',
  data: { labels: Object.keys(perYear),
    datasets: [{ label: 'Kejadian', data: Object.values(perYear), borderColor: '#d8e04a', backgroundColor: 'rgba(216,224,74,.10)', fill: true, tension: .25, pointRadius: 0, borderWidth: 2 }] },
  options: { responsive: true, plugins: { legend: { display: false } },
    scales: { x: { ticks: { maxTicksLimit: 14 }, grid: { display: false } }, y: { grid: { color: 'rgba(69,78,64,.30)' } } } }
});
new Chart(document.getElementById('chartEvent'), {
  type: 'doughnut',
  data: { labels: Object.keys(perEvent),
    datasets: [{ data: Object.values(perEvent), backgroundColor: palet, borderColor: '#0a0f0b', borderWidth: 2 }] },
  options: { responsive: true, cutout: '58%',
    plugins: { legend: { position: 'right', labels: { boxWidth: 10, boxHeight: 10, font: { size: 14 } } } } }
});
new Chart(document.getElementById('chartProv'), {
  type: 'bar',
  data: { labels: Object.keys(topProv),
    datasets: [{ label: 'Kejadian', data: Object.values(topProv), backgroundColor: '#c47b4a', hoverBackgroundColor: '#d8e04a' }] },
  options: { indexAxis: 'y', responsive: true, plugins: { legend: { display: false } },
    scales: { x: { grid: { color: 'rgba(69,78,64,.30)' } }, y: { grid: { display: false } } } }
});
</script>
</body>
</html>
