<?php

/**
 * Tindak lanjut pesan kontak: dibalas, ditangani, dicatat, diarsip.
 *
 * Sampai 31 Desember 2026 satu-satunya yang bisa dicatat dari sebuah pesan
 * adalah "sudah dibaca" — dan kotak masuk yang semuanya sudah dibaca tidak
 * membedakan yang sudah DIJAWAB dari yang cuma dibuka lalu ditutup.
 * PesanController sendiri sudah menuliskan keberatan itu sejak awal.
 *
 * Tiap uji di berkas ini menjaga satu hal yang bisa rusak diam-diam: angka
 * lonceng yang tidak ikut turun saat spam diarsip, jam dibaca yang mundur
 * sendiri, atau tindakan massal yang mengenai baris yang tidak pernah
 * dilihat siapa pun.
 */

use App\Models\Kontak\PesanKontak;

/*
 | Penyiapan dan pembantunya DITULIS ULANG di sini, bukan meminjam
 | PesanKontakDetailTest lewat require_once.
 |
 | Sudah dicoba dan gagal dengan cara yang menyesatkan: beforeEach() milik
 | Pest terikat pada berkas, dan berkas yang di-require dari berkas uji lain
 | tidak membawa penyiapannya ikut — kunci API tidak pernah terpasang dan
 | KEDUA PULUH LIMA uji merah dengan 401, tidak satu pun menyebut hal yang
 | sedang diuji.
 */
const KUNCI_TINDAK = 'kunci-rahasia-untuk-uji-tindak-lanjut';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_TINDAK);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaTindak(): array
{
    return [
        'X-Orcha-Key' => KUNCI_TINDAK,
        'X-Orcha-Admin' => 'admin@phoenix.test',
        'Accept' => 'application/json',
    ];
}

function pesanTindak(array $ubah = []): PesanKontak
{
    return PesanKontak::create(array_merge([
        'nama' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'email' => 'budi@contoh.test',
        'keperluan' => 'open_trip',
        'pesan' => 'Halo, saya mau tanya jadwal open trip terdekat.',
    ], $ubah));
}

test('pesan bisa ditandai sudah dibalas, dan tandanya bisa dilepas', function () {
    $pesan = pesanTindak();

    $balasan = $this->patchJson("/api/v1/pesan/{$pesan->id}/dibalas", [], kepalaTindak())
        ->assertOk()->json();

    expect($balasan['data']['sudah_dibalas'])->toBeTrue()
        // Nama penandanya dari pemanggil, bukan dari muatan: nama yang bisa
        // diketik sendiri bisa diketik nama orang lain.
        ->and($balasan['data']['dibalas_oleh'])->toBe('admin@phoenix.test')
        // Membalas sesuatu yang belum dibaca mustahil — jadi ikut ditandai.
        ->and($balasan['data']['sudah_dibaca'])->toBeTrue();

    $lepas = $this->patchJson("/api/v1/pesan/{$pesan->id}/dibalas", ['batal' => true], kepalaTindak())
        ->assertOk()->json('data');

    expect($lepas['sudah_dibalas'])->toBeFalse()
        ->and($lepas['dibalas_oleh'])->toBeNull()
        // Yang dilepas tandanya dibalas SAJA. "Sudah dibaca" tetap benar: ia
        // memang sudah dibaca, dan mengembalikannya ke belum dibaca membuat
        // angka lonceng naik untuk pekerjaan yang tidak bertambah.
        ->and($lepas['sudah_dibaca'])->toBeTrue();
});

test('tanda sudah dibaca bisa dibatalkan', function () {
    /*
     | Sebelumnya `dibaca_pada ?? now()` searah: satu salah tekan permanen,
     | dan pesan yang sebenarnya belum dikerjakan hilang dari saringan "belum
     | dibaca" tanpa cara mengembalikannya.
     */
    $pesan = pesanTindak(['dibaca_pada' => now()]);

    $balasan = $this->patchJson("/api/v1/pesan/{$pesan->id}/dibaca", ['batal' => true], kepalaTindak())
        ->assertOk()->json('data');

    expect($balasan['sudah_dibaca'])->toBeFalse()
        ->and($balasan['dibaca_pada'])->toBeNull();
});

test('jam dibaca tidak mundur-maju saat tombolnya ditekan dua kali', function () {
    /*
     | Jam dibaca yang berubah tiap kali tombolnya ditekan membuat "sudah
     | didiamkan berapa lama" berbohong — dan itu satu-satunya angka yang
     | dipakai memutuskan mana yang didahulukan.
     */
    $pesan = pesanTindak(['dibaca_pada' => now()->subDays(3)]);
    $semula = $pesan->dibaca_pada;

    $this->patchJson("/api/v1/pesan/{$pesan->id}/dibaca", [], kepalaTindak())->assertOk();

    expect($pesan->fresh()->dibaca_pada->toIso8601String())->toBe($semula->toIso8601String());
});

test('catatan admin tersimpan dan bisa dikosongkan lagi', function () {
    $pesan = pesanTindak();

    $isi = 'Sudah ditelepon, minta ditawari Januari.';

    expect($this->patchJson("/api/v1/pesan/{$pesan->id}/catatan", ['catatan' => $isi], kepalaTindak())
        ->assertOk()->json('data.catatan'))->toBe($isi);

    // Dikosongkan berarti NULL, bukan string kosong: dua bentuk "tidak ada
    // catatan" membuat saringan dan tampilan harus memeriksa keduanya.
    expect($this->patchJson("/api/v1/pesan/{$pesan->id}/catatan", ['catatan' => ''], kepalaTindak())
        ->assertOk()->json('data.catatan'))->toBeNull();
});

test('catatan yang kepanjangan ditolak, bukan dipotong diam-diam', function () {
    $pesan = pesanTindak();

    $this->patchJson("/api/v1/pesan/{$pesan->id}/catatan",
        ['catatan' => str_repeat('a', 2001)], kepalaTindak())
        ->assertStatus(422)
        ->assertJsonValidationErrors('catatan');
});

test('penanggung jawab diambil dari pemanggil, dan bisa dilepas', function () {
    $pesan = pesanTindak();

    expect($this->patchJson("/api/v1/pesan/{$pesan->id}/tangani", [], kepalaTindak())
        ->assertOk()->json('data.ditangani_oleh'))->toBe('admin@phoenix.test');

    expect($this->patchJson("/api/v1/pesan/{$pesan->id}/tangani", ['lepas' => true], kepalaTindak())
        ->assertOk()->json('data.ditangani_oleh'))->toBeNull();
});

test('pesan yang diarsip hilang dari kotak masuk DAN dari angka lonceng', function () {
    /*
     | Inti seluruh fitur arsip. Kalau angkanya tidak ikut turun, mengarsip
     | spam tidak mengubah apa pun yang dilihat admin — dan arsipnya jadi
     | tidak ada gunanya.
     */
    $spam = pesanTindak(['nama' => 'Bot Promo']);
    pesanTindak(['nama' => 'Pelanggan Sungguhan']);

    expect($this->getJson('/api/v1/pesan/perhatian', kepalaTindak())->json('data.belum_dibaca'))->toBe(2);

    $this->patchJson("/api/v1/pesan/{$spam->id}/arsip", ['alasan' => 'Spam'], kepalaTindak())->assertOk();

    $daftar = $this->getJson('/api/v1/pesan', kepalaTindak())->assertOk()->json();

    expect($daftar['data'])->toHaveCount(1)
        ->and($daftar['data'][0]['nama'])->toBe('Pelanggan Sungguhan')
        ->and($daftar['meta']['belum_dibaca'])->toBe(1)
        ->and($daftar['meta']['arsip'])->toBe(1);

    expect($this->getJson('/api/v1/pesan/perhatian', kepalaTindak())->json('data.belum_dibaca'))->toBe(1);
});

test('arsip dibuka sebagai laci tersendiri, bukan dicampur ke kotak masuk', function () {
    $spam = pesanTindak(['nama' => 'Bot Promo']);
    pesanTindak(['nama' => 'Pelanggan Sungguhan']);

    $this->patchJson("/api/v1/pesan/{$spam->id}/arsip", [], kepalaTindak())->assertOk();

    // ?arsip=1 memulangkan HANYA yang terarsip. Laci yang isinya campur
    // bukan laci — dan admin yang membukanya sedang mencari spam, bukan
    // membaca ulang seluruh kotak masuk.
    $arsip = $this->getJson('/api/v1/pesan?arsip=1', kepalaTindak())->assertOk()->json('data');

    expect($arsip)->toHaveCount(1)
        ->and($arsip[0]['nama'])->toBe('Bot Promo')
        ->and($arsip[0]['diarsip'])->toBeTrue();
});

test('pesan yang diarsip bisa dipulihkan', function () {
    // "Spam" kadang cuma pertanyaan yang ditulis dengan buruk.
    $pesan = pesanTindak(['diarsip_pada' => now(), 'arsip_alasan' => 'Spam']);

    $balasan = $this->patchJson("/api/v1/pesan/{$pesan->id}/pulihkan", [], kepalaTindak())
        ->assertOk()->json('data');

    expect($balasan['diarsip'])->toBeFalse()
        ->and($balasan['arsip_alasan'])->toBeNull();

    expect($this->getJson('/api/v1/pesan', kepalaTindak())->json('data'))->toHaveCount(1);
});

test('tindakan massal hanya menyentuh id yang disebutkan', function () {
    /*
     | Idnya DISEBUTKAN satu per satu, bukan "semua yang sedang tersaring":
     | saringan yang ikut berubah di antara permintaan membuat tindakan
     | massal mengenai baris yang tidak pernah dilihat siapa pun.
     */
    $a = pesanTindak(['nama' => 'A']);
    $b = pesanTindak(['nama' => 'B']);
    $c = pesanTindak(['nama' => 'C']);

    $balasan = $this->postJson('/api/v1/pesan/massal',
        ['id' => [$a->id, $b->id], 'tindakan' => 'dibaca'], kepalaTindak())
        ->assertOk()->json('data');

    expect($balasan['jumlah'])->toBe(2)
        ->and($balasan['belum_dibaca'])->toBe(1);

    expect($a->fresh()->sudah_dibaca)->toBeTrue()
        ->and($b->fresh()->sudah_dibaca)->toBeTrue()
        ->and($c->fresh()->sudah_dibaca)->toBeFalse();
});

test('tindakan massal tidak memundurkan jam baca yang sudah ada', function () {
    $lama = pesanTindak(['dibaca_pada' => now()->subDays(3)]);
    $baru = pesanTindak();

    $semula = $lama->dibaca_pada->toIso8601String();

    $jumlah = $this->postJson('/api/v1/pesan/massal',
        ['id' => [$lama->id, $baru->id], 'tindakan' => 'dibaca'], kepalaTindak())
        ->assertOk()->json('data.jumlah');

    // Satu, bukan dua: yang sudah dibaca tidak disentuh sama sekali.
    expect($jumlah)->toBe(1)
        ->and($lama->fresh()->dibaca_pada->toIso8601String())->toBe($semula);
});

test('tindakan massal menolak tindakan yang tidak dikenal', function () {
    $pesan = pesanTindak();

    // assertStatus(422) saja tidak bisa membedakan satu penjaga dari yang
    // lain — pesannya yang ditegaskan.
    $this->postJson('/api/v1/pesan/massal',
        ['id' => [$pesan->id], 'tindakan' => 'hapus'], kepalaTindak())
        ->assertStatus(422)
        ->assertJsonValidationErrors('tindakan');
});

test('saringan "menganggur" memakai batas yang sama dengan angka lonceng', function () {
    /*
     | Dua angka untuk hal yang sama membuat keduanya berhenti dipercaya.
     | Jumlah baris yang keluar dari saringan ini wajib sama dengan 'lama'
     | di perhatian().
     */
    pesanTindak(['nama' => 'Baru Pagi Ini']);
    $lama = pesanTindak(['nama' => 'Sudah Tiga Hari']);
    $lama->forceFill(['created_at' => now()->subDays(3)])->save();

    $perhatian = $this->getJson('/api/v1/pesan/perhatian', kepalaTindak())->json('data');
    $saring = $this->getJson('/api/v1/pesan?menganggur=1', kepalaTindak())->assertOk()->json('data');

    expect($perhatian['lama'])->toBe(1)
        ->and($perhatian['baru'])->toBe(1)
        ->and($saring)->toHaveCount(1)
        ->and($saring[0]['nama'])->toBe('Sudah Tiga Hari')
        ->and($saring[0]['menganggur'])->toBeTrue();
});

test('saringan rentang tanggal memakai tanggal masuknya', function () {
    $kemarin = pesanTindak(['nama' => 'Kemarin']);
    $kemarin->forceFill(['created_at' => now()->subDay()])->save();
    pesanTindak(['nama' => 'Hari Ini']);

    $hariIni = now()->toDateString();

    $hasil = $this->getJson("/api/v1/pesan?dari={$hariIni}", kepalaTindak())->assertOk()->json('data');

    expect($hasil)->toHaveCount(1)->and($hasil[0]['nama'])->toBe('Hari Ini');

    $hasil = $this->getJson("/api/v1/pesan?sampai={$hariIni}", kepalaTindak())->assertOk()->json('data');

    expect($hasil)->toHaveCount(2);
});

test('pencarian ikut menyisir catatan admin', function () {
    // Catatan adalah satu-satunya tempat kata-kata ADMIN tersimpan. Kalau
    // tidak ikut dicari, "siapa tadi yang minta Januari" tidak bisa
    // ditemukan kembali selain dengan membuka satu per satu.
    pesanTindak(['nama' => 'Tanpa Catatan']);
    pesanTindak(['nama' => 'Dengan Catatan', 'catatan' => 'Minta ditawari Januari']);

    $hasil = $this->getJson('/api/v1/pesan?cari=Januari', kepalaTindak())->assertOk()->json('data');

    expect($hasil)->toHaveCount(1)->and($hasil[0]['nama'])->toBe('Dengan Catatan');
});

test('saringan belum dibalas berdiri sendiri dari belum dibaca', function () {
    pesanTindak(['nama' => 'Belum Dibaca']);
    pesanTindak(['nama' => 'Dibaca Belum Dibalas', 'dibaca_pada' => now()]);
    pesanTindak(['nama' => 'Sudah Dibalas', 'dibaca_pada' => now(), 'dibalas_pada' => now()]);

    $hasil = $this->getJson('/api/v1/pesan?belum_dibalas=1', kepalaTindak())->assertOk()->json();

    expect($hasil['data'])->toHaveCount(2)
        ->and($hasil['meta']['belum_dibalas'])->toBe(2)
        ->and($hasil['meta']['belum_dibaca'])->toBe(1);
});

test('alamat ip hanya ikut di detail, tidak di daftar', function () {
    /*
     | Dua hal sekaligus, dan keduanya lahir dari pertanyaan yang sama —
     | "ini orang atau robot".
     |
     | ADA di detail: tanpa IP, kiriman sampah yang lolos honeypot hanya bisa
     | ditebak dari gaya tulisannya, dan tebakan itu kadang mengarsipkan pesan
     | sungguhan yang kebetulan pendek.
     |
     | TIDAK ADA di daftar: ia tidak pernah dibaca sekilas, dan ikut di
     | sepuluh baris sekaligus berarti menyebarkan keterangan pribadi lebih
     | luas daripada perlunya. Kalau suatu saat ada yang menaikkannya ke
     | larik dasar "supaya seragam", uji ini yang memberi tahu.
     */
    $pesan = pesanTindak(['ip' => '203.0.113.9']);

    $satu = $this->getJson("/api/v1/pesan/{$pesan->id}", kepalaTindak())
        ->assertOk()->json('data');

    expect($satu['ip'])->toBe('203.0.113.9');

    $daftar = $this->getJson('/api/v1/pesan', kepalaTindak())
        ->assertOk()->json('data');

    expect($daftar)->toHaveCount(1);
    $this->assertArrayNotHasKey('ip', $daftar[0]);
});

test('ringkasan menyebut berapa yang menumpuk per keperluan', function () {
    /*
     | Saringan keperluan di lemon berupa daftar pilihan, dan daftar pilihan
     | tidak pernah memberi tahu MANA yang sedang menumpuk: admin membukanya
     | satu per satu untuk menemukan enam dari tujuh kosong.
     |
     | Yang dihitung hanya yang BELUM DIBALAS dan belum diarsip. Angka yang
     | memuat pesan selesai akan menyuruh admin membuka keperluan yang
     | sebenarnya sudah beres — dan sesudah dua kali begitu, angkanya berhenti
     | dipakai.
     */
    pesanTindak(['keperluan' => 'open_trip']);
    pesanTindak(['keperluan' => 'open_trip']);
    pesanTindak(['keperluan' => 'sewa_kendaraan']);

    // Sudah dibalas: tidak lagi menumpuk.
    $beres = pesanTindak(['keperluan' => 'open_trip']);
    $this->patchJson("/api/v1/pesan/{$beres->id}/dibalas", [], kepalaTindak())->assertOk();

    // Diarsip: tidak lagi menumpuk.
    $arsip = pesanTindak(['keperluan' => 'study_tour']);
    $this->patchJson("/api/v1/pesan/{$arsip->id}/arsip", [], kepalaTindak())->assertOk();

    $ringkas = $this->getJson('/api/v1/pesan/perhatian', kepalaTindak())
        ->assertOk()->json('data.per_keperluan');

    expect($ringkas)->toBe(['open_trip' => 2, 'sewa_kendaraan' => 1]);
});
