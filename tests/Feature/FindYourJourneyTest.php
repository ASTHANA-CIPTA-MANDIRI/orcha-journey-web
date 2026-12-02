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
     | Selain keduanya, tidak ada tampilan, teks, gaya, maupun alur kuis yang
     | diubah.
     |
     | Sidik jari berkas ASLI dari artifact, untuk rujukan bila suatu saat
     | perlu dibandingkan:
     | 450468b791ea8f769a577181dd2300810467e51ae5cdd9497d7ab659e0cf88da
     |
     | Kalau halamannya memang SENGAJA diperbarui lagi, ganti nilai di bawah
     | dengan sidik jari yang baru. Ujinya memang dimaksudkan memaksa
     | penggantian itu dilakukan sadar, bukan diam-diam.
     */
    $sidik = 'c1ab5f116e7825eab16fc558de0ca3eddea1c20e756c887a94c97e5b0e53e85a';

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
