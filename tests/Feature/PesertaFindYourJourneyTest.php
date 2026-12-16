<?php

use App\Models\FindYourJourney\Peserta;

/**
 * Peserta kuis "Find Your Journey" tersimpan di basis data Orcha.
 *
 * Halamannya statis — tanpa sesi, tanpa token CSRF — jadi satu-satunya jalan
 * masuk adalah jalur API yang TERBUKA untuk umum. Itu satu-satunya jalur
 * terbuka di API ini, jadi yang paling perlu dijaga bukan "apakah datanya
 * masuk", melainkan apa yang TIDAK boleh bisa dilakukan lewat sana.
 */
$kiriman = [
    'voucher' => 'ORCHA-AB12C',
    'nama' => 'Peserta Pameran',
    'wa' => '081234567890',
    'email' => 'peserta@contoh.test',
    'instansi' => 'PT Contoh',
    'jabatan' => 'Manajer',
    'minat' => ['Open trip', 'Study tour'],
    'rencana' => '< 3 bulan',
    'gathering' => 'Ya, sedang direncanakan',
    'tipe' => 'The Explorer',
    'jawaban' => 'EEFKT',
    'diisi_pada' => '2026-12-02T14:00:00.000Z',
];

test('peserta dari halaman kuis tersimpan', function () use ($kiriman) {
    $this->postJson('/api/find-your-journey/peserta', $kiriman)
        ->assertCreated()
        ->assertJson(['ok' => true, 'voucher' => 'ORCHA-AB12C']);

    $p = Peserta::firstOrFail();

    expect($p->nama)->toBe('Peserta Pameran');
    // Senarai, bukan teks gabungan: minat bisa lebih dari satu dan harus
    // tetap bisa disaring satu per satu.
    expect($p->minat)->toBe(['Open trip', 'Study tour']);
    expect($p->gathering)->toBe('Ya, sedang direncanakan');
});

test('kiriman ulang memperbarui baris yang sama, bukan menambah peserta', function () use ($kiriman) {
    /*
     | Halaman menyimpan kiriman yang gagal ke antrean di peramban dan
     | mencobanya lagi nanti. Tanpa kunci unik pada voucher, satu peserta yang
     | jaringannya sempat putus masuk dua kali — dan jumlah peserta di laporan
     | pameran menggelembung tanpa ada yang menyadarinya.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    $this->postJson('/api/find-your-journey/peserta', ['nama' => 'Nama Diperbaiki'] + $kiriman)
        ->assertOk();

    expect(Peserta::count())->toBe(1);
    expect(Peserta::first()->nama)->toBe('Nama Diperbaiki');
});

test('kiriman tanpa nama atau nomor ditolak', function () use ($kiriman) {
    $this->postJson('/api/find-your-journey/peserta', ['voucher' => 'ORCHA-XY99Z'])
        ->assertStatus(422);

    $this->postJson('/api/find-your-journey/peserta', array_merge($kiriman, ['nama' => '']))
        ->assertStatus(422);

    expect(Peserta::count())->toBe(0);
});

test('voucher berformat asing ditolak', function () use ($kiriman) {
    // Kodenya dipakai sebagai kunci alami. Nilai sembarang dari luar halaman
    // akan membuat baris yang tidak bisa dicocokkan dengan voucher mana pun.
    $this->postJson('/api/find-your-journey/peserta', array_merge($kiriman, ['voucher' => 'bukan-kode']))
        ->assertStatus(422);

    expect(Peserta::count())->toBe(0);
});

test('kolom di luar daftar tidak ikut tersimpan', function () use ($kiriman) {
    /*
     | Jalur ini terbuka untuk umum. Kalau kiriman diterima apa adanya, siapa
     | pun bisa menitipkan kolom yang tidak diminta — termasuk kolom yang
     | suatu saat ditambahkan ke tabel ini dan tidak boleh diisi dari luar.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman + ['id' => 9999, 'ip' => '1.2.3.4'])
        ->assertCreated();

    $p = Peserta::firstOrFail();

    expect($p->id)->not->toBe(9999);
    expect($p->ip)->not->toBe('1.2.3.4');
});

test('daftar peserta TIDAK bisa dibaca tanpa kunci', function () use ($kiriman) {
    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    // Menulis boleh umum; MEMBACA tidak. Isinya nama, nomor WhatsApp, dan
    // tempat kerja orang.
    $this->getJson('/api/v1/find-your-journey/peserta')->assertStatus(401);
});

test('halaman mengirim ke jalur Orcha, bukan ke basis data claude.ai', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect($isi)->toContain('/api/find-your-journey/peserta');

    /*
     | Jalur lama HARUS hilang dari penyimpanan. Selama masih ada, data
     | peserta jatuh ke localStorage peramban masing-masing pengunjung dan
     | tidak satu pun bisa dikumpulkan staf — persis keadaan yang diperbaiki.
     */
    expect($isi)->not->toContain('db.collection("leads").doc(c).set');
    expect($isi)->not->toContain('db.collection("leads").doc(r.voucher).set');

    // Jaring pengaman offline tetap ada: booth bisa kehilangan jaringan.
    expect($isi)->toContain('orcha_pending');
});

test('kiriman yang ditolak server tidak dianggap berhasil', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    /*
     | fetch TIDAK melempar sendiri pada status 4xx/5xx. Tanpa pemeriksaan
     | r.ok, kiriman yang ditolak server terbaca sebagai berhasil: peserta
     | melihat "Terima kasih", antreannya tidak terisi, dan datanya hilang
     | tanpa jejak.
     */
    expect($isi)->toContain('if(!r.ok)throw');
});

test('daftar peserta memakai bentuk paginasi yang dibaca lemon', function () use ($kiriman) {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj', 'Accept' => 'application/json'];

    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    $r = $this->getJson('/api/v1/find-your-journey/peserta', $kepala)->assertOk();

    /*
     | Bentuk meta paginasi ditulis SEKALI di ApiController dan dibaca
     | penomoran halaman di lemon apa adanya. Bentuk bawaan Laravel memakai
     | nama lain (current_page, last_page), dan kalau itu yang terkirim tombol
     | halamannya diam-diam berhenti bekerja — tanpa galat apa pun, admin
     | hanya melihat halaman pertama selamanya.
     */
    $r->assertJsonStructure([
        'data' => [['id', 'voucher', 'nama', 'wa', 'minat', 'minat_teks', 'tipe', 'dibuat_pada']],
        'meta' => ['halaman', 'per_halaman', 'total', 'total_peserta', 'prospek_gathering', 'trip_dekat'],
    ]);

    expect($r->json('meta.halaman_terakhir'))->not->toBeNull();
});

test('angka ringkasan tidak ikut tersaring', function () use ($kiriman) {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj2');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj2', 'Accept' => 'application/json'];

    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();
    $this->postJson('/api/find-your-journey/peserta', array_merge($kiriman, [
        'voucher' => 'ORCHA-ZZ88Y', 'nama' => 'Peserta Lain', 'gathering' => 'Tidak',
    ]))->assertCreated();

    // Disaring hanya yang prospek gathering: datanya satu, tapi ANGKA
    // ringkasannya tetap menghitung keseluruhan — yang dipakai menilai hasil
    // pameran bukan halaman yang sedang dilihat.
    $r = $this->getJson('/api/v1/find-your-journey/peserta?gathering='.urlencode('Ya, sedang direncanakan'), $kepala)
        ->assertOk();

    expect($r->json('meta.total'))->toBe(1);
    expect($r->json('meta.total_peserta'))->toBe(2);
    expect($r->json('meta.prospek_gathering'))->toBe(1);
});

test('destinasi akhir dan tempat pilihan peserta ikut tersimpan', function () use ($kiriman) {
    /*
     | Sejak rute kuisnya diturunkan dari jawaban, destinasi akhir berbeda-beda
     | dan peserta memilih sendiri tempat mana yang ingin ia datangi lebih dulu.
     | Itulah keterangan paling berguna yang dibawa pulang dari pameran: bukan
     | "tipe pelancong", melainkan "orang ini mau ke Kawah Ijen".
     |
     | Kalau kedua kolom ini tidak ikut tersimpan, halamannya tetap terlihat
     | bekerja — pengunjung memilih, layar hasil menyebutkan pilihannya — dan
     | yang hilang baru ketahuan berminggu-minggu kemudian saat staf membuka
     | daftar peserta dan menemukan kolomnya kosong semua.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman + [
        'wilayah' => 'Banyuwangi',
        'tempat' => 'Kawah Ijen',
    ])->assertCreated();

    $p = Peserta::firstOrFail();

    expect($p->wilayah)->toBe('Banyuwangi');
    expect($p->tempat)->toBe('Kawah Ijen');
});

test('peserta tetap tersimpan walau belum sempat memilih tempat', function () use ($kiriman) {
    /*
     | Pengunjung booth bisa berhenti di tengah: memilih wilayahnya sudah
     | otomatis, tapi tempatnya tidak. Data peserta lebih berharga daripada
     | kelengkapan satu kolom — menolak kirimannya berarti kehilangan nama dan
     | nomor WhatsApp-nya sekaligus.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman + ['wilayah' => 'Raja Ampat'])
        ->assertCreated();

    $p = Peserta::firstOrFail();

    expect($p->wilayah)->toBe('Raja Ampat');
    expect($p->tempat)->toBeNull();
});

test('nama tempat yang kepanjangan ditolak, bukan dipotong diam-diam', function () use ($kiriman) {
    /*
     | Kolomnya 120 karakter. Tanpa aturan panjang di validator, MySQL dalam
     | mode longgar memotongnya tanpa bersuara — dan nama tempat yang terpotong
     | lebih menyesatkan daripada kolom kosong saat staf menelepon.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman + [
        'tempat' => str_repeat('a', 121),
    ])->assertStatus(422)->assertJsonValidationErrors('tempat');

    expect(Peserta::count())->toBe(0);
});

test('destinasi pilihan ikut terbaca daftar peserta di lemon', function () use ($kiriman) {
    /*
     | Disimpan tapi tidak dikirim ke daftar admin sama saja dengan tidak
     | disimpan: tidak ada layar lain yang membaca tabel ini. Daftar peserta di
     | lemon membacanya LEWAT jalur ini, dan jalur ini menyebut kolomnya satu
     | per satu — kolom baru tidak ikut dengan sendirinya.
     */
    Peserta::create($kiriman + ['wilayah' => 'Banyuwangi', 'tempat' => 'Kawah Ijen']);

    config()->set('orcha.api.kunci', 'kunci-uji-fyj');

    $this->getJson('/api/v1/find-your-journey/peserta', ['X-Orcha-Key' => 'kunci-uji-fyj'])
        ->assertOk()
        ->assertJsonPath('data.0.wilayah', 'Banyuwangi')
        ->assertJsonPath('data.0.tempat', 'Kawah Ijen');
});
