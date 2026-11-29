<?php

use App\Jobs\TerjemahkanBaris;
use App\Models\Etalase\DestinationPopuler;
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
        'teks' => json_encode(['Air-conditioned transport', '3 meals']),
        'sidik_jari' => Terjemahan::sidikJari($paket::rataTeks($paket->fasilitas)),
        'sumber' => 'manual',
    ]);

    app()->setLocale('en');
    expect($paket->load('terjemahan')->teks('fasilitas'))
        ->toBe(['Transportasi AC', 'Makan 3x', 'Tiket masuk']);

    $paket->terjemahan()->where('kolom', 'fasilitas')->update([
        'teks' => json_encode(['Air-conditioned transport', '3 meals', 'Entry tickets']),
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
