//! Mesin hitung Rust untuk dasbor BI Kelompok 8.
//!
//! Membaca `data.csv` (dataset bencana BNPB/DIBI yang sudah dibersihkan),
//! menyaring sesuai argumen, lalu mencetak satu JSON berisi semua angka yang
//! dibutuhkan dasbor: daftar filter, KPI, tren per tahun, sebaran per jenis,
//! sepuluh provinsi terbanyak, dan sepuluh kejadian dengan korban jiwa
//! terbesar. Rumusnya sama persis dengan agregasi SQL versi PHP, jadi hasil
//! dasbor tidak berubah; PHP tetap jadi fallback bila binary ini tidak ada.
//!
//! Contoh: `bi-hitung ../data.csv --event FLOODS --dari 2000 --sampai 2014`

use std::collections::{BTreeMap, HashMap, HashSet};
use std::env;
use std::fs;
use std::process::exit;

/// Saringan dari argumen baris perintah; kosong berarti tidak menyaring.
#[derive(Default)]
struct Saringan {
    event: String,
    provinsi: String,
    pulau: String,
    kabkota: String,
    dari: Option<i64>,
    sampai: Option<i64>,
}

/// Satu baris kejadian yang relevan untuk hitungan dasbor.
struct Kejadian {
    event: String,
    province: String,
    district: String,
    date_ymd: String,
    deaths: f64,
    injured: f64,
    affected: f64,
}

/// Mengurai teks CSV menjadi baris-baris kolom, menghormati tanda kutip.
/// Hanya kolom pada `simpan` yang isinya disimpan (kolom lain jadi kosong),
/// dan penguraian berjalan per byte supaya kolom komentar yang besar cepat dilewati.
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

/// Mengubah sel angka menjadi f64; kosong atau rusak dianggap 0 seperti SUM SQL.
fn angka(teks: &str) -> f64 {
    teks.trim().parse::<f64>().unwrap_or(0.0)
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
            c if (c as u32) < 0x20 => hasil.push_str(&format!("\\u{:04x}", c as u32)),
            c => hasil.push(c),
        }
    }
    hasil
}

/// Menulis angka JSON tanpa ekor .0 bila bulat, sama seperti keluaran SQLite.
fn angka_json(n: f64) -> String {
    if n.fract() == 0.0 && n.abs() < 9.0e15 {
        format!("{}", n as i64)
    } else {
        format!("{n}")
    }
}

/// Mengurutkan peta hitungan menurun, seri diurutkan nama menaik agar stabil.
fn urut_menurun(peta: &BTreeMap<String, i64>) -> Vec<(&String, &i64)> {
    let mut daftar: Vec<(&String, &i64)> = peta.iter().collect();
    daftar.sort_by(|a, b| b.1.cmp(a.1).then_with(|| a.0.cmp(b.0)));
    daftar
}

/// Menulis peta nama->hitungan sebagai objek JSON mengikuti urutan menurun.
fn peta_json(peta: &BTreeMap<String, i64>, batas: Option<usize>) -> String {
    let mut daftar = urut_menurun(peta);
    if let Some(b) = batas {
        daftar.truncate(b);
    }
    let isi: Vec<String> = daftar
        .iter()
        .map(|(nama, c)| format!("\"{}\":{}", lolos_json(nama), c))
        .collect();
    format!("{{{}}}", isi.join(","))
}

/// Memetakan provinsi dataset ke pulau/kepulauannya untuk saringan peta.
fn pulau_dari_provinsi(provinsi: &str) -> &'static str {
    match provinsi {
        "PEMERINTAH ACEH" | "SUMATERA UTARA" | "SUMATERA BARAT" | "RIAU"
        | "KEPULAUAN RIAU" | "JAMBI" | "SUMATERA SELATAN" | "BENGKULU"
        | "LAMPUNG" | "BANGKA-BELITUNG" => "Sumatera",
        "BANTEN" | "DKI JAKARTA" | "JAWA BARAT" | "JAWA TENGAH"
        | "DI YOGYAKARTA" | "JAWA TIMUR" => "Jawa",
        "KALIMANTAN BARAT" | "KALIMANTAN TENGAH" | "KALIMANTAN SELATAN"
        | "KALIMANTAN TIMUR" | "KALIMANTAN UTARA" => "Kalimantan",
        "SULAWESI UTARA" | "GORONTALO" | "SULAWESI TENGAH" | "SULAWESI BARAT"
        | "SULAWESI SELATAN" | "SULAWESI TENGGARA" => "Sulawesi",
        "BALI" | "NUSA TENGGARA BARAT" | "NUSA TENGGARA TIMUR" => "Bali-Nusa Tenggara",
        "MALUKU" | "MALUKU UTARA" => "Maluku",
        "PAPUA BARAT" | "PAPUA" => "Papua",
        _ => "",
    }
}

/// Membaca saringan dari argumen; argumen pertama adalah path data.csv.
fn baca_argumen() -> (String, Saringan) {
    let args: Vec<String> = env::args().skip(1).collect();
    let mut saringan = Saringan::default();
    let mut path = String::new();
    let mut i = 0;
    while i < args.len() {
        match args[i].as_str() {
            "--event" if i + 1 < args.len() => {
                saringan.event = args[i + 1].clone();
                i += 2;
            }
            "--provinsi" if i + 1 < args.len() => {
                saringan.provinsi = args[i + 1].clone();
                i += 2;
            }
            "--pulau" if i + 1 < args.len() => {
                saringan.pulau = args[i + 1].clone();
                i += 2;
            }
            "--kabkota" if i + 1 < args.len() => {
                saringan.kabkota = args[i + 1].clone();
                i += 2;
            }
            "--dari" if i + 1 < args.len() => {
                saringan.dari = args[i + 1].parse().ok();
                i += 2;
            }
            "--sampai" if i + 1 < args.len() => {
                saringan.sampai = args[i + 1].parse().ok();
                i += 2;
            }
            lain => {
                path = lain.to_string();
                i += 1;
            }
        }
    }
    (path, saringan)
}

/// Titik masuk: baca CSV, saring, hitung, cetak JSON ke stdout.
fn main() {
    let (path, saringan) = baca_argumen();
    if path.is_empty() {
        eprintln!("Pemakaian: bi-hitung <data.csv> [--event X] [--provinsi Y] [--pulau Z] [--kabkota KODE] [--dari N] [--sampai N]");
        exit(2);
    }
    let teks = fs::read_to_string(&path).unwrap_or_else(|e| {
        eprintln!("Tidak bisa membaca {path}: {e}");
        exit(1);
    });
    // Header dibaca dulu untuk tahu kolom mana saja yang perlu disimpan.
    let baris_header = teks.lines().next().unwrap_or("");
    let header_awal: Vec<String> = baris_header.split(',').map(|h| h.trim().to_string()).collect();
    let perlu = ["Event", "Province", "Code District", "District", "Date (YMD)", "Comments", "Source",
                 "Serial", "Deaths", "Injured", "Affected", "Houses Destroyed",
                 "Houses Damaged", "Tahun"];
    let simpan: Vec<usize> = perlu.iter()
        .filter_map(|nama| header_awal.iter().position(|h| h == nama))
        .collect();
    let semua = urai_csv(&teks, &simpan);
    if semua.is_empty() {
        eprintln!("CSV kosong: {path}");
        exit(1);
    }
    let header = &semua[0];

    // Indeks kolom dicari sekali, bukan per baris.
    let idx = |nama: &str| header.iter().position(|h| h == nama).unwrap_or(usize::MAX);
    let (i_event, i_prov, i_kode_district, i_district, i_date, i_comments, i_source, i_serial) =
        (idx("Event"), idx("Province"), idx("Code District"), idx("District"), idx("Date (YMD)"),
         idx("Comments"), idx("Source"), idx("Serial"));
    let (i_deaths, i_injured, i_affected, i_hd, i_hdam, i_tahun) =
        (idx("Deaths"), idx("Injured"), idx("Affected"), idx("Houses Destroyed"),
         idx("Houses Damaged"), idx("Tahun"));
    // Mengambil sel baris pada indeks kolom; kosong bila indeks tidak ada.
    fn ambil<'a>(baris: &'a [String], i: usize) -> &'a str {
        baris.get(i).map(|s| s.as_str()).unwrap_or("")
    }

    // Statistik kualitas + agregasi dihitung sambil jalan, tanpa menyimpan
    // semua baris: hanya daftar unik, peta hitungan, dan calon sepuluh teratas.
    let (mut kosong_district, mut kosong_comments, mut kosong_source) = (0i64, 0i64, 0i64);
    let mut dampak_nol = 0i64;
    let mut serials: HashSet<&str> = HashSet::new();
    let mut duplikat_serial = 0i64;
    let mut tahun_unik: HashSet<i64> = HashSet::new();
    let mut events_set: HashSet<&str> = HashSet::new();
    let mut provinces_set: HashSet<&str> = HashSet::new();
    let (mut total, mut cocok_n) = (0i64, 0i64);
    let (mut deaths, mut injured, mut affected, mut houses) = (0.0, 0.0, 0.0, 0.0);
    let mut per_tahun: BTreeMap<i64, i64> = BTreeMap::new();
    let mut per_event: HashMap<&str, i64> = HashMap::new();
    let mut per_prov: HashMap<&str, i64> = HashMap::new();
    // Daftar kab/kota seluruh dataset untuk pilihan peta: kode -> (nama, provinsi, jumlah).
    let mut daftar_kab: BTreeMap<&str, (&str, &str, i64)> = BTreeMap::new();
    let mut teratas: Vec<Kejadian> = Vec::new();

    for baris in &semua[1..] {
        if baris.len() < header.len() {
            continue;
        }
        total += 1;
        let event = ambil(baris, i_event);
        let province = ambil(baris, i_prov);
        let d = angka(ambil(baris, i_deaths));
        let inj = angka(ambil(baris, i_injured));
        let aff = angka(ambil(baris, i_affected));
        let tahun = angka(ambil(baris, i_tahun)) as i64;
        if ambil(baris, i_district).is_empty() { kosong_district += 1; }
        if ambil(baris, i_comments).is_empty() { kosong_comments += 1; }
        if ambil(baris, i_source).is_empty() { kosong_source += 1; }
        if d == 0.0 && inj == 0.0 && aff == 0.0 { dampak_nol += 1; }
        if !serials.insert(ambil(baris, i_serial)) { duplikat_serial += 1; }
        tahun_unik.insert(tahun);
        events_set.insert(event);
        provinces_set.insert(province);
        let kode_district = ambil(baris, i_kode_district);
        if !kode_district.is_empty() && !ambil(baris, i_district).is_empty() {
            let entri = daftar_kab.entry(kode_district)
                .or_insert((ambil(baris, i_district), province, 0));
            entri.2 += 1;
        }

        // Saringan yang sama dengan klausa WHERE versi PHP.
        if !saringan.event.is_empty() && event != saringan.event { continue; }
        if !saringan.provinsi.is_empty() && province != saringan.provinsi { continue; }
        if !saringan.pulau.is_empty() && pulau_dari_provinsi(province) != saringan.pulau { continue; }
        if !saringan.kabkota.is_empty() && ambil(baris, i_kode_district) != saringan.kabkota { continue; }
        if saringan.dari.map_or(false, |dari| tahun < dari) { continue; }
        if saringan.sampai.map_or(false, |sampai| tahun > sampai) { continue; }

        cocok_n += 1;
        deaths += d;
        injured += inj;
        affected += aff;
        houses += angka(ambil(baris, i_hd)) + angka(ambil(baris, i_hdam));
        *per_tahun.entry(tahun).or_insert(0) += 1;
        *per_event.entry(event).or_insert(0) += 1;
        *per_prov.entry(province).or_insert(0) += 1;

        // Calon sepuluh korban jiwa terbesar: simpan hanya yang berpeluang.
        let ambang = teratas.iter().map(|k| k.deaths).fold(f64::INFINITY, f64::min);
        if teratas.len() < 10 || d > ambang {
            teratas.push(Kejadian {
                event: event.to_string(),
                province: province.to_string(),
                district: ambil(baris, i_district).to_string(),
                date_ymd: ambil(baris, i_date).to_string(),
                deaths: d,
                injured: inj,
                affected: aff,
            });
            if teratas.len() > 10 {
                teratas.sort_by(|a, b| b.deaths.partial_cmp(&a.deaths).unwrap_or(std::cmp::Ordering::Equal));
                teratas.truncate(10);
            }
        }
    }

    // Sepuluh korban jiwa terbesar; seri diurutkan tanggal lalu jenis.
    teratas.sort_by(|a, b| {
        b.deaths
            .partial_cmp(&a.deaths)
            .unwrap_or(std::cmp::Ordering::Equal)
            .then_with(|| a.date_ymd.cmp(&b.date_ymd))
            .then_with(|| a.event.cmp(&b.event))
    });
    teratas.truncate(10);

    // Daftar unik terurut nama seperti SELECT DISTINCT ... ORDER BY.
    let mut events: Vec<&str> = events_set.into_iter().collect();
    events.sort();
    let mut provinces: Vec<&str> = provinces_set.into_iter().collect();
    provinces.sort();
    let per_event: BTreeMap<String, i64> = per_event.into_iter().map(|(k, v)| (k.to_string(), v)).collect();
    let per_prov: BTreeMap<String, i64> = per_prov.into_iter().map(|(k, v)| (k.to_string(), v)).collect();

    let daftar = |nama: &[&str]| {
        nama.iter()
            .map(|n| format!("\"{}\"", lolos_json(n)))
            .collect::<Vec<_>>()
            .join(",")
    };
    let tahun_json = per_tahun
        .iter()
        .map(|(t, c)| format!("\"{t}\":{c}"))
        .collect::<Vec<_>>()
        .join(",");
    // Daftar kab/kota sebagai array [kode, nama, provinsi, jumlah], urut provinsi lalu nama.
    let mut kab_urut: Vec<(&&str, &(&str, &str, i64))> = daftar_kab.iter().collect();
    kab_urut.sort_by(|a, b| a.1.1.cmp(b.1.1).then_with(|| a.1.0.cmp(b.1.0)));
    let kab_json = kab_urut
        .iter()
        .map(|(kode, (nama, prov, c))| {
            format!("[\"{}\",\"{}\",\"{}\",{}]", lolos_json(kode), lolos_json(nama), lolos_json(prov), c)
        })
        .collect::<Vec<_>>()
        .join(",");
    let top_json = teratas
        .iter()
        .map(|k| {
            format!(
                "{{\"date_ymd\":\"{}\",\"event\":\"{}\",\"province\":\"{}\",\"district\":\"{}\",\"deaths\":{},\"injured\":{},\"affected\":{}}}",
                lolos_json(&k.date_ymd),
                lolos_json(&k.event),
                lolos_json(&k.province),
                lolos_json(&k.district),
                angka_json(k.deaths),
                angka_json(k.injured),
                angka_json(k.affected),
            )
        })
        .collect::<Vec<_>>()
        .join(",");

    let tahun_min = tahun_unik.iter().min().copied().unwrap_or(0);
    let tahun_max = tahun_unik.iter().max().copied().unwrap_or(0);
    println!(
        "{{\"mesin\":\"rust\",\"kualitas\":{{\"total\":{},\"kolom\":{},\"tahun_min\":{},\"tahun_max\":{},\"tahun_unik\":{},\"kosong_district\":{},\"kosong_comments\":{},\"kosong_source\":{},\"dampak_nol\":{},\"duplikat_serial\":{}}},\"events\":[{}],\"provinces\":[{}],\"kpi\":{{\"events\":{},\"deaths\":{},\"injured\":{},\"affected\":{},\"houses\":{}}},\"perYear\":{{{}}},\"perEvent\":{},\"topProv\":{},\"perProv\":{},\"districts\":[{}],\"top\":[{}]}}",
        total, header.len(), tahun_min, tahun_max, tahun_unik.len(),
        kosong_district, kosong_comments, kosong_source, dampak_nol, duplikat_serial,
        daftar(&events),
        daftar(&provinces),
        cocok_n,
        angka_json(deaths),
        angka_json(injured),
        angka_json(affected),
        angka_json(houses),
        tahun_json,
        peta_json(&per_event, None),
        peta_json(&per_prov, Some(10)),
        peta_json(&per_prov, None),
        kab_json,
        top_json,
    );
}
