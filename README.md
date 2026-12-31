# Register Bencana Indonesia — dasbor BI (full Rust + versi PHP)

Dasbor Business Intelligence Kelompok 8 untuk dataset bencana BNPB/DIBI yang
sudah dibersihkan (17.878 baris, tahun 1815–2014). Desainnya register arsip:
obsidian kehijauan, kuning kapur, dan tembaga (palet planet pikiran), huruf
Instrument Serif yang disertakan lokal, tanpa kartu generik dan tanpa Tailwind.

## Isi folder
- `index.php` — halaman dasbor (hitungan Rust bila binary ada, fallback SQL SQLite)
- `rust-hitung/` — mesin hitung Rust tanpa dependensi (lihat README di dalamnya)
- `bencana.db` — database SQLite (17.878 baris, tabel `bencana`)
- `import_csv.php` — membangun ulang `bencana.db` dari `data.csv` (jalankan: `php import_csv.php`)
- `data.csv` — dataset bersih (26 kolom)
- `assets/` — Chart.js dan huruf Instrument Serif (lisensi OFL disertakan)
- `dasbor-bencana-rust/` — versi full Rust, tanpa PHP (lihat README di dalamnya)

## Cara menjalankan versi full Rust (Windows, tanpa Docker)
1. Buka terminal di folder `dasbor-bencana-rust/`
2. Build sekali: `cargo build --release`
3. Jalankan: `.\target\release\dasbor-bencana-rust.exe`
4. Buka browser: http://localhost:8000

Port lain: `dasbor-bencana-rust.exe 8001`. Semua aset lokal, jadi dasbor
ini bisa dibuka tanpa internet.

## Cara menjalankan versi PHP (Windows, tanpa Docker)
1. Buka terminal di folder ini, jalankan: `php -S localhost:8000`
2. Buka browser: http://localhost:8000

Bila `bencana.db` belum ada, jalankan dulu `php import_csv.php` sekali.

## Fitur
- Filter jenis bencana, provinsi, dan rentang tahun
- Ringkasan hasil filter dan jenis bencana terbanyak pada hasil tersebut
- Pesan keadaan kosong bila filter tidak menemukan kejadian
- Grafik tren per tahun, sebaran jenis, 10 provinsi terbanyak
- Tabel 10 kejadian dengan korban jiwa terbesar
- Definisi KPI tertulis di bawah angka KPI
- Bagian pipeline data 5 tahap dan catatan jujur soal data warehouse
- Bagian kualitas data (kelengkapan kab/kota, sumber, komentar; dampak nol)
  dan tabel lineage dari asal sampai penyajian

## Teknologi
Mesin hitung Rust (`rust-hitung/`, membaca data.csv, keluaran JSON) dengan
fallback PHP + PDO SQLite (agregasi SQL: SUM, GROUP BY, ORDER BY) yang hasil
angkanya sama persis. CSS sendiri, Chart.js dari folder `assets/` (offline).
Di laptop tanpa binary Rust dasbor tetap jalan penuh lewat fallback.

## Versi full Rust
Folder `dasbor-bencana-rust/` adalah versi full Rust (tanpa PHP, tanpa
SQLite): satu program Rust membaca `data.csv`, navigasi bilah tab melayang
di atas tanpa bilah samping. Cara menjalankan ada di README folder itu:
`cargo build --release`, lalu jalankan hasilnya dan buka
http://localhost:8000.
