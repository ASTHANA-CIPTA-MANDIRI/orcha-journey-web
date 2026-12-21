<?php

/**
 * Rekening transfer: satu nomor, dan hanya admin yang melihatnya.
 *
 * Sebelum ini nomor rekening perusahaan tidak ada di mana pun dalam kode.
 * Admin yang menerima telepon mengetiknya dari ingatan tiap kali, dan satu
 * digit salah di situ berarti uang pelanggan berpindah ke rekening orang lain
 * — tidak ada yang bisa menariknya kembali.
 *
 * Yang membuat ini tidak sesederhana "taruh saja di config": nomor yang
 * terpampang di situs gampang disalin penipu untuk membuat halaman tiruan
 * yang tampak meyakinkan. Jadi nomornya ada di tempat yang dibaca admin, dan
 * TIDAK di tempat yang dibaca pengunjung.
 */
beforeEach(function () {
    config()->set('orcha.api.kunci', 'kunci-uji-rekening');
});

function kepalaRekening(): array
{
    return [
        'X-Orcha-Key' => 'kunci-uji-rekening',
        'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ];
}

test('rujukan menyebut rekening transfer lengkap', function () {
    /*
     | Lewat kunci 'pembayaran' yang SUDAH ada — seluruh config pembayaran
     | memang sudah dikirim ke lemon sejak lama. Sempat saya tambahkan kunci
     | kedua untuk ini dan hasilnya kunci array kembar: yang terakhir menang,
     | yang pertama hilang tanpa satu pun galat.
     */
    $rekening = $this->getJson('/api/v1/rujukan', kepalaRekening())
        ->assertOk()->json('data.pembayaran.rekening_admin');

    expect($rekening['bank'])->toBe('Bank Mandiri')
        ->and($rekening['nomor'])->toBe('1370027110804');
});

test('nama penerima tidak ditulis dua kali di rekening admin', function () {
    /*
     | Dua tempat yang menyebut nama penerima adalah dua tempat yang bisa
     | berbeda — dan yang membacakannya lewat telepon tidak punya cara tahu
     | mana yang benar. Jadi rekening_admin.atas_nama sengaja null; yang
     | berlaku nama penerima yang sudah dipakai kwitansi, surel tagihan, dan
     | peringatan penipuan, dan lemon yang menurunkannya dari sana.
     */
    $pembayaran = $this->getJson('/api/v1/rujukan', kepalaRekening())
        ->json('data.pembayaran');

    expect($pembayaran['rekening_admin']['atas_nama'])->toBeNull()
        ->and($pembayaran['atas_nama'])->toBe('PT ASTHANA CIPTA MANDIRI');
});

test('nomornya TIDAK bocor ke halaman publik Ketentuan Pembayaran', function () {
    /*
     | Penjaga arah sebaliknya, dan inilah sebab kunci terpisah itu ada.
     |
     | Halaman publik membaca 'orcha.pembayaran.rekening' — yang sengaja
     | KOSONG. Kalau suatu saat ada yang mengisinya "supaya pelanggan tidak
     | perlu bertanya", nomornya terpampang di situs dan uji ini merah sebelum
     | itu sampai ke produksi.
     |
     | DOKU dimatikan dulu di sini, dan itu bukan sekadar menyiapkan keadaan:
     | tabel rekening hanya tergambar pada jalur TANPA gerbang. Tanpa baris
     | ini halamannya memang tidak menyebut nomor apa pun — tapi karena
     | seksinya tidak ada, bukan karena nomornya ditahan, dan penjaganya lulus
     | hampa. Sudah terbukti: pada putaran pertama mutasinya hanya tertangkap
     | oleh pemeriksaan config di bawah.
     */
    config()->set('doku.aktif', false);

    $this->get(route('ketentuan-pembayaran'))
        ->assertOk()
        // Seksinya memang tergambar — kalau tidak, tidak ada yang sedang diuji.
        ->assertSee('PT ASTHANA CIPTA MANDIRI')
        ->assertDontSee('1370027110804');

    expect(config('orcha.pembayaran.rekening'))->toBe([]);
});

test('jalur rujukan tetap berkunci — rekening tidak terbuka untuk umum', function () {
    // Tanpa kunci, 401/403: yang menjaga nomor ini bukan karena ia tersembunyi
    // di dalam JSON panjang, melainkan karena jalurnya memang tertutup.
    $this->getJson('/api/v1/rujukan', ['Accept' => 'application/json'])
        ->assertStatus(401);
});
