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
