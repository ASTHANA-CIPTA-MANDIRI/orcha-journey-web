<?php

/**
 * Menu "Find Your Journey" dan halaman statisnya.
 *
 * Halaman ini BUKAN halaman Blade. Isinya satu berkas HTML utuh berdiri
 * sendiri — lengkap dengan <head>, font, gaya, dan skripnya sendiri — yang
 * harus tersaji SAMA PERSIS seperti aslinya. Karena itu ia diletakkan di
 * public/ dan disajikan langsung oleh peladen web, tanpa melewati Laravel:
 * begitu dibungkus layout situs, isinya tidak lagi sama.
 *
 * Akibatnya ia tidak bisa diuji lewat $this->get() — rute Laravel tidak
 * mengenalnya. Yang diperiksa di sini: berkasnya ada, isinya belum berubah,
 * dan menunya menunjuk ke alamat yang benar.
 */
$berkasFyj = [
    'index.html', 'bg.jpg', 'bingung.png', 'globe.png',
    'logo.png', 'map.txt', 'mapc.txt', 'nyam.png', 'selfie.png',
];

test('semua berkas halaman Find Your Journey ada di public', function (string $nama) {
    expect(file_exists(public_path('find-your-journey/'.$nama)))->toBeTrue(
        "Berkas find-your-journey/$nama hilang. Halaman akan terbuka tanpa peta, ".
        'maskot, atau logo — dan tidak ada galat yang menyebut sebabnya.'
    );
})->with($berkasFyj);

test('isi halaman belum berubah tanpa disengaja', function () {
    /*
     | Sidik jari isi berkas. Halaman ini diminta tersaji sama persis seperti
     | aslinya, jadi perubahan sekecil apa pun harus ketahuan — termasuk
     | perubahan tak sengaja oleh editor, pemformat otomatis, atau penyalinan
     | ulang yang meleset.
     |
     | DUA perbedaan dari berkas asli memang disengaja:
     |
     | 1. Jalur penyimpanan peserta. Aslinya menyimpan lewat fasilitas basis
     |    data claude.ai, yang tidak ada di situs Orcha — akibatnya seluruh
     |    data jatuh ke localStorage peramban masing-masing pengunjung dan
     |    tidak satu pun bisa dikumpulkan staf. Sekarang dikirim ke
     |    /api/find-your-journey/peserta.
     | 2. Tombol "Kembali ke situs" di kepala halaman. Halaman ini berdiri
     |    sendiri di luar layout situs; tanpa tautan itu pengunjung yang
     |    membukanya dari menu hanya bisa kembali lewat tombol kembali
     |    peramban — yang di layar sentuh booth tidak selalu ada.
     |
     | 15 Des 2026 ditambahkan perbaikan tata letak — DIMINTA pemilik proyek,
     | semuanya lahir dari cacat yang terukur, bukan dari selera:
     |
     | 3. Kartu pos naik ke pita atas dan lebarnya ditahan 230px. Sebelumnya
     |    ia menimpa maskot: 223x103 px di lebar 1440, 252x90 px di 1280.
     | 4. Maskot layar pembuka turun di >=761px. Badan orca memotong nama kota
     |    titik berangkat — "Yogyakarta" terbaca "Yogy" di 1440x900.
     | 5. Di <=760px maskot pindah ke kiri (kartu tetap di kanan). Sebelumnya
     |    keduanya tindih 80x164 px di 390px.
     | 6. Ikon kendaraan digeser 42px ke kiri pin SAAT PARKIR saja, supaya
     |    badannya tidak menutupi nama kota (terukur 23% di 1440).
     | 7. Kompas disembunyikan di <=760px — panel menimbunnya seluruhnya.
     | 8. Maskot mengecil di layar <=760px yang tingginya <=820px, supaya
     |    halaman tidak menggulir hanya untuk pita kosong.
     | 9. Gambar kartu Yogyakarta diganti Tugu Pal Putih. Sebelumnya gambar
     |    senja berpohon cemara yang tidak menyebut Jogja sama sekali.
 | 10. Nama tujuan tidak lagi ditulis di judul pertanyaan saat tombol
     |    ditekan, melainkan saat kendaraannya MENDARAT. Terukur: nama muncul
     |    3 ms sesudah klik sementara pesawatnya baru mendarat 3,7 detik
     |    kemudian, jadi perjalanannya terbaca seperti melompat. Selama
     |    terbang judulnya "Menuju singgahan N dari 5…".
     |
     | Selain itu, tidak ada teks maupun alur kuis yang diubah.
     |
     | Sidik jari berkas ASLI dari artifact, untuk rujukan bila suatu saat
     | perlu dibandingkan:
     | 450468b791ea8f769a577181dd2300810467e51ae5cdd9497d7ab659e0cf88da
     |
     | Kalau halamannya memang SENGAJA diperbarui lagi, ganti nilai di bawah
     | dengan sidik jari yang baru. Ujinya memang dimaksudkan memaksa
     | penggantian itu dilakukan sadar, bukan diam-diam.
     */
    $sidik = '90af7870467badab6f936f86fa361614de063f44e33dd6c90bbf546d8736c19e';

    expect(hash_file('sha256', public_path('find-your-journey/index.html')))->toBe($sidik);
});

test('halaman disajikan mentah, tanpa sintaks Blade', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    /*
     | Berkas di public/ TIDAK pernah dikompilasi Blade. Kalau suatu saat ada
     | yang menyisipkan {{ ... }} atau @include ke dalamnya, tulisan itu akan
     | tercetak mentah di layar pengunjung — bukan galat, hanya halaman yang
     | terlihat rusak.
     */
    expect($isi)->not->toContain('{{')
        ->and($isi)->not->toContain('@include')
        ->and($isi)->not->toContain('@php');

    // Utuh: berkas yang terpotong saat disalin tetap "ada" tapi tak berguna.
    expect(str_starts_with(trim($isi), '<!DOCTYPE html>'))->toBeTrue();
    expect(str_contains($isi, '</html>'))->toBeTrue();
});

test('menu header memuat Find Your Journey dengan garis miring di ujung', function () {
    $menu = menuHeader($this->get(route('home'))->getContent());

    expect($menu)->toContain('Find Your Journey');

    /*
     | Garis miring di ujung WAJIB. Halamannya memanggil gambar dan peta
     | dengan jalur relatif (logo.png, map.txt, selfie.png); tanpa garis
     | miring, peramban mencarinya di AKAR situs dan halaman terbuka tanpa
     | maskot, tanpa peta, dan tanpa satu pun galat yang menyebut sebabnya.
     */
    expect($menu)->toContain('href="/find-your-journey/"')
        ->and($menu)->not->toContain('href="/find-your-journey"');
});

test('jalur relatif di halaman tetap relatif', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    // Inilah yang membuat garis miring di menu jadi penentu.
    expect($isi)->toContain('src="logo.png"')
        ->and($isi)->toContain('fetch("mapc.txt")')
        ->and($isi)->toContain('fetch("map.txt")');
});

test('ada jalan pulang ke situs dari halaman kuis', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    /*
     | Halaman ini berdiri sendiri di luar layout situs: tidak ada bilah
     | navigasi, tidak ada logo yang bisa diklik. Tanpa tautan ini pengunjung
     | yang membukanya dari menu hanya bisa kembali lewat tombol kembali
     | peramban — dan di layar sentuh booth tombol itu tidak selalu ada.
     */
    expect($isi)->toContain('class="pulang" href="/"');
    expect($isi)->toContain('Kembali ke situs');

    // Sasaran sentuh 44px, sama dengan tombol lain di halaman ini.
    expect($isi)->toContain('.pulang{flex:none;display:inline-flex;align-items:center;gap:8px;min-height:44px');

    /*
     | Di layar sempit tinggal panahnya. Teksnya menggencet rel rute sampai
     | titik-titiknya saling menempel dan tidak lagi terbaca sebagai kemajuan.
     */
    expect($isi)->toContain('.pulang-teks{display:none}');
});

test('aturan ponsel tidak tersangkut di blok bersyarat tinggi layar', function () {
    /*
     | Cacat nyata, 15 Des 2026. Satu aturan untuk layar PENDEK disisipkan ke
     | TENGAH blok @media(max-width:760px) dengan menutup blok itu lebih awal.
     | Akibatnya seluruh aturan ponsel sesudah titik sisip — letak kartu pos,
     | penyembunyian cap "Start", lebar logo kepala — ikut tersyarat
     | max-height:820px. Di jendela setinggi 821px semuanya mati sekaligus:
     | kartu pos melompat ke posisi desktop dan menimpa rel rute perjalanan.
     |
     | Yang membuatnya jahat: di layar yang lebih pendek halamannya BENAR, jadi
     | pengukuran di 390x844 maupun 572x790 sama-sama hijau. Hanya satu pita
     | tinggi tertentu yang rusak.
     |
     | Yang diperiksa: aturan ponsel yang menentukan LETAK tidak boleh berada
     | di dalam blok @media yang menyebut tinggi layar.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    // Komentar dibuang DULU. Komentar di berkas itu menjelaskan cacat ini dan
    // ikut menuliskan "@media(max-width:760px)" di dalam kalimatnya — tanpa
    // dibuang, pengurai di bawah menganggapnya awal blok dan memungut potongan
    // berkas yang bukan aturan apa pun.
    $isi = preg_replace('#/\*.*?\*/#s', '', $isi);

    // Kumpulkan setiap blok @media beserta syaratnya, dengan menghitung kurung
    // — bukan regex: isinya sendiri penuh kurung kurawal.
    $blok = [];
    $pos = 0;
    while (($awal = strpos($isi, '@media', $pos)) !== false) {
        $buka = strpos($isi, '{', $awal);
        $syarat = trim(substr($isi, $awal + 6, $buka - $awal - 6));
        $dalam = 1;
        $i = $buka + 1;
        while ($i < strlen($isi) && $dalam > 0) {
            if ($isi[$i] === '{') {
                $dalam++;
            } elseif ($isi[$i] === '}') {
                $dalam--;
            }
            $i++;
        }
        $blok[] = ['syarat' => $syarat, 'isi' => substr($isi, $buka + 1, $i - $buka - 2)];
        $pos = $i;
    }

    // Penjaga yang lolos hampa tidak menjaga apa pun.
    expect(count($blok))->toBeGreaterThanOrEqual(3);

    $wajibLebarSaja = [
        '.postcard .stamp{display:none}' => 'penyembunyian cap "Start" pada kartu pos',
        'top:96px' => 'letak kartu pos di ponsel',
        'header img{width:88px}' => 'lebar logo di kepala halaman',
        '.pulang-teks{display:none}' => 'penyingkatan tombol "Kembali ke situs"',
    ];

    foreach ($wajibLebarSaja as $potongan => $sebut) {
        $ketemu = false;
        foreach ($blok as $b) {
            if (! str_contains($b['isi'], $potongan)) {
                continue;
            }
            $ketemu = true;
            expect(str_contains($b['syarat'], 'height'))->toBeFalse(
                "Aturan ponsel untuk $sebut berada di dalam @media {$b['syarat']} — ".
                'ia menyebut tinggi layar, jadi aturannya mati di jendela yang '.
                'lebih tinggi dan tata letaknya melompat ke bentuk desktop.'
            );
        }
        expect($ketemu)->toBeTrue("Aturan ponsel untuk $sebut tidak ditemukan sama sekali.");
    }
});
