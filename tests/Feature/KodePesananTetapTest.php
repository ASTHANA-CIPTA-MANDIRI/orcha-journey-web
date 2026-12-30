<?php

use App\Exceptions\KodePesananTidakBolehBerubah;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Kode pesanan yang sudah terbit tidak boleh berganti.
 *
 * Lahir dari pertanyaan pemilik proyek 29 Des 2026: "kode private trip apakah
 * OT juga, dan bagaimana kalau pindah dari open trip ke private trip?"
 *
 * Jawabannya: ya, OT juga — awalan itu berarti "pendaftaran trip", bukan
 * "open trip", dan jenisnya ditentukan kategori PAKETNYA, bukan kodenya. Dan
 * kodenya memang tidak berubah saat pindah. Yang belum ada sebelum berkas ini
 * adalah sesuatu yang MENAHANNYA tetap begitu: `kode` fillable, dan godaan
 * "ganti saja kodenya supaya cocok jenisnya" ada persis di jalur pindah itu.
 */
function kptPaket(string $kategori = 'open_trip'): TravelPackage
{
    return TravelPackage::create([
        'name' => 'Paket '.$kategori, 'category' => $kategori,
        'price' => 500000, 'status' => 'terbit',
    ]);
}

function kptPendaftaran(): PendaftaranOpenTrip
{
    $paket = kptPaket();

    return PendaftaranOpenTrip::create([
        'nama' => 'Eva', 'whatsapp' => '0812-3456-7890', 'jumlah_peserta' => 2,
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'status' => 'baru',
    ]);
}

function kptPenyewaan(): PenyewaanKendaraan
{
    // Bentuk fiksturnya DISALIN dari ApiBayarSewaTest, bukan ditebak satu
    // per satu dari galat yang muncul: cars dan penyewaan sama-sama punya
    // medan wajib yang namanya tidak terduga (brand, nama_kendaraan).
    $mobil = Car::create([
        'name' => 'Avanza 2022', 'brand' => 'Toyota', 'type' => 'mobil',
        'price_per_day' => 400000, 'harga_sopir' => 150000,
        'transmission' => 'Matic', 'transmisi_tersedia' => ['Matic'],
        'capacity' => 7, 'is_available' => true,
    ]);

    return PenyewaanKendaraan::create([
        'car_id' => $mobil->id,
        'nama_kendaraan' => $mobil->name,
        'nama' => 'Dedi', 'whatsapp' => '0812-0000-0001',
        'transmisi' => 'Matic', 'satuan' => 'hari', 'durasi' => 2,
        'tanggal_mulai' => '2026-12-30', 'jam_mulai' => '08:00',
        'tanggal_selesai' => '2027-01-01', 'jam_selesai' => '08:00',
        'dengan_sopir' => false, 'luar_kota' => false,
        'lokasi_antar' => 'Bandara YIA', 'lokasi_kembali' => 'Bandara YIA',
        'estimasi_biaya' => 800000,
        'status' => 'baru',
    ]);
}

test('kode pendaftaran dibuat dengan awalan OT, apa pun kategori paketnya', function () {
    /*
     | Yang direkam di sini keadaan yang BENAR dan sering disalahpahami.
     | Pendaftaran di paket private trip tetap ber-kode OT-, karena ia
     | pendaftaran trip — dan satu-satunya yang menyebut jenisnya adalah
     | kategori paketnya. Uji ini akan merah kalau suatu saat ada yang
     | "merapikan" kodenya jadi PT- untuk private trip, dan itulah gunanya:
     | perubahan seperti itu memutus kode yang sudah beredar.
     |
     | DIPUTUSKAN pemilik proyek 30 Des 2026, saat kategori "Event Kantor"
     | ditambahkan dan pertanyaannya diajukan langsung: awalan per-jenis
     | (ST-, EK-) TIDAK dipakai, kodenya tetap OT- untuk semuanya. Tiga
     | sebabnya, dan ketiganya masih berlaku untuk kategori berikutnya:
     |
     |  1. pindahPaket() memindahkan pendaftaran antar jenis dan kodenya
     |     tidak ikut — kode itu dibekukan saat lahir. Awalan per-jenis jadi
     |     BOHONG begitu ada satu yang dipindah, dan penanda yang kadang
     |     benar lebih merugikan daripada penanda netral: orang berhenti
     |     memeriksanya.
     |  2. Pesanan lama tetap OT- dan tidak bisa diganti (ada di email,
     |     kwitansi, percakapan pelanggan; beberapa tabel menaut lewat kode).
     |     Jadi selamanya ada dua populasi, dan mencari "ST-" tidak
     |     menemukan yang lama.
     |  3. Beberapa tempat merutekan lewat awalan OT-/SK-, mis.
     |     PembatalanResource::jenisPesanan().
     |
     | Gantinya: jenisnya terbaca sebagai lencana di daftar DAN di halaman
     | detail, tepat di sebelah kodenya.
     |
     | Kategorinya diambil dari config, bukan diketik: kategori yang baru
     | ditambahkan ikut diuji sejak baris pertama ia ada.
     */
    $kategori = array_keys(config('orcha.kategori_paket'));

    expect(count($kategori))->toBeGreaterThanOrEqual(4);

    foreach ($kategori as $kunci) {
        $paket = kptPaket($kunci);

        $p = PendaftaranOpenTrip::create([
            'nama' => 'Keluarga Eva', 'whatsapp' => '0812-3456-7890', 'jumlah_peserta' => 4,
            'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
            'status' => 'baru',
        ]);

        expect($p->kode)->toStartWith('OT-');
    }

    expect(kptPenyewaan()->kode)->toStartWith('SK-');
});

test('kode pendaftaran yang sudah terbit tidak bisa diganti', function () {
    $p = kptPendaftaran();
    $lama = $p->kode;

    expect(fn () => $p->update(['kode' => 'PT-0101-ABCDEF']))
        ->toThrow(KodePesananTidakBolehBerubah::class);

    expect($p->fresh()->kode)->toBe($lama);
});

test('pengamannya juga menahan penetapan langsung, bukan hanya mass assignment', function () {
    /*
     | Kalau pengamannya cuma mencabut `kode` dari $fillable, baris ini lolos
     | — dan baris seperti inilah yang sebenarnya ditulis orang saat sedang
     | memperbaiki data lewat tinker.
     */
    $p = kptPendaftaran();
    $p->kode = 'OT-0101-ZZZZZZ';

    expect(fn () => $p->save())->toThrow(KodePesananTidakBolehBerubah::class);
});

test('kode penyewaan yang sudah terbit juga tidak bisa diganti', function () {
    // Pengamannya diketik di dua model, jadi ia harus dijaga di dua tempat:
    // mutasi membuktikan melonggarkan salah satunya lolos tanpa merah.
    $s = kptPenyewaan();
    $lama = $s->kode;

    expect(fn () => $s->update(['kode' => 'OT-0101-ABCDEF']))
        ->toThrow(KodePesananTidakBolehBerubah::class);

    expect($s->fresh()->kode)->toBe($lama);
});

test('pesannya menyebut kode lama, kode baru, dan jalan keluarnya', function () {
    /*
     | Galat yang benar tapi tidak terbaca sama buruknya dengan galat yang
     | salah: yang menemuinya sedang memperbaiki data, dan ia perlu tahu
     | APA yang harus dikerjakan sebagai gantinya.
     */
    $p = kptPendaftaran();
    $lama = $p->kode;

    try {
        $p->update(['kode' => 'PT-0101-ABCDEF']);
        $this->fail('Seharusnya melempar.');
    } catch (KodePesananTidakBolehBerubah $e) {
        expect($e->getMessage())
            ->toContain($lama)
            ->toContain('PT-0101-ABCDEF')
            ->toContain('batalkan lalu daftarkan ulang');
    }
});

test('menyimpan hal LAIN pada pendaftaran tidak ikut tertahan', function () {
    // Penjaga yang menahan pengamannya dari terlalu jauh: kait updating
    // berjalan pada SETIAP penyimpanan, dan syarat yang keliru di sana akan
    // mengunci seluruh layar admin, bukan cuma kodenya.
    $p = kptPendaftaran();

    $p->update(['nama' => 'Eva Kurniawati', 'jumlah_peserta' => 6]);

    expect($p->fresh()->nama)->toBe('Eva Kurniawati')
        ->and((int) $p->fresh()->jumlah_peserta)->toBe(6);
});

test('relasi yang menaut lewat KODE tetap menemukan pesanannya', function () {
    /*
     | Inilah kerugian yang sedang dicegah, ditulis sebagai angka: bukti
     | pembayaran menempel pada KODE, bukan pada id. Kode yang berganti
     | membuat barisnya tetap ada tetapi berhenti saling menemukan — tanpa
     | galat, tanpa baris yang hilang.
     */
    $p = kptPendaftaran();

    KonfirmasiPembayaran::create([
        'kode' => $p->kode, 'jenis' => 'dp', 'nominal' => 500000,
        'tanggal_transfer' => '2026-12-20', 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Eva', 'status' => 'diterima',
    ]);

    rescue(fn () => $p->update(['kode' => 'OT-0101-ZZZZZZ']), null, false);

    expect(KonfirmasiPembayaran::where('kode', $p->fresh()->kode)->sum('nominal'))
        ->toBe(500000);
});
