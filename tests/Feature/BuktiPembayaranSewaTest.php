<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\BarisPembayaran;

/**
 * Tiap bukti pembayaran sewa ikut terkirim ke layar pesanannya.
 *
 * Diminta pemilik proyek 26 Des 2026: "saat pembayaran di bantu admin maka
 * pembayaran transfer maupun doku tetap masuk ke tabs bukti pembayaran supaya
 * ter rekap semua nya seperti pendaftaran trip".
 *
 * Datanya memang sudah ada sejak lama — transfer yang dicatat admin dan
 * pembayaran DOKU sama-sama melahirkan baris KonfirmasiPembayaran. Yang tidak
 * ada jalannya ke layar pesanannya: resource penyewaan cuma mengirim
 * 'pembayaran_diterima', yang menjumlahkan per jenis. "DP Rp 150.000" tidak
 * menjawab transfer yang mana, tanggal berapa, dan buktinya mana — dan itu
 * persis yang ditanyakan saat penyewa bilang sudah membayar dua kali.
 */
const KUNCI_BUKTI_SEWA = 'kunci-rahasia-bukti-sewa';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_BUKTI_SEWA);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaBuktiSewa(): array
{
    return ['X-Orcha-Key' => KUNCI_BUKTI_SEWA, 'Accept' => 'application/json'];
}

function sewaBukti(): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create([
        'nama' => 'Budi Santoso', 'whatsapp' => '081234567890',
        'car_id' => 1, 'nama_kendaraan' => 'Hiace Premio', 'transmisi' => 'Manual',
        'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => now()->addDays(10)->toDateString(), 'jam_mulai' => '08:00',
        'dengan_sopir' => true, 'lokasi_antar' => 'Bandara YIA',
        'estimasi_biaya' => 3_000_000, 'status' => 'baru',
    ])->fresh();
}

function buktiSewa(PenyewaanKendaraan $sewa, array $ubah = []): KonfirmasiPembayaran
{
    return KonfirmasiPembayaran::create(array_merge([
        'kode' => $sewa->kode, 'jenis' => 'dp', 'nominal' => 900_000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi Santoso', 'status' => 'diterima',
    ], $ubah));
}

test('transfer yang dicatat admin terkirim sebagai barisnya sendiri', function () {
    $sewa = sewaBukti();
    buktiSewa($sewa, ['catatan' => 'Dibayar di loket']);

    $balasan = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())->assertOk();

    $baris = $balasan->json('data.pembayaran');

    expect($baris)->toHaveCount(1)
        ->and($baris[0]['kanal'])->toBe('transfer')
        ->and($baris[0]['nominal'])->toBe(900_000)
        ->and($baris[0]['bank_pengirim'])->toBe('BCA')
        ->and($baris[0]['catatan'])->toBe('Dibayar di loket')
        ->and($baris[0]['status'])->toBe('diterima');
});

test('pembayaran lewat DOKU ikut terbit di daftar yang sama', function () {
    /*
     | Inti permintaannya: DUA jalur, SATU daftar. Selama baris DOKU tidak
     | ikut, admin yang membuka layar pesanan melihat "sudah bayar" tanpa
     | satu pun baris yang menjelaskan dari mana — lalu mencarinya di
     | halaman lain, atau menyimpulkan uangnya belum masuk.
     */
    $sewa = sewaBukti();
    buktiSewa($sewa, ['kanal' => 'transfer', 'nominal' => 500_000]);
    buktiSewa($sewa, [
        'kanal' => 'doku', 'jenis' => 'pelunasan', 'nominal' => 2_500_000,
        'bank_pengirim' => 'Virtual Account BCA', 'bukti' => null,
    ]);

    $baris = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())
        ->assertOk()->json('data.pembayaran');

    expect($baris)->toHaveCount(2)
        ->and(collect($baris)->pluck('kanal')->sort()->values()->all())
        ->toBe(['doku', 'transfer']);
});

test('bukti yang MASIH MENUNGGU dicek ikut terbit, bukan disembunyikan', function () {
    /*
     | Justru yang menunggu itulah yang dicari admin di loket: unit hendak
     | diserahkan, statusnya masih "Baru", dan sebabnya bukan penyewa belum
     | membayar melainkan buktinya belum sempat dibuka. Daftar yang hanya
     | memuat yang sudah diterima menyembunyikan satu-satunya keterangan
     | yang menjawab itu.
     */
    $sewa = sewaBukti();
    buktiSewa($sewa, ['status' => 'menunggu']);

    $baris = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())
        ->assertOk()->json('data.pembayaran');

    expect($baris)->toHaveCount(1)
        ->and($baris[0]['status'])->toBe('menunggu');
});

test('yang DITOLAK pun tetap terbit — catatannya bukti bahwa ia pernah ada', function () {
    // Baris yang hilang sesudah ditolak membuat penyewa yang bersikeras
    // "saya sudah kirim buktinya" tidak bisa dijawab apa pun.
    $sewa = sewaBukti();
    buktiSewa($sewa, ['status' => 'ditolak', 'catatan_admin' => 'Nominalnya tidak cocok dengan mutasi']);

    $baris = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())
        ->assertOk()->json('data.pembayaran');

    expect($baris)->toHaveCount(1)
        ->and($baris[0]['status'])->toBe('ditolak')
        ->and($baris[0]['catatan_admin'])->toBe('Nominalnya tidak cocok dengan mutasi');
});

test('terbaru lebih dulu — urutan yang dipakai saat mencocokkan mutasi', function () {
    $sewa = sewaBukti();
    $lama = buktiSewa($sewa, ['nominal' => 100_000]);
    $baru = buktiSewa($sewa, ['nominal' => 200_000]);

    $baris = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())
        ->assertOk()->json('data.pembayaran');

    expect(array_column($baris, 'id'))->toBe([$baru->id, $lama->id]);
});

test('bukti milik pesanan lain tidak ikut terbawa', function () {
    // Penjaga kebocoran: daftarnya disaring pada KODE, dan kode sewa serta
    // kode pendaftaran hidup di tabel yang sama.
    $sewa = sewaBukti();
    buktiSewa($sewa);
    KonfirmasiPembayaran::create([
        'kode' => 'OT-9999-LAIN', 'jenis' => 'dp', 'nominal' => 7_000_000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BNI',
        'atas_nama_pengirim' => 'Orang Lain', 'status' => 'diterima',
    ]);

    $baris = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())
        ->assertOk()->json('data.pembayaran');

    expect($baris)->toHaveCount(1)
        ->and($baris[0]['kode'] ?? $sewa->kode)->not->toBe('OT-9999-LAIN')
        ->and(collect($baris)->pluck('nominal')->all())->not->toContain(7_000_000);
});

test('bentuknya SAMA PERSIS dengan daftar pembayaran pendaftaran', function () {
    /*
     | Yang dijaga di sini bukan kerapian melainkan satu partial di lemon.
     | Kartu "Uang Masuk" dipakai kedua layar; partial yang harus memeriksa
     | "ini sewa atau trip" sebelum membaca satu kolom adalah partial yang
     | akan bercabang lagi pada kolom berikutnya.
     |
     | Dan sejarahnya nyata: daftar ini pernah disusun di DUA tempat, dan
     | dua kolom tertinggal satu per satu — 'kanal' lebih dulu, lalu
     | 'bukti'. Yang lupa disalin tidak menghasilkan galat, ia cuma
     | menampilkan hal yang salah, diam-diam.
     */
    $sewa = sewaBukti();
    buktiSewa($sewa);

    $kunci = array_keys(BarisPembayaran::untuk($sewa->kode)[0]);

    expect($kunci)->toBe([
        'id', 'jenis', 'jenis_label', 'kanal', 'kanal_label', 'rincian',
        'nominal', 'nominal_formatted', 'tanggal_transfer', 'bank_pengirim',
        'atas_nama_pengirim', 'bukti', 'bukti_riwayat', 'catatan', 'status',
        'status_label', 'catatan_admin', 'dibuat_pada',
    ]);

    // Dan kedua endpoint benar-benar memanggil perakit yang sama, bukan
    // kebetulan berbentuk serupa.
    foreach ([
        'Http/Controllers/Api/OpenTrip/PendaftaranController.php',
        'Http/Controllers/Api/SewaKendaraan/PenyewaanController.php',
    ] as $berkas) {
        expect(file_get_contents(app_path($berkas)))
            ->toContain('BarisPembayaran::untuk(');
    }
});

test('pesanan tanpa pembayaran mengirim larik kosong, bukan kunci yang hilang', function () {
    // Kunci yang hilang membuat lemon membaca null lalu melempar saat
    // menghitung totalnya; larik kosong punya keadaan kosongnya sendiri.
    $sewa = sewaBukti();

    $balasan = $this->get("/api/v1/penyewaan/{$sewa->id}", kepalaBuktiSewa())->assertOk();

    expect($balasan->json('data'))->toHaveKey('pembayaran')
        ->and($balasan->json('data.pembayaran'))->toBe([]);
});

test('bukti yang pernah diganti ikut sampai ke layar pesanan', function () {
    /*
     | Tertinggal saat BarisPembayaran lahir, dan itu kejadian KETIGA dari
     | cacat yang sama: dua tempat menyusun daftar pembayaran, lalu berbeda
     | pada satu kolom — 'kanal', lalu 'bukti', lalu kolom ini.
     |
     | Yang hilang bukan hiasan. Catatan uang yang buktinya berganti diam-diam
     | adalah hal yang paling sulit dijelaskan saat dipersoalkan, dan yang
     | mempersoalkannya biasanya bukan kita.
     */
    $sewa = sewaBukti();

    buktiSewa($sewa, [
        // Bentuk jalur yang BENAR-BENAR tersimpan — berawalan /storage/.
        // Tanpa awalan itu BerkasRahasia tidak mengenalinya sebagai berkas
        // yang dijaga dan mengembalikannya apa adanya, jadi penjaga tanda
        // tangannya di bawah lolos tanpa menguji apa pun.
        'bukti' => '/storage/bukti-bayar/baru.webp',
        'bukti_riwayat' => [
            ['jalur' => '/storage/bukti-bayar/lama.webp', 'diganti_pada' => '2026-12-20T09:00:00+07:00', 'oleh' => 'Rina'],
        ],
    ]);

    $riwayat = BarisPembayaran::untuk($sewa->kode)[0]['bukti_riwayat'];

    expect($riwayat)->toHaveCount(1)
        ->and($riwayat[0]['oleh'])->toBe('Rina')
        ->and($riwayat[0]['diganti_pada'])->toBe('2026-12-20T09:00:00+07:00')
        // Alamat BERTANDA TANGAN, bukan jalur simpanannya: berkasnya di disk
        // privat, jadi jalur mentah tidak menunjuk apa pun dan yang terlihat
        // admin cuma ikon gambar rusak tanpa satu pun pesan galat.
        ->and($riwayat[0]['bukti'])->not->toBe('/storage/bukti-bayar/lama.webp')
        ->and($riwayat[0]['bukti'])->toContain('signature=');
});

test('catatan yang belum pernah berganti bukti mengirim larik kosong', function () {
    // Bukan null: layar yang menerima null harus memeriksa dua hal sebelum
    // berani menghitungnya, dan yang kedua selalu terlupa.
    $sewa = sewaBukti();
    buktiSewa($sewa);

    expect(BarisPembayaran::untuk($sewa->kode)[0]['bukti_riwayat'])->toBe([]);
});

test('daftar pembayaran dan layar pesanan memakai SATU perakit riwayat bukti', function () {
    /*
     | Inti perbaikannya. Dua daftar berhenti berbeda hanya dengan berhenti
     | disusun dua kali — penjaga yang cuma membandingkan hasilnya akan hijau
     | lagi begitu salinan kedua lahir dan kebetulan masih sama.
     */
    $resource = file_get_contents(app_path('Http/Resources/OpenTrip/PembayaranResource.php'));

    expect($resource)->toContain('BarisPembayaran::riwayatBukti(')
        // Dan salinan lokalnya benar-benar DICABUT, bukan sekadar tidak dipakai.
        ->not->toContain('private function riwayatBukti');
});

test('layar cek punya jalan balik: id dan jenis pesanannya ikut dikirim', function () {
    /*
     | Tanpa keduanya lemon tidak bisa membangun tautannya walau mau — nama
     | dan keterangan tidak menunjuk baris mana pun. Admin yang sedang
     | mencocokkan uang terjebak satu arah: masuk lewat pesanan, keluar cuma
     | lewat tombol Back peramban.
     */
    $sewa = sewaBukti();
    buktiSewa($sewa);

    $baris = $this->get('/api/v1/pembayaran?cari='.$sewa->kode, kepalaBuktiSewa())
        ->assertOk()->json('data.0.pesanan');

    expect($baris['id'])->toBe($sewa->id)
        ->and($baris['jenis'])->toBe('sewa');
});

test('daftar pembayaran bisa disaring trip saja atau sewa saja', function () {
    /*
     | Bukti sewa dan bukti trip tercampur dalam satu daftar. Saringannya
     | memakai RELASI, bukan awalan kode: "SK-" memang awalan sewa hari ini,
     | tetapi kode yang salah ketik pelanggan berawalan apa saja — dan baris
     | yang tidak menunjuk pesanan mana pun punya tabnya sendiri, tidak boleh
     | ikut tersapu ke salah satu sisi.
     */
    $sewa = sewaBukti();
    buktiSewa($sewa);

    // Satu bukti yang kodenya tidak menunjuk pesanan mana pun.
    KonfirmasiPembayaran::create([
        'kode' => 'OT-SALAH-KETIK', 'jenis' => 'dp', 'nominal' => 100_000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BNI',
        'atas_nama_pengirim' => 'Entah Siapa', 'status' => 'menunggu',
    ]);

    $kode = fn (string $tanya) => collect(
        $this->get('/api/v1/pembayaran'.$tanya, kepalaBuktiSewa())->assertOk()->json('data')
    )->pluck('kode')->all();

    expect($kode(''))->toHaveCount(2);
    expect($kode('?pesanan=sewa'))->toBe([$sewa->kode]);
    expect($kode('?pesanan=trip'))->toBe([]);

    // Nilai yang tidak dikenal tidak boleh diam-diam mengosongkan daftar:
    // saringan yang salah ketik lalu terbaca sebagai "tidak ada uang masuk".
    expect($kode('?pesanan=entah'))->toHaveCount(2);
});

test('angka tab ikut menyesuaikan saringan trip/sewa', function () {
    /*
     | Saringan yang berlaku di daftarnya tetapi tidak di angkanya membuat tab
     | berjanji "2 menunggu" lalu memperlihatkan satu. Karena itu ia dipasang
     | di kueri DASAR, yang dipakai barisnya DAN angkanya.
     */
    $sewa = sewaBukti();
    buktiSewa($sewa, ['status' => 'menunggu']);

    KonfirmasiPembayaran::create([
        'kode' => 'OT-SALAH-KETIK', 'jenis' => 'dp', 'nominal' => 100_000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BNI',
        'atas_nama_pengirim' => 'Entah Siapa', 'status' => 'menunggu',
    ]);

    $semua = $this->get('/api/v1/pembayaran', kepalaBuktiSewa())->assertOk();
    $hanyaSewa = $this->get('/api/v1/pembayaran?pesanan=sewa', kepalaBuktiSewa())->assertOk();

    expect($semua->json('meta.jumlah_tab.menunggu'))->toBe(2);
    expect($hanyaSewa->json('meta.jumlah_tab.menunggu'))->toBe(1);

    // Dan "kode tak dikenal" tidak ikut tersapu ke salah satu sisi.
    expect($hanyaSewa->json('meta.jumlah_tab.tak_dikenal'))->toBe(0);
    expect($semua->json('meta.jumlah_tab.tak_dikenal'))->toBe(1);
});
