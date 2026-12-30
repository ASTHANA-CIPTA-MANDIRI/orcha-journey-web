<?php

/*
| Kategori keempat: Event Kantor.
|
| Sebelum ini Orcha mengenal tiga jenis paket. Gathering kantor, outing, dan
| family day tetap dijual — tetapi dicatat sebagai open trip atau private
| trip, jadi tidak ada satu pun laporan yang bisa menjawab "tahun ini berapa
| rombongan kantor". Kategorinya sekarang berdiri sendiri.
|
| Yang dijaga berkas ini BUKAN keberadaan satu baris di config. Yang dijaga
| adalah tempat-tempat yang dulu MENGETIK ketiga kategori itu sendiri:
| masing-masing menerima kategori baru tanpa galat, lalu diam-diam
| menampilkannya sebagai open trip. Diam-diam salah lebih mahal daripada
| gagal, karena tidak ada yang tahu harus memperbaikinya.
*/

use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;

function ekPaket(string $kategori = 'event_kantor', string $nama = 'Gathering Kaliurang'): TravelPackage
{
    return TravelPackage::create([
        'name' => $nama,
        'category' => $kategori,
        'price' => 2_750_000,
        'status' => 'terbit',
        'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'kuota' => 40,
    ]);
}

test('event kantor berdiri sebagai kategori tersendiri, bukan nama lain open trip', function () {
    $kategori = config('orcha.kategori_paket');

    expect($kategori)->toHaveKey('event_kantor')
        ->and($kategori['event_kantor'])->toBe('Event Kantor')
        // Labelnya wajib berbeda dari ketiga yang sudah ada — kategori yang
        // berbagi label tidak bisa dibedakan di layar mana pun.
        ->and(array_count_values($kategori))->each->toBe(1);
});

test('paketnya terbaca sebagai Event Kantor, bukan jatuh ke Open Trip', function () {
    /*
     | TravelPackage::kategoriLabel() memakai `?? 'Open Trip'`. Jatuh-balik
     | itu sah untuk kategori yang tidak dikenal, tetapi kalau kategori baru
     | lupa didaftarkan di config ia akan DIAM-DIAM terbaca "Open Trip" —
     | nama yang masuk akal, jadi tidak ada yang curiga.
     */
    expect(ekPaket()->category_label)->toBe('Event Kantor');
});

test('halaman katalognya punya alamat sendiri dan keterangannya bukan milik kategori lain', function () {
    ekPaket();
    ekPaket('open_trip', 'Dieng Sunrise Contoh');

    $halaman = $this->get(route('paket-wisata', 'event-kantor'))->assertOk();

    $halaman->assertSee('Paket Event Kantor')
        ->assertSee('Gathering Kaliurang')
        // Saringannya sungguh menyaring; kalau tidak, halaman kategori cuma
        // judul yang berbeda di atas daftar yang sama.
        ->assertDontSee('Dieng Sunrise Contoh');
});

test('SETIAP kategori yang disetel punya halaman yang hidup dan keterangan sendiri', function () {
    /*
     | Keterangan per kategori diketik sebagai array di komponen katalog.
     | Kategori yang ditambahkan ke config tanpa menambah keterangannya
     | melempar "Undefined array key" — halaman 500, bukan halaman kurang
     | lengkap. Uji ini yang menangkapnya untuk kategori KELIMA nanti.
     */
    $kategori = config('orcha.kategori_paket');
    expect(count($kategori))->toBeGreaterThanOrEqual(4);

    $keterangan = [];

    foreach (array_keys($kategori) as $kunci) {
        $isi = $this->get(route('paket-wisata', str_replace('_', '-', $kunci)))
            ->assertOk()
            ->getContent();

        // Ambil keterangan di bawah judulnya: penanda yang sama dipakai
        // semua kategori, jadi yang dibandingkan benar-benar teks itu.
        preg_match('/<p data-hero-subtitle[^>]*>(.*?)<\/p>/s', $isi, $cocok);

        $keterangan[$kunci] = trim(strip_tags($cocok[1] ?? ''));

        expect($keterangan[$kunci])->not->toBe('', $kunci.' tidak punya keterangan di katalog');
    }

    expect(array_unique($keterangan))->toHaveCount(count($kategori));
});

test('pembatalan event kantor tidak terhitung sebagai pembatalan open trip', function () {
    /*
     | PembatalanResource::jenisPesanan() dulu mengetik ketiga kategori
     | sebagai daftar putih. Kategori di luar daftar itu jatuh ke
     | 'open_trip' — jadi saringan "open trip" di layar pembatalan akan
     | menghitung rombongan kantor sebagai open trip, dan angkanya dipakai
     | untuk menilai jenis mana yang paling sering batal.
     */
    $paket = ekPaket();

    $pendaftaran = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama_paket' => $paket->name,
        'nama' => 'Humas PT Contoh',
        'whatsapp' => '081233334444',
        'jumlah_peserta' => 25,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ]);

    Pembatalan::create([
        'kode_pendaftaran' => $pendaftaran->kode,
        'nama_pemohon' => 'Humas PT Contoh',
        'whatsapp' => '081233334444',
        'alasan' => 'kondisi_kesehatan',
        'jumlah_dibatalkan' => 25,
        'bank' => 'BCA',
        'nomor_rekening' => '1',
        'atas_nama_rekening' => 'PT Contoh',
        'status' => 'diajukan',
    ]);

    config()->set('orcha.api.kunci', 'kunci-uji-event-kantor');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-event-kantor', 'Accept' => 'application/json'];

    $baris = $this->withHeaders($kepala)->getJson('/api/v1/pembatalan')->assertOk()->json('data');

    expect($baris)->not->toBeEmpty()
        ->and($baris[0]['jenis'])->toBe('event_kantor')
        ->and($baris[0]['jenis_label'] ?? null)->toBe('Event Kantor');

    // Dan ia TIDAK ikut terjaring saat admin menyaring open trip.
    $openTrip = $this->withHeaders($kepala)
        ->getJson('/api/v1/pembatalan?jenis=open_trip')->assertOk()->json('data');

    expect($openTrip)->toBeEmpty();
});

test('lemon boleh menyimpan paket berkategori event kantor', function () {
    /*
     | Aturan validasi kategori di API diturunkan dari config. Kalau suatu
     | saat ada yang mengetik daftarnya kembali, menyimpan paket event
     | kantor akan ditolak 422 — kategorinya ada di layar tetapi tidak bisa
     | dipakai, dan pesan galatnya tidak menyebutkan sebabnya.
     */
    config()->set('orcha.api.kunci', 'kunci-uji-simpan-ek');

    $this->withHeaders(['X-Orcha-Key' => 'kunci-uji-simpan-ek', 'Accept' => 'application/json'])
        ->postJson('/api/v1/paket-wisata', [
            'nama' => 'Family Day Kaliurang',
            'kategori' => 'event_kantor',
            'harga' => 2_750_000,
            'minimal_peserta' => 20,
            'status' => 'terbit',
        ])
        ->assertSuccessful();

    expect(TravelPackage::where('category', 'event_kantor')->exists())->toBeTrue();
});
