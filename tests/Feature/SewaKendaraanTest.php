<?php

use App\Mail\PemberitahuanFormulir;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;
use App\Support\NotaSewa;
use App\Support\SewaKendaraan\KeuntunganSewa;
use App\Support\TagihanPesanan;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Volt\Volt;

/*
 | Tanggal sewa di berkas ini ditulis mati (10 September 2026). Jam dibekukan
 | sebelum tanggal itu supaya pemesanan tidak ditolak sebagai "tanggal lampau"
 | begitu kalender asli melewatinya.
 */
beforeEach(fn () => $this->travelTo(Illuminate\Support\Carbon::parse('2026-09-01 09:00')));

function buatMobil(array $ubah = []): Car
{
    return Car::create(array_merge([
        'name' => 'Avanza Uji',
        'brand' => 'Toyota',
        'type' => 'mobil',
        'price_per_day' => 350000,
        'harga_per_jam' => 55000,
        'harga_12_jam' => 280000,
        'harga_sopir' => 150000,
        'transmission' => 'Manual',
        'transmisi_tersedia' => ['Manual', 'Matic'],
        'capacity' => 7,
        'is_available' => true,
    ], $ubah));
}

/* ---------------------------- TARIF ---------------------------- */

test('tarif per jam, 12 jam, dan per hari disimpan terpisah', function () {
    $mobil = buatMobil();

    expect($mobil->tarif('jam'))->toBe(55000)
        ->and($mobil->tarif('12jam'))->toBe(280000)
        ->and($mobil->tarif('hari'))->toBe(350000);
});

test('estimasi biaya menghitung durasi dan biaya sopir', function () {
    $mobil = buatMobil();

    // 6 jam × 55.000 + sopir 1 hari 150.000
    expect($mobil->estimasiBiaya('jam', 6, true))->toBe(480000)
        // 3 hari × 350.000 + sopir 3 hari
        ->and($mobil->estimasiBiaya('hari', 3, true))->toBe(1500000)
        // tanpa sopir
        ->and($mobil->estimasiBiaya('hari', 2, false))->toBe(700000);
});

test('satuan yang tidak dijual mengembalikan null', function () {
    $bus = buatMobil(['name' => 'Big Bus Uji', 'type' => 'bus', 'harga_per_jam' => null, 'transmisi_tersedia' => ['Manual']]);

    expect($bus->tarif('jam'))->toBeNull()
        ->and($bus->estimasiBiaya('jam', 5))->toBeNull();
});

/* ------------------------- TAMPILAN DAFTAR ------------------------- */

test('kartu daftar menampilkan semua transmisi yang tersedia dan tarifnya', function () {
    buatMobil();

    $this->get(route('sewa-kendaraan'))
        ->assertOk()
        ->assertSee('Manual &amp; Matic', false)   // bukan cuma "Manual"
        ->assertSee('Per jam')
        ->assertSee('Rp 55.000')
        ->assertSee('Per hari (24 jam)')
        ->assertSee('Rp 350.000');
});

test('unit satu transmisi hanya menampilkan transmisi itu', function () {
    buatMobil(['name' => 'HiAce Uji', 'type' => 'hiace', 'transmisi_tersedia' => ['Manual']]);

    $this->get(route('sewa-kendaraan', 'hiace'))
        ->assertOk()
        ->assertSee('HiAce Uji')
        ->assertDontSee('Manual &amp; Matic', false);
});

/* ------------------------ FORMULIR PEMESANAN ------------------------ */

test('formulir sewa bisa dibuka dan memakai uuid unit', function () {
    $mobil = buatMobil();

    $this->get(route('sewa-kendaraan.pesan'))->assertOk();

    $this->get(route('sewa-kendaraan.pesan', ['unit' => $mobil->uuid]))
        ->assertOk()
        ->assertSee('Avanza Uji');

    expect($mobil->uuid)->toHaveLength(36);
});

test('pemesanan sewa tersimpan lengkap dengan estimasi biaya', function () {
    $mobil = buatMobil();

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'jam')
        ->set('durasi', 6)
        ->set('tanggalMulai', now()->addWeek()->toDateString())
        ->set('jamMulai', '07:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Budi Santoso')
        ->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasNoErrors();

    $sewa = PenyewaanKendaraan::firstOrFail();

    expect($sewa->kode)->toStartWith('SK-')
        ->and($sewa->nama_kendaraan)->toBe('Avanza Uji')
        ->and($sewa->transmisi)->toBe('Matic')
        ->and($sewa->satuan)->toBe('jam')
        ->and($sewa->durasi)->toBe(6)
        ->and($sewa->dengan_sopir)->toBeTrue()
        ->and($sewa->estimasi_biaya)->toBe(480000)
        ->and($sewa->status)->toBe('baru');
});

test('pemesanan menolak transmisi yang tidak tersedia pada unit', function () {
    $mobil = buatMobil(['transmisi_tersedia' => ['Manual']]);

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'hari')
        ->set('durasi', 1)
        ->set('tanggalMulai', now()->addWeek()->toDateString())
        ->set('nama', 'Budi Santoso')
        ->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasErrors(['transmisi']);

    expect(PenyewaanKendaraan::count())->toBe(0);
});

test('pemesanan menolak satuan yang tidak dijual unit itu', function () {
    $bus = buatMobil(['name' => 'Bus Uji', 'type' => 'bus', 'harga_per_jam' => null, 'transmisi_tersedia' => ['Manual']]);

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $bus->uuid)
        ->set('transmisi', 'Manual')
        ->set('satuan', 'jam')
        ->set('durasi', 5)
        ->set('tanggalMulai', now()->addWeek()->toDateString())
        ->set('nama', 'Budi Santoso')
        ->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasErrors(['satuan']);

    expect(PenyewaanKendaraan::count())->toBe(0);
});

test('pemesanan menolak isian yang tidak lengkap', function () {
    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('nama', 'A')
        ->set('tanggalMulai', now()->subWeek()->toDateString())
        ->call('pesan')
        ->assertHasErrors(['unit', 'transmisi', 'tanggalMulai', 'nama', 'whatsapp', 'setuju']);
});

/* --------------------- PENATAAN BERKAS PER FITUR --------------------- */

test('berkas blade dikelompokkan per fitur', function () {
    $wajibAda = [
        'resources/views/livewire/public/sewa-kendaraan/index.blade.php',
        'resources/views/livewire/public/sewa-kendaraan/pemesanan.blade.php',
        'resources/views/livewire/public/paket-wisata/index.blade.php',
        'resources/views/livewire/public/paket-wisata/detail.blade.php',
        'resources/views/livewire/public/open-trip/pendaftaran.blade.php',
        'resources/views/livewire/public/informasi/faq.blade.php',
        'resources/views/livewire/admin/sewa-kendaraan/index.blade.php',
        'resources/views/livewire/admin/penyewaan/index.blade.php',
        'resources/views/components/sewa-kendaraan/kartu.blade.php',
        'resources/views/components/paket-wisata/kartu.blade.php',
    ];

    foreach ($wajibAda as $berkas) {
        expect(file_exists(base_path($berkas)))->toBeTrue("$berkas tidak ditemukan");
    }

    // Tidak ada lagi berkas publik yang menggantung di luar folder fitur
    $menggantung = glob(base_path('resources/views/livewire/public/*.blade.php'));
    expect($menggantung)->toBeEmpty();
});

/* ---------------- PENGEMBALIAN, DENDA & PEMERIKSAAN FISIK ---------------- */

test('tenggat pengembalian dihitung dan disimpan saat memesan', function () {
    $mobil = buatMobil();

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'jam')
        ->set('durasi', 6)
        ->set('tanggalMulai', '2026-09-10')
        ->set('jamMulai', '07:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Budi Santoso')
        ->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasNoErrors();

    $sewa = PenyewaanKendaraan::firstOrFail();

    // Sewa 6 jam mulai 07.00 → kembali 13.00 di hari yang sama
    expect($sewa->tanggal_selesai->toDateString())->toBe('2026-09-10')
        ->and(substr((string) $sewa->jam_selesai, 0, 5))->toBe('13:00')
        ->and($sewa->lokasi_kembali)->toBe('Kantor Orcha')
        ->and($sewa->email)->toBe('budi@contoh.test');
});

test('email dan kedua lokasi wajib diisi', function () {
    $mobil = buatMobil();

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'hari')
        ->set('durasi', 1)
        ->set('tanggalMulai', now()->addWeek()->toDateString())
        ->set('jamMulai', '07:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Budi Santoso')
        ->set('whatsapp', '081234567890')
        ->set('setuju', true)
        ->call('pesan')
        // Pada sewa bersopir yang wajib adalah tujuannya, bukan lokasi
        // pengembalian — unitnya tidak diserahkan ke penyewa.
        ->assertHasErrors(['email', 'lokasiAntar', 'tujuan']);
});

test('durasi harian menghasilkan tenggat pada jam yang sama', function () {
    $selesai = PenyewaanKendaraan::hitungSelesai('2026-09-10', '08:00', 'hari', 3);

    expect($selesai->format('Y-m-d H:i'))->toBe('2026-09-13 08:00');
});

test('terlambat dalam tenggang tidak didenda', function () {
    $mobil = buatMobil(['price_per_day' => 500000]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'dikembalikan_pada' => '2026-09-11 08:20',   // telat 20 menit
        'estimasi_biaya' => 500000, 'status' => 'berjalan',
    ]);

    // Macet di jalan bukan hal yang pantas didendakan
    expect($sewa->terlambat_menit)->toBe(20)
        ->and($sewa->terlambat)->toBeFalse()
        ->and($sewa->denda_keterlambatan_usulan)->toBe(0);
});

test('denda keterlambatan dihitung per jam dari tarif harian', function () {
    $mobil = buatMobil(['price_per_day' => 500000]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'dikembalikan_pada' => '2026-09-11 11:00',   // telat 3 jam
        'estimasi_biaya' => 500000, 'status' => 'berjalan',
    ]);

    // Lewat tenggang 30 menit → 2,5 jam dibulatkan 3 jam × 10% × 500.000
    expect($sewa->denda_keterlambatan_usulan)->toBe(150000);
});

test('denda keterlambatan dibatasi tarif sehari per hari telat', function () {
    $mobil = buatMobil(['price_per_day' => 500000]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'dikembalikan_pada' => '2026-09-12 08:00',   // telat sehari penuh
        'estimasi_biaya' => 500000, 'status' => 'berjalan',
    ]);

    // Tanpa batas, 24 jam × 10% = 240% tarif harian untuk telat sehari
    expect($sewa->denda_keterlambatan_usulan)->toBe(500000);
});

test('hanya kerusakan baru yang ditagihkan ke penyewa', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 500000, 'status' => 'berjalan',
        // Bodi kanan SUDAH lecet sebelum unit diserahkan
        'kondisi_awal' => ['bodi_kanan' => 'lecet', 'kaca' => 'baik', 'ban' => 'baik'],
        'kondisi_akhir' => ['bodi_kanan' => 'lecet', 'kaca' => 'rusak', 'ban' => 'baik'],
    ]);

    $baru = $sewa->kerusakan_baru;

    // Lecet lama tidak ikut terhitung; hanya kaca yang memburuk
    expect($baru)->toHaveCount(1)
        ->and($baru[0]['bagian'])->toBe('Kaca & spion')
        ->and($baru[0]['dari'])->toBe('Baik')
        ->and($baru[0]['jadi'])->toBe('Rusak');
});

test('total tagihan menjumlahkan sewa dengan seluruh denda', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 500000, 'status' => 'selesai',
        'denda_keterlambatan' => 150000, 'denda_kerusakan' => 300000, 'denda_lain' => 50000,
    ]);

    expect($sewa->total_denda)->toBe(500000)
        ->and($sewa->total_tagihan)->toBe(1000000);
});

/* ------------- SURAT PEMESANAN & OTOMATISASI SERAH TERIMA ------------- */

test('pemesanan sewa mengirim surat ke kantor dan penyewa', function () {
    Mail::fake();
    config()->set('orcha.email_pemberitahuan', 'halo@orchajourney.com');

    $mobil = buatMobil();

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'hari')
        ->set('durasi', 2)
        ->set('tanggalMulai', '2026-09-10')
        ->set('jamMulai', '08:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Budi Santoso')
        ->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasNoErrors();

    Mail::assertSent(PemberitahuanFormulir::class,
        fn ($surat) => $surat->hasTo('halo@orchajourney.com') && $surat->untukPelanggan === false);

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        if (! $surat->untukPelanggan) {
            return false;
        }

        $isi = $surat->render();

        return $surat->hasTo('budi@contoh.test')
            // Jam pengembalian ikut disebut: itu yang dipakai menagih denda
            && str_contains($isi, 'Ditunggu kembali')
            && str_contains($isi, 'Kantor Orcha')
            // Berkas rinciannya ikut terlampir
            && count($surat->berkasPdf) === 1
            && str_starts_with(reset($surat->berkasPdf), '%PDF-');
    });
});

test('memilih usulan menuliskan nama berikut alamatnya ke isian', function () {
    Http::fake(['*' => Http::response([
        ['lat' => '-7.87', 'lon' => '110.40', 'name' => 'SMAN 1 Pleret',
            'display_name' => 'SMAN 1 Pleret, Jalan Nyi Truntum, Pleret, Bantul'],
    ])]);

    $mobil = buatMobil();

    // Daftar usulan menampilkan dua baris — nama tempat dan alamatnya — lalu
    // baris kedua hilang begitu dipilih, padahal justru itu yang membedakannya
    // dari sekolah bernama sama di kabupaten lain. Yang tersimpan tinggal
    // namanya, dan itulah satu-satunya yang dibaca sopir saat menjemput.
    $k = Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)->set('denganSopir', 'ya')
        ->call('cariTitik', 'jemput', 'SMAN 1 Pleret')
        ->call('pilihTitik', 'jemput', 0);

    expect($k->get('lokasiAntar'))->toBe('SMAN 1 Pleret — Jalan Nyi Truntum, Pleret, Bantul');

    // Titiknya juga tergambar di peta, jadi yang terbaca sama dengan yang terlihat
    expect($k->get('peta')['jemput']['lat'])->toBe(-7.87);
});

test('usulan tanpa alamat tambahan tidak menuliskan namanya dua kali', function () {
    Http::fake(['*' => Http::response([
        ['lat' => '-7.79', 'lon' => '110.36', 'display_name' => 'Borobudur'],
    ])]);

    $mobil = buatMobil();

    $k = Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)->set('denganSopir', 'ya')
        ->call('cariTitik', 'tujuan', 'Borobudur')
        ->call('pilihTitik', 'tujuan', 0);

    expect($k->get('tujuan'))->toBe('Borobudur');
});

test('alamat yang kepanjangan dipotong agar tetap lolos pemeriksaan isian', function () {
    $panjang = 'Jalan '.str_repeat('Purwokerto Selatan ', 20);

    Http::fake(['*' => Http::response([
        ['lat' => '-7.42', 'lon' => '109.23', 'display_name' => 'Terminal Bulupitu, '.$panjang.', Banyumas'],
    ])]);

    $mobil = buatMobil();

    // Isiannya dibatasi 191 huruf oleh kolom dan aturan pemeriksaannya. Tanpa
    // pemotongan, memilih usulan justru membuat formulirnya gagal dikirim —
    // ditolak karena tulisan yang ditaruh sistemnya sendiri.
    $k = Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)->set('denganSopir', 'ya')
        ->call('cariTitik', 'jemput', 'Terminal Bulupitu')
        ->call('pilihTitik', 'jemput', 0);

    expect(mb_strlen($k->get('lokasiAntar')))->toBeLessThanOrEqual(191)
        // Yang dipotong ekor alamatnya, bukan nama tempatnya
        ->and($k->get('lokasiAntar'))->toStartWith('Terminal Bulupitu — ');

    $k->set('transmisi', 'Matic')->set('satuan', 'hari')->set('durasi', 2)
        ->set('tanggalMulai', '2026-09-10')->set('jamMulai', '08:00')
        ->set('nama', 'Budi Santoso')->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('tujuan', 'Borobudur')->set('setuju', true)
        ->call('pesan')->assertHasNoErrors();
});

test('pesanan baru menyimpan perincian estimasi, bukan cuma totalnya', function () {
    $mobil = buatMobil(['harga_sopir' => 150000]);

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)->set('transmisi', 'Matic')
        ->set('satuan', 'hari')->set('durasi', 2)
        ->set('tanggalMulai', '2026-09-10')->set('jamMulai', '08:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Budi Santoso')->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')->set('setuju', true)
        ->call('pesan')->assertHasNoErrors();

    $sewa = PenyewaanKendaraan::latest('id')->first();

    // Disalin saat pesanan dibuat, bukan dihitung ulang belakangan: tarif unit
    // bisa berubah kapan saja, dan perincian yang jumlahnya tidak lagi sama
    // dengan total yang dipesan lebih membingungkan daripada tanpa perincian.
    expect($sewa->rincian_estimasi)->toHaveCount(2)
        ->and($sewa->rincian_estimasi[0]['label'])->toBe('Tarif sewa')
        ->and($sewa->rincian_estimasi[1]['label'])->toBe('Sopir')
        ->and(array_sum(array_column($sewa->rincian_estimasi, 'jumlah')))
        ->toBe((int) $sewa->estimasi_biaya);

    $mobil->update(['price_per_day' => 999000]);

    // Tarifnya sudah naik; notanya tetap menceritakan harga yang dipesan
    expect(NotaSewa::untuk($sewa->fresh())['baris'][0]['nilai'])
        ->toBe('Rp 700.000');
});

test('berkas pesanan baru memuat perincian biaya, bukan satu angka saja', function () {
    Mail::fake();
    config()->set('orcha.email_pemberitahuan', 'halo@orchajourney.com');

    $mobil = buatMobil(['harga_sopir' => 150000]);

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)->set('transmisi', 'Matic')
        ->set('satuan', 'hari')->set('durasi', 2)
        ->set('tanggalMulai', '2026-09-10')->set('jamMulai', '08:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Budi Santoso')->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')->set('setuju', true)
        ->call('pesan')->assertHasNoErrors();

    // Angka tunggal tanpa perincian membuat penyewa bertanya "kok segitu?" —
    // lalu menanyakannya lewat WhatsApp satu per satu. Perinciannya sudah ia
    // lihat di layar sebelum memesan; berkas yang cuma menulis totalnya justru
    // mencabut penjelasan yang tadi ada.
    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        if (! $surat->untukPelanggan) {
            return false;
        }

        $nota = $surat->berkasPdf ? true : false;

        return $nota
            // Badan suratnya menyebut angkanya, terbaca tanpa membuka lampiran
            && str_contains($surat->render(), 'Rp 700.000')
            && str_contains($surat->render(), 'Rp 300.000')
            && str_contains($surat->render(), 'Estimasi total');
    });
});

test('pesanan lama tanpa perincian tetap dapat satu baris seperti sedia kala', function () {
    $mobil = buatMobil();

    // Dibuat sebelum perinciannya ikut disimpan
    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-12', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'baru',
    ]);

    expect(NotaSewa::untuk($sewa)['baris'])->toHaveCount(1)
        ->and(NotaSewa::untuk($sewa)['baris'][0]['label'])->toBe('Biaya sewa');
});

test('perincian yang tidak lagi berjumlah sama dengan totalnya tidak dipakai', function () {
    $mobil = buatMobil();

    // Bisa terjadi bila totalnya disunting admin tanpa menyentuh perinciannya.
    // Menampilkan keduanya berarti satu berkas menagih dua angka berbeda.
    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-12', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 900000, 'status' => 'baru',
        'rincian_estimasi' => [
            ['label' => 'Tarif sewa', 'keterangan' => 'Rp 350.000 × 2 hari', 'jumlah' => 700000],
        ],
    ]);

    $nota = NotaSewa::untuk($sewa);

    expect($nota['baris'])->toHaveCount(1)
        ->and($nota['baris'][0]['label'])->toBe('Biaya sewa')
        ->and($nota['baris'][0]['nilai'])->toBe('Rp 900.000');
});

test('berkas yang uangnya masih ditunggu memuat cara membayar', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-12', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'baru',
    ]);

    // Penanda dulunya tabel biaya open trip, sehingga berkas pemesanan sewa —
    // yang capnya jelas-jelas "Belum Dibayar" — malah diberi kalimat kwitansi
    // lunas: "simpan berkas ini sampai perjalanan selesai", tanpa sepatah pun
    // tentang cara membayarnya.
    $isi = Blade::render(
        file_get_contents(resource_path('views/pdf/kwitansi.blade.php')),
        [
            'judul' => 'Rincian Pemesanan Sewa Kendaraan', 'kode' => $sewa->kode,
            'rincian' => ['Penyewa' => $sewa->nama], 'catatan' => null,
            'jumlah' => 'Rp 700.000', 'jumlahLabel' => 'Estimasi biaya sewa',
            'capStatus' => 'Belum Dibayar', 'biaya' => [], 'tagihan' => [],
            'nota' => NotaSewa::untuk($sewa), 'keadaan' => [], 'caraBayar' => true,
        ]
    );

    expect($isi)->toContain('Cara Pembayaran')
        ->toContain('Konfirmasi Pembayaran')
        ->not->toContain('Simpan berkas ini sampai perjalanan selesai');
});

test('tanda terima pembayaran memuat posisi tagihan, bukan cuma nominalnya', function () {
    $paket = TravelPackage::create([
        'name' => 'Open Trip Banyuwangi', 'category' => 'open_trip', 'price' => 1430000,
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
    ]);

    $pendaftaran = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Siti', 'whatsapp' => '0812', 'jumlah_peserta' => 2,
    ]);

    $tagihan = TagihanPesanan::untuk($pendaftaran);

    $html = view('pdf.kwitansi', [
        'judul' => 'Tanda Terima Pembayaran', 'kode' => $pendaftaran->kode,
        'rincian' => ['Nominal' => 'Rp 858.000'], 'catatan' => null,
        'jumlah' => 'Rp 858.000', 'jumlahLabel' => 'Nominal dilaporkan',
        'capStatus' => 'Menunggu Dicek', 'biaya' => [], 'tagihan' => $tagihan,
    ])->render();

    // Yang ingin diketahui pelanggan sesudah mentransfer adalah sisanya
    expect($html)->toContain('Posisi Tagihan')
        ->and($html)->toContain('Rp 2.860.000')
        ->and($html)->toContain('Sisa pembayaran');
});

test('denda kerusakan diusulkan dari hasil pemeriksaan', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 350000, 'status' => 'berjalan',
        // Bodi kanan sudah lecet sebelum diserahkan, kaca masih baik
        'kondisi_awal' => ['bodi_kanan' => 'lecet', 'kaca' => 'baik', 'ban' => 'baik'],
        'kondisi_akhir' => ['bodi_kanan' => 'rusak', 'kaca' => 'rusak', 'ban' => 'baik'],
    ]);

    // Kaca baik → rusak = 900.000 penuh.
    // Bodi kanan lecet → rusak hanya SELISIHNYA: 1.200.000 − 200.000 = 1.000.000,
    // karena unit memang sudah lecet saat diserahkan.
    expect($sewa->denda_kerusakan_usulan)->toBe(1900000)
        ->and($sewa->rincian_denda_kerusakan)->toHaveCount(2);

    $bodi = collect($sewa->rincian_denda_kerusakan)->firstWhere('bagian', 'Bodi samping kanan');
    expect($bodi['biaya'])->toBe(1000000)
        ->and($bodi['dari'])->toBe('Lecet / minor');
});

test('unit yang kembali tanpa kerusakan baru tidak diusulkan denda', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 350000, 'status' => 'berjalan',
        'kondisi_awal' => ['bodi_kanan' => 'lecet'],
        'kondisi_akhir' => ['bodi_kanan' => 'lecet'],
    ]);

    expect($sewa->denda_kerusakan_usulan)->toBe(0)
        ->and($sewa->rincian_denda_kerusakan)->toBe([]);
});

test('sisa tagihan sewa ikut menghitung dendanya, bukan biaya sewanya saja', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 300000, 'denda_keterlambatan' => 1200000,
        'denda_kerusakan' => 650000, 'status' => 'berjalan',
    ]);

    KonfirmasiPembayaran::create([
        'kode' => $sewa->kode, 'jenis' => 'dp', 'nominal' => 90000,
        'tanggal_transfer' => '2026-09-09', 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);

    /*
     | Denda keterlambatan dan kerusakan sama-sama ditagihkan ke penyewa dan
     | sama-sama harus ia bayar.
     |
     | Selama yang dihitung hanya biaya sewa, halaman serah terima menyebut
     | "Total tagihan Rp 2.150.000" sementara "Sisa tagihan" di kartu pembayaran
     | menyebut Rp 210.000 — dua angka untuk satu tagihan yang sama, di layar
     | yang sama.
     */
    $tagihan = TagihanPesanan::untuk($sewa->fresh(), hanyaDiterima: true);

    expect($tagihan['total'])->toBe(2150000)
        ->and($tagihan['sudah'])->toBe(90000)
        ->and($tagihan['sisa'])->toBe(2060000)
        ->and($tagihan['lunas'])->toBeFalse();
});

test('pembayaran yang diterima dipecah menurut jenisnya', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 3000000, 'status' => 'berjalan',
    ]);

    $bukti = fn (array $u) => KonfirmasiPembayaran::create(array_merge([
        'kode' => $sewa->kode, 'tanggal_transfer' => '2026-09-09',
        'bank_pengirim' => 'BCA', 'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ], $u));

    $bukti(['jenis' => 'dp', 'nominal' => 900000]);
    $bukti(['jenis' => 'pelunasan', 'nominal' => 700000]);
    $bukti(['jenis' => 'pelunasan', 'nominal' => 500000]);
    // Yang belum dicek belum uang: tidak boleh ikut mengurangi tagihan
    $bukti(['jenis' => 'pelunasan', 'nominal' => 999000, 'status' => 'menunggu']);

    $perJenis = collect(TagihanPesanan::diterimaPerJenis($sewa->fresh()))
        ->keyBy('jenis');

    expect($perJenis)->toHaveCount(2)
        ->and($perJenis['dp']['nominal'])->toBe(900000)
        ->and($perJenis['dp']['label'])->toBe('Uang Muka (DP)')
        ->and($perJenis['pelunasan']['nominal'])->toBe(1200000)
        ->and($perJenis['pelunasan']['berkas'])->toBe(2);
});

test('sewa yang perlu ditindak bisa dihitung sendiri lewat api', function () {
    config()->set('orcha.api.kunci', 'kunci-uji');
    config()->set('orcha.api.ip_diizinkan', []);

    $mobil = buatMobil();

    $sewa = fn (array $u) => PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 300000,
    ], $u));

    // Dua pemesanan yang belum disentuh siapa pun
    $sewa(['status' => 'baru']);
    $sewa(['status' => 'baru']);

    // Satu unit yang sudah lewat tenggat dan belum dicatat kembali
    $sewa([
        'status' => 'berjalan',
        'tanggal_selesai' => now()->subWeek()->toDateString(), 'jam_selesai' => '08:00',
    ]);

    // Yang sudah kembali dan yang batal tidak menuntut apa pun lagi
    $sewa([
        'status' => 'selesai', 'dikembalikan_pada' => now()->subDay(),
        'tanggal_selesai' => now()->subWeek()->toDateString(), 'jam_selesai' => '08:00',
    ]);
    $sewa(['status' => 'batal', 'tanggal_selesai' => now()->subWeek()->toDateString()]);

    $data = $this->getJson('/api/v1/penyewaan/perhatian', [
        'X-Orcha-Key' => 'kunci-uji', 'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ])->assertOk()->json('data');

    expect($data['baru'])->toBe(2)
        ->and($data['telat'])->toBe(1);
});

test('nota mengurangi pembayaran yang sudah diterima, bukan menagih penuh', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-08-16', 'jam_mulai' => '09:00',
        'tanggal_selesai' => '2026-08-17', 'jam_selesai' => '09:00',
        'dikembalikan_pada' => '2026-08-20 14:38',
        'estimasi_biaya' => 300000, 'denda_keterlambatan' => 1200000,
        'denda_kerusakan' => 650000, 'status' => 'dp_masuk',
    ]);

    KonfirmasiPembayaran::create([
        'kode' => $sewa->kode, 'jenis' => 'dp', 'nominal' => 90000,
        'tanggal_transfer' => '2026-08-16', 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'diterima',
    ]);

    /*
     | Tanpa pengurangan ini nota berhenti di total dan menagih seluruhnya —
     | padahal penyewa sudah membayar uang muka. Yang dibacanya: diminta
     | membayar DP untuk kedua kalinya. Itu bukan salah paham yang bisa
     | diluruskan belakangan; nota adalah dokumen yang ia pegang.
     */
    $nota = NotaSewa::untuk($sewa->fresh());

    expect($nota['total'])->toBe('Rp 2.150.000')
        ->and($nota['sudah'])->toBe(90000)
        ->and($nota['sisa'])->toBe('Rp 2.060.000')
        ->and($nota['lunas'])->toBeFalse()
        ->and($nota['pembayaran'][0]['label'])->toBe('Uang Muka (DP)')
        ->and($nota['pembayaran'][0]['nilai'])->toBe('Rp 90.000');
});

test('bukti yang masih menunggu dicek tidak mengurangi nota', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 300000, 'status' => 'baru',
    ]);

    KonfirmasiPembayaran::create([
        'kode' => $sewa->kode, 'jenis' => 'dp', 'nominal' => 90000,
        'tanggal_transfer' => '2026-09-09', 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi', 'status' => 'menunggu',
    ]);

    // Mengurangkannya berarti mengakui pembayaran berdasarkan gambar yang belum
    // diperiksa siapa pun — dan nota adalah dokumen resmi.
    $nota = NotaSewa::untuk($sewa->fresh());

    expect($nota['pembayaran'])->toBeEmpty()
        ->and($nota['sudah'])->toBe(0);
});

test('unit yang kembalinya telat tapi dendanya sudah ditetapkan tidak dihitung', function () {
    config()->set('orcha.api.kunci', 'kunci-uji');
    config()->set('orcha.api.ip_diizinkan', []);

    $mobil = buatMobil();

    $sewa = fn (array $u) => PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => now()->subWeeks(2)->toDateString(), 'jam_mulai' => '08:00',
        'tanggal_selesai' => now()->subWeek()->toDateString(), 'jam_selesai' => '08:00',
        'estimasi_biaya' => 300000, 'status' => 'dp_masuk',
        'dikembalikan_pada' => now()->subDays(3),
    ], $u));

    // Kembalinya telat, tetapi dendanya SUDAH ditetapkan: pekerjaan menagihnya
    // selesai, tidak ada yang perlu ditindak lagi.
    $sewa(['denda_keterlambatan' => 1200000]);

    // Kembali juga telat, tetapi belum satu rupiah pun ditetapkan. Nota yang
    // dikirim ke penyewa masih menyebut Rp 0.
    $sewa([]);

    $data = $this->getJson('/api/v1/penyewaan/perhatian', [
        'X-Orcha-Key' => 'kunci-uji', 'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ])->assertOk()->json('data');

    expect($data['telat'])->toBe(0)
        ->and($data['denda'])->toBe(1);
});

test('jalur perhatian tidak terbaca sebagai nomor penyewaan', function () {
    config()->set('orcha.api.kunci', 'kunci-uji');
    config()->set('orcha.api.ip_diizinkan', []);

    // Rutenya harus terdaftar SEBELUM /penyewaan/{penyewaan}; kalau tidak,
    // "perhatian" ditangkap sebagai nomor dan jawabannya 404.
    $this->getJson('/api/v1/penyewaan/perhatian', [
        'X-Orcha-Key' => 'kunci-uji', 'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ])->assertOk()->assertJsonStructure(['data' => ['baru', 'telat']]);
});

test('nota akhir menjumlahkan biaya sewa dengan seluruh denda', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-12', 'jam_selesai' => '08:00',
        'dikembalikan_pada' => '2026-09-12 11:00',
        'estimasi_biaya' => 700000, 'denda_keterlambatan' => 150000,
        'denda_kerusakan' => 900000, 'denda_lain' => 50000, 'status' => 'selesai',
    ]);

    $nota = NotaSewa::untuk($sewa);

    // Sebelumnya denda hanya jadi baris keterangan dan tidak pernah dijumlahkan
    expect($nota['total'])->toBe('Rp 1.800.000')
        ->and($nota['baris'])->toHaveCount(4)
        ->and($nota['baris'][0]['label'])->toBe('Biaya sewa')
        ->and($nota['baris'][1]['nilai'])->toBe('Rp 150.000');

    // Denda yang nol tidak ikut ditampilkan
    $sewa->update(['denda_lain' => 0]);
    expect(NotaSewa::untuk($sewa->fresh())['baris'])
        ->toHaveCount(3);
});

test('unit yang kembali mengirim nota akhir ke penyewa', function () {
    Mail::fake();
    config()->set('orcha.email_pemberitahuan', 'halo@orchajourney.com');
    config()->set('orcha.api.kunci', 'kunci-uji');
    config()->set('orcha.api.ip_diizinkan', []);

    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'email' => 'budi@contoh.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 1, 'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-11', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 350000, 'status' => 'berjalan',
    ]);

    $this->patchJson("/api/v1/penyewaan/{$sewa->id}/serah-terima", [
        'dikembalikan_pada' => '2026-09-11 11:00',
        'denda_keterlambatan' => 105000,
        'catatan_denda' => 'Telat 3 jam.',
    ], [
        'X-Orcha-Key' => config('orcha.api.kunci'),
        'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ])->assertOk();

    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) {
        if (! $surat->untukPelanggan) {
            return false;
        }

        // Bukti penagihan: dendanya disebut, dan berkasnya terlampir
        return $surat->hasTo('budi@contoh.test')
            && $surat->judul === 'Nota Akhir Sewa — Ada Denda'
            && count($surat->berkasPdf) === 1
            && str_starts_with(reset($surat->berkasPdf), '%PDF-');
    });
});

test('unit yang bentrok tetap diterima, lalu ditandai perlu dicarikan', function () {
    /*
     | Armada di katalog bukan unit milik sendiri melainkan contoh: begitu ada
     | yang memesan, unitnya dicarikan dari vendor rekanan. Dua pesanan pada
     | unit dan tanggal yang sama karena itu BUKAN hal mustahil — yang kedua
     | cuma perlu dicarikan dari vendor lain.
     |
     | Dulu yang kedua ditolak mentah-mentah. Yang terjadi: pelanggan yang
     | sebenarnya bisa dilayani disuruh pergi memilih tanggal lain, dan
     | sebagian dari mereka tidak kembali. Itu pesanan yang hilang tanpa
     | alasan.
     */
    $mobil = buatMobil();

    PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Penyewa Pertama',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-13', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 1050000, 'status' => 'dp_masuk',
    ]);

    // Orang kedua memesan unit yang sama, tanggalnya bersinggungan
    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'hari')
        ->set('durasi', 2)
        ->set('tanggalMulai', '2026-09-12')
        ->set('jamMulai', '08:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Penyewa Kedua')
        ->set('whatsapp', '081234567890')
        ->set('email', 'kedua@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasNoErrors();

    // Pesanannya masuk...
    expect(PenyewaanKendaraan::count())->toBe(2);

    // ...dan yang kedua ditandai supaya tim tahu harus mencarikan unitnya.
    $kedua = PenyewaanKendaraan::where('nama', 'Penyewa Kedua')->firstOrFail();
    expect($kedua->perlu_dicarikan)->toBeTrue();
});

test('unit yang tidak bentrok tidak ditandai perlu dicarikan', function () {
    // Tanda yang muncul pada pesanan yang sebenarnya aman akan membuat tim
    // berhenti mempercayainya, lalu mengabaikannya juga saat benar-benar perlu.
    $mobil = buatMobil();

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)->set('transmisi', 'Matic')
        ->set('satuan', 'hari')->set('durasi', 2)
        ->set('tanggalMulai', '2026-09-12')->set('jamMulai', '08:00')
        ->set('denganSopir', 'ya')->set('nama', 'Penyewa Sendirian')
        ->set('whatsapp', '081234567890')->set('email', 'sendiri@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')->set('setuju', true)
        ->call('pesan')
        ->assertHasNoErrors();

    expect(PenyewaanKendaraan::firstOrFail()->perlu_dicarikan)->toBeFalse();
});

test('tanda perlu dicarikan hilang setelah pesanan yang bentrok dibatalkan', function () {
    /*
     | Dihitung saat dibaca, bukan disimpan sebagai kolom — sebab jawabannya
     | berubah. Kolom yang ditulis sekali akan terus menyuruh tim mencari unit
     | yang sebenarnya sudah bebas.
     */
    $mobil = buatMobil();

    $pertama = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Pertama',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-13', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 1050000, 'status' => 'dp_masuk',
    ]);

    $kedua = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Kedua',
        'whatsapp' => '0813', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-12', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-14', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'baru',
    ]);

    expect($kedua->perlu_dicarikan)->toBeTrue();

    $pertama->update(['status' => 'batal']);

    expect($kedua->fresh()->perlu_dicarikan)->toBeFalse();
});

test('unit bebas dipesan lagi tepat setelah yang sebelumnya selesai', function () {
    $mobil = buatMobil();

    PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Penyewa Pertama',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-12', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'dp_masuk',
    ]);

    // Mulai persis saat yang sebelumnya selesai — itu memang cara unit
    // berpindah tangan, bukan tabrakan.
    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('transmisi', 'Matic')
        ->set('satuan', 'hari')
        ->set('durasi', 1)
        ->set('tanggalMulai', '2026-09-12')
        ->set('jamMulai', '08:00')
        ->set('denganSopir', 'ya')
        ->set('nama', 'Penyewa Kedua')
        ->set('whatsapp', '081234567890')
        ->set('email', 'kedua@contoh.test')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('tujuan', 'Borobudur')
        ->set('lokasiKembali', 'Kantor Orcha')
        ->set('setuju', true)
        ->call('pesan')
        ->assertHasNoErrors();

    expect(PenyewaanKendaraan::count())->toBe(2);
});

test('pesanan yang batal tidak menghalangi unitnya dipesan lagi', function () {
    $mobil = buatMobil();

    PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Batal',
        'whatsapp' => '0812', 'email' => 'a@b.test', 'transmisi' => 'Matic',
        'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2026-09-13', 'jam_selesai' => '08:00',
        'estimasi_biaya' => 1050000, 'status' => 'batal',
    ]);

    expect(PenyewaanKendaraan::bentrok(
        $mobil->id,
        Carbon\Carbon::parse('2026-09-11 08:00'),
        Carbon\Carbon::parse('2026-09-12 08:00'),
    ))->toHaveCount(0);
});

test('satuan sewa tertulis di dalam isian lama sewa', function (string $satuan, string $sufiks, string $kelas) {
    $mobil = Car::create([
        'name' => 'HiAce Commuter', 'brand' => 'Toyota', 'type' => 'hiace',
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 14, 'lepas_kunci' => false, 'termasuk_sopir' => true,
        'price_per_day' => 1200000, 'harga_per_jam' => 150000, 'harga_12_jam' => 800000,
        'is_available' => true,
    ]);

    // Angka tanpa satuan mudah salah baca: "2" pada paket 12 jam berarti 24 jam,
    // bukan dua hari.
    $html = Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('satuan', $satuan)
        ->html();

    $isian = substr($html, strpos($html, 'id="sk-durasi"'), 900);

    expect($isian)->toContain($sufiks)
        // Kelasnya menentukan lebar ruang di kanan. Utilitas Tailwind tidak bisa
        // dipakai karena .isian-orcha memakai shorthand padding di berkas yang
        // dimuat belakangan — terukur di peramban, padding kanannya tetap 16px
        // dan angkanya bertumpuk dengan satuannya.
        ->and($isian)->toContain($kelas)
        // Keterangan lama tidak lagi mengulang hal yang sama.
        ->and($html)->not->toContain('Dihitung dalam');
})->with([
    ['hari', 'hari', 'isian-satuan'],
    ['jam', 'jam', 'isian-satuan'],
    ['12jam', '× 12 jam', 'isian-satuan-lebar'],
]);

/* ---------------------- VENDOR & MODAL SEWA ---------------------- */

/*
 | Orcha belum punya kendaraan sendiri: unitnya dicarikan ke vendor begitu ada
 | yang memesan. Sampai sekarang kenyataan itu hanya hidup di komentar kode —
 | tidak ada satu kolom pun yang menyebut vendor, dan tidak ada satu kolom pun
 | yang menyebut berapa yang dibayarkan kepadanya.
 */

/*
 | Namanya dibuat khas berkas ini. Penolong Pest hidup di ruang nama GLOBAL,
 | dan vendorUji() sudah dipakai ApiRabTest — tabrakannya fatal, tetapi hanya
 | muncul saat rangkaian penuh dijalankan, tidak pernah saat --filter.
 */
function vendorSewaUji(array $ubah = []): VendorSewa
{
    return VendorSewa::create(array_merge([
        'nama' => 'CV Rekanan Uji',
        'kontak' => '0812-0000-0000',
        'aktif' => true,
    ], $ubah));
}

test('modal yang belum dicatat memulangkan null, bukan nol', function () {
    $mobil = buatMobil();

    /*
     | Bedanya menentukan: modal nol membuat untungnya terbaca sebesar SELURUH
     | harga sewa, dan angka itu akan dipercaya karena tampil seperti hasil
     | hitungan — bukan seperti data yang belum diisi.
     */
    expect($mobil->modalEstimasi('hari', 3))->toBeNull()
        ->and($mobil->rincianModal('hari', 3))->toBe([]);
});

test('modal dihitung sebentuk dengan harga jualnya', function () {
    $mobil = buatMobil(['modal_per_hari' => 250000, 'modal_per_jam' => 40000, 'modal_sopir' => 100000]);

    // 3 hari × 250.000 + sopir 3 hari × 100.000
    expect($mobil->modalEstimasi('hari', 3, true))->toBe(1050000)
        // 6 jam × 40.000 + sopir SATU hari — sopir selalu harian, sama seperti
        // di rincianEstimasi()
        ->and($mobil->modalEstimasi('jam', 6, true))->toBe(340000)
        ->and($mobil->modalEstimasi('hari', 2, false))->toBe(500000);
});

test('pos operasional tidak ikut dihitung sebagai modal', function () {
    $mobil = buatMobil([
        'modal_per_hari' => 250000,
        'termasuk_bbm' => true, 'biaya_bbm' => 150000,
    ]);

    // BBM ditanggung penyewa atau dibayar di jalan, bukan ditagihkan vendor
    // atas unitnya. Ikut terhitung = untungnya terbaca lebih kecil daripada
    // yang benar-benar diterima.
    expect($mobil->modalEstimasi('hari', 2))->toBe(500000);
});

test('milik sendiri tidak disimpulkan dari vendor yang kosong', function () {
    $tanpaVendor = buatMobil();
    $punyaVendor = buatMobil(['name' => 'Xenia Uji', 'vendor_id' => vendorSewaUji()->id]);
    $sendiri = buatMobil(['name' => 'Innova Uji', 'milik_sendiri' => true]);

    /*
     | Hari migrasi ini jalan, keempat belas unit di katalog semuanya milik
     | vendor dan vendor_id-nya belum terisi. Kalau "kosong" diartikan "milik
     | sendiri", seluruh katalog langsung salah terbaca.
     */
    expect($tanpaVendor->asal_unit)->toBe('Vendor belum ditentukan')
        ->and($punyaVendor->asal_unit)->toBe('CV Rekanan Uji')
        ->and($sendiri->asal_unit)->toBe('Milik Orcha');
});

test('vendor dan modal disalin ke pesanan, tidak dibaca ulang dari katalog', function () {
    $vendor = vendorSewaUji();
    $mobil = buatMobil(['vendor_id' => $vendor->id, 'modal_per_hari' => 250000]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'baru',
        'vendor_id' => $mobil->vendor_id,
        'modal' => $mobil->modalEstimasi('hari', 2),
    ]);

    // Harga vendor naik sesudahnya — pesanan yang sudah jalan tidak boleh ikut
    // berubah untungnya.
    $mobil->update(['modal_per_hari' => 400000]);

    expect($sewa->fresh()->modal)->toBe(500000)
        ->and($sewa->fresh()->untung)->toBe(200000);
});

test('untung null saat modal belum dicatat, bukan sebesar harga sewa', function () {
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'baru',
    ]);

    expect($sewa->untung)->toBeNull()
        ->and($sewa->margin_persen)->toBeNull()
        ->and($sewa->vendor_ditentukan)->toBeFalse();
});

test('denda tidak ikut dihitung sebagai untung', function () {
    $mobil = buatMobil(['modal_per_hari' => 250000]);

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 700000, 'modal' => 500000, 'status' => 'selesai',
        'denda_kerusakan' => 900000,
    ]);

    /*
     | Denda kerusakan hampir selalu habis untuk perbaikan di bengkel vendor.
     | Ikut dihitung = pesanan yang unitnya rusak terbaca paling menguntungkan,
     | persis kebalikan dari kenyataannya.
     */
    expect($sewa->untung)->toBe(200000)
        ->and($sewa->total_tagihan)->toBe(1600000);
});

test('endpoint vendor menyimpan vendor dan modal, dan bisa mengosongkannya', function () {
    $vendor = vendorSewaUji();
    $mobil = buatMobil();

    $sewa = PenyewaanKendaraan::create([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'baru',
    ]);

    $kepala = [
        'X-Orcha-Key' => config('orcha.api.kunci'),
        'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ];

    $this->patchJson("/api/v1/penyewaan/{$sewa->id}/vendor", [
        'vendor_id' => $vendor->id,
        'modal' => 520000,
    ], $kepala)->assertOk();

    expect($sewa->fresh()->vendor_id)->toBe($vendor->id)
        ->and($sewa->fresh()->modal)->toBe(520000)
        ->and($sewa->fresh()->untung)->toBe(180000);

    // Salah ketik harus bisa DIHAPUS, bukan cuma ditimpa angka lain — dan nol
    // bukan cara menghapus, karena nol berarti "gratis".
    $this->patchJson("/api/v1/penyewaan/{$sewa->id}/vendor", [
        'vendor_id' => null,
        'modal' => null,
    ], $kepala)->assertOk();

    expect($sewa->fresh()->modal)->toBeNull()
        ->and($sewa->fresh()->untung)->toBeNull();
});

test('tab belum ada vendor menghitung yang unitnya belum dicarikan', function () {
    $vendor = vendorSewaUji();
    $mobilVendor = buatMobil();
    $mobilSendiri = buatMobil(['name' => 'Innova Milik Sendiri', 'milik_sendiri' => true]);

    $buat = fn (array $ubah) => PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobilVendor->id, 'nama_kendaraan' => 'Avanza Uji', 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 1,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 350000, 'status' => 'baru',
    ], $ubah));

    $belum = $buat([]);
    $buat(['vendor_id' => $vendor->id]);                       // sudah dicarikan
    $buat(['status' => 'batal']);                              // tak perlu dicarikan lagi
    $buat(['status' => 'selesai']);                            // idem
    $buat(['car_id' => $mobilSendiri->id]);                    // tidak punya vendor sama sekali

    $balasan = $this->getJson('/api/v1/penyewaan?tanpa_vendor=1', [
        'X-Orcha-Key' => config('orcha.api.kunci'),
        'X-Orcha-Admin' => 'admin@phoenix.test',
    ])->assertOk()->json();

    expect($balasan['meta']['jumlah_tab']['tanpa_vendor'])->toBe(1)
        ->and(collect($balasan['data'])->pluck('id')->all())->toBe([$belum->id]);
});

/* ------------------- LAPORAN KEUNTUNGAN SEWA ------------------- */

function sewaUntukLaporan(Car $mobil, array $ubah = []): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create(array_merge([
        'car_id' => $mobil->id, 'nama_kendaraan' => $mobil->name, 'nama' => 'Budi',
        'whatsapp' => '0812', 'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-09-10', 'jam_mulai' => '08:00',
        'estimasi_biaya' => 700000, 'status' => 'selesai',
    ], $ubah));
}

test('pendapatan dihitung dari semua sewa, untung hanya dari yang bermodal', function () {
    $mobil = buatMobil();

    sewaUntukLaporan($mobil, ['estimasi_biaya' => 700000, 'modal' => 500000]);
    sewaUntukLaporan($mobil, ['estimasi_biaya' => 300000]);            // modal belum dicatat
    sewaUntukLaporan($mobil, ['estimasi_biaya' => 900000, 'status' => 'batal']);

    $ringkas = KeuntunganSewa::laporan()['ringkas'];

    /*
     | Pendapatan memuat yang modalnya belum dicatat; untung tidak.
     |
     | Sempat keduanya dihitung dari pesanan bermodal saja, dan hasilnya
     | ringkasan menulis "Pendapatan Rp 0" tepat di atas tabel yang
     | menampilkan Rp 15.000.000 — dua angka yang saling membantah di satu
     | layar. Yang batal tidak ikut ke mana pun.
     */
    expect($ringkas['pendapatan'])->toBe(1000000)
        ->and($ringkas['pendapatan_dihitung'])->toBe(700000)
        ->and($ringkas['modal'])->toBe(500000)
        ->and($ringkas['untung'])->toBe(200000)
        ->and($ringkas['pesanan'])->toBe(2)
        ->and($ringkas['tanpa_modal'])->toBe(1)
        // Margin dihitung terhadap pendapatan SUBSET-nya, bukan seluruhnya:
        // membaginya dengan Rp 1 juta memberi 20%, angka yang terbaca jauh
        // lebih buruk daripada yang sebenarnya.
        ->and($ringkas['margin_persen'])->toBe(28.6);
});

test('untung null saat belum ada satu pun modal dicatat', function () {
    $mobil = buatMobil();
    sewaUntukLaporan($mobil, ['estimasi_biaya' => 700000]);

    $ringkas = KeuntunganSewa::laporan()['ringkas'];

    // Bukan nol: nol berarti impas, dan impas adalah kabar yang sangat
    // berbeda dari "belum bisa dihitung".
    expect($ringkas['untung'])->toBeNull()
        ->and($ringkas['margin_persen'])->toBeNull()
        ->and($ringkas['pendapatan'])->toBe(700000);
});

test('margin rata-rata ditimbang nilainya, bukan dirata-rata persennya', function () {
    $mobil = buatMobil();

    // Sewa kecil bermargin 50%, sewa besar bermargin 10%.
    sewaUntukLaporan($mobil, ['estimasi_biaya' => 200000, 'modal' => 100000]);
    sewaUntukLaporan($mobil, ['estimasi_biaya' => 10000000, 'modal' => 9000000]);

    /*
     | Rata-rata persen polos memberi (50+10)/2 = 30% — angka yang dikuasai
     | sewa sehari dua ratus ribu. Yang benar: (10,2jt − 9,1jt) / 10,2jt.
     */
    expect(KeuntunganSewa::marginRataRata())->toBe(10.8);
});

test('laporan memisahkan per unit dan per vendor', function () {
    $vendorA = vendorSewaUji(['nama' => 'CV A']);
    $vendorB = vendorSewaUji(['nama' => 'CV B']);
    $avanza = buatMobil(['name' => 'Avanza']);
    $hiace = buatMobil(['name' => 'HiAce']);

    sewaUntukLaporan($avanza, ['nama_kendaraan' => 'Avanza', 'vendor_id' => $vendorA->id, 'estimasi_biaya' => 700000, 'modal' => 500000]);
    sewaUntukLaporan($hiace, ['nama_kendaraan' => 'HiAce', 'vendor_id' => $vendorB->id, 'estimasi_biaya' => 2000000, 'modal' => 1000000]);

    $laporan = KeuntunganSewa::laporan();

    // Diurutkan untung terbesar lebih dulu: yang dicari pertama adalah yang
    // paling menguntungkan, bukan yang abjadnya paling awal.
    expect(collect($laporan['per_unit'])->pluck('nama')->all())->toBe(['HiAce', 'Avanza'])
        ->and(collect($laporan['per_vendor'])->pluck('nama')->all())->toBe(['CV B', 'CV A'])
        ->and($laporan['per_vendor'][0]['untung'])->toBe(1000000);
});

test('halaman vendor SEWA menjumlahkan belanja lewat pesanan sewa', function () {
    $vendor = vendorSewaUji();
    $mobil = buatMobil();

    sewaUntukLaporan($mobil, ['vendor_id' => $vendor->id, 'modal' => 500000]);
    sewaUntukLaporan($mobil, ['vendor_id' => $vendor->id, 'modal' => 300000]);
    sewaUntukLaporan($mobil, ['vendor_id' => $vendor->id]);                       // belum dicatat
    sewaUntukLaporan($mobil, ['vendor_id' => $vendor->id, 'modal' => 900000, 'status' => 'batal']);

    $data = $this->getJson("/api/v1/vendor-sewa/{$vendor->id}/rincian", [
        'X-Orcha-Key' => config('orcha.api.kunci'),
        'X-Orcha-Admin' => 'admin@phoenix.test',
    ])->assertOk()->json('data');

    /*
     | Untuk pemilik armada, DI SINILAH belanjanya — unit disewa satu per satu
     | lewat pesanan, bukan lewat RAB paket. Angka inilah yang dipakai menawar
     | harga tahun depan.
     |
     | Pindah dari /vendor/{id}/rincian ke /vendor-sewa/{id}/rincian saat
     | vendor sewa disendirikan (22 Des 2026). Kuncinya ikut disederhanakan:
     | di halaman vendor RAB ia harus bernama 'belanja_sewa' untuk dibedakan
     | dari belanja RAB, di sini tidak ada jalur kedua yang perlu dibedakan.
     */
    expect($data['belanja'])->toBe(800000)
        // Yang belum dicatat disebut jumlahnya, tidak dihitung nol: selama
        // angkanya belum nol, belanja di atas masih kurang.
        ->and($data['sewa_tanpa_modal'])->toBe(1)
        // Yang batal tidak ikut ke mana pun.
        ->and($data['sewa_jumlah'])->toBe(3);
});

/* ------------------- KABAR HARIAN & PENJADWAL ------------------- */

test('kabar harian tidak mengirim surat saat tidak ada yang perlu dikabarkan', function () {
    Mail::fake();

    // Surat harian yang tetap datang saat tidak ada apa-apa mengajari
    // penerimanya bahwa surat ini boleh diabaikan.
    $this->artisan('sewa:kabar-harian')->assertSuccessful();

    Mail::assertNothingSent();
});

test('kabar harian menghitung berangkat besok, telat, dan yang belum ada vendor', function () {
    Mail::fake();

    $mobil = buatMobil();

    // Berangkat besok (hari ini dibekukan 1 September 2026).
    sewaUntukLaporan($mobil, ['tanggal_mulai' => '2026-09-02', 'status' => 'dp_masuk']);
    // Belum ada vendor, dan belum selesai.
    sewaUntukLaporan($mobil, ['tanggal_mulai' => '2026-09-20', 'status' => 'baru']);

    $this->artisan('sewa:kabar-harian')
        ->expectsOutputToContain('Berangkat besok: 1')
        ->expectsOutputToContain('Belum ada vendor: 2')
        ->assertSuccessful();

    Mail::assertSent(PemberitahuanFormulir::class);
});

it('menjadwalkan perintah pemeliharaan, tidak membiarkannya mati', function () {
    /*
     | Tiga belas perintah pemeliharaan Orcha tidak pernah dijadwalkan sampai
     | 18 Nov 2026 — semuanya hanya berjalan bila ada yang mengetikkannya di
     | terminal, dan itu berarti tidak pernah.
     |
     | Yang diperiksa NAMANYA di penjadwal, bukan isi berkasnya: perintah yang
     | di-rename tanpa memperbarui jadwalnya akan lolos dari pemeriksaan teks.
     */
    $terdaftar = collect(app(Schedule::class)->events())
        ->map(fn ($e) => $e->description)
        ->filter()
        ->all();

    foreach ([
        'sewa:kabar-harian',
        'orcha:selaraskan-status',
        'orcha:lepas-kursi',
        'orcha:pengingat',
        'orcha:cadangan',
    ] as $perintah) {
        expect($terdaftar)->toContain($perintah);
    }
});

it('memakai pembungkus Artisan::call, bukan Schedule::command', function () {
    /*
     | Komentarnya dibuang dulu. Berkas itu MENJELASKAN kenapa
     | Schedule::command() tidak dipakai, jadi mencari teksnya apa adanya
     | selalu ketemu — di kalimat yang justru melarangnya.
     */
    $sumber = preg_replace(
        ['#/\*.*?\*/#s', '#//[^\n]*#'],
        '',
        file_get_contents(base_path('routes/console.php')),
    );

    /*
     | Schedule::command() menjalankan tiap tugas sebagai proses TERPISAH, dan
     | itu menuntut proc_open — yang dimatikan hosting ini. Sudah terbukti di
     | Phoenix, yang berjalan di server yang sama: seluruh penjadwal diam
     | tanpa satu pun galat.
     */
    expect($sumber)->toContain('Artisan::call($perintah)')
        ->not->toContain('Schedule::command(');

    // Tiap withoutOverlapping diberi batas menit eksplisit: tanpa itu, satu
    // run yang mati di tengah mengunci tugasnya selama 24 JAM diam-diam.
    expect(preg_match_all('/withoutOverlapping\(\d+\)/', $sumber))
        ->toBe(preg_match_all('/withoutOverlapping\(/', $sumber));
});

test('borang publik menolak lama sewa yang melewati batas satuannya', function () {
    /*
     | Cacat yang sama dengan yang baru ditutup di API, dan ia berdiri di
     | sini juga: aturan lamanya max:30 untuk SEMUA satuan, padahal
     | config('orcha.satuan_sewa') sudah menetapkan maks per satuan sejak
     | lama — jam 23, paket 12 jam 2, hari 30 — dan tidak ada yang
     | membacanya.
     |
     | Rentang 23 Des 08:00 sampai 24 Des 08:00 berharga Rp 350.000 sebagai
     | "Per hari × 1" dan Rp 1.320.000 sebagai "Per jam × 24". Penyewa yang
     | mengetik "24" pada satuan jam membayar 3,8 kali lipat untuk rentang
     | yang sama persis.
     */
    $mobil = Car::create([
        'name' => 'Avanza Batas', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350000, 'harga_per_jam' => 55000, 'harga_12_jam' => 280000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 7, 'is_available' => true, 'lepas_kunci' => true,
    ]);

    $uji = Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('satuan', 'jam')
        ->set('durasi', 24)
        ->set('transmisi', 'Manual')
        ->set('tanggalMulai', now()->addDay()->toDateString())
        ->set('jamMulai', '08:00')
        ->set('denganSopir', 'tidak')
        ->set('lokasiAntar', 'Bandara YIA')
        ->set('lokasiKembali', 'Bandara YIA')
        ->set('nama', 'Pak Budi')
        ->set('whatsapp', '081234567890')
        ->set('email', 'budi@contoh.test')
        ->set('setuju', true)
        ->call('pesan');

    $uji->assertHasErrors(['durasi']);

    expect(PenyewaanKendaraan::count())->toBe(0);
});

test('mengganti satuan ikut menjepit lama sewa yang sudah diketik', function () {
    /*
     | Tanpa penjepit, "24" yang diketik pada satuan jam bertahan saat
     | satuannya diganti ke paket 12 jam — lalu ditolak validasi dengan
     | pesan yang menyebut angka yang tidak pernah dipilih penyewa.
     */
    $mobil = Car::create([
        'name' => 'Avanza Jepit', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 350000, 'harga_per_jam' => 55000, 'harga_12_jam' => 280000,
        'transmission' => 'Manual', 'transmisi_tersedia' => ['Manual'],
        'capacity' => 7, 'is_available' => true, 'lepas_kunci' => true,
    ]);

    Volt::test('public.sewa-kendaraan.pemesanan')
        ->set('unit', $mobil->uuid)
        ->set('satuan', 'jam')
        ->set('durasi', 23)
        ->set('satuan', '12jam')
        // maks paket 12 jam = 2; yang ketiga sudah 36 jam.
        ->assertSet('durasi', 2);
});
