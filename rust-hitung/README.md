# Mesin hitung Rust — dasbor BI Kelompok 8

Binary kecil tanpa dependensi luar yang mengerjakan semua hitungan dasbor:
KPI, tren per tahun, sebaran per jenis, sepuluh provinsi terbanyak, sepuluh
korban jiwa terbesar, dan statistik kualitas data. Masukannya `data.csv` dan
saringan dari argumen, keluarannya satu JSON. Rumusnya sama persis dengan
agregasi SQL versi PHP, jadi angka dasbor tidak berubah.

## Cara pasang (opsional)

Dasbor tetap jalan tanpa Rust (fallback PHP/SQLite). Untuk memakai Rust:

1. Pasang Rust dari https://rustup.rs bila belum ada.
2. Di folder ini jalankan: `cargo build --release`
3. Jalankan dasbor seperti biasa: `php -S localhost:8000` dari folder dasbor.

PHP mencari binary di `bi-hitung(.exe)` di folder dasbor atau
`rust-hitung/target/release/bi-hitung(.exe)`. Kaki dasbor menunjukkan mesin
yang aktif: "mesin hitung: Rust" atau "PHP (fallback)".

## Pemakaian langsung

```
bi-hitung ../data.csv --event FLOODS --dari 2000 --sampai 2014
```
