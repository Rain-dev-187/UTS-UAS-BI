# Dasbor Bencana Indonesia — Full Rust

Dasbor Business Intelligence Kelompok 8, versi **full Rust**: tidak ada PHP dan
tidak ada SQLite. Satu program Rust membaca `data.csv`, menghitung semua
angka, dan menyajikan halamannya sendiri. Navigasinya bilah tab melayang di
bagian atas, tanpa bilah samping.

Data: BNPB/DIBI bersih, 17.878 kejadian tahun 1815–2014. Saringan yang sama
seperti versi sebelumnya: jenis bencana, pulau, provinsi, kabupaten/kota,
dan rentang tahun. Angkanya sama persis dengan versi PHP.

## Cara menjalankan di Windows

Syarat: Rust sudah terpasang (cek dengan `rustc --version`).

1. Buka PowerShell biasa (bukan sebagai administrator).
2. Masuk ke folder ini, contoh:

   ```powershell
   cd D:\dasbor-bencana-rust
   ```

3. Build sekali:

   ```powershell
   cargo build --release
   ```

4. Jalankan programnya:

   ```powershell
   .\target\release\dasbor-bencana-rust.exe
   ```

5. Buka peramban ke <http://localhost:8000>.

Berhenti: tekan `Ctrl+C` di jendela PowerShell itu.

## Port lain

Kalau port 8000 sedang dipakai, beri nomor port sebagai argumen:

```powershell
.\target\release\dasbor-bencana-rust.exe 8001
```

lalu buka <http://localhost:8001>. Bisa juga lewat env `PORT`.

## Catatan

- Program tidak memakai crate dari internet, jadi build tidak perlu unduhan.
- `data.csv` harus tetap di folder ini (di samping program atau folder
  kerja). Kalau dipindah, set env `DATA_CSV` ke lokasinya.
- Halaman, grafik, peta, dan huruf sudah ditanam di dalam program; folder
  `assets/` disertakan sebagai sumbernya.
- Pemeriksaan cepat angka: buka <http://localhost:8000/api/ringkasan>
  (bisa ditambah saringan, contoh `?event=FLOODS`).
- Jujur soal metode: analisis deskriptif dari satu berkas CSV bersih,
  belum ada gudang data dan belum ada perkiraan masa depan.
