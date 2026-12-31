//! Dasbor Bencana Indonesia — versi full Rust (tanpa PHP, tanpa SQLite).
//!
//! Satu program ini membaca `data.csv` (dataset BNPB/DIBI bersih, 17.878
//! baris), menghitung KPI dan saringan yang sama persis dengan versi PHP
//! sebelumnya, lalu menyajikan halaman dasbor yang sama tampilannya lewat
//! server HTTP bawaan Rust (`std::net`), tanpa dependensi crate apa pun.
//! Navigasinya bilah tab melayang di atas, tanpa bilah samping.
//!
//! Cara jalan: `dasbor-bencana-rust [port]` atau env `PORT` (bawaan 8000),
//! lalu buka http://localhost:8000 . Berkas data.csv dicari di folder kerja,
//! di samping berkas program, atau lewat env `DATA_CSV`.

use std::collections::{BTreeMap, HashMap, HashSet};
use std::env;
use std::fs;
use std::io::{Read, Write};
use std::net::{TcpListener, TcpStream};
use std::path::PathBuf;
use std::sync::Arc;
use std::thread;

/// Templat halaman dasbor, ditanam ke dalam program saat build.
const TEMPLAT: &str = include_str!("../templat.html");
/// Pustaka grafik Chart.js lokal, ditanam ke dalam program.
const CHART_JS: &[u8] = include_bytes!("../assets/chart.js");
/// Data bentuk wilayah peta Indonesia, ditanam ke dalam program.
const PETA_JS: &[u8] = include_bytes!("../assets/peta-indonesia.js");
/// Huruf Instrument Serif tegak, ditanam ke dalam program.
// Huruf dibaca dari folder assets/ saat diminta, bukan ditanam ke binary,
// supaya build tetap jalan walau berkas .ttf belum ada (mis. hasil git pull).
/// Huruf Instrument Serif miring, ditanam ke dalam program.


/// Daftar pulau dan provinsi anggotanya, sama dengan versi PHP.
const PULAU_PROVINSI: &[(&str, &[&str])] = &[
    ("Sumatera", &["PEMERINTAH ACEH", "SUMATERA UTARA", "SUMATERA BARAT", "RIAU", "KEPULAUAN RIAU", "JAMBI", "SUMATERA SELATAN", "BENGKULU", "LAMPUNG", "BANGKA-BELITUNG"]),
    ("Jawa", &["BANTEN", "DKI JAKARTA", "JAWA BARAT", "JAWA TENGAH", "DI YOGYAKARTA", "JAWA TIMUR"]),
    ("Kalimantan", &["KALIMANTAN BARAT", "KALIMANTAN TENGAH", "KALIMANTAN SELATAN", "KALIMANTAN TIMUR", "KALIMANTAN UTARA"]),
    ("Sulawesi", &["SULAWESI UTARA", "GORONTALO", "SULAWESI TENGAH", "SULAWESI BARAT", "SULAWESI SELATAN", "SULAWESI TENGGARA"]),
    ("Bali-Nusa Tenggara", &["BALI", "NUSA TENGGARA BARAT", "NUSA TENGGARA TIMUR"]),
    ("Maluku", &["MALUKU", "MALUKU UTARA"]),
    ("Papua", &["PAPUA BARAT", "PAPUA"]),
];

/// Satu baris kejadian bencana yang relevan untuk hitungan dasbor.
#[derive(Clone)]
struct Kejadian {
    event: String,
    province: String,
    code_district: String,
    district: String,
    date_ymd: String,
    deaths: f64,
    injured: f64,
    affected: f64,
    houses: f64,
    tahun: i64,
}

/// Seluruh data yang dibaca sekali saat program mulai.
struct Data {
    baris: Vec<Kejadian>,
    kolom: usize,
    events: Vec<String>,
    provinces: Vec<String>,
    districts: Vec<(String, String, String, i64)>, // kode, nama, provinsi, jumlah
    kualitas: Kualitas,
}

/// Statistik kualitas data atas seluruh dataset, sama dengan versi PHP.
#[derive(Clone, Copy)]
struct Kualitas {
    total: i64,
    tahun_min: i64,
    tahun_max: i64,
    tahun_unik: i64,
    kosong_district: i64,
    kosong_comments: i64,
    kosong_source: i64,
    dampak_nol: i64,
    duplikat_serial: i64,
}

/// Saringan dari alamat halaman; kosong berarti tidak menyaring.
#[derive(Default, Clone)]
struct Saringan {
    event: String,
    provinsi: String,
    pulau: String,
    kabkota: String,
    dari: String,
    sampai: String,
}

/// Hasil hitungan untuk satu saringan, siap ditampilkan.
struct Hasil {
    kpi_events: i64,
    kpi_deaths: f64,
    kpi_injured: f64,
    kpi_affected: f64,
    kpi_houses: f64,
    per_tahun: BTreeMap<i64, i64>,
    per_event: Vec<(String, i64)>,
    top_prov: Vec<(String, i64)>,
    per_prov: Vec<(String, i64)>,
    top: Vec<Kejadian>,
}

/// Mengurai teks CSV menjadi baris-baris kolom, menghormati tanda kutip.
/// Hanya kolom pada `simpan` yang isinya disimpan agar kolom komentar yang
/// besar cepat dilewati.
fn urai_csv(teks: &str, simpan: &[usize]) -> Vec<Vec<String>> {
    let bytes = teks.as_bytes();
    let mut baris = Vec::new();
    let mut kolom: Vec<String> = Vec::new();
    let mut sel: Vec<u8> = Vec::new();
    let mut dalam_kutip = false;
    let mut idx = 0usize;
    let mut i = 0usize;
    // Menentukan apakah kolom saat ini perlu disimpan isinya.
    let perlu = |i: usize| simpan.is_empty() || simpan.contains(&i);
    // Menutup sel saat ini menjadi String dan memasukkannya ke baris.
    macro_rules! tutup_sel {
        () => {
            kolom.push(String::from_utf8_lossy(&sel).into_owned());
            sel.clear();
        };
    }
    while i < bytes.len() {
        let b = bytes[i];
        if dalam_kutip {
            if b == b'"' {
                if bytes.get(i + 1) == Some(&b'"') {
                    if perlu(idx) { sel.push(b'"'); }
                    i += 1;
                } else {
                    dalam_kutip = false;
                }
            } else if perlu(idx) {
                sel.push(b);
            }
        } else {
            match b {
                b'"' => dalam_kutip = true,
                b',' => { tutup_sel!(); idx += 1; }
                b'\n' => { tutup_sel!(); baris.push(std::mem::take(&mut kolom)); idx = 0; }
                b'\r' => {}
                _ => { if perlu(idx) { sel.push(b); } }
            }
        }
        i += 1;
    }
    if !sel.is_empty() || !kolom.is_empty() {
        tutup_sel!();
        baris.push(kolom);
    }
    baris
}

/// Mengubah sel angka menjadi f64; kosong atau rusak dianggap 0.
fn angka(teks: &str) -> f64 {
    teks.trim().parse::<f64>().unwrap_or(0.0)
}

/// Mencari lokasi data.csv: env DATA_CSV, folder kerja, lalu samping program.
fn cari_data_csv() -> PathBuf {
    if let Ok(p) = env::var("DATA_CSV") {
        if !p.is_empty() { return PathBuf::from(p); }
    }
    let mut calon = vec![PathBuf::from("data.csv"), PathBuf::from("../data.csv")];
    if let Ok(exe) = env::current_exe() {
        if let Some(dir) = exe.parent() {
            calon.push(dir.join("data.csv"));
            // Saat jalan dari target/release, data.csv ada dua tingkat di atas.
            calon.push(dir.join("../../data.csv"));
        }
    }
    for c in &calon {
        if c.is_file() { return c.clone(); }
    }
    calon.remove(0)
}

/// Membaca data.csv sekali dan menyiapkan daftar pilihan serta statistiknya.
fn muat_data(path: &PathBuf) -> Result<Data, String> {
    let teks = fs::read_to_string(path)
        .map_err(|e| format!("Tidak bisa membaca {}: {e}", path.display()))?;
    let header_awal: Vec<String> = teks.lines().next().unwrap_or("")
        .split(',').map(|h| h.trim().to_string()).collect();
    let perlu = ["Event", "Province", "Code District", "District", "Date (YMD)",
                 "Comments", "Source", "Serial", "Deaths", "Injured", "Affected",
                 "Houses Destroyed", "Houses Damaged", "Tahun"];
    let simpan: Vec<usize> = perlu.iter()
        .filter_map(|nama| header_awal.iter().position(|h| h == nama)).collect();
    let semua = urai_csv(&teks, &simpan);
    if semua.is_empty() { return Err(format!("CSV kosong: {}", path.display())); }
    let header = semua[0].clone();
    // Indeks kolom dicari sekali, bukan per baris.
    let idx = |nama: &str| header.iter().position(|h| h == nama).unwrap_or(usize::MAX);
    let (i_event, i_prov, i_kode, i_district, i_date, i_comments, i_source, i_serial) =
        (idx("Event"), idx("Province"), idx("Code District"), idx("District"),
         idx("Date (YMD)"), idx("Comments"), idx("Source"), idx("Serial"));
    let (i_deaths, i_injured, i_affected, i_hd, i_hdam, i_tahun) =
        (idx("Deaths"), idx("Injured"), idx("Affected"), idx("Houses Destroyed"),
         idx("Houses Damaged"), idx("Tahun"));
    // Mengambil sel baris pada indeks kolom; kosong bila indeks tidak ada.
    fn ambil<'a>(baris: &'a [String], i: usize) -> &'a str {
        baris.get(i).map(|s| s.as_str()).unwrap_or("")
    }

    let mut data_baris: Vec<Kejadian> = Vec::new();
    let mut events_set: HashSet<String> = HashSet::new();
    let mut provinces_set: HashSet<String> = HashSet::new();
    let mut daftar_kab: BTreeMap<String, (String, String, i64)> = BTreeMap::new();
    let mut serials: HashSet<String> = HashSet::new();
    let mut tahun_unik: HashSet<i64> = HashSet::new();
    let mut k = Kualitas { total: 0, tahun_min: 0, tahun_max: 0, tahun_unik: 0,
        kosong_district: 0, kosong_comments: 0, kosong_source: 0,
        dampak_nol: 0, duplikat_serial: 0 };

    for baris in &semua[1..] {
        if baris.len() < header.len() { continue; }
        k.total += 1;
        let event = ambil(baris, i_event).to_string();
        let province = ambil(baris, i_prov).to_string();
        let district = ambil(baris, i_district).to_string();
        let code_district = ambil(baris, i_kode).to_string();
        let deaths = angka(ambil(baris, i_deaths));
        let injured = angka(ambil(baris, i_injured));
        let affected = angka(ambil(baris, i_affected));
        let tahun = angka(ambil(baris, i_tahun)) as i64;
        if district.is_empty() { k.kosong_district += 1; }
        if ambil(baris, i_comments).is_empty() { k.kosong_comments += 1; }
        if ambil(baris, i_source).is_empty() { k.kosong_source += 1; }
        if deaths == 0.0 && injured == 0.0 && affected == 0.0 { k.dampak_nol += 1; }
        if !serials.insert(ambil(baris, i_serial).to_string()) { k.duplikat_serial += 1; }
        tahun_unik.insert(tahun);
        events_set.insert(event.clone());
        provinces_set.insert(province.clone());
        if !code_district.is_empty() && !district.is_empty() {
            let entri = daftar_kab.entry(code_district.clone())
                .or_insert((district.clone(), province.clone(), 0));
            entri.2 += 1;
        }
        data_baris.push(Kejadian {
            event, province, code_district, district,
            date_ymd: ambil(baris, i_date).to_string(),
            deaths, injured, affected,
            houses: angka(ambil(baris, i_hd)) + angka(ambil(baris, i_hdam)),
            tahun,
        });
    }
    k.tahun_min = tahun_unik.iter().min().copied().unwrap_or(0);
    k.tahun_max = tahun_unik.iter().max().copied().unwrap_or(0);
    k.tahun_unik = tahun_unik.len() as i64;

    let mut events: Vec<String> = events_set.into_iter().collect();
    events.sort();
    let mut provinces: Vec<String> = provinces_set.into_iter().collect();
    provinces.sort();
    // Daftar kab/kota urut provinsi lalu nama, sama dengan versi PHP.
    let mut districts: Vec<(String, String, String, i64)> = daftar_kab
        .into_iter().map(|(kode, (nama, prov, c))| (kode, nama, prov, c)).collect();
    districts.sort_by(|a, b| a.2.cmp(&b.2).then_with(|| a.1.cmp(&b.1)));

    Ok(Data { baris: data_baris, kolom: header.len(), events, provinces, districts, kualitas: k })
}

/// Memetakan provinsi dataset ke pulau/kepulauannya untuk saringan peta.
fn pulau_dari_provinsi(provinsi: &str) -> &'static str {
    for (pulau, daftar) in PULAU_PROVINSI {
        if daftar.contains(&provinsi) { return pulau; }
    }
    ""
}

/// Mengurutkan peta hitungan menurun; seri diurutkan nama menaik agar stabil.
fn urut_menurun(peta: HashMap<String, i64>) -> Vec<(String, i64)> {
    let mut daftar: Vec<(String, i64)> = peta.into_iter().collect();
    daftar.sort_by(|a, b| b.1.cmp(&a.1).then_with(|| a.0.cmp(&b.0)));
    daftar
}

/// Menghitung semua angka dasbor untuk satu saringan, rumus sama dengan PHP.
fn hitung(data: &Data, s: &Saringan) -> Hasil {
    let dari: Option<i64> = s.dari.trim().parse().ok();
    let sampai: Option<i64> = s.sampai.trim().parse().ok();
    let mut h = Hasil { kpi_events: 0, kpi_deaths: 0.0, kpi_injured: 0.0,
        kpi_affected: 0.0, kpi_houses: 0.0, per_tahun: BTreeMap::new(),
        per_event: Vec::new(), top_prov: Vec::new(), per_prov: Vec::new(), top: Vec::new() };
    let mut per_event: HashMap<String, i64> = HashMap::new();
    let mut per_prov: HashMap<String, i64> = HashMap::new();
    let mut cocok: Vec<&Kejadian> = Vec::new();

    for b in &data.baris {
        if !s.event.is_empty() && b.event != s.event { continue; }
        if !s.provinsi.is_empty() && b.province != s.provinsi { continue; }
        if !s.pulau.is_empty() && pulau_dari_provinsi(&b.province) != s.pulau { continue; }
        if !s.kabkota.is_empty() && b.code_district != s.kabkota { continue; }
        if dari.map_or(false, |d| b.tahun < d) { continue; }
        if sampai.map_or(false, |d| b.tahun > d) { continue; }
        h.kpi_events += 1;
        h.kpi_deaths += b.deaths;
        h.kpi_injured += b.injured;
        h.kpi_affected += b.affected;
        h.kpi_houses += b.houses;
        *h.per_tahun.entry(b.tahun).or_insert(0) += 1;
        *per_event.entry(b.event.clone()).or_insert(0) += 1;
        *per_prov.entry(b.province.clone()).or_insert(0) += 1;
        cocok.push(b);
    }
    h.per_event = urut_menurun(per_event);
    h.per_prov = urut_menurun(per_prov);
    h.top_prov = h.per_prov.iter().take(10).cloned().collect();
    // Sepuluh korban jiwa terbesar; seri diurutkan tanggal lalu jenis.
    cocok.sort_by(|a, b| b.deaths.partial_cmp(&a.deaths)
        .unwrap_or(std::cmp::Ordering::Equal)
        .then_with(|| a.date_ymd.cmp(&b.date_ymd))
        .then_with(|| a.event.cmp(&b.event)));
    h.top = cocok.into_iter().take(10).cloned().collect();
    h
}

/// Memformat angka dengan pemisah ribuan gaya Indonesia (17.878).
fn fmt(n: f64) -> String {
    let bulat = n.round() as i64;
    let tanda = if bulat < 0 { "-" } else { "" };
    let digit = bulat.abs().to_string();
    let mut hasil = String::new();
    for (i, c) in digit.chars().enumerate() {
        if i > 0 && (digit.len() - i) % 3 == 0 { hasil.push('.'); }
        hasil.push(c);
    }
    format!("{tanda}{hasil}")
}

/// Memformat persen satu desimal gaya Indonesia (99,9%).
fn persen(pembilang: i64, penyebut: i64) -> String {
    if penyebut == 0 { return "0,0%".to_string(); }
    format!("{:.1}%", pembilang as f64 / penyebut as f64 * 100.0).replace('.', ",")
}

/// Lebar meter kualitas dalam persen satu desimal untuk gaya CSS.
fn lebar(pembilang: i64, penyebut: i64) -> String {
    format!("{:.1}", pembilang as f64 / penyebut.max(1) as f64 * 100.0)
}

/// Meloloskan teks untuk ditampilkan aman di HTML.
fn lolos_html(teks: &str) -> String {
    teks.replace('&', "&amp;").replace('<', "&lt;").replace('>', "&gt;")
        .replace('"', "&quot;").replace('\'', "&#039;")
}

/// Meloloskan teks untuk dimasukkan ke JSON.
fn lolos_json(teks: &str) -> String {
    let mut hasil = String::with_capacity(teks.len() + 2);
    for c in teks.chars() {
        match c {
            '"' => hasil.push_str("\\\""),
            '\\' => hasil.push_str("\\\\"),
            '\n' => hasil.push_str("\\n"),
            '\r' => hasil.push_str("\\r"),
            '\t' => hasil.push_str("\\t"),
            '<' => hasil.push_str("\\u003c"),
            '>' => hasil.push_str("\\u003e"),
            '&' => hasil.push_str("\\u0026"),
            c if (c as u32) < 0x20 => hasil.push_str(&format!("\\u{:04x}", c as u32)),
            c => hasil.push(c),
        }
    }
    hasil
}

/// Menulis peta nama->hitungan sebagai objek JSON mengikuti urutan daftar.
fn peta_json(daftar: &[(String, i64)]) -> String {
    let isi: Vec<String> = daftar.iter()
        .map(|(nama, c)| format!("\"{}\":{}", lolos_json(nama), c)).collect();
    format!("{{{}}}", isi.join(","))
}

/// Menerjemahkan nama jenis bencana dari sumber data ke Bahasa Indonesia.
fn nama_jenis(jenis: &str) -> &str {
    match jenis {
        "CLIMATE CHANGE" => "Perubahan iklim",
        "CONFLICT" => "Konflik",
        "DROUGHT" => "Kekeringan",
        "EARTHQUAKE" => "Gempa bumi",
        "EARTHQUAKE AND TSUNAMI" => "Gempa bumi dan tsunami",
        "EPIDEMIC" => "Wabah penyakit",
        "ERUPTION" => "Letusan gunung api",
        "FIRE" => "Kebakaran",
        "FLOODS" => "Banjir",
        "FLOODS AND LANDSLIDES" => "Banjir dan tanah longsor",
        "FOREST FIRE" => "Kebakaran hutan",
        "HUNGER" => "Kelaparan",
        "INDUSTRIAL ACCIDENT" => "Kecelakaan industri",
        "LANDSLIDES" => "Tanah longsor",
        "PLAGUE" => "Wabah sampar",
        "STRONG WIND" => "Angin kencang",
        "SURGE" => "Gelombang badai",
        "TERRORISM" => "Terorisme",
        "TRANSPORTATION ACCIDENT" => "Kecelakaan transportasi",
        "TSUNAMI" => "Tsunami",
        lain => lain,
    }
}

/// Merapikan nama wilayah huruf kapital dari sumber data untuk tampilan.
fn nama_wilayah(nama: &str) -> String {
    if nama == "PEMERINTAH ACEH" { return "Aceh".to_string(); }
    // Rangkaian huruf tunggal berjarak ("D K I") dirapatkan dulu seperti PHP.
    let kata: Vec<&str> = nama.split(' ').collect();
    let mut rapat: Vec<String> = Vec::new();
    let mut i = 0;
    while i < kata.len() {
        if kata[i].len() == 1 && kata[i].chars().all(|c| c.is_ascii_uppercase()) {
            let mut j = i;
            while j < kata.len() && kata[j].len() == 1
                && kata[j].chars().all(|c| c.is_ascii_uppercase()) { j += 1; }
            if j - i >= 3 {
                rapat.push(kata[i..j].concat());
                i = j;
                continue;
            }
        }
        rapat.push(kata[i].to_string());
        i += 1;
    }
    let gabung = rapat.join(" ");
    // Huruf pertama tiap kata (pemisah spasi, strip, garis miring) dikapitalkan.
    let mut hasil = String::new();
    let mut kapital = true;
    for c in gabung.chars() {
        if kapital && c.is_alphabetic() {
            hasil.extend(c.to_uppercase());
            kapital = false;
        } else {
            hasil.extend(c.to_lowercase());
            kapital = matches!(c, ' ' | '-' | '/' | '\t');
        }
    }
    hasil.replace("Dki ", "DKI ").replace("Di ", "DI ")
}

/// Memformat tanggal sumber menjadi tanggal Bahasa Indonesia.
fn tanggal_indonesia(tanggal: &str) -> String {
    const BULAN: [&str; 12] = ["Januari", "Februari", "Maret", "April", "Mei", "Juni",
        "Juli", "Agustus", "September", "Oktober", "November", "Desember"];
    let bagian: Vec<&str> = tanggal.split('-').collect();
    if bagian.len() != 3 { return tanggal.to_string(); }
    let hari: i64 = bagian[2].parse().unwrap_or(0);
    let bulan: usize = bagian[1].parse().unwrap_or(0);
    let nama_bulan = BULAN.get(bulan.wrapping_sub(1)).copied().unwrap_or(bagian[1]);
    format!("{hari} {nama_bulan} {}", bagian[0])
}

/// Membuat daftar opsi pilihan jenis bencana untuk form saringan.
fn opsi_jenis(data: &Data, terpilih: &str) -> String {
    data.events.iter().map(|e| format!(
        "        <option value=\"{}\" {}>{}</option>",
        lolos_html(e),
        if terpilih == e { "selected" } else { "" },
        lolos_html(nama_jenis(e)))).collect::<Vec<_>>().join("\n")
}

/// Membuat daftar opsi pilihan pulau untuk form saringan.
fn opsi_pulau(terpilih: &str) -> String {
    PULAU_PROVINSI.iter().map(|(pulau, _)| format!(
        "        <option value=\"{}\" {}>{}</option>",
        lolos_html(pulau),
        if terpilih == *pulau { "selected" } else { "" },
        lolos_html(pulau))).collect::<Vec<_>>().join("\n")
}

/// Membuat daftar opsi pilihan provinsi untuk form saringan.
fn opsi_provinsi(data: &Data, terpilih: &str) -> String {
    data.provinces.iter().map(|p| format!(
        "        <option value=\"{}\" {}>{}</option>",
        lolos_html(p),
        if terpilih == p { "selected" } else { "" },
        lolos_html(&nama_wilayah(p)))).collect::<Vec<_>>().join("\n")
}

/// Membuat daftar opsi kabupaten/kota berkelompok provinsi, mengikuti
/// saringan pulau/provinsi yang sedang aktif seperti versi PHP.
fn opsi_kabkota(data: &Data, s: &Saringan) -> String {
    let mut hasil = String::new();
    let mut prov_terakhir = "";
    for (kode, nama, prov, jumlah) in &data.districts {
        if !s.provinsi.is_empty() && *prov != s.provinsi { continue; }
        if !s.pulau.is_empty() && pulau_dari_provinsi(prov) != s.pulau { continue; }
        if prov != prov_terakhir {
            if !prov_terakhir.is_empty() { hasil.push_str("        </optgroup>\n"); }
            prov_terakhir = prov;
            hasil.push_str(&format!("        <optgroup label=\"{}\">\n",
                lolos_html(&nama_wilayah(prov))));
        }
        hasil.push_str(&format!(
            "        <option value=\"{}\" data-provinsi=\"{}\" {}>{} ({})</option>\n",
            lolos_html(kode), lolos_html(prov),
            if s.kabkota == *kode { "selected" } else { "" },
            lolos_html(&nama_wilayah(nama)), fmt(*jumlah as f64)));
    }
    if !prov_terakhir.is_empty() { hasil.push_str("        </optgroup>"); }
    hasil
}

/// Membuat kalimat ringkasan hasil saringan di bawah form.
fn ringkasan(data: &Data, s: &Saringan, h: &Hasil, nama_kab: &str) -> String {
    let mut teks = format!("<p class=\"ringkasan\" role=\"status\">\n  Menampilkan {} kejadian",
        fmt(h.kpi_events as f64));
    if !s.event.is_empty() {
        teks.push_str(&format!(" jenis {}", lolos_html(nama_jenis(&s.event))));
    }
    if !nama_kab.is_empty() {
        teks.push_str(&format!(" di {}", lolos_html(&nama_wilayah(nama_kab))));
    } else if !s.provinsi.is_empty() {
        teks.push_str(&format!(" di {}", lolos_html(&nama_wilayah(&s.provinsi))));
    } else if !s.pulau.is_empty() {
        teks.push_str(&format!(" di Pulau {}", lolos_html(&s.pulau)));
    }
    if !s.dari.is_empty() || !s.sampai.is_empty() {
        let dari = if s.dari.is_empty() { "1815" } else { &s.dari };
        let sampai = if s.sampai.is_empty() { "2014" } else { &s.sampai };
        teks.push_str(&format!(" tahun {}–{}", lolos_html(dari), lolos_html(sampai)));
    }
    teks.push('.');
    if let Some((terbanyak, jumlah)) = h.per_event.first() {
        teks.push_str(&format!(
            "\n  Jenis terbanyak pada hasil ini: <strong>{}</strong> ({} kejadian).",
            lolos_html(nama_jenis(terbanyak)), fmt(*jumlah as f64)));
    }
    let _ = data;
    teks.push_str("\n</p>");
    teks
}

/// Membuat baris-baris tabel sepuluh korban jiwa terbesar.
fn baris_korban(h: &Hasil) -> String {
    if h.top.is_empty() {
        return "      <tr><td colspan=\"7\" class=\"kosong\">Tidak ada kejadian yang cocok dengan saringan ini. Coba longgarkan rentang tahunnya.</td></tr>".to_string();
    }
    h.top.iter().map(|r| format!(
        "      <tr>\n        <td>{}</td>\n        <td>{}</td>\n        <td>{}</td>\n        <td>{}</td>\n        <td class=\"angka utama\">{}</td>\n        <td class=\"angka\">{}</td>\n        <td class=\"angka\">{}</td>\n      </tr>",
        lolos_html(&tanggal_indonesia(&r.date_ymd)),
        lolos_html(nama_jenis(&r.event)),
        lolos_html(&nama_wilayah(&r.province)),
        lolos_html(&nama_wilayah(&r.district)),
        fmt(r.deaths), fmt(r.injured), fmt(r.affected)))
        .collect::<Vec<_>>().join("\n")
}

/// Mengisi templat halaman dengan hasil hitungan untuk saringan ini.
fn render(data: &Data, s: &Saringan) -> String {
    let h = hitung(data, s);
    let k = &data.kualitas;
    let nama_kab = data.districts.iter()
        .find(|d| d.0 == s.kabkota).map(|d| d.1.clone()).unwrap_or_default();
    let per_tahun_json = format!("{{{}}}", h.per_tahun.iter()
        .map(|(t, c)| format!("\"{t}\":{c}")).collect::<Vec<_>>().join(","));
    let nama_jenis_json = format!("{{{}}}", h.per_event.iter()
        .map(|(e, _)| format!("\"{}\":\"{}\"", lolos_json(e), lolos_json(nama_jenis(e))))
        .collect::<Vec<_>>().join(","));
    let saringan_json = format!(
        "{{\"pulau\":\"{}\",\"provinsi\":\"{}\",\"kabkota\":\"{}\",\"namaKab\":\"{}\"}}",
        lolos_json(&s.pulau), lolos_json(&s.provinsi),
        lolos_json(&s.kabkota), lolos_json(&nama_kab));

    let pengganti: Vec<(&str, String)> = vec![
        ("{{OPSI_JENIS}}", opsi_jenis(data, &s.event)),
        ("{{OPSI_PULAU}}", opsi_pulau(&s.pulau)),
        ("{{OPSI_PROVINSI}}", opsi_provinsi(data, &s.provinsi)),
        ("{{OPSI_KABKOTA}}", opsi_kabkota(data, s)),
        ("{{RINGKASAN}}", ringkasan(data, s, &h, &nama_kab)),
        ("{{BARIS_KORBAN}}", baris_korban(&h)),
        ("{{KPI_KEJADIAN}}", fmt(h.kpi_events as f64)),
        ("{{KPI_MENINGGAL}}", fmt(h.kpi_deaths)),
        ("{{KPI_LUKA}}", fmt(h.kpi_injured)),
        ("{{KPI_TERDAMPAK}}", fmt(h.kpi_affected)),
        ("{{KPI_RUMAH}}", fmt(h.kpi_houses)),
        ("{{DARI}}", lolos_html(&s.dari)),
        ("{{SAMPAI}}", lolos_html(&s.sampai)),
        ("{{TAHUN_MIN}}", k.tahun_min.to_string()),
        ("{{TAHUN_MAX}}", k.tahun_max.to_string()),
        ("{{TOTAL}}", fmt(k.total as f64)),
        ("{{KOLOM}}", fmt(data.kolom as f64)),
        ("{{TAHUN_UNIK}}", fmt(k.tahun_unik as f64)),
        ("{{DUPLIKAT}}", fmt(k.duplikat_serial as f64)),
        ("{{PERSEN_DISTRICT}}", persen(k.total - k.kosong_district, k.total)),
        ("{{LEBAR_DISTRICT}}", lebar(k.total - k.kosong_district, k.total)),
        ("{{KOSONG_DISTRICT}}", fmt(k.kosong_district as f64)),
        ("{{PERSEN_SOURCE}}", persen(k.total - k.kosong_source, k.total)),
        ("{{LEBAR_SOURCE}}", lebar(k.total - k.kosong_source, k.total)),
        ("{{KOSONG_SOURCE}}", fmt(k.kosong_source as f64)),
        ("{{PERSEN_COMMENTS}}", persen(k.total - k.kosong_comments, k.total)),
        ("{{LEBAR_COMMENTS}}", lebar(k.total - k.kosong_comments, k.total)),
        ("{{KOSONG_COMMENTS}}", fmt(k.kosong_comments as f64)),
        ("{{PERSEN_DAMPAK_NOL}}", persen(k.dampak_nol, k.total)),
        ("{{LEBAR_DAMPAK_NOL}}", lebar(k.dampak_nol, k.total)),
        ("{{DAMPAK_NOL}}", fmt(k.dampak_nol as f64)),
        ("{{JSON_SARINGAN}}", saringan_json),
        ("{{JSON_PER_PROV}}", peta_json(&h.per_prov)),
        ("{{JSON_NAMA_JENIS}}", nama_jenis_json),
        ("{{JSON_PER_TAHUN}}", per_tahun_json),
        ("{{JSON_PER_JENIS}}", peta_json(&h.per_event)),
        ("{{JSON_TOP_PROV}}", peta_json(&h.top_prov)),
    ];
    let mut halaman = TEMPLAT.to_string();
    for (penanda, isi) in pengganti {
        halaman = halaman.replace(penanda, &isi);
    }
    halaman
}

/// Ringkasan angka dalam JSON untuk pemeriksaan cepat lewat /api/ringkasan.
fn ringkasan_json(data: &Data, s: &Saringan) -> String {
    let h = hitung(data, s);
    format!(
        "{{\"mesin\":\"rust-penuh\",\"kejadian\":{},\"meninggal\":{},\"luka\":{},\"terdampak\":{},\"rumah\":{},\"perJenis\":{},\"topProvinsi\":{}}}",
        h.kpi_events, h.kpi_deaths as i64, h.kpi_injured as i64,
        h.kpi_affected as i64, h.kpi_houses as i64,
        peta_json(&h.per_event), peta_json(&h.top_prov))
}

/// Mengurai persen-encoding dan tanda tambah pada query alamat.
fn urai_query(teks: &str) -> String {
    let bytes = teks.as_bytes();
    let mut hasil: Vec<u8> = Vec::new();
    let mut i = 0;
    while i < bytes.len() {
        match bytes[i] {
            b'+' => { hasil.push(b' '); i += 1; }
            b'%' if i + 2 < bytes.len() => {
                let hex = std::str::from_utf8(&bytes[i + 1..i + 3]).unwrap_or("");
                match u8::from_str_radix(hex, 16) {
                    Ok(b) => { hasil.push(b); i += 3; }
                    Err(_) => { hasil.push(bytes[i]); i += 1; }
                }
            }
            b => { hasil.push(b); i += 1; }
        }
    }
    String::from_utf8_lossy(&hasil).into_owned()
}

/// Membaca saringan dari query alamat, aturan sama dengan versi PHP:
/// pulau tak dikenal dikosongkan, kabkota hanya angka.
fn saringan_dari_query(query: &str) -> Saringan {
    let mut s = Saringan::default();
    for pasangan in query.split('&') {
        let mut bagian = pasangan.splitn(2, '=');
        let kunci = bagian.next().unwrap_or("");
        let nilai = urai_query(bagian.next().unwrap_or(""));
        match kunci {
            "event" => s.event = nilai,
            "provinsi" => s.provinsi = nilai,
            "pulau" => s.pulau = nilai,
            "kabkota" => s.kabkota = nilai.chars().filter(|c| c.is_ascii_digit()).collect(),
            "dari" => s.dari = nilai,
            "sampai" => s.sampai = nilai,
            _ => {}
        }
    }
    if !PULAU_PROVINSI.iter().any(|(p, _)| *p == s.pulau) { s.pulau.clear(); }
    s
}

/// Mengirim satu jawaban HTTP lengkap ke peramban.
fn kirim(stream: &mut TcpStream, status: &str, tipe: &str, isi: &[u8]) {
    let kepala = format!(
        "HTTP/1.1 {status}\r\nContent-Type: {tipe}\r\nContent-Length: {}\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n",
        isi.len());
    let _ = stream.write_all(kepala.as_bytes());
    let _ = stream.write_all(isi);
    let _ = stream.flush();
}

/// Menangani satu koneksi: halaman dasbor, berkas aset, atau JSON ringkasan.
fn tangani(mut stream: TcpStream, data: Arc<Data>) {
    let mut buf = [0u8; 8192];
    let n = stream.read(&mut buf).unwrap_or(0);
    if n == 0 { return; }
    let permintaan = String::from_utf8_lossy(&buf[..n]).into_owned();
    let baris_pertama = permintaan.lines().next().unwrap_or("");
    let mut bagian = baris_pertama.split_whitespace();
    let metode = bagian.next().unwrap_or("");
    let alamat = bagian.next().unwrap_or("/");
    if metode != "GET" {
        kirim(&mut stream, "405 Method Not Allowed", "text/plain; charset=utf-8",
              "Hanya GET yang dilayani.".as_bytes());
        return;
    }
    let (path, query) = match alamat.split_once('?') {
        Some((p, q)) => (p, q),
        None => (alamat, ""),
    };
    match path {
        "/" | "/index.html" => {
            let halaman = render(&data, &saringan_dari_query(query));
            kirim(&mut stream, "200 OK", "text/html; charset=utf-8", halaman.as_bytes());
        }
        "/api/ringkasan" => {
            let json = ringkasan_json(&data, &saringan_dari_query(query));
            kirim(&mut stream, "200 OK", "application/json; charset=utf-8", json.as_bytes());
        }
        "/assets/chart.js" =>
            kirim(&mut stream, "200 OK", "text/javascript; charset=utf-8", CHART_JS),
        "/assets/peta-indonesia.js" =>
            kirim(&mut stream, "200 OK", "text/javascript; charset=utf-8", PETA_JS),
        "/assets/InstrumentSerif-Regular.ttf" | "/assets/InstrumentSerif-Italic.ttf" => {
            // Sajikan huruf dari folder assets/ di samping program bila ada;
            // bila belum ada, browser memakai huruf cadangan dari CSS.
            let nama = path.rsplit('/').next().unwrap_or("");
            match std::fs::read(format!("assets/{nama}")) {
                Ok(isi) => kirim(&mut stream, "200 OK", "font/ttf", &isi),
                Err(_) => kirim(&mut stream, "404 Not Found", "text/plain; charset=utf-8",
                                "Huruf belum ada.".as_bytes()),
            }
        }
        "/favicon.ico" =>
            kirim(&mut stream, "204 No Content", "text/plain", b""),
        _ => kirim(&mut stream, "404 Not Found", "text/plain; charset=utf-8",
                   "Tidak ditemukan.".as_bytes()),
    }
}

/// Menentukan port dari argumen pertama atau env PORT; bawaan 8000.
fn tentukan_port() -> u16 {
    if let Some(arg) = env::args().nth(1) {
        if let Ok(p) = arg.parse::<u16>() { return p; }
    }
    env::var("PORT").ok().and_then(|p| p.parse().ok()).unwrap_or(8000)
}

/// Titik masuk: muat data, buka server, layani tiap koneksi di utas sendiri.
fn main() {
    let path = cari_data_csv();
    let data = match muat_data(&path) {
        Ok(d) => Arc::new(d),
        Err(e) => {
            eprintln!("{e}");
            eprintln!("Letakkan data.csv di samping program ini, atau set env DATA_CSV.");
            std::process::exit(1);
        }
    };
    let port = tentukan_port();
    let pendengar = TcpListener::bind(("127.0.0.1", port)).unwrap_or_else(|e| {
        eprintln!("Port {port} tidak bisa dipakai: {e}");
        eprintln!("Coba port lain, contoh: dasbor-bencana-rust 8001");
        std::process::exit(1);
    });
    println!("Dasbor Bencana Indonesia (full Rust) siap.");
    println!("Data: {} ({} baris)", path.display(), data.kualitas.total);
    println!("Buka http://localhost:{port} di peramban. Tekan Ctrl+C untuk berhenti.");
    for koneksi in pendengar.incoming() {
        match koneksi {
            Ok(stream) => {
                let data = Arc::clone(&data);
                thread::spawn(move || tangani(stream, data));
            }
            Err(e) => eprintln!("Koneksi gagal: {e}"),
        }
    }
}
