<?php

use App\Models\JejakAudit;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Support\Rab\TandaiTripSelesai;
use Illuminate\Testing\TestResponse;

/**
 * Rombongan yang dicatat tangan tetap tertaut ke RAB-nya, dan trip yang sudah
 * pulang menandai dirinya selesai.
 *
 * Dua hal yang kegagalannya SUNYI — tidak ada galat, tidak ada layar yang
 * merah, cuma angka yang tidak pernah sampai ke laporan:
 *
 *   - Tanpa kode_pendaftaran terisi, rombongannya tidak pernah muncul di
 *     Rekap Pengeluaran, Tunggakan, maupun Keuangan Trip. Tripnya jalan, uang
 *     vendornya keluar, dan tidak satu pun layar keuangan tahu ia ada.
 *   - Tanpa status 'selesai', pertanyaan "trip mana yang belum direkap?" tidak
 *     bisa dijawab sama sekali.
 */
function kepalaRomb(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-romb');

    return ['X-Orcha-Key' => 'kunci-uji-romb', 'Accept' => 'application/json'];
}

function rabSiap($uji, array $ubah = [], array $biaya = []): array
{
    $rab = $uji->postJson('/api/v1/rab', array_merge([
        'judul' => 'Study Tour SMA 1',
        'nama_pelanggan' => 'Bu Siti',
        'whatsapp' => '081234567890',
        'provinsi' => 'DI Yogyakarta',
        'jumlah_hari' => 3,
        'jumlah_malam' => 2,
        'jumlah_peserta' => 17,
        'margin_jenis' => 'persen',
        'margin_nilai' => 20,
    ], $ubah), kepalaRomb())->assertCreated()->json('data');

    // Baris bawaan (item wajib) dibuang supaya angkanya cuma dari yang
    // ditambahkan uji ini — alasan panjangnya di ApiRabTest.
    RabBiaya::where('rab_id', $rab['id'])->delete();

    foreach ($biaya ?: [
        ['kategori' => 'tiket', 'nama' => 'Tiket', 'satuan' => 'orang', 'harga_satuan' => 50_000],
        ['kategori' => 'transportasi', 'nama' => 'Bus', 'satuan' => 'unit_hari', 'harga_satuan' => 1_200_000, 'kapasitas' => 40],
    ] as $b) {
        $uji->postJson('/api/v1/rab/'.$rab['id'].'/biaya', $b, kepalaRomb())->assertOk();
    }

    Rab::whereKey($rab['id'])->update(['status' => 'disetujui']);

    return $uji->getJson('/api/v1/rab/'.$rab['id'], kepalaRomb())->json('data');
}

function paketRomb(array $ubah = []): TravelPackage
{
    return TravelPackage::create(array_merge([
        'name' => 'Study Tour Jogja',
        'category' => 'study_tour',
        'price' => 0,
        'status' => 'terbit',
    ], $ubah));
}

/*
|--------------------------------------------------------------------------
| Daftar RAB yang siap dipakai mendaftarkan rombongan
|--------------------------------------------------------------------------
*/

test('hanya RAB disetujui yang belum terpakai yang ditawarkan', function () {
    $siap = rabSiap($this);
    $draf = rabSiap($this, ['judul' => 'Masih draf']);
    $terpakai = rabSiap($this, ['judul' => 'Sudah dipakai']);

    Rab::whereKey($draf['id'])->update(['status' => 'draf']);
    Rab::whereKey($terpakai['id'])->update(['kode_pendaftaran' => 'OT-ABC123']);

    $daftar = $this->getJson('/api/v1/rab/siap-pendaftaran', kepalaRomb())
        ->assertOk()->json('data');

    expect(collect($daftar)->pluck('id')->all())->toBe([$siap['id']]);
});

test('angka yang ditawarkan sama persis dengan ringkasan RAB', function () {
    /*
     | Yang dijaga: harga di daftar ini TIDAK dihitung ulang dengan rumus
     | sendiri. Kolom yang tidak ikut terambil terbaca null, dan RAB nego
     | Rp 395.000 pernah tampil Rp 406.250 dengan untung Rp 0 tanpa satu pun
     | galat — angka itulah yang dipakai admin memutuskan, jadi salahnya
     | berakhir di tagihan pelanggan.
     */
    $rab = rabSiap($this, ['harga_nego' => 395_000, 'alasan_nego' => 'langganan']);

    $satu = collect($this->getJson('/api/v1/rab/siap-pendaftaran', kepalaRomb())->json('data'))
        ->firstWhere('id', $rab['id']);

    expect($satu['harga_jual'])->toBe((int) $rab['ringkasan']['untuk_pendaftaran']['harga_jual'])
        ->and($satu['harga_modal'])->toBe((int) $rab['ringkasan']['untuk_pendaftaran']['harga_modal'])
        ->and($satu['biaya_tetap'])->toBe((int) $rab['ringkasan']['untuk_pendaftaran']['biaya_tetap'])
        ->and($satu['modal_total'])->toBe((int) $rab['ringkasan']['modal_total']);
});

/*
|--------------------------------------------------------------------------
| Mendaftarkan rombongan dengan rab_id
|--------------------------------------------------------------------------
*/

function daftarkanRomb($uji, array $ubah = []): TestResponse
{
    return $uji->postJson('/api/v1/pendaftaran', array_merge([
        'nama' => 'Bu Siti',
        'whatsapp' => '081234567890',
        'jumlah_peserta' => 17,
    ], $ubah), kepalaRomb());
}

test('rombongan bertaut RAB memakai angka RAB, bukan yang diketik', function () {
    $rab = rabSiap($this);
    $paket = paketRomb();

    $kode = daftarkanRomb($this, [
        'travel_package_id' => $paket->id,
        'rab_id' => $rab['id'],
        // Angka ketikan yang SALAH disengaja: kalau ia yang menang, uji ini
        // merah — dan itulah satu-satunya cara membuktikan RAB yang menang.
        'harga_jual' => 1,
        'harga_modal' => 2,
        'biaya_tetap' => 3,
    ])->assertCreated()->json('data.kode');

    $p = PendaftaranOpenTrip::where('kode', $kode)->firstOrFail();
    $r = $rab['ringkasan']['untuk_pendaftaran'];

    expect((int) $p->harga_jual)->toBe((int) $r['harga_jual'])
        ->and((int) $p->harga_modal)->toBe((int) $r['harga_modal'])
        ->and((int) $p->biaya_tetap)->toBe((int) $r['biaya_tetap'])
        // Tautan baliknya: ini yang membuat tripnya terlihat di Keuangan Trip.
        ->and(Rab::find($rab['id'])->kode_pendaftaran)->toBe($kode);
});

test('RAB yang sama tidak bisa dipakai dua rombongan', function () {
    $rab = rabSiap($this);
    $paket = paketRomb();

    daftarkanRomb($this, ['travel_package_id' => $paket->id, 'rab_id' => $rab['id']])->assertCreated();

    daftarkanRomb($this, ['travel_package_id' => $paket->id, 'rab_id' => $rab['id']])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'sudah dipakai pendaftaran'));

    expect(PendaftaranOpenTrip::count())->toBe(1);
});

test('RAB yang belum disetujui ditolak dan statusnya disebut', function () {
    $rab = rabSiap($this);
    Rab::whereKey($rab['id'])->update(['status' => 'dikirim']);

    daftarkanRomb($this, ['travel_package_id' => paketRomb()->id, 'rab_id' => $rab['id']])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'belum disetujui') && str_contains($p, 'dikirim'));

    expect(PendaftaranOpenTrip::count())->toBe(0);
});

test('jumlah peserta yang tidak sama dengan RAB ditahan', function () {
    /*
     | Harga per orang di RAB dihitung UNTUK jumlah kepala tertentu. Dipakai
     | pada rombongan yang jumlahnya lain, total tagihannya berubah tanpa ada
     | yang memutuskannya.
     */
    $rab = rabSiap($this);

    daftarkanRomb($this, [
        'travel_package_id' => paketRomb()->id,
        'rab_id' => $rab['id'],
        'jumlah_peserta' => 20,
    ])->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, '17 orang'));
});

test('paket yang berbeda dari paket RAB ditahan', function () {
    $rab = rabSiap($this);
    $paketRab = paketRomb(['name' => 'Paket RAB']);
    $lain = paketRomb(['name' => 'Paket Lain']);

    Rab::whereKey($rab['id'])->update(['travel_package_id' => $paketRab->id]);

    daftarkanRomb($this, ['travel_package_id' => $lain->id, 'rab_id' => $rab['id']])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'Paket RAB') && str_contains($p, 'Paket Lain'));

    daftarkanRomb($this, ['travel_package_id' => $paketRab->id, 'rab_id' => $rab['id']])->assertCreated();
});

test('rombongan tanpa RAB tetap bisa masuk, dan jejaknya menyebutnya', function () {
    /*
     | Study tour yang disepakati di telepon kadang memang belum punya RAB.
     | Menolaknya berarti rombongannya kembali dicatat di kertas — yang
     | dijaga bukan penolakannya, melainkan bahwa ketiadaan RAB-nya tercatat
     | dan bisa dicari belakangan.
     */
    $kode = daftarkanRomb($this, [
        'travel_package_id' => paketRomb()->id,
        'harga_jual' => 750_000,
    ])->assertCreated()->json('data.kode');

    $p = PendaftaranOpenTrip::where('kode', $kode)->firstOrFail();

    expect((int) $p->harga_jual)->toBe(750_000)
        ->and(JejakAudit::where('kode', $kode)->value('ringkasan'))->toContain('tanpa rab');
});

/*
|--------------------------------------------------------------------------
| Paket ↔ RAB di rujukan
|--------------------------------------------------------------------------
*/

test('rujukan menyebut RAB di belakang tiap paket beserta persetujuannya', function () {
    $rab = rabSiap($this);
    $paket = paketRomb();
    $tanpaRab = paketRomb(['name' => 'Diketik langsung']);

    Rab::whereKey($rab['id'])->update(['travel_package_id' => $paket->id]);

    $daftar = collect($this->getJson('/api/v1/rujukan', kepalaRomb())->assertOk()
        ->json('data.paket_wisata'))->keyBy('nama');

    expect($daftar[$paket->name]['rab']['kode'])->toBe($rab['kode'])
        ->and($daftar[$paket->name]['rab']['disetujui'])->toBeTrue()
        // null, bukan larik kosong: layarnya membedakan "belum ada RAB" dari
        // "RAB-nya ada tetapi belum disetujui", dan keduanya berbeda nasihat.
        ->and($daftar['Diketik langsung']['rab'])->toBeNull();
});

test('RAB yang belum disetujui dilaporkan apa adanya di rujukan', function () {
    $rab = rabSiap($this);
    $paket = paketRomb();

    Rab::whereKey($rab['id'])->update(['travel_package_id' => $paket->id, 'status' => 'draf']);

    $satu = collect($this->getJson('/api/v1/rujukan', kepalaRomb())->json('data.paket_wisata'))
        ->firstWhere('nama', $paket->name);

    expect($satu['rab']['status'])->toBe('draf')
        ->and($satu['rab']['disetujui'])->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Trip yang sudah pulang menandai dirinya selesai
|--------------------------------------------------------------------------
*/

test('RAB disetujui yang tripnya sudah pulang ditandai selesai', function () {
    $rab = rabSiap($this);

    // Trip 3 hari yang mulai 10 hari lalu: pulangnya 8 hari lalu.
    Rab::whereKey($rab['id'])->update(['tanggal_mulai' => now()->subDays(10)->toDateString()]);

    expect(TandaiTripSelesai::sapu())->toBe([$rab['kode']])
        ->and(Rab::find($rab['id'])->status)->toBe('selesai')
        // Jejaknya atas nama sistem, bukan atas nama admin yang kebetulan
        // membuka daftarnya.
        ->and(JejakAudit::where('kode', $rab['kode'])->where('admin', 'sistem')->exists())->toBeTrue();
});

test('trip yang pulang HARI INI belum ditandai selesai', function () {
    /*
     | Trip tiga hari yang pulang hari ini masih berjalan sampai malam, dan
     | rekap yang dibuka siang itu berisi angka separuh.
     */
    $rab = rabSiap($this);
    Rab::whereKey($rab['id'])->update(['tanggal_mulai' => now()->subDays(2)->toDateString()]);

    expect(Rab::find($rab['id'])->tanggal_pulang->toDateString())->toBe(now()->toDateString())
        ->and(TandaiTripSelesai::sapu())->toBe([])
        ->and(Rab::find($rab['id'])->status)->toBe('disetujui');
});

test('yang belum disetujui, dibatalkan, atau tanpa tanggal tidak disentuh', function () {
    $draf = rabSiap($this, ['judul' => 'Draf']);
    $batal = rabSiap($this, ['judul' => 'Batal']);
    $tanpaTanggal = rabSiap($this, ['judul' => 'Tanpa tanggal']);

    $lalu = now()->subDays(30)->toDateString();

    Rab::whereKey($draf['id'])->update(['status' => 'draf', 'tanggal_mulai' => $lalu]);
    Rab::whereKey($batal['id'])->update(['status' => 'batal', 'tanggal_mulai' => $lalu]);
    Rab::whereKey($tanpaTanggal['id'])->update(['tanggal_mulai' => null]);

    expect(TandaiTripSelesai::sapu())->toBe([]);

    expect(Rab::find($draf['id'])->status)->toBe('draf')
        ->and(Rab::find($batal['id'])->status)->toBe('batal')
        ->and(Rab::find($tanpaTanggal['id'])->status)->toBe('disetujui');
});

test('daftar RAB menyapu sendiri sebelum angkanya disusun', function () {
    /*
     | Penjadwal di hosting ini tidak bisa dipercaya jalan, jadi penandanya
     | dikerjakan saat daftarnya dibaca. Yang diuji: pembacaan daftar — bukan
     | pemanggilan sapu() langsung — benar-benar memindahkan statusnya,
     | supaya ubin "belum direkap" tidak pernah menyebut angka yang berbeda
     | dari isi daftar yang baru saja digambar.
     */
    $rab = rabSiap($this);
    Rab::whereKey($rab['id'])->update(['tanggal_mulai' => now()->subDays(10)->toDateString()]);

    $this->getJson('/api/v1/rab', kepalaRomb())->assertOk();

    expect(Rab::find($rab['id'])->status)->toBe('selesai');
});

/*
|--------------------------------------------------------------------------
| Kiriman ganda
|--------------------------------------------------------------------------
*/

test('rombongan kembar di paket dan tanggal yang sama ditahan', function () {
    /*
     | Dua kode untuk satu rombongan sama-sama sah di mata sistem: dua
     | tagihan, dua manifes, dua baris di laporan keuntungan, dan kuota yang
     | terpotong dua kali. Yang menemukannya biasanya tour leader.
     */
    $paket = paketRomb();

    daftarkanRomb($this, ['travel_package_id' => $paket->id])->assertCreated();

    daftarkanRomb($this, ['travel_package_id' => $paket->id])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'sudah punya pendaftaran'))
        ->assertJsonPath('kembaran.nama', 'Bu Siti')
        ->assertJsonPath('butuh_paksa', true);

    expect(PendaftaranOpenTrip::count())->toBe(1);
});

test('nomor yang sama dengan tanda baca berbeda tetap terbaca kembar', function () {
    // "+62 812-3400-0111" dan "081234000111" adalah orang yang sama, dan
    // penjaga yang lolos karena bedanya tanda baca sama saja dengan tidak ada.
    $paket = paketRomb();

    daftarkanRomb($this, ['travel_package_id' => $paket->id, 'whatsapp' => '081234000111'])
        ->assertCreated();

    daftarkanRomb($this, ['travel_package_id' => $paket->id, 'whatsapp' => '+62 812-3400-0111'])
        ->assertUnprocessable();
});

test('rombongan kedua yang memang disengaja bisa dinyatakan', function () {
    // Satu sekolah memang bisa mengirim dua rombongan lewat satu nomor
    // panitia; yang tidak bisa ditebak dari peladen adalah apakah ini
    // rombongan kedua atau tombol yang tertekan dua kali.
    $paket = paketRomb();

    daftarkanRomb($this, ['travel_package_id' => $paket->id])->assertCreated();
    daftarkanRomb($this, ['travel_package_id' => $paket->id, 'paksa' => true])->assertCreated();

    expect(PendaftaranOpenTrip::count())->toBe(2);
});

test('pendaftaran yang sudah dibatalkan tidak dihitung kembar', function () {
    // Yang batal memang didaftarkan ULANG — menahannya berarti rombongan
    // yang berubah pikiran tidak bisa kembali.
    $paket = paketRomb();

    $kode = daftarkanRomb($this, ['travel_package_id' => $paket->id])->assertCreated()->json('data.kode');
    PendaftaranOpenTrip::where('kode', $kode)->update(['status' => 'batal']);

    daftarkanRomb($this, ['travel_package_id' => $paket->id])->assertCreated();
});

test('paket lain tidak terhitung kembar', function () {
    daftarkanRomb($this, ['travel_package_id' => paketRomb(['name' => 'Paket A'])->id])->assertCreated();
    daftarkanRomb($this, ['travel_package_id' => paketRomb(['name' => 'Paket B'])->id])->assertCreated();

    expect(PendaftaranOpenTrip::count())->toBe(2);
});

test('medan bukan-uang milik RAB ikut ditawarkan untuk mengisi borang', function () {
    /*
     | Semuanya sudah diketik sekali saat RAB disusun. Tidak dikirim, admin
     | mengetik ulang apa yang sudah ada — dan yang paling sering keliru
     | justru tanggalnya, karena satu paket bisa dijual untuk tiga tanggal.
     */
    $rab = rabSiap($this, ['catatan' => 'Minta bus seat 2-2', 'daerah' => 'Sleman']);
    Rab::whereKey($rab['id'])->update(['tanggal_mulai' => '2026-12-20']);

    $satu = collect($this->getJson('/api/v1/rab/siap-pendaftaran', kepalaRomb())->json('data'))
        ->firstWhere('id', $rab['id']);

    expect($satu['tanggal_mulai'])->toBe('2026-12-20')
        // 3 hari mulai 20 Des: pulangnya 22 Des.
        ->and($satu['tanggal_pulang'])->toBe('2026-12-22')
        ->and($satu['catatan'])->toBe('Minta bus seat 2-2')
        ->and($satu['daerah'])->toBe('Sleman')
        ->and($satu['jumlah_hari'])->toBe(3);
});

/*
|--------------------------------------------------------------------------
| Open trip: RAB-nya milik keberangkatan, bukan milik satu rombongan
|--------------------------------------------------------------------------
|
| Layar Daftarkan Rombongan dipakai untuk SEMUA layanan — open trip, private
| trip, study tour, trip kantor. Yang membedakan cuma satu hal, dan hanya
| soal RAB.
|
| Private trip & study tour dijual per rombongan: satu RAB satu rombongan,
| dan tanpa tautannya rombongan itu tidak punya angka modal di mana pun.
|
| Open trip dijual per kursi. Satu keberangkatan diisi banyak pendaftaran
| yang tidak saling kenal, dan RAB-nya menghitung seluruh bus. Ditautkan ke
| rombongan yang kebetulan mendaftar paling dulu, modal satu bus penuh
| tercatat atas nama empat orang — dan RAB-nya lenyap dari daftar untuk
| pendaftar berikutnya karena kode_pendaftaran-nya sudah terisi.
*/

test('RAB open trip tidak ditawarkan untuk ditautkan ke satu rombongan', function () {
    $privat = rabSiap($this, ['judul' => 'Study Tour SMA 1']);
    $open = rabSiap($this, ['judul' => 'Open Trip Banyuwangi']);

    Rab::whereKey($open['id'])->update(['jenis' => 'open']);

    $daftar = $this->getJson('/api/v1/rab/siap-pendaftaran', kepalaRomb())
        ->assertOk()->json('data');

    expect(collect($daftar)->pluck('id')->all())->toBe([$privat['id']]);
});

test('rab_id yang menunjuk RAB open trip DITOLAK, berikut alasannya', function () {
    /*
     | Dijaga di API, bukan cuma di layar: daftar yang ditawarkan lemon sudah
     | menyaringnya, tetapi rab_id tetap bisa datang dari kiriman lain — dan
     | penjaga yang hanya ada di layar bukan penjaga.
     */
    $rab = rabSiap($this, ['judul' => 'Open Trip Banyuwangi']);
    $paket = paketRomb(['name' => 'Open Trip Banyuwangi', 'category' => 'open_trip']);

    Rab::whereKey($rab['id'])->update(['jenis' => 'open']);

    $balasan = daftarkanRomb($this, [
        'travel_package_id' => $paket->id,
        'rab_id' => $rab['id'],
    ])->assertStatus(422);

    expect($balasan->json('pesan'))
        ->toContain('open trip')
        ->toContain('Daftarkan saja tanpa RAB');

    // Yang penting: RAB-nya TIDAK ikut terpakai oleh percobaan yang ditolak.
    expect(Rab::whereKey($rab['id'])->value('kode_pendaftaran'))->toBeNull();
});

test('rombongan open trip tetap bisa didaftarkan tanpa RAB', function () {
    /*
     | Inti seluruh blok ini. Empat orang sekeluarga yang minta didaftarkan
     | sekalian lewat chat harus bisa masuk — tanpa RAB, tanpa penolakan, dan
     | tanpa pernyataan apa pun yang keliru.
     */
    $paket = paketRomb(['name' => 'Open Trip Banyuwangi', 'category' => 'open_trip']);

    $balasan = daftarkanRomb($this, [
        'travel_package_id' => $paket->id,
        'jumlah_peserta' => 4,
        'harga_jual' => 750_000,
    ])->assertCreated();

    expect($balasan->json('data.jumlah_peserta'))->toBe(4)
        ->and($balasan->json('data.rab'))->toBeNull();
});

test('rujukan menyebut jenis RAB tiap paket, supaya layar tahu harus menuntut atau tidak', function () {
    $open = rabSiap($this, ['judul' => 'Open Trip Banyuwangi']);
    $privat = rabSiap($this, ['judul' => 'Study Tour SMA 1']);

    $paketOpen = paketRomb(['name' => 'Open Trip Banyuwangi', 'category' => 'open_trip']);
    $paketPrivat = paketRomb(['name' => 'Study Tour Jogja']);

    Rab::whereKey($open['id'])->update(['jenis' => 'open', 'travel_package_id' => $paketOpen->id]);
    Rab::whereKey($privat['id'])->update(['travel_package_id' => $paketPrivat->id]);

    $paketRujukan = collect($this->getJson('/api/v1/rujukan', kepalaRomb())
        ->assertOk()->json('data.paket_wisata'));

    $o = $paketRujukan->firstWhere('id', $paketOpen->id);
    $p = $paketRujukan->firstWhere('id', $paketPrivat->id);

    expect($o['rab']['jenis'])->toBe('open')
        ->and($o['rab']['per_keberangkatan'])->toBeTrue()
        ->and($p['rab']['jenis'])->toBe('private')
        ->and($p['rab']['per_keberangkatan'])->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Paket yang belum ada dibuatkan dari RAB-nya
|--------------------------------------------------------------------------
|
| Private trip & study tour disusun di RAB dulu. Paketnya cuma wadah supaya
| pendaftarannya punya tempat berdiri — dan wadah itu tidak pernah ada sampai
| seseorang membuatnya dengan tangan di borang paket.
|
| Ditanyakan 8 Des 2026: RAB-2612-3Z9P sudah disetujui, tetapi pemilih paket
| di layar Daftarkan Rombongan tidak memuat tripnya sama sekali — satu-satunya
| yang ditawarkan adalah private trip bulan sebelumnya. Jalan keluar yang
| tersedia cuma dua, dan keduanya buruk: pergi ke layar paket lalu mengetik
| ulang nama, tanggal, dan harganya, atau memilih paket lain yang namanya
| mirip — yang berarti rombongannya tercatat di trip yang salah, dan yang
| menemukannya tour leader di hari keberangkatan.
*/

function rabBertanggal($uji, array $ubah = [], string $tanggal = '2027-01-05'): array
{
    $rab = rabSiap($uji, $ubah);

    Rab::whereKey($rab['id'])->update(['tanggal_mulai' => $tanggal]);

    return $uji->getJson('/api/v1/rab/'.$rab['id'], kepalaRomb())->json('data');
}

test('paket dibuatkan sendiri dari RAB yang belum punya paket', function () {
    $rab = rabBertanggal($this);

    expect(TravelPackage::count())->toBe(0);

    $balasan = daftarkanRomb($this, ['rab_id' => $rab['id']])->assertCreated();

    $paket = TravelPackage::sole();
    $p = PendaftaranOpenTrip::sole();

    expect((int) $p->travel_package_id)->toBe($paket->id)
        ->and($paket->name)->toBe('Study Tour SMA 1')
        ->and($p->nama_paket)->toBe('Study Tour SMA 1')
        // Tautannya dua arah: RAB-nya ikut menunjuk wadahnya, supaya
        // penyelarasan berikutnya tahu paket mana yang harus diperbarui.
        ->and((int) Rab::find($rab['id'])->travel_package_id)->toBe($paket->id)
        ->and(Rab::find($rab['id'])->kode_pendaftaran)->toBe($p->kode)
        // Layarnya diberi tahu, supaya admin yang tidak pernah memilih paket
        // tahu paket mana yang kini memuat rombongannya.
        ->and($balasan->json('data.paket_baru.nama'))->toBe('Study Tour SMA 1');
});

test('wadah yang dibuatkan tidak pernah tayang dan bukan open trip', function () {
    /*
     | Paket open trip memajang tanggalnya di halaman publik lengkap dengan
     | harga rombongan yang bersangkutan — terjadi di produksi 25 Nov 2026,
     | "Open Trip Dieng 1 Hari" memajang trip privat satu keluarga. Dan paket
     | yang tayang tanpa foto serta tanpa titik jemput terlihat rusak di mata
     | calon pelanggan; sekali terlihat tidak bisa ditarik.
     */
    $rab = rabBertanggal($this);

    daftarkanRomb($this, ['rab_id' => $rab['id']])->assertCreated();

    $paket = TravelPackage::sole();

    expect($paket->category)->toBe('private_trip')
        ->and($paket->status)->toBe('draf');
});

test('tanggal rombongannya ikut lahir, dengan kuota sejumlah rombongan itu', function () {
    /*
     | Tanpa barisnya, rombongan ini tidak punya tanggal berangkat — dan
     | tanggal itu mengalir ke kuota, batas pelunasan, manifes, serta surat
     | konfirmasinya.
     |
     | Kuotanya dipatok sejumlah rombongan ini: tanggal yang kuotanya terbuka
     | bisa didaftari orang lain, dan trip yang disewa satu rombongan
     | tiba-tiba kedatangan orang asing adalah kesalahan yang tidak bisa
     | ditarik.
     */
    $rab = rabBertanggal($this);

    daftarkanRomb($this, ['rab_id' => $rab['id']])->assertCreated();

    $k = TravelPackage::sole()->keberangkatan()->sole();
    $p = PendaftaranOpenTrip::sole();
    $r = $rab['ringkasan']['untuk_pendaftaran'];

    expect($k->tanggal_berangkat->toDateString())->toBe('2027-01-05')
        // jumlah_hari 3 → pulang dua hari sesudahnya, bukan hari yang sama.
        ->and($k->tanggal_pulang->toDateString())->toBe('2027-01-07')
        ->and((int) $k->kuota)->toBe(17)
        ->and((int) $k->price)->toBe((int) $r['harga_jual'])
        ->and((int) $k->harga_modal)->toBe((int) $r['harga_modal'])
        // Rombongannya memang masuk ke baris itu, bukan ke paketnya saja.
        ->and((int) $p->keberangkatan_id)->toBe($k->id)
        ->and($p->tanggal_berangkat->toDateString())->toBe('2027-01-05');
});

test('kiriman kedua tidak melahirkan paket kedua', function () {
    /*
     | Tombol Daftarkan yang tertekan dua kali tidak lagi tertahan penjaga
     | kembaran — ia menghitung pendaftaran di dalam paketnya, dan paket yang
     | baru dibuat memang belum punya satu pun. Yang menahannya adalah
     | penjaga yang lebih tepat: RAB-nya sudah terpakai yang pertama.
     */
    $rab = rabBertanggal($this);

    daftarkanRomb($this, ['rab_id' => $rab['id']])->assertCreated();

    daftarkanRomb($this, ['rab_id' => $rab['id']])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'sudah dipakai pendaftaran'));

    expect(TravelPackage::count())->toBe(1)
        ->and(PendaftaranOpenTrip::count())->toBe(1);
});

test('paket RAB dipakai walau pemanggil tidak menyebutnya', function () {
    $rab = rabBertanggal($this);
    $paket = paketRomb(['name' => 'Paket RAB']);

    Rab::whereKey($rab['id'])->update(['travel_package_id' => $paket->id]);

    daftarkanRomb($this, ['rab_id' => $rab['id']])->assertCreated();

    expect(TravelPackage::count())->toBe(1)
        ->and((int) PendaftaranOpenTrip::sole()->travel_package_id)->toBe($paket->id);
});

test('RAB tanpa tanggal mulai ditolak, dengan menyebut apa yang kurang', function () {
    $rab = rabSiap($this);

    expect(Rab::find($rab['id'])->tanggal_mulai)->toBeNull();

    daftarkanRomb($this, ['rab_id' => $rab['id']])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'tanggal mulai'));

    expect(TravelPackage::count())->toBe(0)
        ->and(PendaftaranOpenTrip::count())->toBe(0);
});

test('tanpa paket dan tanpa RAB tetap ditolak', function () {
    daftarkanRomb($this)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('travel_package_id');

    expect(PendaftaranOpenTrip::count())->toBe(0);
});

test('tanggal keberangkatan tanpa paket ditolak', function () {
    $rab = rabBertanggal($this);
    $paket = paketRomb();
    $k = $paket->keberangkatan()->create(['tanggal_berangkat' => '2027-01-05', 'aktif' => true]);

    daftarkanRomb($this, ['rab_id' => $rab['id'], 'keberangkatan_id' => $k->id])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'tanpa paket'));

    expect(PendaftaranOpenTrip::count())->toBe(0);
});

test('RAB open trip tanpa paket ditolak tanpa meninggalkan wadah', function () {
    /*
     | Penolakan open trip terjadi SEBELUM wadahnya dibuat. Terbalik
     | urutannya, tiap percobaan yang ditolak meninggalkan satu paket kosong
     | di pemilih paket rombongan berikutnya — tidak bisa dibedakan dari
     | paket yang sungguhan.
     */
    $rab = rabBertanggal($this);
    Rab::whereKey($rab['id'])->update(['jenis' => 'open']);

    daftarkanRomb($this, ['rab_id' => $rab['id']])
        ->assertUnprocessable()
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'open trip'));

    expect(TravelPackage::count())->toBe(0);
});
