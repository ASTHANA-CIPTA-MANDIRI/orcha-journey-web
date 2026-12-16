# Find Your Journey — yang sudah ada, dan yang belum

Halaman kuis di `public/find-your-journey/index.html`. Berkas statis: tidak
melewati Laravel, tanpa sesi dan tanpa token CSRF. Dipakai di booth pameran,
bergantian oleh banyak orang, dan layarnya bersih sendiri setelah 90 detik.

## Yang sudah berdiri (16 Des 2026)

- Rute & destinasi akhir disusun dari jawaban kuis atas 26 wilayah se-Indonesia,
  disaring oleh waktu dan anggaran yang dijawab peserta, dan dibatasi ke wilayah
  yang BENAR-BENAR ada di katalog Orcha.
- `GET /api/find-your-journey/katalog` — destinasi & paket tayang, terbuka.
- `POST /api/find-your-journey/peserta` — satu-satunya jalur tulis untuk umum.
- `GET /api/v1/find-your-journey/peserta` dan `.../{voucher}` — jalur berkunci
  untuk layar admin di lemon. Yang kedua ikut mengirim `jawaban_rinci`:
  pertanyaan & jawaban yang sungguh dipilih, DIBACA dari halaman kuisnya sendiri
  (`App\Support\FindYourJourney\KuisFindYourJourney`), bukan disalin ke PHP.
- Layar hasil: destinasi jadi judul, alasan dari jawaban, satu paket nyata
  berharga, dua alternatif, voucher, dan tombol kirim ke WhatsApp.
- Layar pilih tempat: 175 nama tempat, masing-masing dengan jenisnya yang
  diturunkan dari namanya sendiri atau dari `scene` wilayahnya.

## Yang BELUM dikerjakan, beserta sebabnya

Urutan berat: uang & data bocor > data hilang > alur macet > tampilan.

```
[SEDANG] public/find-your-journey/index.html — 175 nama tempat masih diketik
         di halaman, tidak datang dari katalog Orcha.
  Munculkan: buka wilayah mana pun di layar "mau ke mana dulu?"
  Terjadi:   nama tempatnya tetap hidup walau Orcha menghapus/mengganti
             destinasinya; tidak ada yang akan menyadarinya.
  Seharusnya: tempat ikut katalog, dengan daftar tetap sebagai cadangan untuk
             wilayah yang katalognya belum punya tempat.
  Rugi:      peserta memilih tempat yang tidak lagi dijual — baru ketahuan
             saat staf menelepon.
```

```
[SEDANG] public/find-your-journey/index.html — tidak ada versi bahasa Inggris.
  Munculkan: `<html lang="id">`; situsnya sendiri punya /tour-packages,
             /about-us, dan trait PunyaTerjemahan.
  Terjadi:   pengunjung asing di booth tidak bisa memakainya sama sekali.
  Seharusnya: satu sakelar bahasa, teksnya dari satu objek terjemahan.
  Rugi:      alur macet untuk sebagian pengunjung; bukan uang maupun data.
```

```
[RINGAN] public/find-your-journey/index.html — hanya 1 dari 26 wilayah punya
         latar foto penuh layar (Labuan Bajo).
  Munculkan: selesaikan kuis sampai wilayah mana pun selain Labuan Bajo.
  Terjadi:   layar hasilnya terasa berbeda jenis — yang satu berfoto, 25
             lainnya bergambar peta.
  Seharusnya: foto katalog Orcha dipakai juga sebagai latar, atau tidak satu
             pun memakainya.
  Rugi:      tampilan.
```

```
[RINGAN] Tidak ada cara staf memutar ulang hasil seorang peserta di booth.
  Munculkan: peserta bertanya "tadi hasil saya apa?" sesudah layarnya bersih.
  Terjadi:   staf membuka lemon di HP, membaca barisnya, dan membacakannya.
  Seharusnya: `?voucher=ORCHA-XXXXX` membuka langsung layar hasilnya.
  Rugi:      alur macet sebentar; datanya sendiri aman.
```

```
[SEDANG] public/find-your-journey/index.html — tombol "Kirim ke WhatsApp
         Orcha" bisa jatuh di bawah lipatan pada layar setinggi 720px.
  Munculkan: selesaikan kuis sampai destinasi yang keterangannya panjang
             (mis. Danau Toba), lalu ukur di 1280x720 — `rwa` top = 850.
  Terjadi:   tombol yang MEMBUKA percakapan dengan Orcha harus dicari dengan
             menggulir, dan layarnya bersih sendiri dalam 90 detik.
  Seharusnya: terlihat tanpa menggulir di tiap tinggi layar yang wajar.
  Rugi:      calon pelanggan hilang — bukan tampilan. Sejak tautannya menuju
             nomor Orcha, tombol ini satu-satunya hal di layar yang
             menempatkan peserta di kotak masuk Orcha sebelum ia pergi.
  Catatan:   SUDAH ADA sebelum tautannya diarahkan ke Orcha — diukur dengan
             label lama ("Kirim ke WhatsApp"), letaknya sama persis (top 850,
             tombol Selesai 782). Yang berubah cuma taruhannya. Tingginya
             bergantung panjang keterangan destinasi, jadi tidak muncul di
             setiap hasil; layar booth yang lebih tinggi menyembunyikannya
             lagi. Perbaikannya kemungkinan memindahkan deret tombol ke
             bar yang menempel di dasar panel.
```

## Mengukur tampilannya

Halaman ini TIDAK ikut `tests/browser/ukur-pratinjau.sh` (ia berkas statis,
bukan tangkapan Blade). Ukur langsung terhadap server yang jalan:

```bash
php artisan serve --port=8099 &
node tests/browser/ukur.mjs http://127.0.0.1:8099/find-your-journey/index.html 390 844 /tmp/a.png <probe>
```

Probe yang menelusuri alurnya sampai layar hasil ada di catatan sesi; intinya
menyetop `fetch` ke `/peserta` supaya tidak menulis data uji ke basis data.
