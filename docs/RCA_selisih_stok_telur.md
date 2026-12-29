# Analisa Penyebab (RCA): Stok Telur Gudang Berubah Sendiri (+0,9 kg menjadi −0,9 kg)

Tanggal analisa: 10 Des 2026
Aplikasi: Nochi Farm Input (menu Gudang > Telur)

## Ringkasan

Stok telur di Gudang tampil +0,9 kg pada 9 Des, lalu −0,9 kg pada 10 Des, padahal tidak ada
input baru yang mengubahnya. Selisih ini bukan salah input user. Penyebabnya adalah cara
sistem menghitung **berat telur pecah** yang ikut mengurangi stok.

## Kronologi singkat

| Tanggal | Kejadian |
|---|---|
| 27 Nov | Telur pecah mulai dibatasi: hanya pecah sampai 27 Nov yang mengurangi stok. |
| 28 Nov | Koreksi gudang `koreksi_stok_telur_kg` diatur owner ke 14,6 kg. Stok fisik 29 peti cocok dengan layar. |
| 29 Nov | Terjual 64 peti (2 trip), stok praktis habis (sekitar 0). |
| 9 Des | Stok tampil +0,9 kg. |
| 10 Des (Kamis) | Stok tampil −0,9 kg, tanpa ada input apa pun. |

## Penyebab utama

Berat telur pecah tidak disimpan. Setiap halaman dibuka, sistem menghitung ulang:

    berat pecah = jumlah butir pecah x berat telur standar pada umur ayam saat tanggal produksi

Umur ayam dihitung dari dua bagian yang tidak sejajar:

1. Umur kloter sekarang = umur awal + jumlah minggu penuh sejak tanggal masuk kloter (sampai hari ini).
2. Selisih minggu antara tanggal produksi dan hari ini (dihitung mundur dari hari ini).

Kloter 1 masuk 9 Juli 2026 dan Kloter 2 masuk 27 Agustus 2026, keduanya hari **Kamis**.
Setiap Kamis umur kloter naik 1 minggu, tapi bagian kedua belum ikut naik. Akibatnya
semua catatan telur pecah di masa lalu dihitung dengan umur yang salah (selisih 1 minggu),
berat standarnya berubah, dan total kg pecah yang mengurangi stok ikut berubah.

Hasil uji pada data produksi:

| Waktu | Stok | Berat pecah |
|---|---|---|
| Rabu 23:59 | +0,9 kg | 2,6 kg |
| Kamis 00:01 | −0,9 kg | 4,7 kg |
| Rabu berikutnya | +0,9 kg | 2,6 kg |

Pola ini berulang setiap minggu. Data di database tidak berubah sama sekali; hanya hasil hitungnya.

## Faktor yang memperparah

- Telur pecah ikut mengurangi stok gudang, padahal itu seharusnya hanya informasi (kartu "Rusak").
- Pengurangan telur pecah hanya berlaku sampai tanggal 27 Nov (aturan di kode), sehingga stok
  bergantung pada angka lama yang dihitung ulang terus-menerus.
- Stok gudang diperlakukan sebagai hasil hitungan otomatis, bukan hanya hasil input user.

## Perbaikan yang dilakukan

1. **Umur ayam dihitung stabil** (`ProductionStandardService.php`, fungsi `getDynamicAgeWeeks`):
   umur = umur awal kloter + selisih minggu antara tanggal masuk kloter dan tanggal yang diminta.
   Tidak lagi bergantung pada hari ini.
2. **Stok telur tidak lagi dipengaruhi telur pecah** (`OutboundIntegrationService.php`):
   stok = telur masuk - telur keluar, apa adanya, tanpa pembulatan. Telur pecah tetap tampil di kartu Rusak.
3. **Penyesuaian tetap 87,8 kg** pada stok keseluruhan, supaya stok sama dengan kondisi fisik
   gudang per 10 Des 2026 (0 peti). Angka ini mewakili telur pecah sampai 27 Nov yang dulu
   dikurangi otomatis. Koreksi owner (`koreksi_stok_telur_kg` = 14,6) tidak diubah.

Hasil: stok 0 Peti + 0,0 Kg dan tidak berubah saat tanggal berganti.

## Cara memastikan (sudah diuji)

- Simulasi 30 hari lewat web (input produksi, telur masuk/keluar manual, penjualan pusat,
  trip lengkap dengan penjualan dan telur kembali, pergantian hari termasuk Kamis):
  selisih 0, tanpa error input.
- Stok tetap sama saat dicek di tanggal-tanggal setelahnya.

## Langkah upload ke server

1. Backup dua file lama di server dan export database.
2. Upload hanya:
   - `app/Services/OutboundIntegrationService.php`
   - `app/Services/ProductionStandardService.php`
3. **Jangan upload `.env`** (di komputer lokal sudah diarahkan ke database uji).
4. Jalankan `php artisan optimize:clear` bila hosting memakai cache.
5. Cek Gudang > Telur: stok harus 0 Peti. Bila tidak 0, cek apakah ada input setelah file database
   diunduh (10 Des 2026 pukul 09:15). Selisihnya adalah input baru, bukan bug.

## Pencegahan ke depan

- Stok gudang hanya berubah karena input user. Jangan menambah perhitungan otomatis lain ke stok.
- Telur pecah hanya informasi. Jangan memakai "telur keluar manual" untuk penjualan karena
  sistem menganggapnya telur rusak (menambah kartu Rusak).
- Telur masuk dari luar kandang harus diinput di Gudang > Telur > Masuk (satuan Peti atau Kg,
  bukan Butir) pada tanggal sebenarnya.
- Bila stok fisik dihitung ulang dan beda dengan sistem, catat selisihnya sebagai transaksi
  masuk/keluar bertanggal, bukan dengan mengubah umur atau rumus.
- Penyesuaian tetap 87,8 kg di kode diberi komentar `shortcut`. Ganti hanya bila gudang
  dihitung ulang secara resmi.

## Batasan

- Belum diuji: edit/hapus transaksi setelah dibuat, penjualan stand, penjualan pakan.
- Setelah upload, satu penjualan nyata dari aplikasi Penjualan sebaiknya dicoba sekali.
