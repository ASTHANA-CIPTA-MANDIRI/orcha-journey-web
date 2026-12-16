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

test('seluruh perjalanan tersimpan, bukan cuma destinasi terakhirnya', function () use ($kiriman) {
    /*
     | Permintaan pemilik proyek. Kuisnya menerbangkan peserta melewati lima
     | singgahan sebelum sampai, dan layar hasil menyodorkan dua alternatif —
     | semuanya tampil lalu hilang saat layarnya bersih sendiri, sementara yang
     | tersimpan cuma destinasi terakhirnya.
     |
     | URUTAN singgahan ikut dijaga di sini: itulah yang membuatnya terbaca
     | sebagai perjalanan ("Jogja, lalu Bromo, lalu Komodo"). Disimpan sebagai
     | himpunan tak berurut, ia cuma jadi daftar nama tanpa cerita.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman + [
        'wilayah' => 'Banyuwangi',
        'tempat' => 'De Djawatan',
        'rute' => ['Bromo Tengger', 'Labuan Bajo & Komodo', 'Raja Ampat', 'Danau Toba', 'Pulau Weh, Sabang'],
        'alternatif' => ['Bali', 'Lombok'],
    ])->assertCreated();

    $p = Peserta::firstOrFail();

    expect($p->rute)->toBe(['Bromo Tengger', 'Labuan Bajo & Komodo', 'Raja Ampat', 'Danau Toba', 'Pulau Weh, Sabang']);
    expect($p->alternatif)->toBe(['Bali', 'Lombok']);
});

test('peserta lama tanpa rute tetap bisa tersimpan dan terbaca', function () use ($kiriman) {
    /*
     | Antrean di peramban booth bisa memuat kiriman yang dirakit halaman
     | versi SEBELUM kolom ini ada, dan kiriman itu menyusul berhari-hari
     | kemudian. Ditolak, satu peserta sungguhan hilang hanya karena
     | halamannya diperbarui di sela-sela.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    $p = Peserta::firstOrFail();

    // Null di basis data, senarai kosong di jalur API: layar admin tidak perlu
    // menangani dua bentuk ketiadaan untuk hal yang sama.
    expect($p->rute)->toBeNull();

    config()->set('orcha.api.kunci', 'kunci-uji-fyj');

    $this->getJson('/api/v1/find-your-journey/peserta/'.$kiriman['voucher'], ['X-Orcha-Key' => 'kunci-uji-fyj'])
        ->assertOk()
        ->assertJsonPath('data.rute', [])
        ->assertJsonPath('data.alternatif', []);
});

test('rute yang isinya bukan nama tempat ditolak', function () use ($kiriman) {
    /*
     | Jalur ini TERBUKA untuk umum. Tanpa batas panjang per nama, satu
     | kiriman yang asal bisa menanam puluhan kilobita ke tiap baris —
     | dan tabel peserta pameran adalah tabel yang paling sering dibaca utuh.
     */
    $this->postJson('/api/find-your-journey/peserta', $kiriman + [
        'rute' => [str_repeat('a', 81)],
    ])->assertStatus(422)->assertJsonValidationErrors('rute.0');

    $this->postJson('/api/find-your-journey/peserta', $kiriman + [
        'rute' => array_fill(0, 9, 'Bali'),
    ])->assertStatus(422)->assertJsonValidationErrors('rute');

    expect(Peserta::count())->toBe(0);
});

test('destinasi pilihan ikut terbaca daftar peserta di lemon', function () use ($kiriman) {
    /*
     | Disimpan tapi tidak dikirim ke daftar admin sama saja dengan tidak
     | disimpan: tidak ada layar lain yang membaca tabel ini. Daftar peserta di
     | lemon membacanya LEWAT jalur ini, dan jalur ini menyebut kolomnya satu
     | per satu — kolom baru tidak ikut dengan sendirinya.
     */
    Peserta::create($kiriman + [
        'wilayah' => 'Banyuwangi',
        'tempat' => 'Kawah Ijen',
        'rute' => ['Bromo Tengger', 'Bali'],
        'alternatif' => ['Lombok', 'Raja Ampat'],
    ]);

    config()->set('orcha.api.kunci', 'kunci-uji-fyj');

    $this->getJson('/api/v1/find-your-journey/peserta', ['X-Orcha-Key' => 'kunci-uji-fyj'])
        ->assertOk()
        ->assertJsonPath('data.0.wilayah', 'Banyuwangi')
        ->assertJsonPath('data.0.tempat', 'Kawah Ijen')
        ->assertJsonPath('data.0.rute', ['Bromo Tengger', 'Bali'])
        ->assertJsonPath('data.0.alternatif', ['Lombok', 'Raja Ampat']);
});

/*
|--------------------------------------------------------------------------
| Satu peserta, untuk layar rinci di lemon
|--------------------------------------------------------------------------
|
| Sebelum ini lemon cuma punya daftar. Staf yang menelepon satu peserta
| membaca barisnya di tabel — dan baris tabel tidak muat memuat lima jawaban
| kuis, sehingga satu-satunya hal yang BENAR-BENAR diketahui tentang peserta
| itu (apa yang ia cari dari liburan) tidak pernah sampai ke orang yang
| meneleponnya.
*/

test('satu peserta bisa dibaca lewat kode vouchernya', function () use ($kiriman) {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj', 'Accept' => 'application/json'];

    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    $r = $this->getJson('/api/v1/find-your-journey/peserta/ORCHA-AB12C', $kepala)->assertOk();

    expect($r->json('data.nama'))->toBe('Peserta Pameran');
    expect($r->json('data.voucher'))->toBe('ORCHA-AB12C');
    expect($r->json('data.minat'))->toBe(['Open trip', 'Study tour']);
});

test('layar rinci menerima jawaban kuis yang sudah bisa dibaca', function () use ($kiriman) {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj', 'Accept' => 'application/json'];

    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    $r = $this->getJson('/api/v1/find-your-journey/peserta/ORCHA-AB12C', $kepala)->assertOk();

    /*
     | "EEFKT" lima huruf dan tidak berarti apa pun bagi staf penjualan.
     | Yang dikirim harus pertanyaan DAN jawaban yang sungguh dipilih — dan
     | keduanya dibaca dari halaman kuisnya sendiri, bukan disalin ke PHP,
     | supaya tidak pernah ada dua versi pertanyaan yang berbeda.
     */
    $rinci = $r->json('data.jawaban_rinci');

    expect($rinci)->toHaveCount(5);
    expect($rinci[0]['pertanyaan'])->toBe('Liburan idealmu itu seperti apa?');
    expect($rinci[0]['jawaban'])->toBe('Pantai dan pulau eksotis');
    expect($rinci[0]['tipe_nama'])->toBe('Si Penjelajah');
    // Huruf ketiga 'F' → pertanyaan ketiga, pilihan bertipe F.
    expect($rinci[2]['jawaban'])->toBe('Makanan khas yang dicoba');
});

test('jawaban yang pertanyaannya sudah tidak ada tetap ditampilkan', function () use ($kiriman) {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj', 'Accept' => 'application/json'];

    /*
     | Peserta lama menjawab kuis yang pertanyaannya lebih sedikit — atau
     | lebih banyak, kalau nanti ada yang dihapus. Jawaban tanpa pasangan
     | pertanyaan DIBUANG berarti peserta itu kehilangan jejak bahwa ia
     | pernah menjawabnya, dan jumlah jawabannya diam-diam berbeda dari yang
     | tersimpan.
     */
    $this->postJson('/api/find-your-journey/peserta', ['jawaban' => 'EEFKTTT'] + $kiriman)->assertCreated();

    $rinci = $this->getJson('/api/v1/find-your-journey/peserta/ORCHA-AB12C', $kepala)
        ->assertOk()->json('data.jawaban_rinci');

    expect($rinci)->toHaveCount(7);
    expect($rinci[6]['pertanyaan'])->toBeNull();
    // Tipenya tetap terbaca walau pertanyaannya tidak ada lagi.
    expect($rinci[6]['tipe_nama'])->toBe('Si Kapten Tim');
});

test('layar rinci tidak membocorkan alamat IP peserta', function () use ($kiriman) {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj', 'Accept' => 'application/json'];

    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    /*
     | IP dicatat untuk menelusuri penyalahgunaan pembatas laju, bukan untuk
     | dibaca staf penjualan. Tidak ada satu pun pekerjaan di layar admin yang
     | membutuhkannya, dan data yang tidak dibutuhkan tapi terkirim adalah
     | data yang suatu saat ikut tersalin ke tempat yang tidak dijaga.
     */
    $data = $this->getJson('/api/v1/find-your-journey/peserta/ORCHA-AB12C', $kepala)
        ->assertOk()->json('data');

    expect(array_key_exists('ip', $data))->toBeFalse();
});

test('voucher yang tidak ada membalas 404, bukan daftar penuh', function () {
    config()->set('orcha.api.kunci', 'kunci-uji-fyj');
    $kepala = ['X-Orcha-Key' => 'kunci-uji-fyj', 'Accept' => 'application/json'];

    $this->getJson('/api/v1/find-your-journey/peserta/ORCHA-ZZZ99', $kepala)->assertNotFound();

    /*
     | Dan rute daftarnya TIDAK boleh ikut tertangkap pola voucher. Kalau
     | tertangkap, "/peserta" membalas 404 dan seluruh layar daftar di lemon
     | mati — bukan karena datanya hilang, tapi karena urutan rutenya salah.
     */
    $this->getJson('/api/v1/find-your-journey/peserta', $kepala)->assertOk();
});

test('layar rinci tetap terkunci kunci API', function () use ($kiriman) {
    $this->postJson('/api/find-your-journey/peserta', $kiriman)->assertCreated();

    $this->getJson('/api/v1/find-your-journey/peserta/ORCHA-AB12C')->assertStatus(401);
});
