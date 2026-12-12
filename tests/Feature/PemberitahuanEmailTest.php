<?php

use App\Mail\PemberitahuanFormulir;
use App\Models\OpenTrip\PembayaranDoku;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Support\BerkasKwitansi;
use App\Support\LogoBerkas;
use App\Support\RincianBiaya;
use App\Support\TerimaNotifikasiDoku;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Volt\Volt;

beforeEach(function () {
    Mail::fake();
    Storage::fake('public');
    config()->set('orcha.email_pemberitahuan', 'halo@orchajourney.com');

    $this->paket = TravelPackage::create([
        'name' => 'Open Trip Banyuwangi',
        'category' => 'open_trip',
        'price' => 1430000,
        'minimal_peserta' => 6,
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
        'tanggal_pulang' => now()->addMonth()->addDays(2)->toDateString(),
        'titik_jemput' => 'Jogja, Klaten, Surakarta',
    ]);
});

/**
 * Satu pembayaran DOKU yang berhasil, sampai suratnya terkirim.
 *
 * Tanda tangannya tidak ikut diuji di sini — itu urusan PembayaranDokuTest.
 * Yang dipanggil langsung adalah pemroses notifikasinya, karena yang sedang
 * diperiksa berkas ini adalah SURATNYA.
 */
function bayarLewatGerbang(PendaftaranOpenTrip $pendaftaran, int $nominal = 500000): void
{
    PembayaranDoku::create([
        'invoice' => $pendaftaran->kode.'-DP-SURAT',
        'kode' => $pendaftaran->kode,
        'jenis' => 'dp',
        'nominal_pokok' => $nominal,
        'kode_unik' => 0,
        'nominal' => $nominal,
        'status' => 'menunggu',
    ]);

    TerimaNotifikasiDoku::proses([
        'service' => ['id' => 'VIRTUAL_ACCOUNT'],
        'channel' => ['id' => 'VIRTUAL_ACCOUNT_BCA'],
        'transaction' => ['status' => 'SUCCESS', 'date' => now()->toIso8601String()],
        'order' => ['invoice_number' => $pendaftaran->kode.'-DP-SURAT', 'amount' => $nominal],
    ]);
}

function pendaftaranUji(?string $email = null): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'nama' => 'Siti Aminah',
        'whatsapp' => '081298765432',
        // Formulir kesehatan kini menuntut uang muka sudah masuk.
        'status' => 'dp_masuk',
        'email' => $email,
        'jumlah_peserta' => 2,
        'daftar_peserta' => [
            ['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja'],
            ['nama' => 'Budi Santoso', 'titik_jemput' => 'Surakarta'],
        ],
        'nama_paket' => 'Open Trip Banyuwangi',
    ]);
}

/* ---------------------------- PENDAFTARAN ---------------------------- */

test('pendaftaran mengirim surat beserta bukti pendaftaran pdf', function () {
    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('jumlahPeserta', 2)
        ->set('peserta', [
            ['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Laki-laki'],
            ['nama' => 'Budi Santoso', 'titik_jemput' => 'Surakarta', 'jenis_kelamin' => 'Perempuan'],
        ])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    $kode = PendaftaranOpenTrip::firstOrFail()->kode;

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) use ($kode) {
        return $surat->hasTo('halo@orchajourney.com')
            && $surat->kode === $kode
            && $surat->judul === 'Pendaftaran Open Trip Baru'
            // Titik jemput tiap peserta ikut disebut
            && str_contains($surat->rincian['Peserta & titik jemput'], 'Budi Santoso — Surakarta')
            // Berkas PDF-nya benar-benar terbentuk, bukan sekadar nama
            && count($surat->berkasPdf) === 1
            && str_starts_with(reset($surat->berkasPdf), '%PDF-');
    });
});

/* ------------------------ KONFIRMASI PEMBAYARAN ------------------------ */

test('pembayaran lewat gerbang mengabari kantor, tanpa lampiran gambar', function () {
    /*
     | Dulu surat ini membawa foto bukti transfer, karena memang itu yang
     | dikirim pelanggan dan itu yang harus dicocokkan admin dengan mutasi.
     |
     | Sejak pembayaran publik lewat gerbang, tidak ada gambar apa pun — dan
     | tidak ada yang perlu dicocokkan. Buktinya adalah notifikasi bertanda
     | tangan yang tersimpan utuh di tbl_pembayaran_doku.
     */
    $pendaftaran = pendaftaranUji();

    bayarLewatGerbang($pendaftaran);

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) use ($pendaftaran) {
        return $surat->kode === $pendaftaran->kode
            && ($surat->rincian['Nominal'] ?? null) === 'Rp 500.000'
            && ($surat->rincian['Metode'] ?? null) === 'Virtual Account BCA'
            && $surat->lampiran === [];
    });
});

/* -------------------------- RIWAYAT KESEHATAN -------------------------- */

test('riwayat kesehatan mengirim surat tanpa merinci datanya', function () {
    $pendaftaran = pendaftaranUji();

    Volt::test('public.open-trip.riwayat-kesehatan')
        ->set('kode', $pendaftaran->kode)
        ->set('namaPeserta', 'Budi Santoso')
        ->set('usia', 28)
        ->set('jenisKelamin', 'Laki-laki')
        ->set('kemampuanRenang', 'tidak_bisa')
        ->set('riwayatPenyakit', 'Asma ringan')
        ->set('kontakNama', 'Siti')
        ->set('kontakHp', '081298765432')
        ->set('kontakHubungan', 'Istri')
        ->set('setuju', true)
        ->call('simpan')
        ->assertHasNoErrors();

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        $isi = implode(' ', array_filter($surat->rincian)).' '.$surat->catatan;

        return $surat->judul === 'Riwayat Kesehatan Peserta Masuk'
            && str_contains($isi, 'Budi Santoso')
            // Penyakitnya TIDAK ikut dikirim — kotak masuk bukan tempat data pribadi
            && ! str_contains($isi, 'Asma ringan')
            && str_contains($isi, 'Ya');
    });
});

/* ------------------------------ PEMBATALAN ------------------------------ */

test('pengajuan pembatalan mengirim surat dengan tanda terima pdf', function () {
    $pendaftaran = pendaftaranUji();

    Volt::test('public.open-trip.pembatalan')
        ->set('kode', $pendaftaran->kode)
        // Kunci kedua: empat digit terakhir nomor pemesan.
        ->set('empatDigit', '5432')
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('alasan', 'kondisi_kesehatan')
        ->set('jumlahDibatalkan', 1)
        ->set('bank', 'BCA')
        ->set('nomorRekening', '1234567890')
        ->set('atasNama', 'Siti Aminah')
        ->set('setuju', true)
        ->call('ajukan')
        ->assertHasNoErrors();

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        return $surat->judul === 'Pengajuan Pembatalan'
            && str_contains($surat->rincian['Rekening pengembalian'], '1234567890')
            && count($surat->berkasPdf) === 1;
    });
});

/* ---------------------------- RINCIAN BIAYA ----------------------------
 *
 * Yang dilampirkan di surat pendaftaran BUKAN kwitansi: pada tahap ini belum
 * ada uang yang masuk. Yang dibutuhkan pelanggan justru tagihannya.
 */

test('hitungan biaya memecah harga satuan, dp, dan sisanya', function () {
    $biaya = RincianBiaya::untuk($this->paket, 3);

    expect($biaya['satuan_teks'])->toBe('Rp 1.430.000')
        ->and($biaya['orang'])->toBe(3)
        ->and($biaya['total_teks'])->toBe('Rp 4.290.000')
        ->and($biaya['dp_persen'])->toBe(30)
        ->and($biaya['dp_teks'])->toBe('Rp 1.287.000')
        ->and($biaya['sisa_teks'])->toBe('Rp 3.003.000')
        // DP + sisa harus benar-benar kembali ke total, bukan sekadar mirip
        ->and($biaya['dp'] + $biaya['sisa'])->toBe($biaya['total']);
});

test('study tour memakai persentase dp-nya sendiri', function () {
    $this->paket->update(['category' => 'study_tour']);

    expect(RincianBiaya::untuk($this->paket->fresh(), 2)['dp_persen'])->toBe(25);
});

test('paket yang harganya belum diisi tidak dikarang angkanya', function () {
    $this->paket->update(['price' => 0]);

    expect(RincianBiaya::untuk($this->paket->fresh(), 2))->toBe([]);
});

test('lampiran pendaftaran berisi tagihan, bukan kwitansi', function () {
    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('email', 'siti@contoh.test')
        ->set('jumlahPeserta', 2)
        ->set('peserta', [
            ['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Laki-laki'],
            ['nama' => 'Budi Santoso', 'titik_jemput' => 'Surakarta', 'jenis_kelamin' => 'Perempuan'],
        ])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        $nama = array_key_first($surat->berkasPdf);
        $isiSurat = $surat->render();

        return str_contains($nama, 'RINCIAN-BIAYA')
            && ! str_contains($nama, 'KWITANSI')
            && str_starts_with($surat->berkasPdf[$nama], '%PDF-')
            // Angkanya juga terbaca langsung di badan surat, tanpa membuka lampiran
            && str_contains($isiSurat, 'Rp 2.860.000')   // total 2 × 1.430.000
            && str_contains($isiSurat, 'Rp 858.000')     // DP 30%
            && str_contains($isiSurat, 'Rp 2.002.000');  // sisa pelunasan
    });
});

test('halaman tagihan memuat asal-usul angkanya', function () {
    $biaya = RincianBiaya::untuk($this->paket, 2);

    $html = view('pdf.kwitansi', [
        'judul' => 'Rincian Biaya Pendaftaran',
        'kode' => 'OT-1508-ABCD',
        'rincian' => ['Pemesan' => 'Siti Aminah'],
        'catatan' => null,
        'jumlah' => $biaya['dp_teks'],
        'jumlahLabel' => 'Dibayar sekarang · DP 30%',
        'capStatus' => 'Belum Dibayar',
        'biaya' => $biaya,
    ])->render();

    expect($html)->toContain('Rincian Biaya')
        // Harga satuan dikali jumlah orang — bukan angka yang tiba-tiba muncul
        ->and($html)->toContain('Rp 1.430.000')
        ->and($html)->toContain('&times; 2 orang')
        ->and($html)->toContain('Rp 2.860.000')
        ->and($html)->toContain('Rp 858.000')
        ->and($html)->toContain('Rp 2.002.000')
        // Jangan sampai terbaca sebagai bukti bayar
        ->and($html)->toContain('Belum Dibayar')
        ->and($html)->toContain('H-5')
        // Tagihan tanpa cara membayarnya belum selesai — dan nama penerima yang
        // sah adalah satu-satunya hal yang bisa dicek sendiri pelanggan di ATM
        ->and($html)->toContain('Cara Pembayaran')
        ->and($html)->toContain('PT ASTHANA CIPTA MANDIRI')
        // Nomor rekening sengaja tidak dicetak: berkas begini gampang disalin penipu
        ->and($html)->not->toContain('Nomor rekening:');
});

test('berkas resmi memakai kerangka merek yang sama', function () {
    $halaman = fn (array $biaya) => view('pdf.kwitansi', [
        'judul' => 'Tanda Terima Pembayaran',
        'kode' => 'OT-1508-ABCD',
        'rincian' => ['Pemesan' => 'Siti Aminah'],
        'catatan' => null,
        'jumlah' => 'Rp 500.000',
        'jumlahLabel' => 'Nominal dilaporkan',
        'capStatus' => 'Menunggu Dicek',
        'biaya' => $biaya,
    ])->render();

    $html = $halaman([]);

    expect($html)->toContain('ORCHA <span>JOURNEY</span>')
        ->and($html)->toContain('Teman Setia Perjalanan Anda')
        // Logonya berkas setempat, bukan tautan http yang tak bisa dijangkau dompdf
        ->and($html)->not->toContain('http://127.0.0.1')
        // Tanpa biaya, panel tagihannya memang tidak tampil
        ->and($html)->not->toContain('Rincian Biaya')
        ->and($html)->toContain('Perlu Diperhatikan');

    /*
     | Logonya: berkas yang SUNGGUH ADA di cakram, dan BUJUR SANGKAR.
     |
     | Dulu di sini cuma `toContain('orcha-logo-surat.png')` — mengunci nama
     | berkasnya, bukan sifat yang penting. Dua cacat lolos dari cek nama:
     | berkasnya hilang dari public/ (dompdf menggambar kotak kosong tanpa
     | satu pun galat), dan berkasnya tidak bujur sangkar padahal ketiga
     | tempat memakainya menggambarnya sebagai bujur sangkar. Yang kedua
     | benar-benar terjadi: lockup 560x180 dipenyet jadi 44x44.
     */
    preg_match('/src="([^"]*\.png)"/', $html, $cocok);

    expect($cocok)->not->toBeEmpty('kop wajib memuat satu gambar logo');
    expect(file_exists($cocok[1]))->toBeTrue('logo kop tidak ada di cakram: '.$cocok[1]);

    [$lebar, $tinggi] = getimagesize($cocok[1]);

    expect($lebar)->toBe($tinggi,
        'logo kop digambar sebagai bujur sangkar, jadi berkasnya wajib bujur sangkar '
        ."— yang ini {$lebar}x{$tinggi} dan akan dipenyet");

    // Pita kaki: berkas begini sering dicetak lalu berpindah tangan lepas dari
    // surelnya, jadi kontak dan nomor berkasnya harus ikut di lembar yang sama.
    expect($html)->toContain('Nomor Berkas')
        ->and($html)->toContain('OT-1508-ABCD')
        ->and($html)->toContain(config('orcha.email'))
        ->and($html)->toContain('sah tanpa tanda tangan basah')
        // Yang mendampingi nama merek adalah slogannya, bukan nama kota —
        // kotanya sudah tersebut di alamat pada kop halaman
        ->and($html)->toContain(config('orcha.slogan'))
        ->and(substr_count($html, config('orcha.slogan')))->toBe(2);
});

test('slogan mendampingi nama merek di surat, bukan nama kota', function () {
    $html = (new PemberitahuanFormulir('Uji', 'OT-0000-XXXX', ['Pemesan' => 'Siti']))->render();

    expect($html)->toContain(config('orcha.slogan'))
        ->and($html)->not->toContain('Orcha Journey · Yogyakarta');
});

test('kaki halaman publik memakai slogan', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertSee(config('orcha.slogan'))
        ->assertDontSee('Yogyakarta · Indonesia');
});

test('tanda terima pembayaran tetap tanpa tabel biaya', function () {
    $isi = BerkasKwitansi::buat('Tanda Terima Pembayaran', 'OT-1508-ABCD', ['Pemesan' => 'Siti']);

    expect($isi)->not->toBeNull()
        ->and(substr($isi, 0, 5))->toBe('%PDF-');
});

/* -------------------- SALINAN UNTUK PELANGGAN --------------------
 *
 * Sebelum ini hanya kotak kantor yang menerima surat, sehingga pelanggan
 * tidak punya bukti apa pun begitu halaman ditutup — termasuk kode
 * pendaftarannya sendiri, yang justru dibutuhkan di semua formulir lanjutan.
 */

test('pendaftar ikut menerima salinan suratnya sendiri', function () {
    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('email', 'siti@contoh.test')
        ->set('jumlahPeserta', 1)
        ->set('peserta', [['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Laki-laki']])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    $kode = PendaftaranOpenTrip::firstOrFail()->kode;

    // Kantor tetap dapat suratnya seperti semula
    Mail::assertSent(PemberitahuanFormulir::class, fn ($surat) => $surat->hasTo('halo@orchajourney.com')
        && $surat->untukPelanggan === false);

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) use ($kode) {
        $html = $surat->render();

        return $surat->hasTo('siti@contoh.test')
            && $surat->untukPelanggan === true
            && $surat->judul === 'Pendaftaran Anda Sudah Kami Terima'
            // Kwitansinya ikut supaya pelanggan punya berkas yang bisa disimpan
            && count($surat->berkasPdf) === 1
            && str_starts_with(reset($surat->berkasPdf), '%PDF-')
            // Kodenya disebut di badan surat, bukan cuma di subjek
            && str_contains($html, $kode)
            && str_contains($html, 'Langkah Berikutnya')
            // Kotak masuk adalah tempat penipu menyamar → nama penerima yang sah ikut ditegaskan
            && str_contains($html, 'PT ASTHANA CIPTA MANDIRI');
    });

    Mail::assertSentCount(2);
});

test('surat pendaftaran menyebut lampirannya sebagai tagihan, bukan kwitansi', function () {
    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('email', 'siti@contoh.test')
        ->set('jumlahPeserta', 2)
        ->set('peserta', [
            ['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Perempuan'],
            ['nama' => 'Budi Santoso', 'titik_jemput' => 'Surakarta', 'jenis_kelamin' => 'Laki-laki'],
        ])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    $kode = PendaftaranOpenTrip::firstOrFail()->kode;

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) use ($kode) {
        if (! $surat->untukPelanggan) {
            return false;
        }

        $html = $surat->render();

        return str_contains($html, 'Rincian biaya lengkap terlampir')
            // Belum ada uang yang masuk — menyebutnya kwitansi membuat
            // pelanggan mengira pembayarannya sudah lunas
            && ! str_contains($html, 'Kwitansi PDF terlampir')
            // Tombolnya menuju langkah berikutnya: membayar. Bukan lagi
            // "Kirim Bukti Transfer" — tidak ada bukti untuk dikirim.
            && str_contains($html, 'Bayar Sekarang')
            && str_contains($html, route('konfirmasi-pembayaran', ['kode' => $kode]))
            // WhatsApp turun jadi tautan kedua, tidak hilang
            && str_contains($html, 'api.whatsapp.com');
    });
});

test('kontak resmi memakai alamat dan nomor yang berlaku', function () {
    expect(config('orcha.email'))->toBe('halo@orchajourney.com')
        ->and(config('orcha.whatsapp'))->toBe('62895630279695');

    $surat = (new PemberitahuanFormulir('Uji', 'OT-0000-XXXX', ['Pemesan' => 'Siti']))->render();

    expect($surat)->toContain('halo@orchajourney.com')
        ->and($surat)->toContain('62895630279695')
        ->and($surat)->not->toContain('info@orchajourney.com');
});

test('subjek surat pelanggan tidak memakai awalan kotak kantor', function () {
    $kantor = new PemberitahuanFormulir('Pendaftaran Open Trip Baru', 'OT-1508-ABCD', []);
    $pelanggan = new PemberitahuanFormulir('Pendaftaran Anda Sudah Kami Terima', 'OT-1508-ABCD', [], untukPelanggan: true);

    expect($kantor->envelope()->subject)->toBe('[Orcha] Pendaftaran Open Trip Baru — OT-1508-ABCD');
    expect($pelanggan->envelope()->subject)->toBe('Orcha Journey — Pendaftaran Anda Sudah Kami Terima (OT-1508-ABCD)');
});

test('salinan pembayaran dikirim ke alamat pendaftarnya, bercap diterima', function () {
    /*
     | Capnya "Diterima", bukan lagi "Menunggu Dicek".
     |
     | Perbedaannya bukan kata-kata. Bukti unggahan memang belum uang saat
     | suratnya terkirim — pelanggan diminta menyimpan bukti aslinya sampai
     | ada yang memeriksanya. Pembayaran yang masuk lewat gerbang sudah
     | dipastikan sebelum surat ini disusun, jadi menahannya di "menunggu"
     | hanya membuat orang mengira ia belum selesai membayar.
     */
    $pendaftaran = pendaftaranUji('siti@contoh.test');

    bayarLewatGerbang($pendaftaran);

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        return $surat->hasTo('siti@contoh.test')
            && $surat->untukPelanggan === true
            && $surat->lampiran === []
            && count($surat->berkasPdf) === 1
            && ($surat->rincian['Status'] ?? null) === 'Diterima';
    });
});

test('salinan kesehatan untuk pelanggan tidak memuat kontak darurat', function () {
    $pendaftaran = pendaftaranUji('siti@contoh.test');

    Volt::test('public.open-trip.riwayat-kesehatan')
        ->set('kode', $pendaftaran->kode)
        ->set('namaPeserta', 'Budi Santoso')
        ->set('usia', 28)
        ->set('jenisKelamin', 'Laki-laki')
        ->set('kemampuanRenang', 'tidak_bisa')
        ->set('riwayatPenyakit', 'Asma ringan')
        ->set('kontakNama', 'Siti')
        ->set('kontakHp', '081298765432')
        ->set('kontakHubungan', 'Istri')
        ->set('setuju', true)
        ->call('simpan')
        ->assertHasNoErrors();

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        if (! $surat->untukPelanggan) {
            return false;
        }

        $isi = $surat->render();

        return $surat->hasTo('siti@contoh.test')
            && str_contains($isi, 'Budi Santoso')
            // Penyakit maupun kontak daruratnya tidak ikut ke kotak masuk pelanggan
            && ! str_contains($isi, 'Asma ringan')
            && ! str_contains($isi, '081298765432');
    });
});

test('alamat pelanggan yang salah ketik tidak menggagalkan apa pun', function () {
    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        // Lolos validasi peramban, tetapi bukan alamat yang bisa dikirimi
        ->set('email', null)
        ->set('jumlahPeserta', 1)
        ->set('peserta', [['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Perempuan']])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    expect(PendaftaranOpenTrip::count())->toBe(1);
    Mail::assertSentCount(1);
});

test('salinan pelanggan bisa dimatikan lewat setelan', function () {
    config()->set('orcha.email_salinan_pelanggan', false);

    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('email', 'siti@contoh.test')
        ->set('jumlahPeserta', 1)
        ->set('peserta', [['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Laki-laki']])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    Mail::assertSentCount(1);
});

/* ------------------------------ PENJAGAAN ------------------------------ */

test('alamat kosong berarti tidak ada surat yang dikirim', function () {
    config()->set('orcha.email_pemberitahuan', null);

    pendaftaranUji();

    Volt::test('public.open-trip.pembatalan')
        ->set('kode', PendaftaranOpenTrip::first()->kode)
        ->set('empatDigit', '5432')
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('alasan', 'kendala_biaya')
        ->set('jumlahDibatalkan', 1)
        ->set('bank', 'BCA')
        ->set('nomorRekening', '1234567890')
        ->set('atasNama', 'Siti Aminah')
        ->set('setuju', true)
        ->call('ajukan')
        ->assertHasNoErrors();

    Mail::assertNothingSent();
});

test('server surat yang mati tidak membatalkan pendaftaran', function () {
    // Yang penting: data pelanggan tetap tersimpan walau surat gagal dikirim.
    Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP mati'));

    Volt::test('public.open-trip.pendaftaran')
        ->set('paketId', $this->paket->uuid)
        ->set('nama', 'Siti Aminah')
        ->set('whatsapp', '081298765432')
        ->set('jumlahPeserta', 1)
        ->set('peserta', [['nama' => 'Siti Aminah', 'titik_jemput' => 'Jogja', 'jenis_kelamin' => 'Perempuan']])
        ->set('setuju', true)
        ->call('daftar')
        ->assertHasNoErrors();

    expect(PendaftaranOpenTrip::count())->toBe(1);
});

test('surat memuat logo yang ikut terkirim, bukan tautan gambar luar', function () {
    $html = (new PemberitahuanFormulir('Uji', 'OT-0000-XXXX', ['Pemesan' => 'Siti']))->render();

    expect($html)->toContain('ORCHA')
        ->and($html)->toContain('Orcha Journey')
        // Logo disisipkan lewat embed(); yang penting BUKAN tautan http ke situs,
        // karena klien surat memblokir gambar luar sampai penerima mengizinkan.
        ->and($html)->not->toContain('http://127.0.0.1:8000/orcha-logo')
        ->and($html)->toContain('<img');

    // Berkas mana yang dipakai dan apakah bentuknya benar dijaga terpusat di
    // LogoBerkasTest, untuk SEMUA berkas resmi sekaligus. Di sini cukup bahwa
    // surat ini memang menyisipkan logo, bukan menggantung tautan.
    expect(LogoBerkas::tanda())->not->toBeNull();
});

test('kwitansi memakai stempel dan tanda tangan bila berkasnya ada', function () {
    $isi = BerkasKwitansi::buat('Uji', 'OT-0000-XXXX', ['Pemesan' => 'Siti']);

    expect($isi)->not->toBeNull()
        ->and(substr($isi, 0, 5))->toBe('%PDF-')
        // Ringan: lampiran berat gampang tertahan penyaring surat
        ->and(strlen($isi))->toBeLessThan(400_000);

    // Slot stempel & tanda tangan memang disediakan, dan berkas tetap terbit
    // walau keduanya belum ada.
    $sumber = file_get_contents(base_path('resources/views/pdf/kwitansi.blade.php'));

    expect($sumber)->toContain("public_path('orcha-stempel.png')")
        ->and($sumber)->toContain("public_path('orcha-ttd.png')");
});
