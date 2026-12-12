<?php

use App\Support\LogoBerkas;

/**
 * Logo pada berkas yang DICETAK dan DIKIRIM.
 *
 * Cacat yang melahirkan berkas ini terbit berbulan-bulan tanpa satu pun
 * galat, dan itu bukan kebetulan: dompdf serta klien surat menggambar
 * gambar yang nisbahnya salah APA ADANYA. Tidak ada kekecualian, tidak ada
 * peringatan, tidak ada baris log. Yang rusak hanya terlihat oleh orang
 * yang membuka berkasnya — dan orang itu biasanya pelanggan.
 *
 * Tiga hal yang dijaga di sini, ketiganya pernah benar-benar terjadi:
 *
 *   1. Berkas logonya HILANG dari public/. Kop terbit berisi kotak kosong.
 *   2. Berkasnya ada tapi TIDAK BUJUR SANGKAR, sementara kotaknya digambar
 *      bujur sangkar. Lockup 560x180 dipenyet jadi 44x44 — tulisannya tak
 *      terbaca dan lambangnya berubah bentuk.
 *   3. Templat memilih berkasnya SENDIRI-SENDIRI lewat public_path(). Situs
 *      sudah lama memakai lambang baru sementara SETIAP berkas resmi masih
 *      mencetak lambang lama, dan tak ada satu pun yang bisa ditunjuk
 *      sebagai acuan.
 *
 * Yang dikunci di sini SIFATNYA, bukan nama berkasnya. Versi lama uji ini
 * cuma `toContain('orcha-logo-surat.png')`, dan cek nama itu meloloskan
 * cacat 1 dan 2 sekaligus.
 */

/** Semua berkas yang dicetak atau dikirim ke luar. */
function berkasResmi(): array
{
    return collect([
        ...(glob(resource_path('views/pdf/*.blade.php')) ?: []),
        ...(glob(resource_path('views/emails/*.blade.php')) ?: []),
    ])->values()->all();
}

/** Lebar dan tinggi yang DIPATOK pada satu tag <img>, dari atribut maupun style. */
function ukuranDipatok(string $tag): array
{
    $ambil = function (string $nama) use ($tag) {
        if (preg_match('/\b'.$nama.'="(\d+)(?:px)?"/', $tag, $c)) {
            return (int) $c[1];
        }
        if (preg_match('/\b'.$nama.'\s*:\s*(\d+)px/', $tag, $c)) {
            return (int) $c[1];
        }

        return null;
    };

    return [$ambil('width'), $ambil('height')];
}

test('kedua bentuk logo ada di cakram dan nisbahnya memang berbeda', function () {
    $tanda = LogoBerkas::tanda();
    $memanjang = LogoBerkas::memanjang();

    expect($tanda)->not->toBeNull('lambang bujur sangkar hilang dari public/');
    expect($memanjang)->not->toBeNull('lambang memanjang hilang dari public/');

    [$lt, $tt] = getimagesize($tanda);
    expect($lt)->toBe($tt, "tanda() dipakai di kotak bujur sangkar, jadi berkasnya wajib bujur sangkar — yang ini {$lt}x{$tt} dan akan dipenyet");

    [$lm, $tm] = getimagesize($memanjang);
    expect($lm / $tm)->toBeGreaterThan(2.0, "memanjang() seharusnya lambang BERTULISAN — yang ini {$lm}x{$tm}, nisbahnya terlalu dekat ke bujur sangkar");

    // Berlatar tembus, kalau tidak latar putihnya tercetak sebagai kotak di
    // atas pita navy — itu cacat yang kedua, bukan yang pertama.
    foreach ([$tanda, $memanjang] as $jalur) {
        $berkas = basename($jalur);
        $kanal = ord(file_get_contents($jalur, false, null, 25, 1));
        expect($kanal)->toBeIn([4, 6], "{$berkas} tidak punya kanal alfa; latarnya akan ikut tercetak");
    }

    // Surat yang berat gampang tertahan penapis kotak masuk.
    expect(filesize($tanda))->toBeLessThan(400_000);
});

test('tidak ada berkas resmi yang memilih logonya sendiri lewat public_path', function () {
    $pelanggar = [];

    foreach ([...berkasResmi(), ...(glob(app_path('**/*.php')) ?: [])] as $jalur) {
        if (str_ends_with($jalur, 'LogoBerkas.php')) {
            continue;
        }
        if (preg_match('/public_path\(\s*[\'"][^\'"]*logo[^\'"]*[\'"]/i', file_get_contents($jalur))) {
            $pelanggar[] = str_replace(base_path().'/', '', $jalur);
        }
    }

    // Pemindaian app/ dengan glob tidak menembus semua tingkat, jadi ulangi
    // dengan penelusuran sungguhan — pemindai yang tidak menemukan apa-apa
    // lulus hampa sambil tetap hijau.
    $diperiksa = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $berkas) {
        if ($berkas->getExtension() !== 'php' || $berkas->getFilename() === 'LogoBerkas.php') {
            continue;
        }
        $diperiksa++;
        if (preg_match('/public_path\(\s*[\'"][^\'"]*logo[^\'"]*[\'"]/i', file_get_contents($berkas->getPathname()))) {
            $pelanggar[] = str_replace(base_path().'/', '', $berkas->getPathname());
        }
    }

    expect($diperiksa)->toBeGreaterThan(100, 'pemindainya tidak membaca apa pun');
    expect(array_unique($pelanggar))->toBe([], implode("\n", [
        'Berkas resmi memilih logonya sendiri. Pakai App\Support\LogoBerkas:',
        '  tanda()     untuk kotak bujur sangkar (hampir semua kop & pita kaki)',
        '  memanjang() untuk tempat tanpa teks merek di sebelahnya',
        ...array_unique($pelanggar),
    ]));
});

test('setiap kotak logo di berkas resmi digambar sesuai nisbah berkasnya', function () {
    $ditemukan = 0;
    $salah = [];

    foreach (berkasResmi() as $jalur) {
        $isi = file_get_contents($jalur);
        $nama = basename($jalur);

        // Templat yang tidak memakai $logo sama sekali memang ada (rab-rekap),
        // dan itu sah — ia cuma tidak ikut diperiksa.
        if (! str_contains($isi, 'src="{{ $logo }}"')) {
            continue;
        }

        // Bentuk mana yang mengisi $logo. Bawaannya tanda(): templat yang
        // menerima $logo dari controller tidak menyebut helper-nya sendiri,
        // dan SEMUA pengirim di app/ mengirim tanda() — dijaga uji di atas.
        $berkasLogo = str_contains($isi, 'LogoBerkas::memanjang()')
            ? LogoBerkas::memanjang()
            : LogoBerkas::tanda();

        [$lebarAsli, $tinggiAsli] = getimagesize($berkasLogo);
        $nisbahAsli = $lebarAsli / $tinggiAsli;

        preg_match_all('/<img\b[^>]*>/s', $isi, $tags);

        foreach ($tags[0] as $tag) {
            if (! str_contains($tag, '{{ $logo }}')) {
                continue;
            }

            $ditemukan++;
            [$lebar, $tinggi] = ukuranDipatok($tag);

            // Hanya satu sisi dipatok: sisi lain mengikuti nisbah aslinya.
            // Itu justru cara yang aman, jadi tidak ada yang perlu diperiksa.
            if ($lebar === null || $tinggi === null) {
                continue;
            }

            $nisbah = $lebar / $tinggi;

            if (abs($nisbah - $nisbahAsli) > 0.02) {
                $salah[] = sprintf(
                    '%s — digambar %dx%d (nisbah %.2f) padahal %s berukuran %dx%d (nisbah %.2f)',
                    $nama, $lebar, $tinggi, $nisbah,
                    basename($berkasLogo), $lebarAsli, $tinggiAsli, $nisbahAsli
                );
            }
        }
    }

    // Tanpa ini pemindainya lulus hampa begitu seseorang mengubah cara
    // menulis tag-nya dan tak satu pun kotak terbaca lagi.
    expect($ditemukan)->toBeGreaterThanOrEqual(12, "cuma {$ditemukan} kotak logo terbaca; pemindainya kehilangan jejak");

    expect($salah)->toBe([], implode("\n", [
        'Kotak logo digambar pada nisbah yang bukan nisbah berkasnya. Dompdf dan',
        'klien surat MEMENYETNYA tanpa mengeluh — tidak akan ada galat, hanya',
        'berkas yang terbit dengan lambang berubah bentuk.',
        ...$salah,
    ]));
});

test('logo di atas pita navy selalu berkeping putih', function () {
    // Lambangnya berlatar tembus dan hijau tuanya cuma ~2,2:1 di atas navy.
    // Keping putihnya DISENGAJA — dulu kotak putih di kop memang sisa latar
    // PNG, dan memperbaikinya tanpa keping membuat lambangnya nyaris lenyap.
    $wajibBerkeping = [
        'views/pdf/kwitansi.blade.php' => 2,            // kop + pita kaki (blok ttd berlatar putih)
        'views/pdf/surat-penggantian.blade.php' => 2,   // kop + pita kaki
        'views/pdf/rab-internal.blade.php' => 1,
        'views/pdf/rab-penawaran.blade.php' => 1,
        'views/pdf/daftar-orcha.blade.php' => 1,        // kop navy; pita kakinya krem
        'views/emails/pemberitahuan.blade.php' => 1,
        'views/emails/tagihan.blade.php' => 1,
        'views/emails/penawaran-rab.blade.php' => 1,
    ];

    foreach ($wajibBerkeping as $berkas => $jumlah) {
        $isi = file_get_contents(resource_path($berkas));

        // Keping = latar putih yang membungkus tag <img> si logo, dalam 400
        // aksara sebelum tag-nya. Dicari dengan melihat potongan di depan
        // tiap kotak logo, bukan sekadar "ada #fff di berkas ini".
        $berkeping = 0;
        preg_match_all('/<img\b[^>]*>/s', $isi, $tags, PREG_OFFSET_CAPTURE);

        foreach ($tags[0] as [$tag, $posisi]) {
            if (! str_contains($tag, '{{ $logo }}')) {
                continue;
            }
            $depan = substr($isi, max(0, $posisi - 400), min(400, $posisi));
            if (preg_match('/background(?:-color)?\s*:\s*#(?:fff|ffffff)\b/i', $depan)) {
                $berkeping++;
            }
        }

        expect($berkeping)->toBeGreaterThanOrEqual($jumlah,
            basename($berkas)." seharusnya punya {$jumlah} kotak logo berkeping putih, terbaca {$berkeping}");
    }
});
