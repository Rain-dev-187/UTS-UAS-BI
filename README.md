# Register Bencana Indonesia — versi anti-slop (PHP + CSS sendiri)

Dasbor Business Intelligence Kelompok 8 untuk dataset bencana BNPB/DIBI yang
sudah dibersihkan (17.878 baris, tahun 1815–2014). Desainnya register arsip:
obsidian kehijauan, kuning kapur, dan tembaga (palet planet pikiran), huruf
Instrument Serif yang disertakan lokal, tanpa kartu generik dan tanpa Tailwind.

## Isi folder
- `index.php` — halaman dasbor (query SQL ke database SQLite)
- `bencana.db` — database SQLite (17.878 baris, tabel `bencana`)
- `import_csv.php` — membangun ulang `bencana.db` dari `data.csv` (jalankan: `php import_csv.php`)
- `data.csv` — dataset bersih (26 kolom)
- `assets/` — Chart.js dan huruf Instrument Serif (lisensi OFL disertakan)

## Cara menjalankan (Windows, tanpa Docker)
1. Buka terminal di folder ini, jalankan: `php -S localhost:8000`
2. Buka browser: http://localhost:8000

Bila `bencana.db` belum ada, jalankan dulu `php import_csv.php` sekali.
Semua aset lokal, jadi dasbor ini bisa dibuka tanpa internet.

## Fitur
- Filter jenis bencana, provinsi, dan rentang tahun
- Ringkasan hasil filter dan jenis bencana terbanyak pada hasil tersebut
- Pesan keadaan kosong bila filter tidak menemukan kejadian
- Grafik tren per tahun, sebaran jenis, 10 provinsi terbanyak
- Tabel 10 kejadian dengan korban jiwa terbesar

## Teknologi
PHP + PDO SQLite (agregasi SQL: SUM, GROUP BY, ORDER BY), CSS sendiri,
Chart.js dari folder `assets/` (offline).
