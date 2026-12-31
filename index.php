<?php
// Dasbor Bencana Indonesia — PHP + CSS sendiri + Chart.js lokal.
// Hitungan dikerjakan mesin Rust (rust-hitung/) bila binary-nya ada;
// bila tidak ada, PHP menghitung sendiri dari SQLite bencana.db (fallback).
// Hasil kedua mesin sama persis, jadi dasbor jalan seperti semula di mana pun.

// Peta provinsi dataset ke pulau/kepulauannya, sama dengan mesin Rust.
const PULAU_PROVINSI = [
    'Sumatera' => ['PEMERINTAH ACEH','SUMATERA UTARA','SUMATERA BARAT','RIAU','KEPULAUAN RIAU','JAMBI','SUMATERA SELATAN','BENGKULU','LAMPUNG','BANGKA-BELITUNG'],
    'Jawa' => ['BANTEN','DKI JAKARTA','JAWA BARAT','JAWA TENGAH','DI YOGYAKARTA','JAWA TIMUR'],
    'Kalimantan' => ['KALIMANTAN BARAT','KALIMANTAN TENGAH','KALIMANTAN SELATAN','KALIMANTAN TIMUR','KALIMANTAN UTARA'],
    'Sulawesi' => ['SULAWESI UTARA','GORONTALO','SULAWESI TENGAH','SULAWESI BARAT','SULAWESI SELATAN','SULAWESI TENGGARA'],
    'Bali-Nusa Tenggara' => ['BALI','NUSA TENGGARA BARAT','NUSA TENGGARA TIMUR'],
    'Maluku' => ['MALUKU','MALUKU UTARA'],
    'Papua' => ['PAPUA BARAT','PAPUA'],
];

// Mencari binary Rust di lokasi yang dikenal; null bila tidak ditemukan.
function cari_binary_rust() {
    $env = getenv('BI_RUST_BIN');
    $calon = array_filter([
        $env ?: null,
        __DIR__ . '/bi-hitung.exe',
        __DIR__ . '/bi-hitung',
        __DIR__ . '/rust-hitung/target/release/bi-hitung.exe',
        __DIR__ . '/rust-hitung/target/release/bi-hitung',
    ]);
    foreach ($calon as $path) {
        if (is_file($path)) return $path;
    }
    return null;
}

// Menjalankan mesin Rust untuk saringan ini; null bila gagal di titik mana pun.
function hitung_dengan_rust($fEvent, $fProv, $fPulau, $fKab, $fFrom, $fTo) {
    $bin = cari_binary_rust();
    $csv = __DIR__ . '/data.csv';
    if ($bin === null || !is_file($csv) || !function_exists('exec')) return null;
    $perintah = escapeshellarg($bin) . ' ' . escapeshellarg($csv);
    if ($fEvent !== '') $perintah .= ' --event ' . escapeshellarg($fEvent);
    if ($fProv !== '')  $perintah .= ' --provinsi ' . escapeshellarg($fProv);
    if ($fPulau !== '') $perintah .= ' --pulau ' . escapeshellarg($fPulau);
    if ($fKab !== '')   $perintah .= ' --kabkota ' . escapeshellarg($fKab);
    if ($fFrom !== '')  $perintah .= ' --dari ' . escapeshellarg((string)(int)$fFrom);
    if ($fTo !== '')    $perintah .= ' --sampai ' . escapeshellarg((string)(int)$fTo);
    $keluaran = [];
    $kode = 1;
    exec($perintah . ' 2>/dev/null', $keluaran, $kode);
    if ($kode !== 0 || !$keluaran) return null;
    $data = json_decode(implode("\n", $keluaran), true);
    if (!is_array($data) || !isset($data['kpi'], $data['perYear'], $data['perEvent'], $data['topProv'], $data['perProv'], $data['districts'], $data['top'], $data['kualitas'])) return null;
    $data['mesin'] = 'Rust';
    return $data;
}

// Menjalankan query berparameter dan mengembalikan statement-nya.
function q($pdo, $sql, $params) {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st;
}

// Menghitung semua angka dasbor dengan SQL SQLite (fallback tanpa Rust).
function hitung_dengan_php($fEvent, $fProv, $fPulau, $fKab, $fFrom, $fTo) {
    $dbFile = __DIR__ . '/bencana.db';
    if (!file_exists($dbFile)) {
        die('Database bencana.db belum ada. Jalankan dulu: php import_csv.php');
    }
    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $events = $pdo->query('SELECT DISTINCT event FROM bencana ORDER BY event')->fetchAll(PDO::FETCH_COLUMN);
    $provinces = $pdo->query('SELECT DISTINCT province FROM bencana ORDER BY province')->fetchAll(PDO::FETCH_COLUMN);

    $where = [];
    $params = [];
    if ($fEvent !== '') { $where[] = 'event = ?';    $params[] = $fEvent; }
    if ($fProv !== '')  { $where[] = 'province = ?'; $params[] = $fProv; }
    if ($fPulau !== '' && isset(PULAU_PROVINSI[$fPulau])) {
        $where[] = 'province IN (' . implode(',', array_fill(0, count(PULAU_PROVINSI[$fPulau]), '?')) . ')';
        $params = array_merge($params, PULAU_PROVINSI[$fPulau]);
    }
    if ($fKab !== '')   { $where[] = 'code_district = ?'; $params[] = $fKab; }
    if ($fFrom !== '')  { $where[] = 'tahun >= ?';   $params[] = (int)$fFrom; }
    if ($fTo !== '')    { $where[] = 'tahun <= ?';   $params[] = (int)$fTo; }
    $w = $where ? (' WHERE ' . implode(' AND ', $where)) : '';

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
    foreach (q($pdo, "SELECT event, COUNT(*) AS c FROM bencana$w GROUP BY event ORDER BY c DESC, event", $params) as $r) {
        $perEvent[$r['event']] = (int)$r['c'];
    }
    $topProv = [];
    foreach (q($pdo, "SELECT province, COUNT(*) AS c FROM bencana$w GROUP BY province ORDER BY c DESC, province LIMIT 10", $params) as $r) {
        $topProv[$r['province']] = (int)$r['c'];
    }
    $perProv = [];
    foreach (q($pdo, "SELECT province, COUNT(*) AS c FROM bencana$w GROUP BY province ORDER BY c DESC, province", $params) as $r) {
        $perProv[$r['province']] = (int)$r['c'];
    }
    // Daftar kab/kota seluruh dataset untuk pilihan peta: [kode, nama, provinsi, jumlah].
    $districts = [];
    foreach ($pdo->query("SELECT code_district, district, province, COUNT(*) AS c FROM bencana
        WHERE code_district IS NOT NULL AND code_district <> '' AND district IS NOT NULL AND district <> ''
        GROUP BY code_district ORDER BY province, district") as $r) {
        $districts[] = [$r['code_district'], $r['district'], $r['province'], (int)$r['c']];
    }
    $top = q($pdo, "SELECT date_ymd, event, province, district, deaths, injured, affected
        FROM bencana$w ORDER BY deaths DESC, date_ymd, event LIMIT 10", $params)->fetchAll(PDO::FETCH_ASSOC);

    // Statistik kualitas data atas seluruh dataset, sama dengan keluaran Rust.
    $k = $pdo->query("SELECT COUNT(*) AS total, MIN(tahun) AS tahun_min, MAX(tahun) AS tahun_max,
        COUNT(DISTINCT tahun) AS tahun_unik,
        SUM(CASE WHEN district IS NULL OR district = '' THEN 1 ELSE 0 END) AS kosong_district,
        SUM(CASE WHEN comments IS NULL OR comments = '' THEN 1 ELSE 0 END) AS kosong_comments,
        SUM(CASE WHEN source IS NULL OR source = '' THEN 1 ELSE 0 END) AS kosong_source,
        SUM(CASE WHEN deaths = 0 AND injured = 0 AND affected = 0 THEN 1 ELSE 0 END) AS dampak_nol
        FROM bencana")->fetch(PDO::FETCH_ASSOC);
    $duplikat = (int)$pdo->query('SELECT COUNT(*) FROM (SELECT serial FROM bencana GROUP BY serial HAVING COUNT(*) > 1)')->fetchColumn();
    $kualitas = ['total' => (int)$k['total'], 'kolom' => 26, 'tahun_min' => (int)$k['tahun_min'],
        'tahun_max' => (int)$k['tahun_max'], 'tahun_unik' => (int)$k['tahun_unik'],
        'kosong_district' => (int)$k['kosong_district'], 'kosong_comments' => (int)$k['kosong_comments'],
        'kosong_source' => (int)$k['kosong_source'], 'dampak_nol' => (int)$k['dampak_nol'],
        'duplikat_serial' => $duplikat];

    return ['mesin' => 'PHP (fallback)', 'events' => $events, 'provinces' => $provinces,
            'kpi' => $kpi, 'perYear' => $perYear, 'perEvent' => $perEvent,
            'topProv' => $topProv, 'perProv' => $perProv, 'districts' => $districts,
            'top' => $top, 'kualitas' => $kualitas];
}

// Memformat angka dengan pemisah ribuan gaya Indonesia.
function fmt($n) { return number_format($n, 0, ',', '.'); }

// Memformat persen satu desimal gaya Indonesia.
function persen($pembilang, $penyebut) {
    if (!$penyebut) return '0,0%';
    return number_format($pembilang / $penyebut * 100, 1, ',', '.') . '%';
}

// Filter dari form (GET), lalu hitung: Rust dulu, PHP/SQLite bila Rust absen.
$fEvent = $_GET['event'] ?? '';
$fProv  = $_GET['provinsi'] ?? '';
$fPulau = $_GET['pulau'] ?? '';
if (!isset(PULAU_PROVINSI[$fPulau])) $fPulau = '';
$fKab   = preg_replace('/[^0-9]/', '', $_GET['kabkota'] ?? '');
$fFrom  = $_GET['dari'] ?? '';
$fTo    = $_GET['sampai'] ?? '';

$hasil = hitung_dengan_rust($fEvent, $fProv, $fPulau, $fKab, $fFrom, $fTo)
    ?? hitung_dengan_php($fEvent, $fProv, $fPulau, $fKab, $fFrom, $fTo);
$mesin = $hasil['mesin'];
$events = $hasil['events'];
$provinces = $hasil['provinces'];
$kpi = $hasil['kpi'];
$perYear = $hasil['perYear'];
$perEvent = $hasil['perEvent'];
$topProv = $hasil['topProv'];
$perProv = $hasil['perProv'];
$districts = $hasil['districts'];
// Nama kab/kota terpilih dicari dari daftar, untuk ringkasan dan label pin.
$namaKab = '';
foreach ($districts as $d) { if ($d[0] === $fKab) { $namaKab = $d[1]; break; } }
$top = $hasil['top'];
$kualitas = $hasil['kualitas'];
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
form.saring{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:0;border-top:1px solid var(--garis);border-bottom:1px solid var(--garis)}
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

.definisi{color:var(--redup);font-size:16px;margin:10px 0 0;max-width:90ch}
.definisi strong{color:var(--putih-hangat);font-weight:400}
.pipeline{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));border-top:1px solid var(--garis-terang)}
.pipeline div{padding:16px 16px 18px 0;border-right:1px solid var(--garis)}
.pipeline div+div{padding-left:16px}
.pipeline div:last-child{border-right:0}
.pipeline .langkah{color:var(--tembaga);font-size:16px}
.pipeline .nama{font-size:22px;line-height:1.15;margin:2px 0 4px}
.pipeline p{margin:0;color:var(--redup);font-size:16px}
.kualitas{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 clamp(24px,4vw,64px)}
.baris-kualitas{padding:13px 0;border-bottom:1px solid var(--garis)}
.baris-kualitas .atas{display:flex;justify-content:space-between;gap:16px}
.baris-kualitas .nilai{color:var(--kapur)}
.baris-kualitas .catatan{color:var(--redup);font-size:16px}
.meter{height:5px;background:var(--obsidian-3);margin-top:8px}
.meter i{display:block;height:100%;background:var(--kapur)}
.meter i.tembaga{background:var(--tembaga)}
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
  .pipeline{grid-template-columns:minmax(0,1fr)}
  .pipeline div{border-right:0;border-bottom:1px solid var(--garis);padding-left:0}
  .kualitas{grid-template-columns:minmax(0,1fr)}
  .judul-bagian p{display:none}
}

/* Vision UI Dashboard (Figma Community) sebagai acuan tata letak: sidebar kaca,
   kartu gradien membulat, navbar melayang. Warna diganti palet planet pikiran Mio. */
:root{--kaca:rgba(242,239,228,.055);--kaca-kuat:rgba(242,239,228,.09);--radius:20px;
  --bayang:0 20px 45px rgba(0,0,0,.38);--sans:"Onest",system-ui,-apple-system,"Segoe UI",sans-serif}
body{font-family:var(--sans);font-size:16px;background:
  radial-gradient(900px 520px at 88% -10%,rgba(216,224,74,.20),transparent 60%),
  radial-gradient(760px 520px at -12% 32%,rgba(196,123,74,.16),transparent 60%),
  linear-gradient(160deg,#0d130d,var(--obsidian) 55%,#080c08);background-attachment:fixed}
h1,h2,.angka-raksasa .nilai,.kpi .nilai,.pipeline .nama{font-family:var(--font)}
.lembar{max-width:1440px;display:grid;grid-template-columns:264px minmax(0,1fr);gap:26px;padding:26px clamp(16px,3vw,36px) 40px}
.sidebar{position:sticky;top:26px;height:calc(100vh - 52px);display:flex;flex-direction:column;gap:26px;
  background:linear-gradient(165deg,var(--kaca-kuat),var(--kaca));border:1px solid var(--garis);
  border-radius:24px;padding:26px 20px;backdrop-filter:blur(18px);box-shadow:var(--bayang)}
.logo{display:flex;gap:12px;align-items:center}
.logo-mark{display:grid;place-items:center;width:46px;height:46px;border-radius:14px;flex:none;
  background:linear-gradient(135deg,var(--lime),var(--kapur) 55%,var(--tembaga));color:var(--obsidian);font-weight:800}
.logo strong{display:block;font-size:16px;line-height:1.2}.logo small{color:var(--redup);font-size:13px}
.sidebar nav{display:grid;gap:6px}
.sidebar nav a{color:var(--redup);text-decoration:none;padding:12px 14px;border-radius:14px;font-size:15px;transition:.18s}
.sidebar nav a:hover{color:var(--putih-hangat);background:var(--kaca-kuat)}
.sidebar nav a.aktif{color:var(--obsidian);font-weight:700;background:linear-gradient(120deg,var(--lime),var(--kapur));box-shadow:0 10px 24px rgba(216,224,74,.25)}
.sidebar-kartu{margin-top:auto;border-radius:18px;padding:18px;color:var(--obsidian);
  background:linear-gradient(140deg,var(--lime),var(--kapur) 58%,var(--tembaga))}
.sidebar-kartu span{font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.06em}
.sidebar-kartu strong{display:block;font-size:24px;margin:2px 0 6px}
.sidebar-kartu p{margin:0;font-size:14px;line-height:1.45}
.utama{min-width:0}
header{border:0;padding:8px 4px 0}
.kepala-atas{font-size:14px}
h1{font-size:clamp(42px,5.6vw,76px)}
.angka-raksasa .nilai{font-size:clamp(68px,9vw,132px);background:linear-gradient(100deg,var(--lime),var(--kapur) 60%,var(--tembaga));
  -webkit-background-clip:text;background-clip:text;color:transparent}
.angka-raksasa p{font-size:17px}
form.saring{gap:14px;border:1px solid var(--garis);border-radius:var(--radius);padding:16px;
  background:linear-gradient(160deg,var(--kaca-kuat),var(--kaca));backdrop-filter:blur(16px);box-shadow:var(--bayang)}
form.saring label{border:0;padding:0}
form.saring label span{font-size:13px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
form.saring select,form.saring input{font-family:var(--sans);font-size:16px;background:rgba(10,15,11,.55);
  border:1px solid var(--garis);border-radius:12px;padding:11px 12px}
form.saring select:hover,form.saring input:hover{border-color:var(--garis-terang)}
.tombol{gap:10px;align-items:center}
.tombol button{border-radius:12px;padding:12px 26px;font-family:var(--sans);font-size:16px;font-weight:700;
  background:linear-gradient(120deg,var(--lime),var(--kapur));box-shadow:0 10px 24px rgba(216,224,74,.22)}
.tombol a{border:1px solid var(--garis);border-radius:12px;padding:11px 16px}
.ringkasan{font-size:16px}
.kpi{gap:16px;border:0;margin-top:20px}
.kpi>div,.kpi>div+div{padding:20px;border:1px solid var(--garis);border-radius:var(--radius);
  background:linear-gradient(160deg,var(--kaca-kuat),var(--kaca));backdrop-filter:blur(16px);box-shadow:var(--bayang)}
.kpi .sorot{background:linear-gradient(150deg,rgba(196,123,74,.34),rgba(196,123,74,.10))}
.kpi .label{font-size:14px}
section{margin-top:22px;padding:24px;border:1px solid var(--garis);border-radius:24px;
  background:linear-gradient(165deg,var(--kaca-kuat),var(--kaca));backdrop-filter:blur(16px);box-shadow:var(--bayang)}
.dua-kolom{margin-top:22px;gap:22px}
.dua-kolom>section{margin-top:0}
.judul-bagian{border-bottom-color:var(--garis)}
.judul-bagian .nomor{display:grid;place-items:center;width:38px;height:38px;border-radius:12px;flex:none;
  background:linear-gradient(135deg,var(--lime),var(--tembaga));color:var(--obsidian);font-weight:800;font-size:15px}
.judul-bagian p{font-size:14px}
.pipeline{gap:14px;border:0}
.pipeline>div,.pipeline>div+div{padding:18px;border:1px solid var(--garis);border-radius:18px;background:rgba(10,15,11,.38)}
.pipeline .langkah{font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.pipeline p{font-size:14px}
.baris-kualitas{border-bottom-color:var(--garis)}
.baris-kualitas .catatan{font-size:14px}
.meter{height:8px;border-radius:99px;overflow:hidden}
.meter i{border-radius:99px;background:linear-gradient(90deg,var(--kapur),var(--lime))}
.meter i.tembaga{background:linear-gradient(90deg,var(--tembaga),var(--kapur))}
.tabel-bungkus{border:1px solid var(--garis);border-radius:18px;padding:6px 18px;background:rgba(10,15,11,.32)}
table{font-size:16px}th{font-size:14px}
footer{border-top-color:var(--garis);font-size:14px}
@media (max-width:980px){
  .lembar{grid-template-columns:minmax(0,1fr);padding-top:16px}
  .sidebar{position:static;height:auto;padding:18px}
  .sidebar nav{display:flex;overflow-x:auto;padding-bottom:4px}
  .sidebar nav a{white-space:nowrap}
  .sidebar-kartu{display:none}
  .kpi{grid-template-columns:repeat(2,minmax(0,1fr))}
  .kpi div:nth-child(even){padding-left:20px}
  section{padding:18px}
}
@media (max-width:560px){.kpi{grid-template-columns:minmax(0,1fr)}}


/* Satu dashboard utuh: Vision UI (sidebar kaca lengket, kartu gradien membulat)
   + ZoomCharts (tab Top 10, KPI beraksen atas, cross-filter klik grafik/peta,
   judul dinamis, reset) + senior data engineer (pipeline, kualitas, lineage).
   Peta asli Indonesia. Warna planet pikiran Mio. */
.tab-zoom{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:16px 0 4px}
.tab-zoom a{padding:9px 18px;border:1px solid var(--garis);border-radius:99px;color:var(--redup);text-decoration:none;font-size:15px;background:var(--kaca)}
.tab-zoom a:hover,.tab-zoom a.aktif{background:linear-gradient(120deg,var(--lime),var(--kapur));color:var(--obsidian);font-weight:700}
.tab-zoom .petunjuk{margin-left:auto;color:var(--tembaga);font-size:14px;font-weight:700}
.kpi>div{position:relative;overflow:hidden}
.kpi>div::before{content:"";position:absolute;inset:0 0 auto;height:5px;background:var(--putih-hangat)}
.kpi>div:first-child::before{background:var(--kapur)}
.kpi>div.sorot::before{background:var(--tembaga)}
.bubble-bungkus{display:flex;flex-wrap:wrap;gap:18px;align-items:flex-end;justify-content:center;padding:18px 6px 6px}
.bubble{display:grid;place-items:center;border-radius:50%;text-decoration:none;color:var(--putih-hangat);
  border:3px solid var(--kapur);background:rgba(216,224,74,.16);text-align:center;transition:transform .15s ease}
.bubble:hover{transform:scale(1.06);background:rgba(216,224,74,.30)}
.bubble.tembaga{border-color:var(--tembaga);background:rgba(196,123,74,.18)}
.bubble small{display:block;color:var(--redup);font-size:12px}
.bubble strong{font-size:15px;line-height:1.15;padding:0 10px}
canvas{cursor:pointer}
.peta-bungkus{position:relative;border:1px solid var(--garis);border-radius:18px;background:radial-gradient(700px 320px at 50% 0%,rgba(216,224,74,.10),transparent 65%),rgba(10,15,11,.45);padding:10px}
.peta-bungkus svg{display:block;width:100%;height:auto}
.wilayah{stroke:var(--kapur);stroke-width:.8;cursor:pointer;transition:fill .15s ease}
.wilayah:hover{fill:rgba(226,238,94,.55)}
.wilayah.terpilih{stroke:var(--lime);stroke-width:2.2}
.wilayah.pulau-terpilih{stroke:var(--tembaga);stroke-width:1.4}
.label-pulau{fill:var(--redup);font-size:15px;font-weight:700;letter-spacing:.08em;pointer-events:none}
.titik-prov{fill:var(--kapur);stroke:var(--obsidian);stroke-width:1.6;cursor:pointer}
.titik-prov:hover{fill:var(--lime)}
.titik-prov.terpilih{fill:var(--lime);stroke:var(--putih-hangat);stroke-width:2.4}
.pin-kab{fill:var(--tembaga);stroke:var(--putih-hangat);stroke-width:2.4}
.pin-halo{fill:none;stroke:var(--tembaga);stroke-width:2;opacity:.8}
.label-pin{fill:var(--putih-hangat);font-size:17px;font-weight:800;paint-order:stroke;stroke:var(--obsidian);stroke-width:4px;pointer-events:none}
.peta-kaki{display:flex;gap:16px;flex-wrap:wrap;justify-content:space-between;color:var(--redup);font-size:14px;margin-top:10px}
.peta-kaki strong{color:var(--kapur)}
@media (max-width:980px){.sidebar-kartu{margin-left:0}.tab-zoom .petunjuk{margin-left:0}}

@media (prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}
</style>
<script src="assets/chart.js"></script>
<script src="assets/peta-indonesia.js"></script>
</head>
<body>
<div class="lembar">
<aside class="sidebar" aria-label="Navigasi dasbor">
  <div class="logo"><span class="logo-mark">BI</span><div><strong>Register Bencana</strong><small>Kelompok 8 · Kelas A1</small></div></div>
  <nav>
    <a class="aktif" href="#atas">Ringkasan</a>
    <a href="#sebaran">Peta Indonesia</a>
    <a href="#tren">Tren per tahun</a>
    <a href="#jenis">Jenis &amp; provinsi</a>
    <a href="#pipeline">Pipeline data</a>
    <a href="#kualitas">Kualitas &amp; lineage</a>
    <a href="#korban">Korban jiwa</a>
  </nav>
  <div class="sidebar-kartu"><span>Mesin hitung</span><strong><?= htmlspecialchars($mesin) ?></strong><p>Rust menghitung agregasi, PHP/SQLite jadi cadangan otomatis.</p></div>
</aside>
<main class="utama" id="atas">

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
<nav class="tab-zoom" aria-label="Tab ringkasan">
  <a class="aktif" href="#sebaran">Top 10 Provinsi</a>
  <a href="#jenis">Per Jenis</a>
  <a href="#korban">Korban Jiwa</a>
  <a href="index.php">↺ Atur ulang semua</a>
  <span class="petunjuk">Klik grafik = saring semua panel</span>
</nav>

<form class="saring" method="get" onsubmit="tombolProgres(this)">
  <label><span>Jenis bencana</span>
    <select name="event">
      <option value="">Semua jenis</option>
      <?php foreach ($events as $e): ?>
        <option value="<?= htmlspecialchars($e) ?>" <?= $fEvent === $e ? 'selected' : '' ?>><?= htmlspecialchars($e) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><span>Pulau</span>
    <select name="pulau" onchange="gantiPulau(this)">
      <option value="">Semua pulau</option>
      <?php foreach (array_keys(PULAU_PROVINSI) as $pulau): ?>
        <option value="<?= htmlspecialchars($pulau) ?>" <?= $fPulau === $pulau ? 'selected' : '' ?>><?= htmlspecialchars($pulau) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><span>Provinsi</span>
    <select name="provinsi" onchange="gantiProvinsi(this)">
      <option value="">Semua provinsi</option>
      <?php foreach ($provinces as $p): ?>
        <option value="<?= htmlspecialchars($p) ?>" <?= $fProv === $p ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <label><span>Kab/Kota</span>
    <select name="kabkota" onchange="gantiKabKota(this)">
      <option value="">Semua kab/kota</option>
      <?php $provTerakhir = ''; foreach ($districts as $d):
        if ($fProv !== '' && $d[2] !== $fProv) continue;
        if ($fPulau !== '' && !in_array($d[2], PULAU_PROVINSI[$fPulau], true)) continue;
        if ($d[2] !== $provTerakhir) { if ($provTerakhir !== '') echo '</optgroup>'; $provTerakhir = $d[2]; ?>
        <optgroup label="<?= htmlspecialchars($d[2]) ?>">
      <?php } ?>
        <option value="<?= htmlspecialchars($d[0]) ?>" data-provinsi="<?= htmlspecialchars($d[2]) ?>" <?= $fKab === $d[0] ? 'selected' : '' ?>><?= htmlspecialchars($d[1]) ?> (<?= fmt($d[3]) ?>)</option>
      <?php endforeach; if ($provTerakhir !== '') echo '</optgroup>'; ?>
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
  <?= $namaKab !== '' ? 'di ' . htmlspecialchars($namaKab) : ($fProv !== '' ? 'di ' . htmlspecialchars($fProv) : ($fPulau !== '' ? 'di Pulau ' . htmlspecialchars($fPulau) : '')) ?>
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
<p class="definisi">Definisi KPI, dihitung dari hasil saringan di atas: <strong>total kejadian</strong> = jumlah baris kejadian; <strong>meninggal</strong>, <strong>luka-luka</strong>, dan <strong>terdampak</strong> = jumlah kolom dampak sumber; <strong>rumah rusak atau hancur</strong> = rumah hancur ditambah rumah rusak. Nilai dampak 0 pada sumber dapat berarti tidak tercatat, jadi KPI dampak adalah batas bawah, bukan angka pasti.</p>

<section id="tren">
  <div class="judul-bagian"><span class="nomor">01</span><h2>Tren per tahun</h2><p>garis kapur, tanpa titik</p></div>
  <div class="kanvas"><canvas id="chartYear" height="110"></canvas></div>
</section>

<section id="sebaran">
  <div class="judul-bagian"><span class="nomor">◎</span><h2>Peta asli Indonesia</h2><p>klik wilayah provinsi untuk menyaring · warna wilayah = jumlah kejadian</p></div>
  <div class="peta-bungkus">
    <svg id="petaIndonesia" viewBox="0 0 1000 383" role="img" aria-label="Peta Indonesia dengan titik provinsi"></svg>
    <div class="peta-kaki">
      <span id="petaStatus">Menampilkan seluruh Indonesia.</span>
      <span>Pin <strong>kuning kapur</strong> = provinsi · pin <strong style="color:var(--tembaga)">tembaga</strong> = kab/kota terpilih</span>
    </div>
  </div>
  <p class="definisi">Bentuk wilayah memakai batas 38 provinsi sebenarnya (GeoJSON batas provinsi, disederhanakan ringan agar ringan dibuka); provinsi baru di Papua digabung ke nama provinsi pada dataset 1815–2014. Titik kab/kota memakai koordinat kode wilayah (dataset terbuka 514 kab/kota). Memilih pulau, provinsi, atau kab/kota langsung memindahkan pin, mendekatkan peta, dan menyaring semua panel.</p>
</section>

<div class="dua-kolom" id="jenis">
  <section>
    <div class="judul-bagian"><span class="nomor">02</span><h2>Per jenis bencana</h2></div>
    <div class="kanvas"><canvas id="chartEvent" height="300"></canvas></div>
  </section>
  <section>
    <div class="judul-bagian"><span class="nomor">03</span><h2>Sepuluh provinsi terbanyak</h2></div>
    <div class="kanvas"><canvas id="chartProv" height="300"></canvas></div>
  </section>
</div>


<section id="pipeline">
  <div class="judul-bagian"><span class="nomor">04</span><h2>Pipeline data</h2><p>dari sumber sampai dasbor</p></div>
  <div class="pipeline">
    <div><span class="langkah">Tahap 1 · Sumber</span><div class="nama">BNPB / DIBI</div><p>Data Informasi Bencana Indonesia, catatan kejadian <?= fmt($kualitas['tahun_min']) ?>–<?= fmt($kualitas['tahun_max']) ?>.</p></div>
    <div><span class="langkah">Tahap 2 · Pembersihan</span><div class="nama">34 → 26 kolom</div><p>Kolom kosong dan bermasalah dibuang; jumlah baris tetap <?= fmt($kualitas['total']) ?>.</p></div>
    <div><span class="langkah">Tahap 3 · Dataset bersih</span><div class="nama">data.csv</div><p><?= fmt($kualitas['total']) ?> baris, <?= fmt($kualitas['kolom']) ?> kolom, satu baris satu kejadian.</p></div>
    <div><span class="langkah">Tahap 4 · Penyimpanan &amp; hitung</span><div class="nama">SQLite + Rust</div><p>import_csv.php membangun tabel bencana; agregasi dihitung mesin <?= htmlspecialchars($mesin) ?>, fallback PHP/SQLite.</p></div>
    <div><span class="langkah">Tahap 5 · Penyajian</span><div class="nama">Dasbor ini</div><p>KPI, tren, sebaran, dan tabel dihitung ulang setiap saringan berubah. Berjalan offline.</p></div>
  </div>
  <p class="definisi">Catatan jujur: belum ada data warehouse. Penyimpanannya satu tabel bersih bernama <strong>bencana</strong>, bukan skema bintang; analisisnya deskriptif, tanpa prediksi.</p>
</section>

<section id="kualitas">
  <div class="judul-bagian"><span class="nomor">05</span><h2>Kualitas data &amp; lineage</h2><p>seluruh dataset, tanpa saringan</p></div>
  <div class="kualitas">
    <div class="baris-kualitas"><div class="atas"><span>Kelengkapan kab/kota</span><span class="nilai"><?= persen($kualitas['total'] - $kualitas['kosong_district'], $kualitas['total']) ?></span></div><div class="meter"><i style="width:<?= number_format(($kualitas['total'] - $kualitas['kosong_district']) / max($kualitas['total'],1) * 100, 1, '.', '') ?>%"></i></div><span class="catatan"><?= fmt($kualitas['kosong_district']) ?> baris tanpa kab/kota</span></div>
    <div class="baris-kualitas"><div class="atas"><span>Kelengkapan sumber rujukan</span><span class="nilai"><?= persen($kualitas['total'] - $kualitas['kosong_source'], $kualitas['total']) ?></span></div><div class="meter"><i style="width:<?= number_format(($kualitas['total'] - $kualitas['kosong_source']) / max($kualitas['total'],1) * 100, 1, '.', '') ?>%"></i></div><span class="catatan"><?= fmt($kualitas['kosong_source']) ?> baris tanpa sumber</span></div>
    <div class="baris-kualitas"><div class="atas"><span>Kelengkapan komentar kejadian</span><span class="nilai"><?= persen($kualitas['total'] - $kualitas['kosong_comments'], $kualitas['total']) ?></span></div><div class="meter"><i style="width:<?= number_format(($kualitas['total'] - $kualitas['kosong_comments']) / max($kualitas['total'],1) * 100, 1, '.', '') ?>%"></i></div><span class="catatan"><?= fmt($kualitas['kosong_comments']) ?> baris tanpa komentar</span></div>
    <div class="baris-kualitas"><div class="atas"><span>Dampak tercatat nol semua</span><span class="nilai"><?= persen($kualitas['dampak_nol'], $kualitas['total']) ?></span></div><div class="meter"><i class="tembaga" style="width:<?= number_format($kualitas['dampak_nol'] / max($kualitas['total'],1) * 100, 1, '.', '') ?>%"></i></div><span class="catatan"><?= fmt($kualitas['dampak_nol']) ?> baris; nol dapat berarti tidak tercatat</span></div>
  </div>
  <div class="tabel-bungkus">
  <table>
    <thead><tr><th>Lineage</th><th>Isi</th><th>Bukti / catatan</th></tr></thead>
    <tbody>
      <tr><td>Asal</td><td>BNPB/DIBI, <?= fmt($kualitas['tahun_min']) ?>–<?= fmt($kualitas['tahun_max']) ?> (<?= fmt($kualitas['tahun_unik']) ?> tahun berbeda)</td><td>Data berhenti 2014; kejadian sesudahnya tidak ada</td></tr>
      <tr><td>Transformasi</td><td>Pembersihan 34 → <?= fmt($kualitas['kolom']) ?> kolom, baris tetap <?= fmt($kualitas['total']) ?></td><td>Duplikat nomor seri: <?= fmt($kualitas['duplikat_serial']) ?></td></tr>
      <tr><td>Penyimpanan</td><td>data.csv dan SQLite bencana.db, tabel bencana</td><td>Dibangun ulang dengan php import_csv.php</td></tr>
      <tr><td>Hitungan</td><td>Agregasi KPI, tren, sebaran, peringkat</td><td>Mesin aktif: <?= htmlspecialchars($mesin) ?>; hasil Rust dan PHP sama persis</td></tr>
      <tr><td>Penyajian</td><td>Dasbor offline ini, saringan jenis/provinsi/tahun</td><td>Tanpa data warehouse, tanpa prediksi</td></tr>
    </tbody>
  </table>
  </div>
</section>

<section id="korban">
  <div class="judul-bagian"><span class="nomor">06</span><h2>Korban jiwa terbesar</h2><p>sepuluh kejadian, sesuai saringan</p></div>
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
  <span>Sumber data BNPB/DIBI, dataset sesudah pembersihan 17.878 baris dan 26 kolom. Berjalan offline; mesin hitung: <?= htmlspecialchars($mesin) ?>.</span>
  <span class="tanda">Kelompok 8</span>
</footer>

</div>
<script>
const saringanWilayah = <?= json_encode(['pulau'=>$fPulau,'provinsi'=>$fProv,'kabkota'=>$fKab,'namaKab'=>$namaKab]) ?>;
const perProvPeta = <?= json_encode($perProv) ?>;

// Mengirim form saringan setelah pilihan wilayah berubah.
function kirimSaringan() { document.querySelector('form.saring').requestSubmit(); }
// Ganti pulau: provinsi dan kab/kota dikosongkan supaya tidak bertabrakan.
function gantiPulau(el) {
  const form = el.form;
  form.provinsi.value = ''; form.kabkota.value = ''; kirimSaringan();
}
// Ganti provinsi: kab/kota dikosongkan, pulau mengikuti provinsi terpilih.
function gantiProvinsi(el) {
  const form = el.form;
  form.kabkota.value = '';
  const info = window.PETA_PROVINSI[el.value];
  if (info) form.pulau.value = info[2];
  kirimSaringan();
}
// Ganti kab/kota: provinsi dan pulau mengikuti kab/kota terpilih.
function gantiKabKota(el) {
  const form = el.form;
  const opsi = el.selectedOptions[0];
  if (opsi && opsi.dataset.provinsi) {
    form.provinsi.value = opsi.dataset.provinsi;
    const info = window.PETA_PROVINSI[opsi.dataset.provinsi];
    if (info) form.pulau.value = info[2];
  }
  kirimSaringan();
}
// Mengubah lon/lat menjadi koordinat SVG peta (Indonesia saja).
function xyPeta(lon, lat) { return [(lon - 94.5) * (1000 / 47), (6.5 - lat) * (1000 / 47)]; }
// Menggambar peta asli Indonesia: wilayah provinsi bisa diklik,
// pin langsung ke pulau/provinsi/kab-kota yang dipilih dan tampilan mendekat ke sana.
function gambarPeta() {
  const svg = document.getElementById('petaIndonesia');
  const NS = 'http://www.w3.org/2000/svg';
  // Membuat elemen SVG dengan atributnya.
  const buat = (nama, atribut) => {
    const el = document.createElementNS(NS, nama);
    for (const [k, v] of Object.entries(atribut)) el.setAttribute(k, v);
    return el;
  };
  // Membuka alamat saringan baru dengan satu parameter wilayah diganti.
  const saringKe = (param) => {
    const u = new URL(location.href);
    for (const k of ['pulau','provinsi','kabkota']) u.searchParams.delete(k);
    for (const [k, v] of Object.entries(param)) if (v) u.searchParams.set(k, v);
    location.href = u;
  };
  const maks = Math.max(1, ...Object.values(perProvPeta));
  // Wilayah provinsi asli: warna mengikuti jumlah kejadian, klik = saring provinsi itu.
  for (const wilayah of window.PETA_WILAYAH) {
    const jumlah = perProvPeta[wilayah.nama] || 0;
    const kuat = jumlah ? 0.10 + 0.55 * Math.sqrt(jumlah / maks) : 0.05;
    const d = wilayah.cincin.map(cincin =>
      'M' + cincin.map(([lon, lat]) => xyPeta(lon, lat).map(n => n.toFixed(1)).join(',')).join('L') + 'Z').join('');
    const kelas = 'wilayah'
      + (saringanWilayah.provinsi === wilayah.nama ? ' terpilih' : '')
      + (saringanWilayah.pulau === wilayah.pulau && !saringanWilayah.provinsi ? ' pulau-terpilih' : '');
    const bentuk = buat('path', {d: d, class: kelas, fill: 'rgba(216,224,74,' + kuat.toFixed(2) + ')'});
    const judul = buat('title', {});
    judul.textContent = wilayah.geo + ' — ' + jumlah.toLocaleString('id-ID') + ' kejadian, klik untuk menyaring';
    bentuk.appendChild(judul);
    bentuk.addEventListener('click', () => saringKe({pulau: wilayah.pulau, provinsi: wilayah.nama}));
    svg.appendChild(bentuk);
  }
  const posisiLabel = {Sumatera:[101,4.6], Jawa:[110,-6.0], Kalimantan:[113.5,5.4],
    Sulawesi:[121.5,2.2], 'Bali-Nusa Tenggara':[119,-7.6], Maluku:[128.2,2.6], Papua:[137,-1.2]};
  for (const [namaPulau, posisi] of Object.entries(posisiLabel)) {
    const [lx, ly] = xyPeta(...posisi);
    const label = buat('text', {x: lx, y: ly - 8, 'text-anchor': 'middle', class: 'label-pulau'});
    label.textContent = namaPulau.toUpperCase();
    svg.appendChild(label);
  }
  for (const [namaProv, info] of Object.entries(window.PETA_PROVINSI)) {
    const jumlah = perProvPeta[namaProv] || 0;
    if (!jumlah) continue;
    const [x, y] = xyPeta(info[1], info[0]);
    const r = 2 + 4.5 * Math.sqrt(jumlah / maks);
    const titik = buat('circle', {cx: x, cy: y, r: r, class: 'titik-prov' + (saringanWilayah.provinsi === namaProv ? ' terpilih' : '')});
    const judul = buat('title', {});
    judul.textContent = namaProv + ' — ' + jumlah.toLocaleString('id-ID') + ' kejadian, klik untuk menyaring';
    titik.appendChild(judul);
    titik.addEventListener('click', () => saringKe({pulau: info[2], provinsi: namaProv}));
    svg.appendChild(titik);
  }
  // Pin dan zoom ke wilayah terpilih: kab/kota paling dekat, lalu provinsi, lalu pulau.
  let fokus = null, labelPin = '', kelasPin = 'titik-prov terpilih';
  if (saringanWilayah.kabkota && window.PETA_KABKOTA[saringanWilayah.kabkota]) {
    const [lat, lon] = window.PETA_KABKOTA[saringanWilayah.kabkota];
    fokus = {lon, lat, lebar: 15}; labelPin = saringanWilayah.namaKab; kelasPin = 'pin-kab';
  } else if (saringanWilayah.provinsi && window.PETA_PROVINSI[saringanWilayah.provinsi]) {
    const info = window.PETA_PROVINSI[saringanWilayah.provinsi];
    fokus = {lon: info[1], lat: info[0], lebar: 22}; labelPin = saringanWilayah.provinsi;
  } else if (saringanWilayah.pulau) {
    const semua = window.PETA_WILAYAH.filter(w => w.pulau === saringanWilayah.pulau)
      .flatMap(w => w.cincin.flat());
    const lonMin = Math.min(...semua.map(p => p[0])), lonMax = Math.max(...semua.map(p => p[0]));
    const latMin = Math.min(...semua.map(p => p[1])), latMax = Math.max(...semua.map(p => p[1]));
    fokus = {lon: (lonMin + lonMax) / 2, lat: (latMin + latMax) / 2, lebar: Math.max(lonMax - lonMin, (latMax - latMin) * 2.6) * 1.25};
    labelPin = 'Pulau ' + saringanWilayah.pulau;
  }
  const status = document.getElementById('petaStatus');
  if (fokus) {
    const [x, y] = xyPeta(fokus.lon, fokus.lat);
    // Ukuran pin dan label mengikuti lebar zoom supaya tidak membesar berlebihan.
    const rPin = Math.max(2.5, fokus.lebar * 0.18);
    svg.appendChild(buat('circle', {cx: x, cy: y, r: rPin * 1.9, class: 'pin-halo'}));
    svg.appendChild(buat('circle', {cx: x, cy: y, r: rPin, class: kelasPin}));
    const label = buat('text', {x: x + rPin * 1.8, y: y + rPin * 0.7, class: 'label-pin',
      style: 'font-size:' + Math.max(8, fokus.lebar * 0.42) + 'px'});
    label.textContent = labelPin;
    svg.appendChild(label);
    const skala = 1000 / 47, lebarPx = fokus.lebar * skala, tinggiPx = lebarPx * 383 / 1000;
    const tujuan = [x - lebarPx / 2, y - tinggiPx / 2, lebarPx, tinggiPx];
    // Menganimasikan viewBox mendekat ke titik terpilih.
    const awal = [0, 0, 1000, 383], mulai = performance.now();
    const langkah = (sekarang) => {
      const t = Math.min(1, (sekarang - mulai) / 750), e = 1 - Math.pow(1 - t, 3);
      svg.setAttribute('viewBox', awal.map((a, i) => a + (tujuan[i] - a) * e).join(' '));
      if (t < 1) requestAnimationFrame(langkah);
    };
    requestAnimationFrame(langkah);
    status.textContent = 'Pin di ' + labelPin + ' — semua panel tersaring ke wilayah ini.';
  }
}
gambarPeta();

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
  options: { responsive: true, onClick: (e, el) => { if (el.length) { const th = Object.keys(perYear)[el[0].index]; const u = new URL(location.href); u.searchParams.set('dari', th); u.searchParams.set('sampai', th); location.href = u; } }, plugins: { legend: { display: false } },
    scales: { x: { ticks: { maxTicksLimit: 14 }, grid: { display: false } }, y: { grid: { color: 'rgba(69,78,64,.30)' } } } }
});
new Chart(document.getElementById('chartEvent'), {
  type: 'doughnut',
  data: { labels: Object.keys(perEvent),
    datasets: [{ data: Object.values(perEvent), backgroundColor: palet, borderColor: '#0a0f0b', borderWidth: 2 }] },
  options: { responsive: true, cutout: '58%', onClick: (e, el) => { if (el.length) { const u = new URL(location.href); u.searchParams.set('event', Object.keys(perEvent)[el[0].index]); location.href = u; } },
    plugins: { legend: { position: 'right', labels: { boxWidth: 10, boxHeight: 10, font: { size: 14 } } } } }
});
new Chart(document.getElementById('chartProv'), {
  type: 'bar',
  data: { labels: Object.keys(topProv),
    datasets: [{ label: 'Kejadian', data: Object.values(topProv), backgroundColor: '#c47b4a', hoverBackgroundColor: '#d8e04a' }] },
  options: { indexAxis: 'y', responsive: true, onClick: (e, el) => { if (el.length) { const u = new URL(location.href); u.searchParams.set('provinsi', Object.keys(topProv)[el[0].index]); location.href = u; } }, plugins: { legend: { display: false } },
    scales: { x: { grid: { color: 'rgba(69,78,64,.30)' } }, y: { grid: { display: false } } } }
});
</script>
</body>
</html>
