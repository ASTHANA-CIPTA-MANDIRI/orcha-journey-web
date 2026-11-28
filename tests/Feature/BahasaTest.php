<?php

use App\Support\Bahasa;
use Illuminate\Support\Facades\File;

/*
 | Dua bahasa, dua alamat.
 |
 | Yang dijaga di sini bukan terjemahannya — itu urusan manusia membacanya —
 | melainkan hal-hal yang jebol tanpa bunyi: halaman /en yang diam-diam
 | menyajikan teks Indonesia, pemilih bahasa yang muncul di halaman tanpa
 | kembaran lalu menjatuhkan pengunjung ke halaman yang salah, dan hreflang
 | yang hilang sehingga mesin pencari membaca keduanya sebagai isi kembar.
 */
test('beranda Indonesia dan Inggris sama-sama terbuka', function () {
    $this->get('/')->assertOk()->assertSee('lang="id"', false);
    $this->get('/en')->assertOk()->assertSee('lang="en"', false);
});

test('pemilih bahasa saling menunjuk antara kedua beranda', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('hreflang="en"', false)
        ->assertSee(url('/en'), false);

    $this->get('/en')
        ->assertOk()
        ->assertSee('hreflang="id"', false);
});

test('kedua beranda menyebut hreflang lengkap dengan x-default', function () {
    foreach (['/', '/en'] as $alamat) {
        $this->get($alamat)
            ->assertOk()
            ->assertSee('rel="alternate" hreflang="id"', false)
            ->assertSee('rel="alternate" hreflang="en"', false)
            ->assertSee('hreflang="x-default"', false);
    }
});

/*
 | Halaman yang belum diterjemahkan TIDAK boleh memajang pemilih bahasa.
 |
 | Kalau ia tetap muncul, satu-satunya tujuan yang masuk akal baginya adalah
 | beranda — dan pengunjung yang mengkliknya dari halaman Paket Wisata
 | mengira ia akan membaca paket itu dalam bahasa Inggris, bukan terlempar ke
 | muka situs. Lebih baik tombolnya tidak ada.
 */
test('halaman tanpa kembaran tidak memajang pemilih bahasa', function (string $rute) {
    $this->get(route($rute))
        ->assertOk()
        ->assertDontSee('hreflang="en"', false);
})->with(['paket-wisata', 'destinasi', 'kontak', 'faq']);

test('Bahasa::padanan memulangkan null untuk rute yang belum punya kembaran', function () {
    $this->get(route('faq'))->assertOk();

    // Di luar permintaan apa pun, tidak ada rute aktif — jangan sampai galat.
    expect(Bahasa::padanan())->toBeNull();
});

/*
 | Grup /en hanya boleh memuat halaman yang teksnya SUDAH punya terjemahan.
 |
 | Mendaftarkan halaman yang belum diterjemahkan membuat /en menyajikan
 | halaman berbahasa Indonesia dengan alamat Inggris. Uji ini membuat
 | penambahan rute /en jadi keputusan sadar: begitu ada rute baru di sana,
 | daftar di bawah ini harus ikut diperbarui, dan yang memperbaruinya terpaksa
 | memastikan terjemahannya memang ada.
 */
test('daftar halaman Inggris persis seperti yang sudah diterjemahkan', function () {
    $terdaftar = collect(app('router')->getRoutes()->getRoutesByName())
        ->keys()
        ->filter(fn (string $nama) => str_starts_with($nama, 'en.'))
        ->sort()
        ->values()
        ->all();

    expect($terdaftar)->toBe(['en.home']);
});

test('berkas terjemahan Inggris ada dan berupa JSON yang sah', function () {
    $berkas = lang_path('en.json');

    expect(File::exists($berkas))->toBeTrue('lang/en.json tidak ada');

    $isi = json_decode(File::get($berkas), true);

    expect(json_last_error())->toBe(JSON_ERROR_NONE, 'lang/en.json bukan JSON yang sah');
    expect($isi)->toBeArray()->not->toBeEmpty();
});

/*
 | Tiap kunci terjemahan WAJIB benar-benar dipakai.
 |
 | Kunci yang tidak terpakai bukan sekadar sampah: ia membuat berkasnya
 | terbaca seolah halaman sudah diterjemahkan, padahal teks yang dipajang
 | datang dari tempat lain. Yang paling sering terjadi, kalimatnya diubah di
 | Blade tapi kuncinya tertinggal — dan halaman Inggrisnya diam-diam kembali
 | berbahasa Indonesia karena kuncinya tak lagi cocok.
 */
test('tidak ada kunci terjemahan yang tidak terpakai', function () {
    $kunci = array_keys(json_decode(File::get(lang_path('en.json')), true));

    /*
     | config/ ikut dipindai: sebagian teks yang dipajang halaman tidak
     | ditulis di Blade melainkan diambil dari config — slogan perusahaan,
     | misalnya, yang dibungkus __(config('orcha.slogan')). Tanpa config/
     | di sini, kunci yang justru dipakai malah dilaporkan nganggur.
     */
    $sumber = '';
    foreach ([resource_path('views'), app_path(), config_path()] as $akar) {
        foreach (File::allFiles($akar) as $berkas) {
            if ($berkas->getExtension() === 'php' && ! preg_match('/ \d+\.php$/', $berkas->getFilename())) {
                $sumber .= File::get($berkas->getPathname());
            }
        }
    }

    $nganggur = array_values(array_filter(
        $kunci,
        fn (string $k) => ! str_contains($sumber, $k)
    ));

    expect($nganggur)->toBe([], "Kunci terjemahan tidak dipakai di mana pun:\n  ".implode("\n  ", $nganggur));
});

/*
 | Kebalikannya, dan ini yang paling sering jebol: teks dibungkus __() tapi
 | kuncinya lupa ditambahkan ke lang/en.json.
 |
 | Laravel tidak menganggap itu galat — __() memulangkan kuncinya sendiri saat
 | tidak ketemu. Jadi halaman /en terbuka dengan rapi, tanpa satu pun pesan
 | galat, hanya saja kalimat itu tetap berbahasa Indonesia. Tanpa uji ini,
 | yang menemukan biasanya pengunjung.
 */
test('setiap teks yang dibungkus __() punya terjemahan Inggrisnya', function () {
    $kamus = json_decode(File::get(lang_path('en.json')), true);

    $tanpaTerjemahan = [];
    foreach (berkasSudahDiterjemahkan() as $berkas) {
        preg_match_all("/__\('((?:[^'\\\\]|\\\\.)*)'\)/", File::get($berkas), $cocok);
        foreach ($cocok[1] as $kunci) {
            $kunci = str_replace(["\\'", '\\\\'], ["'", '\\'], $kunci);
            if (! array_key_exists($kunci, $kamus)) {
                $tanpaTerjemahan[] = basename($berkas).' → '.$kunci;
            }
        }
    }

    expect($tanpaTerjemahan)->toBe([], "Teks dibungkus __() tapi tidak ada di lang/en.json:\n  ".implode("\n  ", $tanpaTerjemahan));
});

/*
 | Halaman yang SUDAH punya alamat /en tidak boleh menyisakan kalimat yang
 | belum dibungkus __().
 |
 | Dijaga dengan cara kasar tapi jitu: isi halaman Inggrisnya diminta betulan,
 | lalu dicari kata-kata Indonesia yang mustahil muncul di halaman berbahasa
 | Inggris. Satu saja ketemu, berarti ada kalimat yang terlewat.
 */
test('halaman Inggris tidak menyisakan kata Indonesia yang menyolok', function () {
    $isi = $this->get('/en')->assertOk()->getContent();

    // Hanya teks yang dibaca manusia; markah dan skrip tidak dihitung.
    $teks = strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $isi));

    $tertinggal = [];
    foreach (['Rencanakan', 'Hubungi', 'Jelajahi', 'Lihat Semua', 'Pesan Sekarang', 'Selengkapnya', 'Mulai dari'] as $kata) {
        if (str_contains($teks, $kata)) {
            $tertinggal[] = $kata;
        }
    }

    expect($tertinggal)->toBe([], 'Masih ada kata Indonesia di /en: '.implode(', ', $tertinggal));
});

/** Berkas yang sudah dinyatakan punya versi Inggris. Tambah seiring terjemahannya. */
function berkasSudahDiterjemahkan(): array
{
    return [
        resource_path('views/components/layouts/guest.blade.php'),
        resource_path('views/livewire/public/beranda/index.blade.php'),
    ];
}

/*
 | Judul dan keterangan halaman ikut bahasanya.
 |
 | Dua hal ini yang dibaca mesin pencari dan yang tampil saat tautannya
 | dibagikan. Halaman Inggris berjudul Indonesia tetap terbuka dengan rapi,
 | jadi cacatnya tidak pernah terlihat dari layar — yang terlihat hanya
 | halaman itu tak pernah muncul di pencarian berbahasa Inggris.
 */
test('judul dan keterangan halaman ikut bahasanya', function () {
    $this->get('/')
        ->assertOk()
        ->assertSee('<title>Orcha Journey — Open Trip, Private Trip, Study Tour &amp; Sewa Kendaraan</title>', false);

    $this->get('/en')
        ->assertOk()
        ->assertSee('<title>Orcha Journey — Open Trips, Private Trips, Study Tours &amp; Vehicle Rental</title>', false)
        ->assertSee('Orcha Journey runs open trips', false)
        ->assertDontSee('Orcha Journey melayani open trip', false);
});

/*
 | Entitas HTML TIDAK boleh ada di dalam __().
 |
 | {{ }} meng-escape isinya, jadi "&mdash;" yang dulu ditulis mentah di markah
 | berubah jadi "&amp;mdash;" begitu dibungkus __() — dan yang terbaca
 | pengunjung adalah tulisan "&mdash;" di tengah kalimat. Halamannya tetap
 | 200, ujinya tetap hijau, dan yang menemukan biasanya orang yang membacanya.
 |
 | Pakai hurufnya langsung: — dan –.
 */
test('teks terjemahan memakai huruf, bukan entitas HTML', function () {
    $pelanggar = [];

    foreach (berkasSudahDiterjemahkan() as $berkas) {
        preg_match_all("/__\('([^']*)'\)/", File::get($berkas), $cocok);
        foreach ($cocok[1] as $kunci) {
            if (preg_match('/&[a-z]+;/i', $kunci)) {
                $pelanggar[] = basename($berkas).' → '.$kunci;
            }
        }
    }

    foreach (json_decode(File::get(lang_path('en.json')), true) as $kunci => $nilai) {
        if (preg_match('/&[a-z]+;/i', $kunci.$nilai)) {
            $pelanggar[] = 'en.json → '.$kunci;
        }
    }

    expect($pelanggar)->toBe([], "Entitas HTML di dalam teks terjemahan:\n  ".implode("\n  ", $pelanggar));
});

test('halaman Indonesia tetap mencetak tanda pisah, bukan tulisan entitasnya', function () {
    foreach (['/', '/en'] as $alamat) {
        $this->get($alamat)->assertOk()->assertDontSee('&amp;mdash;', false)->assertDontSee('&amp;ndash;', false);
    }
});
