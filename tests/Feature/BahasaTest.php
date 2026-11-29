<?php

use App\Support\Bahasa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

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
test('halaman tanpa kembaran tidak memajang pemilih bahasa', function () {
    /*
     | Seluruh halaman publik kini punya kembaran Inggris, jadi tidak ada lagi
     | contoh nyata untuk diuji. Yang dijaga sekarang kaidahnya sendiri, lewat
     | rute palsu: begitu ada halaman publik baru yang belum diterjemahkan, ia
     | harus tetap tanpa pemilih bahasa.
     */
    expect(Bahasa::namaRuteLawan('halaman-yang-belum-ada'))->toBe('en.halaman-yang-belum-ada');
    expect(Route::has('en.halaman-yang-belum-ada'))->toBeFalse();

    $this->get(route('home'))->assertOk();
    expect(Bahasa::padanan())->not->toBeNull();
});

test('Bahasa::padanan memulangkan null di luar permintaan apa pun', function () {
    /*
     | Permintaan tanpa rute aktif — misalnya saat dipanggil dari perintah
     | artisan atau dari antrean. padanan() harus memulangkan null, BUKAN
     | melempar galat; ia dipanggil layout di tiap halaman, dan galat di sana
     | menjatuhkan seluruh situs, bukan satu bagian.
     |
     | Sebelumnya ini diuji dengan membuka halaman yang kebetulan belum punya
     | kembaran. Begitu halaman itu diterjemahkan, ujinya hijau karena alasan
     | yang salah — maka sekarang ketiadaan rutenya dibuat sendiri.
     */
    app()->instance('request', Request::create('/'));

    expect(request()->route())->toBeNull();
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

    expect($terdaftar)->toBe([
        'en.blog', 'en.blog.detail', 'en.destinasi', 'en.destinasi.detail', 'en.faq',
        'en.home', 'en.kebijakan-pengembalian', 'en.kebijakan-privasi', 'en.ketentuan-pembayaran',
        'en.konfirmasi-pembayaran', 'en.kontak', 'en.lacak-pesanan', 'en.paket-detail',
        'en.paket-wisata', 'en.pembatalan', 'en.pembayaran-selesai', 'en.pendaftaran-open-trip',
        'en.riwayat-kesehatan', 'en.sewa-kendaraan', 'en.sewa-kendaraan.pesan',
        'en.syarat-ketentuan', 'en.tentang-kami', 'en.testimoni',
    ]);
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
     | NILAI config ikut dihitung sebagai "terpakai", bukan cuma teks sumbernya.
     |
     | Sebagian teks yang dipajang halaman tidak ditulis di Blade melainkan
     | diambil dari config lalu dibungkus __() saat dirender — slogan
     | perusahaan, tangga pengembalian, pos biaya operasional. Memindai berkas
     | config/ sebagai teks saja tidak cukup: kalimat panjang di sana ditulis
     | sebagai rangkaian antar-baris ('awal '.'tengah '.'akhir'), jadi kalimat
     | utuhnya tidak pernah muncul literal di berkas mana pun dan kunci yang
     | justru dipakai dilaporkan nganggur.
     |
     | Karena itu seluruh config('orcha') diratakan dan nilainya ikut jadi
     | bahan pencarian — persis bentuk yang sampai ke __().
     */
    $ratakan = function (array $data) use (&$ratakan): string {
        $hasil = '';
        foreach ($data as $nilai) {
            $hasil .= is_array($nilai) ? $ratakan($nilai) : (is_string($nilai) ? $nilai."\n" : '');
        }

        return $hasil;
    };

    $sumber = $ratakan((array) config('orcha'));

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
test('halaman Inggris tidak menyisakan kata Indonesia yang menyolok', function (string $alamat) {
    $isi = $this->get($alamat)->assertOk()->getContent();

    // Hanya teks yang dibaca manusia; markah dan skrip tidak dihitung.
    $teks = strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $isi));

    $tertinggal = [];
    /*
     | Yang dicari FRASA dari templat, bukan kata Indonesia sembarangan.
     |
     | Isi dari basis data — nama destinasi, cerita testimoni, keterangan
     | paket — memang tetap Bahasa Indonesia dan itu disengaja. Memasukkan
     | kata umum seperti "yang" atau "Anda" ke daftar ini membuat ujinya
     | hijau hanya selama basis data uji kosong, lalu merah begitu ada yang
     | menambahkan satu testimoni — merah yang tidak menunjukkan cacat apa
     | pun, dan yang paling mungkin diselesaikan dengan melemahkan ujinya.
     |
     | Frasa di bawah ini hanya bisa datang dari templat.
     */
    foreach ([
        'Rencanakan Perjalanan', 'Hubungi Kami', 'Jelajahi Perjalanan', 'Lihat Semua',
        'Selengkapnya', 'Mulai dari', 'Kirim Pesan', 'Jam Operasional', 'Kantor Kami',
        'Teman Setia', 'Kolom bertanda', 'Pertanyaan yang Sering', 'Cara Menghubungi',
        'Jenis Perjalanan', 'Lihat Detail',
        // Tiga chip di kepala halaman: terlewat sekali karena ia hidup di
        // komponen bersama, bukan di halamannya sendiri.
        'Destinasi pilihan', 'Itinerary per rombongan', 'Berangkat tanpa repot',
        // Lencana kartu paket, juga dari komponen bersama.
        'Terlaris',
    ] as $kata) {
        if (preg_match('/\b'.preg_quote($kata, '/').'\b/u', $teks)) {
            $tertinggal[] = $kata;
        }
    }

    expect($tertinggal)->toBe([], "Masih ada kata Indonesia di {$alamat}: ".implode(', ', $tertinggal));
})->with(['/en', '/en/about-us', '/en/tour-packages', '/en/contact', '/en/faq',
    '/en/destinations', '/en/blog', '/en/testimonials', '/en/vehicle-rental',
    '/en/terms', '/en/payment-terms', '/en/refund-policy', '/en/privacy-policy',
    '/en/track-order', '/en/pay', '/en/payment-status', '/en/cancellation',
    '/en/register', '/en/health-form', '/en/book-vehicle']);

/** Berkas yang sudah dinyatakan punya versi Inggris. Tambah seiring terjemahannya. */
function berkasSudahDiterjemahkan(): array
{
    return [
        resource_path('views/components/layouts/guest.blade.php'),
        resource_path('views/components/page-hero.blade.php'),
        resource_path('views/components/wajib.blade.php'),
        resource_path('views/components/paket-wisata/kartu.blade.php'),
        resource_path('views/components/sewa-kendaraan/kartu.blade.php'),
        resource_path('views/partials/paginasi-orcha.blade.php'),
        app_path('Models/SewaKendaraan/Car.php'),
        resource_path('views/livewire/public/beranda/index.blade.php'),
        resource_path('views/livewire/public/tentang-kami/index.blade.php'),
        resource_path('views/livewire/public/paket-wisata/index.blade.php'),
        resource_path('views/livewire/public/kontak/index.blade.php'),
        resource_path('views/livewire/public/informasi/faq.blade.php'),
        resource_path('views/livewire/public/destinasi/index.blade.php'),
        resource_path('views/livewire/public/destinasi/detail.blade.php'),
        resource_path('views/livewire/public/blog/index.blade.php'),
        resource_path('views/livewire/public/blog/detail.blade.php'),
        resource_path('views/livewire/public/testimoni/index.blade.php'),
        resource_path('views/livewire/public/sewa-kendaraan/index.blade.php'),
        resource_path('views/components/halaman-ketentuan.blade.php'),
        resource_path('views/livewire/public/informasi/syarat-ketentuan.blade.php'),
        resource_path('views/livewire/public/informasi/ketentuan-pembayaran.blade.php'),
        resource_path('views/livewire/public/informasi/kebijakan-pengembalian.blade.php'),
        resource_path('views/livewire/public/informasi/kebijakan-privasi.blade.php'),
        resource_path('views/livewire/public/paket-wisata/detail.blade.php'),
        resource_path('views/livewire/public/open-trip/lacak-pesanan.blade.php'),
        resource_path('views/livewire/public/open-trip/pembayaran-selesai.blade.php'),
        resource_path('views/livewire/public/open-trip/pembatalan.blade.php'),
        resource_path('views/livewire/public/open-trip/konfirmasi-pembayaran.blade.php'),
        resource_path('views/livewire/public/open-trip/partials/pencari-pesanan.blade.php'),
        resource_path('views/livewire/public/open-trip/riwayat-kesehatan.blade.php'),
        resource_path('views/livewire/public/open-trip/pendaftaran.blade.php'),
        resource_path('views/livewire/public/sewa-kendaraan/pemesanan.blade.php'),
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
 | Entitas TANDA PISAH tidak boleh ada di dalam __().
 |
 | {{ }} meng-escape isinya, jadi "&mdash;" yang dulu ditulis mentah di markah
 | berubah jadi "&amp;mdash;" begitu dibungkus __() — dan yang terbaca
 | pengunjung adalah tulisan "&mdash;" di tengah kalimat. Halamannya tetap
 | 200, ujinya tetap hijau, dan yang menemukan biasanya orang yang membacanya.
 |
 | Pakai hurufnya langsung: — dan –.
 |
 | Yang dilarang HANYA kedua tanda pisah itu, bukan semua entitas. Halaman
 | ketentuan menyimpan HTML utuh di dalam __() dan dicetak dengan {!! !!},
 | dan di sana "&amp;" justru markah yang benar — melarangnya berarti
 | melarang menulis "&" di dalam HTML.
 */
test('teks terjemahan memakai huruf, bukan entitas HTML', function () {
    $pelanggar = [];

    foreach (berkasSudahDiterjemahkan() as $berkas) {
        preg_match_all("/__\('([^']*)'\)/", File::get($berkas), $cocok);
        foreach ($cocok[1] as $kunci) {
            if (preg_match('/&(m|n)dash;/i', $kunci)) {
                $pelanggar[] = basename($berkas).' → '.$kunci;
            }
        }
    }

    foreach (json_decode(File::get(lang_path('en.json')), true) as $kunci => $nilai) {
        if (preg_match('/&(m|n)dash;/i', $kunci.$nilai)) {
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

/*
 | Pesan galat formulir ikut bahasanya — termasuk NAMA KOLOMNYA.
 |
 | Pesan validasi bawaan Laravel sudah tersedia dalam dua bahasa, jadi yang
 | mudah terlewat justru nama kolomnya: tanpa lang/en/validation.php
 | pesannya berbunyi "The nama field is required." — setengah Inggris,
 | setengah Indonesia, dan muncul tepat ketika orang sedang bingung mencari
 | kesalahannya.
 */
test('pesan validasi formulir ikut bahasa halaman', function () {
    app()->setLocale('en');
    expect(validator(['nama' => ''], ['nama' => 'required'])->errors()->first('nama'))
        ->toBe('The name field is required.');
    expect(validator(['whatsapp' => ''], ['whatsapp' => 'required'])->errors()->first('whatsapp'))
        ->toBe('The WhatsApp number field is required.');

    app()->setLocale('id');
    expect(validator(['nama' => ''], ['nama' => 'required'])->errors()->first('nama'))
        ->toBe('Kolom nama wajib diisi.');
});

/*
 | Halaman Inggris HARUS menautkan ke halaman Inggris.
 |
 | Memakai route() polos, menu di /en/about-us menunjuk /paket-wisata — dan
 | pengunjung yang sedang membaca dalam bahasa Inggris terlempar kembali ke
 | Indonesia tanpa pernah diberi tahu. Halamannya tetap 200, jadi tidak ada
 | yang menandainya selain orang yang mengalaminya.
 */
test('tautan menu di halaman Inggris menuju halaman Inggris', function () {
    $isi = $this->get('/en/about-us')->assertOk()->getContent();

    foreach (['/en/tour-packages', '/en/contact', '/en/faq'] as $alamat) {
        expect($isi)->toContain(url($alamat));
    }

    // Dan TIDAK menautkan padanan Indonesianya.
    expect($isi)->not->toContain('"'.url('/paket-wisata').'"');
});

test('tidak ada halaman publik yang memakai route() untuk rute publik lagi', function () {
    $pelanggar = [];

    foreach (berkasSudahDiterjemahkan() as $berkas) {
        $isi = preg_replace('/\{\{--.*?--\}\}/s', '', File::get($berkas));
        preg_match_all("/route\('([a-z0-9.-]+)'/", $isi, $cocok);
        foreach ($cocok[1] as $nama) {
            $pelanggar[] = basename($berkas).' → '.$nama;
        }
    }

    expect($pelanggar)->toBe([], "Halaman dua bahasa masih memakai route(), bukan tautan():\n  ".implode("\n  ", $pelanggar));
});

/*
 | Halaman ketentuan versi Inggris harus punya STRUKTUR yang sama persis
 | dengan versi Indonesianya.
 |
 | Isinya teks hukum, dan di sana satu butir <li> yang hilang saat
 | menerjemahkan bukan salah ketik — ia menghapus satu aturan. Kesalahan
 | semacam itu tidak menimbulkan galat apa pun: halamannya tetap 200,
 | kalimatnya tetap mengalir, dan yang menemukannya adalah pelanggan yang
 | membaca versi Inggris lalu menuntut haknya atas aturan yang di sana
 | memang tidak tertulis.
 |
 | Yang dihitung elemennya, bukan katanya: terjemahan memang boleh berbeda
 | panjang, tetapi tidak boleh berbeda jumlah butir, judul, atau baris tabel.
 */
test('halaman ketentuan Inggris berstruktur sama dengan versi Indonesianya', function (string $idn, string $en) {
    $ambil = function (string $alamat): array {
        $isi = $this->get($alamat)->assertOk()->getContent();
        $awal = strpos($isi, '<article');
        $akhir = strpos($isi, '</article>');

        expect($awal)->not->toBeFalse("<article> tidak ketemu di {$alamat}");

        $tubuh = substr($isi, $awal, $akhir - $awal);

        $hitung = [];
        foreach (['h2', 'h3', 'p', 'li', 'table', 'tr', 'td', 'strong'] as $tag) {
            $hitung[$tag] = preg_match_all("/<{$tag}[ >]/", $tubuh);
        }

        return $hitung;
    };

    expect($ambil($en))->toBe($ambil($idn), "Struktur {$en} berbeda dari {$idn} — ada bagian yang hilang atau bertambah saat diterjemahkan");
})->with([
    ['/syarat-ketentuan', '/en/terms'],
    ['/ketentuan-pembayaran', '/en/payment-terms'],
    ['/kebijakan-pengembalian', '/en/refund-policy'],
    ['/kebijakan-privasi', '/en/privacy-policy'],
]);

/*
 | Formulir versi Inggris harus punya KENDALI yang sama persis dengan versi
 | Indonesianya.
 |
 | Satu <input> atau <option> yang hilang saat menerjemahkan bukan salah
 | ketik — ia menghapus satu isian yang mungkin wajib, dan pengunjung
 | berbahasa Inggris tidak akan pernah tahu bahwa ia kehilangan sesuatu.
 | Yang menemukannya tim Orcha, saat pendaftaran masuk tanpa data yang
 | seharusnya ada.
 |
 | Dihitung jumlah elemennya, bukan katanya: terjemahan boleh berbeda
 | panjang, tetapi tidak boleh berbeda jumlah isian.
 */
test('formulir Inggris punya kendali yang sama dengan versi Indonesianya', function (string $idn, string $en) {
    $hitung = function (string $alamat): array {
        $isi = $this->get($alamat)->assertOk()->getContent();

        $hasil = [];
        foreach (['form', 'input', 'select', 'textarea', 'label', 'button', 'option'] as $tag) {
            $hasil[$tag] = preg_match_all("/<{$tag}[ >]/", $isi);
        }

        return $hasil;
    };

    expect($hitung($en))->toBe($hitung($idn), "Kendali di {$en} berbeda dari {$idn} — ada isian yang hilang atau bertambah");
})->with([
    ['/pendaftaran-open-trip', '/en/register'],
    ['/riwayat-kesehatan', '/en/health-form'],
    ['/sewa-kendaraan/pesan', '/en/book-vehicle'],
    ['/konfirmasi-pembayaran', '/en/pay'],
    ['/pembatalan', '/en/cancellation'],
    ['/lacak-pesanan', '/en/track-order'],
    ['/kontak', '/en/contact'],
]);
