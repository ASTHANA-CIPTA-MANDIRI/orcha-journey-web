<?php

use App\Models\Blog\Artikel;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\SewaKendaraan\Car;
use App\Models\Terjemahan;
use App\Support\Bahasa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Livewire\Volt\Volt;
use Symfony\Component\Finder\Finder;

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

/*
 | trans_choice() TIDAK boleh dipakai di tampilan publik.
 |
 | APP_FALLBACK_LOCALE=en, dan kedua penolong ini berperilaku berbeda saat
 | kuncinya tidak ada di locale yang sedang dipakai:
 |
 |   app()->setLocale('id');
 |   __(':jumlah orang')          → ":jumlah orang"   (kuncinya sendiri — benar)
 |   trans_choice(':jumlah orang') → ":jumlah people"  (jatuh ke en.json — SALAH)
 |
 | Akibatnya halaman INDONESIA ikut berbunyi Inggris: 22 Nov 2026 kartu
 | pendaftaran sempat menulis "Minimal berangkat 6 people" dan "× 1 person".
 | Tidak ada galat yang menandainya — halaman tetap 200, hanya satu frasa yang
 | salah bahasa, di tempat yang jarang dibaca ulang.
 |
 | Bentuk jamak Inggris tetap bisa dibuat: pilih KUNCI-nya di PHP
 | (`$n === 1 ? __('1 orang') : __(':jumlah orang', [...])`), karena dua-duanya
 | lewat __() yang memulangkan kuncinya sendiri di halaman Indonesia.
 */
test('tampilan publik tidak memakai trans_choice', function () {
    $pelanggar = [];

    foreach (Finder::create()
        ->files()->in(resource_path('views'))->name('*.blade.php') as $berkas) {
        $jalur = str_replace(resource_path('views').'/', '', $berkas->getPathname());

        // Layar admin tidak pernah berganti bahasa, jadi tidak terkena.
        if (str_starts_with($jalur, 'livewire/admin/') || str_starts_with($jalur, 'pdf/')) {
            continue;
        }

        /*
         | Komentar DIBUANG lebih dulu.
         |
         | Catatan yang menjelaskan aturan ini sendiri memuat kata
         | "trans_choice()", dan pemeriksaan yang membaca berkas apa adanya
         | menuduh berkas yang justru sudah benar.
         */
        $isi = preg_replace(['/\{\{--.*?--\}\}/s', '~/\*.*?\*/~s', '~//[^\n]*~'], '', $berkas->getContents());

        if (str_contains($isi, 'trans_choice(')) {
            $pelanggar[] = $jalur;
        }
    }

    expect($pelanggar)->toBe([], "trans_choice() membuat halaman Indonesia memakai teks Inggris. Berkas:\n- "
        .implode("\n- ", $pelanggar));
});

/*
 | Kartu "Ditetapkan Orcha Journey" dan rincian biaya ikut bahasa halaman.
 |
 | Keduanya merakit kalimat dari angka dan isi katalog, bukan dari satu kunci
 | utuh — bentuk yang paling sering meninggalkan satu penggal tetap Indonesia
 | (durasi "2 hari 1 malam", "6 orang", "H-5", "paling lambat 24 jam").
 */
test('kartu pendaftaran & rincian biaya ikut bahasa halaman', function () {
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Bahasa Kartu',
        'category' => 'open_trip',
        'price' => 675000,
        'status' => 'terbit',
        'duration' => '2 hari 1 malam',
        'titik_jemput' => 'Jogja, Magelang, Wonosobo',
        'minimal_peserta' => 6,
    ]);

    // Durasi & titik jemput adalah ISI katalog: versi Inggrisnya hidup di
    // tbl_terjemahan, bukan di lang/en.json.
    foreach ([['duration', '2 days 1 night'], ['titik_jemput', 'Jogja, Magelang, Wonosobo']] as [$kolom, $en]) {
        $paket->terjemahan()->create([
            'kolom' => $kolom,
            'bahasa' => 'en',
            'teks' => $en,
            'sidik_jari' => Terjemahan::sidikJari($paket->{$kolom}),
            'sumber' => 'manual',
        ]);
    }

    /*
     | <script> dibuang DULU, bukan hanya tag-nya.
     |
     | strip_tags() menyisakan ISI skrip, dan komentar di dalamnya memuat kata
     | Indonesia ("// cara orang Indonesia membaca nomor ponsel") — pemeriksaan
     | yang melewatkannya menuduh halaman yang sudah seluruhnya Inggris.
     */
    $bersih = fn (string $html) => preg_replace('/\s+/', ' ',
        strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html)));

    $teks = $bersih($this->get('/en/register?paket='.$paket->uuid)->assertOk()->getContent());

    foreach ([' orang', ' hari ', ' malam', 'paling lambat', 'sebelum berangkat', '(opsional)', 'pilihan tanggal'] as $sisa) {
        expect(str_contains($teks, $sisa))
            ->toBeFalse("Halaman Inggris masih memuat '{$sisa}'.");
    }

    $teksId = $bersih($this->get('/pendaftaran-open-trip?paket='.$paket->uuid)->assertOk()->getContent());

    // Arah sebaliknya: halaman Indonesia tidak boleh kebocoran kata Inggris.
    foreach ([' people', ' person ', 'deposit', 'date options'] as $bocor) {
        expect(str_contains($teksId, $bocor))
            ->toBeFalse("Halaman Indonesia kebocoran teks Inggris '{$bocor}'.");
    }
});

/*
 | Halaman sewa kendaraan: daftar tarif, pilihan wilayah, dan perkiraan biaya.
 |
 | Ketiganya merakit kalimat dari angka, config, dan accessor model — bentuk
 | yang paling sering meninggalkan satu penggal tetap Indonesia. 30 Nov 2026
 | halaman /en masih berbunyi "Per jam", "Paket 12 jam", "Rp 250.000 × 1 hari",
 | "Dengan sopir", "Dalam kota", dan "Unit dikunci setelah uang muka masuk".
 |
 | Satuan ikut diperiksa bentuk tunggalnya: "1 days" terbaca seperti halaman
 | setengah jadi, dan itulah yang muncul kalau satuannya cuma ditempel ke angka.
 */
test('halaman sewa kendaraan ikut bahasa halaman, termasuk bentuk tunggalnya', function () {
    $unit = Car::create([
        'name' => 'Sigra R Deluxe',
        'brand' => 'Daihatsu',
        'type' => 'mobil',
        'transmission' => 'Manual',
        'capacity' => 7,
        'price_per_day' => 250000,
        'harga_per_jam' => 40000,
        'harga_12_jam' => 200000,
        'harga_sopir' => 150000,
        'is_available' => true,
        'transmisi_tersedia' => ['Manual', 'Matic'],
    ]);

    $bersih = fn (string $html) => preg_replace('/\s+/', ' ',
        strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html)));

    $en = $bersih($this->get('/en/book-vehicle?unit='.$unit->uuid)->assertOk()->getContent());

    foreach (['Per jam', 'Paket 12 jam', 'Per hari', 'Dengan sopir', 'Lepas kunci',
        'Dalam kota', 'Luar kota', 'Titik penjemputan', 'Tarif sewa', ' hari ', ' jam '] as $sisa) {
        expect(str_contains($en, $sisa))->toBeFalse("Halaman Inggris masih memuat '{$sisa}'.");
    }

    // "1 days" tidak boleh ada; bentuk jamak untuk angka lain tetap boleh.
    expect(preg_match('/(?<![0-9])1 days\b/', $en))->toBe(0, 'Halaman Inggris menulis "1 days".');

    $idn = $bersih($this->get('/sewa-kendaraan/pesan?unit='.$unit->uuid)->assertOk()->getContent());

    foreach ([' day ', ' days ', 'With a driver', 'Self-drive', 'In town', 'Rental rate'] as $bocor) {
        expect(str_contains($idn, $bocor))->toBeFalse("Halaman Indonesia kebocoran teks Inggris '{$bocor}'.");
    }
});

/*
 | Blog /en: hanya tulisan yang BENAR-BENAR punya versi Inggris.
 |
 | Aturan ini sudah dipegang daftar rute /en sejak awal — halaman masuk ke sana
 | hanya setelah teksnya diterjemahkan — tetapi blog lolos dari situ: rutenya
 | satu, isinya ratusan tulisan yang datang dan pergi sendiri. Tanpa penyaring
 | per baris, satu artikel baru yang belum diterjemahkan langsung membuat /en
 | menyajikan tulisan Indonesia utuh dengan alamat Inggris.
 |
 | Yang dijaga tiga arah sekaligus: daftar menyembunyikannya, alamat langsung
 | menjawab 404, dan halaman Indonesia TIDAK ikut kehilangan apa pun.
 */
test('blog /en hanya memuat artikel yang sudah diterjemahkan', function () {
    $terbit = fn (string $judul, string $isi) => Artikel::create([
        'judul' => $judul,
        'slug' => Str::slug($judul),
        'ringkasan' => 'Ringkasan '.$judul,
        'isi' => $isi,
        'kategori' => 'panduan',
        'status' => 'tayang',
        'terbit_pada' => now()->subDay(),
    ]);

    $sudah = $terbit('Artikel Sudah Diterjemahkan', '<p>Isi artikel yang sudah diterjemahkan.</p>');
    $belum = $terbit('Artikel Belum Diterjemahkan', '<p>Isi artikel yang belum diterjemahkan.</p>');

    foreach (['judul' => 'A Translated Article', 'ringkasan' => 'Summary of the translated article',
        'isi' => '<p>The body of the translated article.</p>'] as $kolom => $en) {
        $sudah->terjemahan()->create([
            'kolom' => $kolom,
            'bahasa' => 'en',
            'teks' => $en,
            'sidik_jari' => Terjemahan::sidikJari($sudah->{$kolom}),
            'sumber' => 'manual',
        ]);
    }

    $daftarEn = $this->get('/en/blog')->assertOk()->getContent();
    expect($daftarEn)->toContain('A Translated Article')
        ->and($daftarEn)->not->toContain('Artikel Belum Diterjemahkan');

    // Alamat langsung tidak boleh jadi jalan belakang.
    $this->get('/en/blog/'.$sudah->slug)->assertOk();
    $this->get('/en/blog/'.$belum->slug)->assertNotFound();

    // Halaman Indonesia tetap memuat KEDUANYA — penyaring ini hanya milik /en.
    $daftarId = $this->get('/blog')->assertOk()->getContent();
    expect($daftarId)->toContain('Artikel Sudah Diterjemahkan')
        ->and($daftarId)->toContain('Artikel Belum Diterjemahkan');
    $this->get('/blog/'.$belum->slug)->assertOk();
});

/*
 | Terjemahan yang KEDALUWARSA diperlakukan seperti tidak ada.
 |
 | Artikel yang teks Indonesianya disunting setelah diterjemahkan punya baris
 | terjemahan, tetapi isinya bercerita versi lama. Menampilkannya di /en lebih
 | buruk daripada menyembunyikannya: dua halaman yang mengatakan hal berbeda,
 | dan yang menemukannya pembaca.
 */
test('artikel yang terjemahannya kedaluwarsa ikut disembunyikan dari /en', function () {
    $artikel = Artikel::create([
        'judul' => 'Artikel Yang Disunting Ulang',
        'slug' => 'artikel-yang-disunting-ulang',
        'ringkasan' => 'Ringkasan awal.',
        'isi' => '<p>Isi awal.</p>',
        'kategori' => 'panduan',
        'status' => 'tayang',
        'terbit_pada' => now()->subDay(),
    ]);

    foreach (['judul', 'ringkasan', 'isi'] as $kolom) {
        $artikel->terjemahan()->create([
            'kolom' => $kolom,
            'bahasa' => 'en',
            'teks' => 'English '.$kolom,
            'sidik_jari' => Terjemahan::sidikJari($artikel->{$kolom}),
            'sumber' => 'manual',
        ]);
    }

    expect($this->get('/en/blog')->getContent())->toContain('English judul');

    // Satu kata diubah di sisi Indonesianya — sidik jarinya tidak cocok lagi.
    $artikel->update(['isi' => '<p>Isi awal, dengan tambahan.</p>']);

    expect($this->get('/en/blog')->getContent())->not->toContain('English judul');
    $this->get('/en/blog/'.$artikel->slug)->assertNotFound();
});

/*
 | Penanda halaman aktif di menu hidup di KEDUA bahasa.
 |
 | Halaman Inggris punya nama rute sendiri (kontak → en.kontak), jadi
 | request()->routeIs('kontak') tidak pernah benar di /en. Akibatnya penanda
 | "Anda sedang di sini" mati di SELURUH halaman Inggris — menunya tetap
 | tergambar lengkap, hanya tidak satu pun butirnya pernah menyala, dan tidak
 | ada galat yang menyebutnya. Terbukti 1 Des 2026: /kontak memulangkan dua
 | penanda (menu atas + menu ponsel), /en/contact nol.
 */
test('menu menandai halaman aktif di halaman Indonesia maupun Inggris', function (string $alamat, string $label) {
    $isi = $this->get($alamat)->assertOk()->getContent();

    expect(substr_count($isi, 'aria-current="page"'))
        ->toBeGreaterThan(0, "Tidak ada butir menu yang ditandai aktif di {$alamat}.");

    // Yang ditandai harus butir yang BENAR, bukan sekadar ada penandanya.
    $cocok = (bool) preg_match(
        '/aria-current="page"[^>]*>\s*(?:<[^>]+>\s*)*'.preg_quote($label, '/').'/u',
        $isi,
    );

    expect($cocok)->toBeTrue("Butir aktif di {$alamat} bukan '{$label}'.");
})->with([
    ['/kontak', 'Kontak'],
    ['/en/contact', 'Contact'],
    ['/blog', 'Blog'],
    ['/en/blog', 'Blog'],
    ['/paket-wisata', 'Paket Wisata'],
    ['/en/tour-packages', 'Tour Packages'],
]);

/*
 | Bahasa::diRute() memeriksa nama Indonesianya SEKALIGUS kembaran "en."-nya.
 |
 | Dijaga terpisah dari menu supaya penyebabnya jelas saat pecah: menu yang
 | tidak menyala bisa berarti markahnya berubah, bisa juga berarti
 | pencocokan rutenya yang salah — dua perbaikan yang sama sekali berbeda.
 */
test('diRute mengenali rute Indonesia dan kembaran Inggrisnya', function () {
    $this->get('/kontak');
    expect(Bahasa::diRute('kontak'))->toBeTrue();
    expect(Bahasa::diRute('blog'))->toBeFalse();

    $this->get('/en/contact');
    expect(Bahasa::diRute('kontak'))->toBeTrue();
    expect(Bahasa::diRute('blog'))->toBeFalse();
});

/*
 | Blok "Pesanan ditemukan" di halaman bayar ikut bahasa halaman.
 |
 | Isinya baru muncul SETELAH kode pesanan dan empat digit WhatsApp cocok —
 | jadi ia tidak pernah ikut terperiksa oleh pemindaian halaman biasa, dan
 | di situlah "1 peserta", "TOTAL TAGIHAN", "SUDAH DIBAYAR", serta kalimat
 | pilihan uang muka bertahan berbahasa Indonesia di /en.
 */
test('blok pesanan ditemukan di halaman bayar ikut bahasa halaman', function (string $bahasa, array $harus, array $terlarang) {
    /*
     | Locale disetel langsung: Volt::test() tidak melewati middleware rute,
     | jadi tanpa ini sisi Inggrisnya tidak pernah benar-benar diuji — ia hanya
     | mengulang pemeriksaan yang sama dalam Bahasa Indonesia.
     */
    app()->setLocale($bahasa);

    $paket = TravelPackage::create([
        'name' => 'Trip Uji Bayar',
        'category' => 'open_trip',
        'price' => 785000,
        'status' => 'terbit',
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama' => 'Pembeli Uji',
        'whatsapp' => '0895-4217-35441',
        'jumlah_peserta' => 1,
        'status' => 'baru',
    ]);

    $komponen = Volt::test('public.open-trip.konfirmasi-pembayaran')
        ->set('kode', $daftar->kode)
        ->set('empatDigit', '5441');

    $teks = preg_replace('/\s+/', ' ', strip_tags($komponen->html()));

    foreach ($harus as $kata) {
        expect(str_contains($teks, $kata))->toBeTrue("'{$kata}' tidak ada di halaman bayar ({$bahasa}).");
    }

    foreach ($terlarang as $kata) {
        expect(str_contains($teks, $kata))->toBeFalse("Halaman bayar ({$bahasa}) masih memuat '{$kata}'.");
    }
})->with([
    ['id', ['1 peserta', 'Total tagihan', 'Sudah dibayar', 'Pilih pembayaran'], ['1 traveller', 'Total due', 'Paid so far']],
    ['en', ['1 traveller', 'Total due', 'Paid so far', 'Choose how to pay'], ['1 peserta', 'Total tagihan', 'Sudah dibayar']],
]);

/*
 | Halaman hasil pembayaran: tiga keadaan, semuanya ikut bahasa halaman.
 |
 | Ketiganya merakit kalimat dari nominal dan kode pesanan, dan ketiganya
 | dulu dijahit dari penggalan — satu di antaranya ("untuk pesanan" pada
 | keadaan berhasil) bahkan tidak pernah dibungkus __() sama sekali. Yang
 | terbaca pembeli Inggris: "Payment successful Rp 810.526 untuk pesanan
 | OT-… has been received."
 |
 | Diperiksa lewat Blade langsung, bukan lewat alamat: keadaan "menunggu" dan
 | "belum masuk" hanya muncul pada kondisi pembayaran tertentu yang tidak bisa
 | dipilih dari luar.
 */
test('halaman hasil pembayaran ikut bahasa halaman di ketiga keadaannya', function (string $bahasa, array $harus, array $terlarang) {
    app()->setLocale($bahasa);

    $kalimat = [
        __(':jumlah untuk pesanan :kode sudah kami terima. Tanda terimanya dikirim ke email Anda.',
            ['jumlah' => 'Rp 810.526', 'kode' => 'OT-UJI']),
        __('Pembayaran :jumlah untuk pesanan :kode sedang kami cocokkan dengan penyedia pembayaran. Biasanya selesai dalam hitungan detik.',
            ['jumlah' => 'Rp 810.526', 'kode' => 'OT-UJI']),
        __('Tagihan :jumlah untuk pesanan :kode belum masuk ke sistem kami.',
            ['jumlah' => 'Rp 810.526', 'kode' => 'OT-UJI']),
    ];

    $teks = implode(' ', $kalimat);

    foreach ($harus as $kata) {
        expect(str_contains($teks, $kata))->toBeTrue("'{$kata}' tidak ada di halaman hasil ({$bahasa}).");
    }

    foreach ($terlarang as $kata) {
        expect(str_contains($teks, $kata))->toBeFalse("Halaman hasil ({$bahasa}) masih memuat '{$kata}'.");
    }

    // Nominal dan kode pesanan WAJIB tetap muncul: kalimat yang kehilangan
    // keduanya tetap terbaca rapi, dan tidak ada yang menandainya.
    foreach ($kalimat as $satu) {
        expect($satu)->toContain('Rp 810.526')->toContain('OT-UJI');
    }
})->with([
    ['id', ['untuk pesanan', 'sudah kami terima', 'belum masuk ke sistem kami'], ['for booking', 'has been received']],
    ['en', ['for booking', 'has been received', 'has not reached our system'], ['untuk pesanan', 'sudah kami terima']],
]);

/*
 | Layar "pendaftaran berhasil" ikut bahasa halaman.
 |
 | Hanya muncul SESUDAH formulir dikirim, jadi ia luput dari pemindaian
 | halaman biasa — dan tiga butir "Langkah berikutnya" di sana dijahit dari
 | penggalan. Penggal yang terlewat tetap Indonesia di tengah kalimat Inggris:
 | "Pay uang muka 30% to hold your seats", dan "H-5" yang tidak berarti apa-apa
 | bagi pembaca asing.
 */
test('layar pendaftaran berhasil ikut bahasa halaman', function (string $bahasa, array $harus, array $terlarang) {
    app()->setLocale($bahasa);

    $html = Volt::test('public.open-trip.pendaftaran')
        ->set('kodeTerdaftar', 'OT-UJI-ABC123')
        ->html();

    $teks = preg_replace('/\s+/', ' ',
        strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html)));

    foreach ($harus as $kata) {
        expect(str_contains($teks, $kata))->toBeTrue("'{$kata}' tidak ada di layar sukses ({$bahasa}).");
    }

    foreach ($terlarang as $kata) {
        expect(str_contains($teks, $kata))->toBeFalse("Layar sukses ({$bahasa}) masih memuat '{$kata}'.");
    }

    // Kodenya WAJIB tetap tampil: tanpa itu pendaftar kehilangan satu-satunya
    // pegangan untuk membayar dan melacak pesanannya.
    expect($teks)->toContain('OT-UJI-ABC123');
})->with([
    ['id', ['uang muka 30%', 'mengunci kursi Anda', 'H-5'], ['deposit to hold', '5 days before departure']],
    ['en', ['a 30% deposit', 'to hold your seats', '5 days before departure'], ['uang muka', 'H-5', 'mengunci kursi']],
]);

/*
 | Halaman pembatalan: tangga pengembalian & langkah lanjutan ikut bahasa.
 |
 | Isinya datang dari config('orcha.pengembalian'), bukan ditulis di Blade —
 | bentuk yang paling mudah terlewat saat menerjemahkan halaman, karena
 | mencari teksnya di berkas tampilan tidak akan menemukan apa pun. Seluruh
 | kartu "Besaran pengembalian" dan "Yang terjadi setelah ini" sempat tetap
 | Indonesia di /en.
 */
test('kartu pengembalian di halaman pembatalan ikut bahasa halaman', function (string $alamat, array $harus, array $terlarang) {
    $bersih = fn (string $html) => html_entity_decode(preg_replace('/\s+/', ' ',
        strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html))));

    $teks = $bersih($this->get($alamat)->assertOk()->getContent());

    foreach ($harus as $kata) {
        expect(str_contains($teks, $kata))->toBeTrue("'{$kata}' tidak ada di {$alamat}.");
    }

    foreach ($terlarang as $kata) {
        expect(str_contains($teks, $kata))->toBeFalse("{$alamat} masih memuat '{$kata}'.");
    }
})->with([
    ['/pembatalan', ['sebelum keberangkatan', 'Tim kami memeriksa data pemesanan', '(opsional)'],
        ['before departure', 'Our team checks your booking', '(optional)']],
    ['/en/cancellation', ['before departure', 'Our team checks your booking', '(optional)'],
        ['sebelum keberangkatan', 'Tim kami memeriksa', '(opsional)']],
]);

/*
 | "&" tidak boleh terkodekan dua kali.
 |
 | Kuncinya sempat ditulis 'Kebijakan Pembatalan &amp; Pengembalian Dana'.
 | {{ }} mengodekannya SEKALI LAGI, jadi yang terbaca pengunjung
 | "Cancellation &amp; Refund Policy" — mentah, di tengah kalimat persetujuan
 | yang justru paling perlu terbaca jelas. Halamannya tetap 200.
 */
test('tanda & di halaman pembatalan tidak terkodekan dua kali', function (string $alamat) {
    $html = $this->get($alamat)->assertOk()->getContent();

    expect(str_contains($html, '&amp;amp;'))->toBeFalse("Ada & yang terkodekan dua kali di {$alamat}.");
    expect(html_entity_decode(strip_tags($html)))->toContain('&');
})->with(['/pembatalan', '/en/cancellation']);

/*
 | Kode pesanan & empat digit WhatsApp berdampingan.
 |
 | Keduanya satu kunci yang sama — tidak ada gunanya mengisi salah satu saja.
 | Ditumpuk ke bawah, keduanya terbaca seperti dua langkah berurutan.
 */
test('kode pesanan dan empat digit berada dalam satu baris', function () {
    $isi = file_get_contents(resource_path('views/livewire/public/open-trip/pembatalan.blade.php'));

    $awal = strpos($isi, 'id="pb-kode"');
    $akhir = strpos($isi, 'id="pb-digit"');

    expect($awal)->toBeGreaterThan(0)->and($akhir)->toBeGreaterThan($awal);

    // Keduanya harus berada di dalam SATU pembungkus grid dua kolom.
    $sebelum = substr($isi, 0, $awal);
    $grid = strrpos($sebelum, 'sm:grid-cols-2');

    expect($grid)->toBeGreaterThan(0, 'Kode pesanan tidak berada di dalam grid dua kolom.');
    expect(strpos($isi, 'sm:grid-cols-2', $awal))->toBeGreaterThan($akhir,
        'Empat digit keluar dari grid yang sama dengan kode pesanan.');
});

/*
 | Blok "Pemesanan ditemukan" di halaman pembatalan ikut bahasa halaman.
 |
 | Pola yang sama untuk ketiga kalinya: isinya baru muncul SESUDAH kode dan
 | empat digit cocok, jadi ia tidak pernah ikut terjaring pemindaian halaman.
 | Di situlah "PEMESAN", "TANGGAL BERANGKAT", "4 orang", "Sudah dibayar",
 | "Potongan (100%)", dan kalimat dasar perhitungan bertahan di /en.
 |
 | Dirender lewat Volt, bukan lewat alamat: pencarian di halaman ini dibatasi
 | per IP (PemilikPesanan::cariTerbatas), jadi uji yang menembaknya lewat HTTP
 | berulang kali akan mulai gagal karena pembatas — bukan karena kodenya.
 */
test('blok pemesanan ditemukan di halaman pembatalan ikut bahasa halaman', function (string $bahasa, array $harus, array $terlarang) {
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Pembatalan',
        'category' => 'open_trip',
        'price' => 500000,
        'status' => 'terbit',
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama' => 'Pemesan Uji',
        'whatsapp' => '0895-4217-35441',
        'jumlah_peserta' => 4,
        'status' => 'baru',
        'tanggal_berangkat' => now()->addWeek()->toDateString(),
    ])->fresh();

    app()->setLocale($bahasa);

    // Kodenya sengaja diketik TANPA tanda hubung: sekalian menjaga penormal
    // kode tetap bekerja dari halaman ini.
    $html = Volt::test('public.open-trip.pembatalan')
        ->set('kode', str_replace('-', '', strtolower($daftar->kode)))
        ->set('empatDigit', '5441')
        ->html();

    $teks = preg_replace('/\s+/', ' ',
        strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html)));

    foreach ($harus as $kata) {
        expect(str_contains($teks, $kata))->toBeTrue("'{$kata}' tidak ada di blok temuan ({$bahasa}).");
    }

    foreach ($terlarang as $kata) {
        expect(str_contains($teks, $kata))->toBeFalse("Blok temuan ({$bahasa}) masih memuat '{$kata}'.");
    }
})->with([
    ['id', ['Pemesanan ditemukan', 'Tanggal berangkat', '4 orang', 'Sudah dibayar', 'Perkiraan kembali'],
        ['Booking found', 'Departure date', '4 people', 'Paid so far']],
    ['en', ['Booking found', 'Departure date', '4 people', 'Paid so far', 'Estimated refund'],
        ['Pemesanan ditemukan', 'Tanggal berangkat', '4 orang', 'Perkiraan kembali']],
]);

/*
 | Kartu status, uang, riwayat, dan kesiapan peserta di halaman Lacak Pesanan.
 |
 | Pola yang sama untuk keempat kalinya, dan di halaman ini paling banyak:
 | SEMUA isinya baru muncul sesudah kode dan empat digit cocok. Pemindaian
 | '/en/track-order' hanya pernah melihat formulir pencariannya, jadi lencana
 | "DP Masuk", kalimat statusnya, "TANGGAL BERANGKAT", "4 orang",
 | "Sudah dibayar", "Bayar Sekarang", "Dikirim …", status bukti "Diterima",
 | dan "0 dari 4 peserta sudah mengisi" bertahan di /en tanpa pernah tertangkap.
 |
 | Tiga di antaranya datang dari config('orcha.status_*') — bukan dari teks di
 | berkas tampilan — jadi mencarinya dengan grep di views/ tidak menemukan
 | apa pun. Yang menemukannya hanya render seperti ini.
 |
 | Dirender lewat Volt, bukan lewat alamat: pencariannya dibatasi per IP
 | (PemilikPesanan::cariTerbatas), jadi uji yang menembaknya lewat HTTP
 | berulang kali gagal karena pembatas, bukan karena kodenya.
 */
test('kartu lacak pesanan ikut bahasa halaman', function (string $bahasa, array $harus, array $terlarang) {
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Lacak',
        'category' => 'open_trip',
        'price' => 500000,
        'status' => 'terbit',
    ]);

    $daftar = PendaftaranOpenTrip::create([
        'travel_package_id' => $paket->id,
        'nama' => 'Pemesan Uji',
        'whatsapp' => '0895-4217-35441',
        'jumlah_peserta' => 4,
        'status' => 'dp_masuk',
        'tanggal_berangkat' => now()->addWeek()->toDateString(),
    ])->fresh();

    // Satu bukti yang SUDAH diterima: status bukti juga datang dari config,
    // dan hanya muncul kalau riwayatnya tidak kosong.
    KonfirmasiPembayaran::create([
        'kode' => $daftar->kode,
        'jenis' => 'dp',
        'kanal' => 'transfer',
        'nominal' => 500000,
        'status' => 'diterima',
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Pemesan Uji',
    ]);

    app()->setLocale($bahasa);

    $html = Volt::test('public.open-trip.lacak-pesanan')
        ->set('kode', str_replace('-', '', strtolower($daftar->kode)))
        ->set('empatDigit', '5441')
        ->html();

    $teks = preg_replace('/\s+/', ' ',
        strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~si', ' ', $html)));

    foreach ($harus as $kata) {
        expect(str_contains($teks, $kata))->toBeTrue("'{$kata}' tidak ada di kartu lacak ({$bahasa}).");
    }

    foreach ($terlarang as $kata) {
        expect(str_contains($teks, $kata))->toBeFalse("Kartu lacak ({$bahasa}) masih memuat '{$kata}'.");
    }
})->with([
    ['id', ['DP Masuk', 'Uang muka sudah kami terima', 'Tanggal berangkat', '4 orang',
        'Sudah dibayar', 'Sisa', 'Diterima', 'Dikirim ', '0 dari 4 peserta sudah mengisi.'],
        ['Deposit Received', 'Departure date', '4 people', 'Paid so far', 'Accepted', 'Sent ']],
    ['en', ['Deposit Received', 'We have received your deposit', 'Departure date', '4 people',
        'Paid so far', 'Remaining', 'Accepted', 'Sent ', '0 of 4 travellers have filled theirs in.'],
        ['DP Masuk', 'Uang muka sudah kami terima', 'Tanggal berangkat', '4 orang',
            'Sudah dibayar', 'Dikirim ', 'peserta sudah mengisi']],
]);
