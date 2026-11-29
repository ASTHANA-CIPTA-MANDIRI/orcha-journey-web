<?php

use App\Jobs\TerjemahkanBaris;
use App\Models\Etalase\DestinationPopuler;
use App\Models\Etalase\Testimoni;
use App\Models\PaketWisata\Keberangkatan;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Terjemahan;
use App\Services\Penerjemah;
use App\Services\Penerjemah\PenerjemahDeepL;
use App\Services\Penerjemah\PenerjemahMati;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 | Terjemahan ISI katalog — yang diketik admin lewat lemon, bukan teks
 | program.
 |
 | Yang dijaga di sini bukan mutu terjemahannya, melainkan hal-hal yang
 | jebol tanpa bunyi: halaman Inggris memajang keterangan yang sudah tidak
 | sama dengan versi Indonesianya, terjemahan tangan ditimpa mesin diam-diam,
 | dan daftar fasilitas yang separuhnya berganti bahasa.
 */
function destinasiUji(array $ubah = []): DestinationPopuler
{
    return DestinationPopuler::create(array_merge([
        'destination_name' => 'Pantai Uji',
        'slug' => 'pantai-uji-'.uniqid(),
        'wilayah' => 'jawa',
        'provinsi' => 'DI Yogyakarta',
        'deskripsi' => 'Pantai berpasir putih untuk uji coba.',
    ], $ubah));
}

test('isi katalog tampil Inggris di halaman Inggris, Indonesia di halaman Indonesia', function () {
    $dest = destinasiUji();

    $dest->terjemahan()->create([
        'kolom' => 'deskripsi',
        'bahasa' => 'en',
        'teks' => 'A white-sand beach, for testing.',
        'sidik_jari' => Terjemahan::sidikJari($dest->deskripsi),
        'sumber' => 'manual',
    ]);

    $dest->load('terjemahan');

    app()->setLocale('id');
    expect($dest->teks('deskripsi'))->toBe('Pantai berpasir putih untuk uji coba.');

    app()->setLocale('en');
    expect($dest->teks('deskripsi'))->toBe('A white-sand beach, for testing.');
});

/*
 | Inti seluruh rancangannya.
 |
 | Admin memperbaiki satu kata di lemon, dan terjemahan Inggrisnya seketika
 | berhenti dipakai. Tanpa ini, halaman Inggris terus bercerita versi lama —
 | dua halaman yang mengatakan hal berbeda tentang harga, tanggal, atau
 | aturan, tanpa satu pun galat yang menandainya.
 |
 | Jatuh ke Bahasa Indonesia itu kegagalan yang AMAN: pengunjung membaca
 | bahasa yang bukan pilihannya, tetapi isinya benar.
 */
test('mengubah teks Indonesianya membuat terjemahan lama berhenti dipakai', function () {
    $dest = destinasiUji();

    $dest->terjemahan()->create([
        'kolom' => 'deskripsi',
        'bahasa' => 'en',
        'teks' => 'A white-sand beach, for testing.',
        'sidik_jari' => Terjemahan::sidikJari($dest->deskripsi),
        'sumber' => 'manual',
    ]);

    app()->setLocale('en');
    expect($dest->load('terjemahan')->teks('deskripsi'))->toBe('A white-sand beach, for testing.');

    $dest->update(['deskripsi' => 'Pantai berpasir putih untuk uji coba. Sekarang ada warungnya.']);

    expect($dest->refresh()->load('terjemahan')->teks('deskripsi'))
        ->toBe('Pantai berpasir putih untuk uji coba. Sekarang ada warungnya.');
});

test('terjemahan tangan tidak pernah ditimpa penerjemah otomatis', function () {
    config(['orcha.terjemahan.aktif' => true]);

    $dest = destinasiUji();

    $dest->terjemahan()->create([
        'kolom' => 'deskripsi',
        'bahasa' => 'en',
        'teks' => 'Wording the team settled on.',
        'sidik_jari' => Terjemahan::sidikJari($dest->deskripsi),
        'sumber' => 'manual',
    ]);

    // Penerjemah yang SELALU menjawab — kalau ia terpanggil untuk kolom ini,
    // terjemahan tangannya akan tertimpa dan ujinya merah.
    app()->bind(Penerjemah::class, fn () => new class implements Penerjemah
    {
        public function terjemahkan(array $teks, string $dari = 'id', string $ke = 'en'): array
        {
            return array_map(fn () => 'HASIL MESIN', $teks);
        }

        public function aktif(): bool
        {
            return true;
        }
    });

    (new TerjemahkanBaris($dest::class, $dest->getKey()))->handle(app(Penerjemah::class));

    app()->setLocale('en');
    expect($dest->refresh()->load('terjemahan')->teks('deskripsi'))->toBe('Wording the team settled on.');
});

test('daftar diterjemahkan utuh, atau tidak sama sekali', function () {
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Daftar',
        'category' => 'open_trip',
        'price' => 1000000,
        'status' => 'terbit',
        'fasilitas' => ['Transportasi AC', 'Makan 3x', 'Tiket masuk'],
    ]);

    // Terjemahan dengan jumlah butir BERBEDA harus diabaikan: daftar yang
    // butirnya bergeser memasangkan keterangan ke baris yang salah.
    $paket->terjemahan()->create([
        'kolom' => 'fasilitas',
        'bahasa' => 'en',
        // Sengaja KURANG satu daun: butir ketiga tidak punya terjemahan.
        'teks' => json_encode(['0' => 'Air-conditioned transport', '1' => '3 meals']),
        'sidik_jari' => Terjemahan::sidikJari($paket::rataTeks($paket->fasilitas)),
        'sumber' => 'manual',
    ]);

    app()->setLocale('en');
    expect($paket->load('terjemahan')->teks('fasilitas'))
        ->toBe(['Transportasi AC', 'Makan 3x', 'Tiket masuk']);

    $paket->terjemahan()->where('kolom', 'fasilitas')->update([
        'teks' => json_encode(['0' => 'Air-conditioned transport', '1' => '3 meals', '2' => 'Entry tickets']),
    ]);

    expect($paket->refresh()->load('terjemahan')->teks('fasilitas'))
        ->toBe(['Air-conditioned transport', '3 meals', 'Entry tickets']);
});

/*
 | Tanpa kunci penyedia, TIDAK ADA panggilan jaringan apa pun.
 |
 | Bukan sekadar soal biaya: uji yang menembak jaringan jadi merah karena
 | hal-hal di luar kode, dan situs yang menunggu jawaban penyedia saat
 | menyimpan terasa seperti situs yang rusak.
 */
test('tanpa kunci penyedia, tidak ada panggilan keluar dan isinya tetap Indonesia', function () {
    config(['orcha.terjemahan.deepl_kunci' => null]);
    Http::preventStrayRequests();

    expect(app(Penerjemah::class))->toBeInstanceOf(PenerjemahMati::class);
    expect(app(Penerjemah::class)->aktif())->toBeFalse();
    expect(app(Penerjemah::class)->terjemahkan(['a' => 'Pantai']))->toBe([]);

    $dest = destinasiUji();

    app()->setLocale('en');
    expect($dest->load('terjemahan')->teks('deskripsi'))->toBe('Pantai berpasir putih untuk uji coba.');
});

test('dengan kunci penyedia, DeepL yang dipasang', function () {
    config(['orcha.terjemahan.deepl_kunci' => 'uji-coba-saja']);

    expect(app(Penerjemah::class))->toBeInstanceOf(PenerjemahDeepL::class);
});

/*
 | Fiturnya MATI secara bawaan.
 |
 | Menyalakannya berarti mengirim isi katalog ke layanan pihak ketiga, dan
 | itu tidak boleh terjadi hanya karena seseorang menjalankan migrasi.
 */
test('penerjemah otomatis mati secara bawaan, dan tidak mengantrekan apa pun', function () {
    Queue::fake();

    config(['orcha.terjemahan.aktif' => false]);
    destinasiUji();

    Queue::assertNothingPushed();

    config(['orcha.terjemahan.aktif' => true]);
    destinasiUji(['destination_name' => 'Pantai Uji Dua']);

    Queue::assertPushed(TerjemahkanBaris::class);
});

test('menghapus barisnya ikut menghapus terjemahannya', function () {
    $dest = destinasiUji();

    $dest->terjemahan()->create([
        'kolom' => 'deskripsi',
        'bahasa' => 'en',
        'teks' => 'Something.',
        'sidik_jari' => Terjemahan::sidikJari($dest->deskripsi),
        'sumber' => 'manual',
    ]);

    expect(Terjemahan::count())->toBe(1);

    $dest->delete();

    expect(Terjemahan::count())->toBe(0);
});

test('berkas terjemahan katalog ada dan berupa JSON yang sah', function () {
    $berkas = database_path('terjemahan/en.json');

    expect(file_exists($berkas))->toBeTrue();

    $isi = json_decode(file_get_contents($berkas), true);

    expect(json_last_error())->toBe(JSON_ERROR_NONE);
    expect($isi)->toBeArray()->not->toBeEmpty();
});

/*
 | Testimoni yang diterjemahkan WAJIB mengaku dirinya terjemahan.
 |
 | Ini kutipan langsung. Pelanggan itu menulis dalam Bahasa Indonesia, dan
 | memajang kalimat Inggris tanpa keterangan berarti mengutipnya mengucapkan
 | sesuatu yang tidak pernah ia ucapkan — sebagus apa pun terjemahannya.
 | Google Maps dan TripAdvisor memakai penanda yang sama, dan karena itu
 | pembacanya tahu persis apa yang sedang ia baca.
 |
 | Yang BELUM diterjemahkan tidak boleh ikut ditandai: penanda pada kalimat
 | yang memang aslinya justru menyesatkan ke arah sebaliknya.
 */
test('testimoni berbahasa Inggris ditandai sebagai terjemahan', function () {
    $asli = 'Pelayanannya ramah sekali, tidak terburu-buru.';

    $t = Testimoni::create([
        'customer_name' => 'Pelanggan Uji',
        'rating' => 5,
        'testimonial' => $asli,
        'status' => 'tayang',
    ]);

    $t->terjemahan()->create([
        'kolom' => 'testimonial',
        'bahasa' => 'en',
        'teks' => 'The service was very friendly, and nothing felt rushed.',
        'sidik_jari' => Terjemahan::sidikJari($asli),
        'sumber' => 'manual',
    ]);

    $t->load('terjemahan');

    app()->setLocale('id');
    expect($t->teks('testimonial'))->toBe($asli);
    expect($t->sudahDiterjemahkan())->toBeFalse();

    app()->setLocale('en');
    expect($t->teks('testimonial'))->toBe('The service was very friendly, and nothing felt rushed.');
    expect($t->sudahDiterjemahkan())->toBeTrue();
});

test('testimoni yang belum diterjemahkan tidak ikut ditandai', function () {
    $t = Testimoni::create([
        'customer_name' => 'Pelanggan Uji Dua',
        'rating' => 5,
        'testimonial' => 'Belum ada terjemahannya sama sekali.',
        'status' => 'tayang',
    ]);

    app()->setLocale('en');

    expect($t->load('terjemahan')->teks('testimonial'))->toBe('Belum ada terjemahannya sama sekali.');
    expect($t->sudahDiterjemahkan())->toBeFalse();
});

test('nama penulis testimoni tidak pernah diterjemahkan', function () {
    $t = Testimoni::create([
        'customer_name' => 'Budi Santoso',
        'rating' => 5,
        'testimonial' => 'Bagus sekali.',
        'status' => 'tayang',
    ]);

    expect($t->kolomTerjemahan)->toBe(['testimonial']);
    expect($t->kolomTerjemahan)->not->toContain('customer_name');
});

/*
 | Itinerary: JSON bersarang, dan yang paling rawan dari semuanya.
 |
 | Bentuknya [{hari, agenda:[{jam, kegiatan}]}]. Yang disimpan hanya DAUN
 | teksnya, jadi bentuk aslinya selalu yang dipakai saat menampilkan —
 | jumlah hari, urutan agenda, dan JAM-nya tidak mungkin bergeser gara-gara
 | terjemahan. Jadwal yang jamnya bergeser di satu bahasa membuat rombongan
 | datang di waktu yang salah.
 */
test('itinerary bersarang diterjemahkan tanpa menggeser jam atau urutannya', function () {
    $asli = [
        ['hari' => 'Hari 1', 'agenda' => [
            ['jam' => '20.00', 'kegiatan' => 'Kumpul & berangkat'],
            ['jam' => '23.30', 'kegiatan' => 'Tiba di homestay'],
        ]],
    ];

    $paket = TravelPackage::create([
        'name' => 'Trip Uji Itinerary',
        'category' => 'open_trip',
        'price' => 500000,
        'status' => 'terbit',
        'itinerary' => $asli,
    ]);

    // Jam TIDAK ikut jadi daun — ia waktu, bukan kata.
    expect(array_values(TravelPackage::daunTeks($asli)))
        ->toBe(['Hari 1', 'Kumpul & berangkat', 'Tiba di homestay']);

    $paket->terjemahan()->create([
        'kolom' => 'itinerary',
        'bahasa' => 'en',
        'teks' => json_encode([
            '0.hari' => 'Day 1',
            '0.agenda.0.kegiatan' => 'Meet up & depart',
            '0.agenda.1.kegiatan' => 'Arrive at the homestay',
        ]),
        'sidik_jari' => Terjemahan::sidikJari(TravelPackage::rataTeks($asli)),
        'sumber' => 'manual',
    ]);

    app()->setLocale('en');
    $hasil = $paket->load('terjemahan')->teks('itinerary');

    expect($hasil[0]['hari'])->toBe('Day 1');
    expect($hasil[0]['agenda'][0]['kegiatan'])->toBe('Meet up & depart');
    expect($hasil[0]['agenda'][1]['kegiatan'])->toBe('Arrive at the homestay');

    // Yang TIDAK boleh berubah.
    expect($hasil[0]['agenda'][0]['jam'])->toBe('20.00');
    expect($hasil[0]['agenda'][1]['jam'])->toBe('23.30');
    expect($hasil[0]['agenda'])->toHaveCount(2);
});

test('itinerary dengan satu daun tanpa terjemahan tetap Bahasa Indonesia seluruhnya', function () {
    $asli = [
        ['hari' => 'Hari 1', 'agenda' => [
            ['jam' => '20.00', 'kegiatan' => 'Kumpul & berangkat'],
            ['jam' => '23.30', 'kegiatan' => 'Tiba di homestay'],
        ]],
    ];

    $paket = TravelPackage::create([
        'name' => 'Trip Uji Itinerary Sebagian',
        'category' => 'open_trip',
        'price' => 500000,
        'status' => 'terbit',
        'itinerary' => $asli,
    ]);

    // Agenda kedua sengaja dilewatkan.
    $paket->terjemahan()->create([
        'kolom' => 'itinerary',
        'bahasa' => 'en',
        'teks' => json_encode([
            '0.hari' => 'Day 1',
            '0.agenda.0.kegiatan' => 'Meet up & depart',
        ]),
        'sidik_jari' => Terjemahan::sidikJari(TravelPackage::rataTeks($asli)),
        'sumber' => 'manual',
    ]);

    app()->setLocale('en');

    expect($paket->load('terjemahan')->teks('itinerary'))->toBe($asli);
});

/*
 | Nama bulan mengikuti bahasa halaman.
 |
 | Dulu dipaku locale('id') di dalam model, jadi halaman /en memajang
 | "7 – 8 Desember 2026" di tengah kalimat Inggris. Nama bulan bukan nama
 | tempat: pembaca Inggris memang tidak mengenalnya, dan tanggal adalah hal
 | yang paling tidak boleh salah dibaca di halaman pemesanan.
 |
 | Yang TIDAK ikut berubah: tanggal di PDF, kwitansi, dan layar admin.
 | Semuanya dibaca tim Orcha, dan dokumen yang bahasanya berganti mengikuti
 | pengunjung justru menyulitkan yang mengarsipkannya.
 */
test('rentang tanggal keberangkatan ikut bahasa halaman', function () {
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Tanggal',
        'category' => 'open_trip',
        'price' => 500000,
        'status' => 'terbit',
    ]);

    $kb = Keberangkatan::create([
        'travel_package_id' => $paket->id,
        'tanggal_berangkat' => '2026-12-07',
        'tanggal_pulang' => '2026-12-08',
        'kuota' => 20,
    ]);

    app()->setLocale('id');
    expect($kb->refresh()->rentang_tanggal)->toContain('Desember');

    app()->setLocale('en');
    expect($kb->refresh()->rentang_tanggal)->toContain('December');
    expect($kb->refresh()->rentang_tanggal)->not->toContain('Desember');
});

test('tanggal di PDF dan admin TIDAK ikut berganti bahasa', function () {
    /*
     | Dijaga lewat sumbernya, bukan lewat render: berkas-berkas ini
     | menghasilkan PDF, dan merendernya di dalam uji jauh lebih rapuh
     | daripada memastikan locale-nya memang masih dipaku.
     */
    foreach ([
        app_path('Support/Rab/BerkasRab.php'),
        app_path('Support/Rab/RekapRab.php'),
        app_path('Models/Rab/MasterHarga.php'),
    ] as $berkas) {
        // toContain($needle, $pesan) memperlakukan pesannya sebagai needle
        // KEDUA — jadi pesannya ditaruh di assertion PHPUnit, bukan di sini.
        expect(str_contains(file_get_contents($berkas), "locale('id')"))
            ->toBeTrue('Tanggal di '.basename($berkas).' seharusnya tetap Bahasa Indonesia');
    }
});
