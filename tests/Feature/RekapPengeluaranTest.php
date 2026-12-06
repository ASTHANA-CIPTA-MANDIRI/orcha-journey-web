<?php

use App\Models\JejakAudit;
use App\Models\Rab\Rab;
use App\Models\Rab\RabBiaya;
use App\Models\Rab\RabPemasukan;
use App\Models\Rab\RabRealisasi;
use App\Models\Rab\RabRealisasiBayar;
use App\Models\Rab\Vendor;
use App\Support\BerkasRahasia;
use App\Support\Rab\BerkasRab;
use App\Support\Rab\HitungRab;
use App\Support\Rab\RekapRab;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Rekap pengeluaran sesudah trip jalan: RAB vs tagihan vs dibayar.
 *
 * Yang dijaga di sini — dan ini seluruh gunanya fitur ini: HEMAT dan KURANG
 * BAYAR tidak boleh tertukar. Keduanya memberi "RAB − dibayar" yang sama
 * persis, tetapi yang satu untung dan yang satu utang.
 *
 * Angkanya dari Hotel Fave: RAB 8jt, cashback jadi tagihan 7jt.
 */
function kepalaRekap(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-rekap');

    return ['X-Orcha-Key' => 'kunci-uji-rekap', 'Accept' => 'application/json'];
}

function rabRekap(string $status = 'selesai', int $peserta = 11): Rab
{
    return Rab::create([
        'judul' => 'Private Trip Dieng',
        'nama_pelanggan' => 'Pak Hendra',
        'provinsi' => 'Jawa Tengah',
        'tanggal_mulai' => '2026-11-01',
        'jumlah_hari' => 3,
        'jumlah_malam' => 2,
        'jumlah_peserta' => $peserta,
        'margin_jenis' => 'persen',
        'margin_nilai' => 10,
        'status' => $status,
    ])->fresh();
}

function biayaRekap(Rab $rab, string $nama, int $harga, array $ubah = []): RabBiaya
{
    return RabBiaya::create(array_merge([
        'rab_id' => $rab->id,
        'kategori' => 'akomodasi',
        'nama' => $nama,
        'satuan' => 'rombongan',
        'harga_satuan' => $harga,
        'jumlah' => 1,
        'urutan' => 1,
    ], $ubah));
}

/* ============ YANG MEMBEDAKAN HEMAT DARI KURANG BAYAR ============ */

it('membaca cashback sebagai hemat, bukan kurang bayar', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    // Tagihan turun jadi 7jt karena cashback, dan dibayar lunas 7jt.
    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 500_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => 6_500_000]);

    $rekap = RekapRab::untuk($rab->fresh());

    expect($rekap['hemat'])->toBe(1_000_000, 'cashback 1jt masuk hemat');
    expect($rekap['kurang_bayar'])->toBe(0, 'sudah lunas ke vendor');
});

it('membaca hotel yang belum dilunasi sebagai kurang bayar, bukan hemat', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    // Tagihan tetap 8jt, baru dibayar 7jt.
    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 8_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 500_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => 6_500_000]);

    $rekap = RekapRab::untuk($rab->fresh());

    /*
     | "RAB − dibayar" pada kedua uji ini sama persis: 8jt − 7jt = 1jt.
     | Tanpa tagihan yang dicatat terpisah, hotel yang lupa dilunasi akan
     | tampil sebagai cashback satu juta — laporan menjanjikan untung yang
     | uangnya justru masih harus keluar.
     */
    expect($rekap['hemat'])->toBe(0, 'tidak ada diskon: tagihan sama dengan RAB');
    expect($rekap['kurang_bayar'])->toBe(1_000_000, 'masih utang 1jt');
});

it('baluran yang dibayar sekali tanpa DP menutup rapi', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Tiket Baluran', 10_000, ['kategori' => 'tiket', 'satuan' => 'orang']);

    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 110_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => 110_000]);

    $rekap = RekapRab::untuk($rab->fresh());

    expect($rekap['rab_total'])->toBe(110_000, '10rb x 11 orang');
    expect($rekap['hemat'])->toBe(0);
    expect($rekap['kurang_bayar'])->toBe(0);
    expect($rekap['baris'][0]['lunas'])->toBeTrue();
});

it('refund mengurangi uang keluar, bukan menambah', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 8_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => 8_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'refund', 'nominal' => 1_000_000]);

    /*
     | Nominal refund disimpan POSITIF dan arahnya dari jenisnya. Ditulis
     | sebagai angka negatif, setiap penjumlahan di seluruh laporan harus
     | ingat memeriksa tandanya — dan satu yang lupa salah tanpa berbunyi.
     */
    expect(RekapRab::untuk($rab->fresh())['dibayar_total'])->toBe(7_000_000);
});

/* ==================== BELUM DIREKAP ≠ NOL ==================== */

it('membedakan belum direkap dari tagihan nol', function () {
    $rab = rabRekap();
    $gratis = biayaRekap($rab, 'Parkir gratis', 50_000);
    $belum = biayaRekap($rab, 'Hotel Fave', 8_000_000, ['urutan' => 2]);

    // Yang satu benar-benar nol; yang satu belum diperiksa sama sekali.
    RabRealisasi::create(['rab_biaya_id' => $gratis->id, 'tagihan' => 0]);

    $rekap = RekapRab::untuk($rab->fresh());

    expect($rekap['belum_direkap'])->toBe(['Hotel Fave']);
    expect($rekap['lengkap'])->toBeFalse();
    expect(collect($rekap['baris'])->firstWhere('nama', 'Parkir gratis')['sudah_direkap'])->toBeTrue();
});

it('menghitung baris yang belum direkap sebesar RAB-nya, bukan nol', function () {
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $rekap = RekapRab::untuk($rab->fresh());

    /*
     | Dianggap nol, untung nyata akan melonjak seolah hotelnya gratis —
     | laporan setengah jadi yang terbaca seperti kabar baik, dan dipercaya
     | justru karena angkanya menyenangkan.
     */
    expect($rekap['hemat'])->toBe(0);
    expect($rekap['untung_nyata'])->toBe($rekap['untung_rencana']);
});

it('menyebut lengkap saat semua baris sudah direkap', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);

    $rekap = RekapRab::untuk($rab->fresh());

    expect($rekap['lengkap'])->toBeTrue();
    expect($rekap['belum_direkap'])->toBe([]);
});

/* ======================== UNTUNG NYATA ======================== */

it('menghitung untung nyata dari tagihan, bukan dari yang sudah dibayar', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 8_000_000]);
    // Baru DP; sisanya belum dibayar.
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 500_000]);

    $rekap = RekapRab::untuk($rab->fresh());

    /*
     | Trip yang belum melunasi hotelnya BELUM untung lebih banyak — ia cuma
     | belum mengeluarkan uangnya. Dihitung dari yang dibayar, laporan akan
     | berkata untung 7,5jt lebih besar daripada seharusnya.
     */
    expect($rekap['untung_nyata'])->toBe($rekap['untung_rencana']);
    expect($rekap['kurang_bayar'])->toBe(7_500_000);
});

it('cashback menambah untung nyata di atas untung rencana', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);

    $rekap = RekapRab::untuk($rab->fresh());

    expect($rekap['untung_nyata'] - $rekap['untung_rencana'])->toBe(1_000_000);
});

/* ========================= PER KATEGORI ========================= */

it('mengelompokkan selisih per kategori', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $tiket = biayaRekap($rab, 'Tiket Baluran', 110_000, ['kategori' => 'tiket', 'urutan' => 2]);

    RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    RabRealisasi::create(['rab_biaya_id' => $tiket->id, 'tagihan' => 110_000]);

    $kat = collect(RekapRab::untuk($rab->fresh())['per_kategori'])->keyBy('kategori');

    expect($kat['akomodasi']['hemat'])->toBe(1_000_000);
    expect($kat['tiket']['hemat'])->toBe(0);
});

/* ======================= PEMBAYARAN & BUKTI ======================= */

it('mencatat pembayaran lewat API beserta buktinya', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp',
        'nominal' => 500_000,
        'tanggal' => '2026-10-20',
        'bukti' => UploadedFile::fake()->image('transfer.jpg'),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();

    expect($bayar->jenis)->toBe('dp');
    expect($bayar->nominal)->toBe(500_000);
    expect($bayar->bukti)->not->toBeNull();
});

it('mengirim bukti sebagai alamat bertanda tangan, bukan jalur cakram', function () {
    /*
     | Bukti transfer disimpan di cakram `rahasia` — DI LUAR public. Jalur
     | mentah "/storage/bukti-bayar/x.webp" karena itu tidak menunjuk apa pun
     | yang bisa dibuka peramban, dan tautan "bukti" di layar rekap mati sejak
     | hari pertama: tidak ada galat, tidak ada 404 yang terlihat dari lemon,
     | cuma tab baru yang kosong.
     |
     | Jalur pelanggan dan jaminan sewa sudah lewat BerkasRahasia sejak awal;
     | rekap vendor satu-satunya yang terlewat.
     */
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp',
        'nominal' => 500_000,
        'tanggal' => '2026-10-20',
        'bukti' => UploadedFile::fake()->image('transfer.jpg'),
    ], kepalaRekap())->assertCreated();

    $tautan = RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0]['bukti'];

    expect($tautan)->toStartWith('http');
    expect($tautan)->toContain('berkas-rahasia');
    // Tanda tangan + kedaluwarsa: alamat yang bocor tidak berlaku selamanya.
    expect($tautan)->toContain('signature=');
    expect($tautan)->toContain('expires=');

    // Dan alamat itu memang membuka berkasnya.
    $this->get($tautan)->assertOk();
});

/* ============ PENGELUARAN TAK TERDUGA DI LUAR RAB ============ */

it('pengeluaran di luar RAB TIDAK menggeser satu angka pun di rencana', function () {
    /*
     | INI UJI YANG PALING PENTING DI BERKAS INI.
     |
     | Sebelum ada jalur ini, satu-satunya cara mencatat ban bocor adalah
     | menambahkannya ke RAB — yang menaikkan modal rencana, menggeser untung
     | rencana, dan membuat penawaran yang SUDAH DISETUJUI pelanggan terbaca
     | berbeda dari yang ditandatangani.
     |
     | Yang dibandingkan karena itu bukan satu-dua angka, melainkan SELURUH
     | keluaran HitungRab sebelum dan sesudah pengeluaran itu dicatat. Apa
     | pun yang bergeser akan berbunyi di sini, termasuk yang belum terpikir
     | saat uji ini ditulis.
     */
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $sebelum = HitungRab::ringkas($rab->fresh());

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor di Sapuangin',
        'kategori' => 'lainnya',
        'nominal' => 350_000,
        'pic' => 'Hanifah',
    ], kepalaRekap())->assertCreated();

    $sesudah = HitungRab::ringkas($rab->fresh());

    expect($sesudah)->toEqual($sebelum);
});

it('mencatat pengeluaran di luar RAB dengan RAB nol dan tagihan sebesar uangnya', function () {
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor di Sapuangin',
        'kategori' => 'lainnya',
        'nominal' => 350_000,
        'pic' => 'Hanifah',
        'catatan' => 'Dibayar tunai di bengkel, nota difoto',
    ], kepalaRekap())->assertCreated();

    $rekap = RekapRab::untuk($rab->fresh());
    $baris = collect($rekap['baris'])->firstWhere('nama', 'Ban bocor di Sapuangin');

    expect($baris)->not->toBeNull();
    expect($baris['di_luar_rab'])->toBeTrue();
    expect($baris['rab'])->toBe(0);
    expect($baris['tagihan'])->toBe(350_000);
    expect($baris['pic'])->toBe('Hanifah');
    expect($baris['catatan'])->toBe('Dibayar tunai di bengkel, nota difoto');
    // Langsung terhitung direkap: ia dicatat justru KARENA uangnya keluar.
    expect($baris['sudah_direkap'])->toBeTrue();

    /*
     | Tidak punya "hemat" sendiri: RAB-nya nol, jadi selisih per barisnya
     | akan selalu sebesar tagihannya dan terbaca sebagai pemborosan di tiap
     | baris. Yang benar menyebutnya sekali, di total.
     */
    expect($baris['hemat'])->toBeNull();
});

it('pengeluaran di luar RAB menurunkan untung nyata, bukan untung rencana', function () {
    /*
     | Pembedaan yang jadi seluruh guna fitur ini. Untung RENCANA adalah
     | angka yang dipakai menawar dan sudah disepakati — ia tidak boleh
     | bergerak. Untung NYATA bergerak, karena uangnya memang keluar.
     */
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 8_000_000]);

    $sebelum = RekapRab::untuk($rab->fresh());

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Parkir dadakan',
        'kategori' => 'transportasi',
        'nominal' => 150_000,
    ], kepalaRekap())->assertCreated();

    $sesudah = RekapRab::untuk($rab->fresh());

    expect($sesudah['rab_total'])->toBe($sebelum['rab_total']);
    expect($sesudah['untung_rencana'])->toBe($sebelum['untung_rencana']);

    // Yang bergerak: tagihan, untung nyata, hemat, dan utang ke vendor.
    expect($sesudah['tagihan_total'])->toBe($sebelum['tagihan_total'] + 150_000);
    expect($sesudah['untung_nyata'])->toBe($sebelum['untung_nyata'] - 150_000);
    expect($sesudah['hemat'])->toBe($sebelum['hemat'] - 150_000);
    expect($sesudah['kurang_bayar'])->toBe($sebelum['kurang_bayar'] + 150_000);
});

it('pengeluaran di luar RAB tidak berdiri di tabel biaya RAB', function () {
    /*
     | Tabel biaya di layar penyusun adalah RENCANA. "Ban bocor" yang berdiri
     | di sana dengan harga Rp 0 juga akan dituduh peringatan "harga masih
     | Rp 0" — peringatan yang dirancang menangkap item wajib yang lupa
     | diisi harganya, dan yang jadi tidak berguna begitu ia berbunyi untuk
     | baris yang memang seharusnya nol.
     */
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor di Sapuangin',
        'kategori' => 'lainnya',
        'nominal' => 350_000,
    ], kepalaRekap())->assertCreated();

    $r = HitungRab::ringkas($rab->fresh());

    expect(collect($r['baris'])->pluck('nama'))->not->toContain('Ban bocor di Sapuangin');
    expect($r['harga_nol'])->not->toContain('Ban bocor di Sapuangin');
});

it('menolak pengeluaran di luar RAB bernominal nol', function () {
    /*
     | Berbeda dari tagihan baris RAB — yang boleh kosong, artinya "belum
     | diperiksa". Pengeluaran tak terduga tidak punya keadaan itu.
     */
    $rab = rabRekap();

    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Entah apa',
        'kategori' => 'lainnya',
        'nominal' => 0,
    ], kepalaRekap())->assertStatus(422);

    expect(RabBiaya::count())->toBe(0);
});

it('menghapus pengeluaran di luar RAB, tetapi menolak menghapus baris RAB', function () {
    /*
     | Baris RAB yang sebenarnya dihapus lewat layar penyusun. Menghapusnya
     | dari rekap berarti mengubah penawaran dari tempat yang tidak
     | memperlihatkan akibatnya.
     */
    $rab = rabRekap();
    $rencana = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Tip porter',
        'kategori' => 'lainnya',
        'nominal' => 100_000,
    ], kepalaRekap())->assertCreated();

    $luar = RabBiaya::where('di_luar_rab', true)->firstOrFail();

    $this->delete('/api/v1/rab/'.$rab->id.'/rekap/luar/'.$rencana->id, [], kepalaRekap())
        ->assertNotFound();
    expect(RabBiaya::find($rencana->id))->not->toBeNull();

    $this->delete('/api/v1/rab/'.$rab->id.'/rekap/luar/'.$luar->id, [], kepalaRekap())
        ->assertOk();
    expect(RabBiaya::find($luar->id))->toBeNull();
});

it('biaya lain-lain ikut terbaca di rekap seperti biaya lain', function () {
    /*
     | Biaya yang ditambahkan manual dari jendela "Biaya lain-lain" bukan
     | catatan tempelan: ia baris di tbl_rab_biaya yang sama, jadi ia ikut
     | punya tagihan, PIC, pembayaran, dan ikut dihitung hemat / kurang bayar.
     |
     | Yang membedakannya dari baris tarikan master cuma kategorinya, dan
     | kategori tidak pernah dipakai menyaring rekap.
     */
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $lain = biayaRekap($rab, 'Dokumentasi drone', 750_000, ['kategori' => 'lainnya', 'urutan' => 2]);

    RabRealisasi::create([
        'rab_biaya_id' => $lain->id,
        'tagihan' => 700_000,
        'pic' => 'Hanifah',
    ]);

    $rekap = RekapRab::untuk($rab->fresh());
    $baris = collect($rekap['baris'])->firstWhere('biaya_id', $lain->id);

    expect($baris)->not->toBeNull('Biaya lain-lain hilang dari rekap.');
    expect($baris['rab'])->toBe(750_000);
    expect($baris['tagihan'])->toBe(700_000);
    expect($baris['sudah_direkap'])->toBeTrue();

    // Ikut dijumlah, bukan cuma ditampilkan.
    expect($rekap['rab_total'])->toBe(8_750_000);
    // Hotel belum direkap -> tagihannya dianggap sebesar RAB-nya.
    expect($rekap['tagihan_total'])->toBe(700_000);
    expect($rekap['hemat'])->toBe(50_000);

    // Dan ia ikut muncul di kelompoknya sendiri.
    expect(collect($rekap['per_kategori'])->pluck('kategori'))->toContain('lainnya');
});

it('menerima pembayaran tanpa bukti dan menyebutnya', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    /*
     | Pembayaran yang sudah terjadi tetap harus bisa dicatat walau fotonya
     | masih di ponsel orang lain. Yang belum punya bukti DISEBUT, jadi ia
     | tidak hilang diam-diam.
     */
    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 1_000_000,
    ], kepalaRekap())->assertCreated();

    expect(RekapRab::untuk($rab->fresh())['bayar_tanpa_bukti'])->toBe(1);
});

it('tidak mengisi tagihan dari nominal pembayaran pertama', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp', 'nominal' => 500_000,
    ], kepalaRekap())->assertCreated();

    /*
     | Mengisinya otomatis akan membuat DP Rp 500.000 terbaca sebagai
     | tagihan Rp 500.000 — lalu hotel delapan juta tampil hemat tujuh
     | setengah juta.
     */
    expect(RabRealisasi::first()->tagihan)->toBeNull();
    expect(RekapRab::untuk($rab->fresh())['belum_direkap'])->toBe(['Hotel Fave']);
});

it('mengarsipkan bukti lama saat diganti', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp', 'nominal' => 500_000,
        'bukti' => UploadedFile::fake()->image('lama.jpg'),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();
    $lama = $bayar->bukti;

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id.'/bukti', [
        'bukti' => UploadedFile::fake()->image('baru.jpg'),
    ], kepalaRekap())->assertOk();

    $bayar = $bayar->fresh();

    /*
     | Mengganti bukti pada catatan uang adalah tindakan yang paling mungkin
     | dipersoalkan belakangan, dan yang mempersoalkannya akan bertanya
     | "yang lama mana?".
     */
    expect($bayar->bukti)->not->toBe($lama);
    expect(collect($bayar->bukti_riwayat)->pluck('jalur'))->toContain($lama);
});

it('menolak nominal negatif', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    // Refund punya jenisnya sendiri; angka negatif tidak pernah sah.
    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'refund', 'nominal' => -1_000_000,
    ], kepalaRekap())->assertStatus(422)->assertJsonValidationErrors('nominal');
});

it('menyimpan tagihan dan PIC lewat API', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id, [
        'tagihan' => 7_000_000, 'pic' => 'Berto',
    ], kepalaRekap())->assertOk();

    $r = RabRealisasi::first();

    expect($r->tagihan)->toBe(7_000_000);
    expect($r->pic)->toBe('Berto');
});

it('mengosongkan tagihan mengembalikannya ke belum direkap', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);

    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id,
        ['tagihan' => null], kepalaRekap())->assertOk();

    expect(RekapRab::untuk($rab->fresh())['belum_direkap'])->toBe(['Hotel Fave']);
});

it('menolak baris biaya milik RAB lain', function () {
    $rab = rabRekap();
    $lain = rabRekap();
    $b = biayaRekap($lain, 'Hotel Fave', 8_000_000);

    $this->postJson('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id,
        ['tagihan' => 7_000_000], kepalaRekap())->assertNotFound();
});

it('menghapus pembayaran tanpa membuang berkas buktinya', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp', 'nominal' => 500_000,
        'bukti' => UploadedFile::fake()->image('bukti.jpg'),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();
    $jalur = str_replace('/storage/', '', $bayar->bukti);

    $this->deleteJson('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id, [], kepalaRekap())->assertOk();

    expect(RabRealisasiBayar::count())->toBe(0);
    // Bukti sebuah transaksi yang pernah dicatat tidak boleh hilang karena
    // satu baris salah ketik.
    Storage::disk('rahasia')->assertExists($jalur);
});

/* ========================== TUNGGAKAN ========================== */

it('menyebut trip selesai yang rekapnya belum beres', function () {
    $rab = rabRekap('selesai');
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $daftar = $this->getJson('/api/v1/rab/rekap-tunggakan', kepalaRekap())
        ->assertOk()->json('data');

    expect(collect($daftar)->pluck('kode'))->toContain($rab->fresh()->kode);
});

it('tidak menyebut trip yang rekapnya sudah lengkap', function () {
    /*
     | "Lengkap" di sini berarti tagihannya terisi SEKALIGUS lunas dan
     | berbukti. Dulu cukup tagihannya terisi — dan trip yang semua
     | tagihannya sudah dicatat tetapi hotelnya belum dilunasi justru hilang
     | dari daftar, persis pada saat uangnya paling nyata menggantung.
     */
    $rab = rabRekap('selesai');
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan',
        'nominal' => 7_000_000, 'bukti' => '/storage/bukti-bayar/a.webp']);

    $daftar = $this->getJson('/api/v1/rab/rekap-tunggakan', kepalaRekap())
        ->assertOk()->json('data');

    expect(collect($daftar)->pluck('kode'))->not->toContain($rab->fresh()->kode);
});

it('tidak menyebut trip yang belum selesai', function () {
    $rab = rabRekap('disetujui');
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    /*
     | RAB draf yang belum tentu jadi tidak boleh muncul di daftar yang
     | harus direkap — daftar tunggakan yang penuh hal yang belum terjadi
     | adalah daftar yang berhenti dibaca.
     */
    expect($this->getJson('/api/v1/rab/rekap-tunggakan', kepalaRekap())->json('data'))->toBe([]);
});

it('status selesai dikenali dan bisa disimpan', function () {
    $rab = rabRekap('disetujui');

    $this->patchJson('/api/v1/rab/'.$rab->id, ['status' => 'selesai'], kepalaRekap())->assertOk();

    expect($rab->fresh()->status)->toBe('selesai');
    expect($rab->fresh()->status_label)->toBe('Selesai');
});

it('rekap ikut terhapus saat baris biayanya dihapus', function () {
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 500_000]);

    $b->delete();

    expect(RabRealisasi::count())->toBe(0);
    expect(RabRealisasiBayar::count())->toBe(0, 'pembayaran ikut lewat cascade');
});

it('mengirim daftar kategori bersama rekapnya, supaya borang lemon tidak memanggil katalog', function () {
    /*
     | Borang "pengeluaran di luar RAB" butuh daftar kategori. Tanpa daftar
     | itu di muatan rekap, lemon harus memanggil /rab/katalog — yang
     | membawa seluruh master harga, vendor, dan destinasi — hanya untuk
     | sepuluh label pilihan.
     */
    $rab = rabRekap();

    $data = $this->getJson('/api/v1/rab/'.$rab->id.'/rekap', kepalaRekap())
        ->assertOk()->json('data');

    expect($data['kategori'])->toBeArray()
        ->and($data['kategori'])->toHaveKey('lainnya')
        ->and($data['kategori']['lainnya'])->toBe('Lain-lain')
        // Kuncinya harus kunci yang sama yang diterima tambahLuar().
        ->and(array_keys($data['kategori']))->toEqual(array_keys(config('orcha.rab.kategori')));
});

it('pengeluaran di luar RAB tidak berpenjelasan "Rp 0 ×", dan kategorinya menghitungnya', function () {
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor di Sapuangin', 'kategori' => 'lainnya', 'nominal' => 350_000,
    ], kepalaRekap())->assertCreated();

    $r = RekapRab::untuk($rab->fresh());
    $luar = collect($r['baris'])->firstWhere('di_luar_rab', true);

    /*
     | "Rp 0 × 1 rombongan" berdiri tepat di sebelah tagihan Rp 350.000 dan
     | terbaca sebagai baris yang lupa diisi harganya — kelalaian, bukan ban
     | bocor.
     */
    expect($luar['penjelasan'])->not->toContain('Rp 0')
        ->and($luar['penjelasan'])->toBe('dicatat setelah trip jalan');

    // Dan kategorinya menyebut berapa barisnya yang di luar RAB, supaya
    // "selisih MERAH Rp 350.000" di tabel kategori punya sebab yang terbaca.
    $lainnya = collect($r['per_kategori'])->firstWhere('kategori', 'lainnya');
    $akomodasi = collect($r['per_kategori'])->firstWhere('kategori', 'akomodasi');

    expect($lainnya['di_luar_rab'])->toBe(1)
        ->and($akomodasi['di_luar_rab'])->toBe(0);
});

/* --- pengeluaran luar RAB: pembayaran & kwitansinya sekalian --- */

it('mencatat pembayaran beserta kwitansinya dalam satu langkah', function () {
    /*
     | Uang tak terduga hampir selalu SUDAH keluar saat dicatat — sering
     | tunai, sering dari kantong orang. Memaksa dua langkah membuat langkah
     | kedua terlupa, dan barisnya menggantung sebagai kurang bayar pada uang
     | yang sebenarnya sudah lunas di tempat.
     */
    $rab = rabRekap();

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor di Sapuangin',
        'kategori' => 'lainnya',
        'nominal' => 350_000,
        'bayar_jenis' => 'pelunasan',
        'bayar_nominal' => 350_000,
        'bayar_tanggal' => '2026-11-03',
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();

    expect($bayar)->not->toBeNull()
        ->and($bayar->jenis)->toBe('pelunasan')
        ->and($bayar->nominal)->toBe(350_000)
        ->and($bayar->tanggal->toDateString())->toBe('2026-11-03')
        ->and($bayar->bukti)->not->toBeNull();

    $r = RekapRab::untuk($rab->fresh());
    $luar = collect($r['baris'])->firstWhere('di_luar_rab', true);

    // Dan barisnya langsung LUNAS, bukan menggantung kurang bayar.
    expect($luar['dibayar'])->toBe(350_000)
        ->and($luar['kurang_bayar'])->toBe(0)
        ->and($luar['lunas'])->toBeTrue()
        ->and($r['kurang_bayar'])->toBe(0);
});

it('mencatat DP yang baru sebagian, sisanya tetap terbaca sebagai kurang bayar', function () {
    $rab = rabRekap();

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Sewa perahu dadakan',
        'kategori' => 'transportasi',
        'nominal' => 1_000_000,
        'bayar_jenis' => 'dp',
        'bayar_nominal' => 400_000,
    ], kepalaRekap())->assertCreated();

    $r = RekapRab::untuk($rab->fresh());
    $luar = collect($r['baris'])->firstWhere('di_luar_rab', true);

    expect($luar['dibayar'])->toBe(400_000)
        ->and($luar['kurang_bayar'])->toBe(600_000)
        ->and($luar['lunas'])->toBeFalse()
        // Bukti boleh menyusul — yang belum berbukti DISEBUT, bukan ditolak.
        ->and($r['bayar_tanpa_bukti'])->toBe(1);
});

it('pembayaran boleh tanpa kwitansi, tetapi kwitansi tidak boleh tanpa pembayaran', function () {
    $rab = rabRekap();

    // Tanpa kwitansi: diterima. Fotonya mungkin masih di ponsel orang lain.
    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Parkir dadakan', 'kategori' => 'lainnya', 'nominal' => 50_000,
        'bayar_jenis' => 'pelunasan', 'bayar_nominal' => 50_000,
    ], kepalaRekap())->assertCreated();

    /*
     | Sebaliknya ditolak: selembar bukti tanpa pembayaran yang dibuktikannya
     | tidak punya tempat tinggal, dan tidak akan pernah terlihat lagi di
     | layar mana pun.
     */
    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Tip porter', 'kategori' => 'lainnya', 'nominal' => 50_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertStatus(422)->assertJsonValidationErrors('bayar_nominal');
});

it('menolak refund sebagai pembayaran pertama sebuah pengeluaran', function () {
    /*
     | Uang yang baru saja keluar tidak bisa sekaligus kembali. Kalau
     | vendornya mengembalikan sebagian, itu peristiwa KEDUA — dicatat lewat
     | panel bayar barisnya, bukan saat pengeluarannya lahir.
     */
    $rab = rabRekap();

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor', 'kategori' => 'lainnya', 'nominal' => 350_000,
        'bayar_jenis' => 'refund', 'bayar_nominal' => 350_000,
    ], kepalaRekap())->assertStatus(422)->assertJsonValidationErrors('bayar_jenis');

    expect(RabRealisasiBayar::count())->toBe(0);
});

it('pengeluaran berikut pembayarannya TETAP tidak menggeser satu angka pun di rencana', function () {
    // Penjaga yang sama seperti tanpa pembayaran — sekarang dengan uang yang
    // benar-benar berpindah, jalur yang paling mungkin menyentuh rencana.
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $sebelum = HitungRab::ringkas($rab->fresh());

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ban bocor', 'kategori' => 'lainnya', 'nominal' => 350_000,
        'bayar_jenis' => 'pelunasan', 'bayar_nominal' => 350_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertCreated();

    expect(HitungRab::ringkas($rab->fresh()))->toEqual($sebelum);
});

/* ============== BEBERAPA LEMBAR BUKTI UNTUK SATU PEMBAYARAN ============== */

/*
 | Satu kali uang keluar sering punya lebih dari selembar kertas: kwitansi
 | vendor, nota, dan bukti transfer bank — atau satu kwitansi yang difoto dua
 | halaman. Sebelum ini slotnya satu, jadi lembar kedua hanya bisa masuk lewat
 | "Ganti bukti", yang MENGARSIPKAN lembar pertama: berkasnya tetap di cakram,
 | tetapi hilang dari layar, dan itu terbaca persis seperti bukti hilang.
 */

it('menempelkan beberapa lembar bukti pada satu pembayaran', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
        'bukti_lain' => [
            UploadedFile::fake()->image('nota.jpg'),
            UploadedFile::fake()->image('transfer.jpg'),
        ],
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();

    expect($bayar->semua_bukti)->toHaveCount(3)
        ->and($bayar->bukti_lain)->toHaveCount(2)
        // Tidak ada yang diarsipkan: menambah lembar BUKAN mengganti.
        ->and($bayar->bukti_riwayat)->toBeNull();

    $p = RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0];

    expect($p['bukti_jumlah'])->toBe(3)
        ->and($p['bukti_diganti'])->toBe(0)
        ->and($p['bukti_lain'])->toHaveCount(2)
        // Tautannya BERTANDA TANGAN, sama seperti lembar utama — jalur
        // mentahnya menunjuk cakram rahasia yang tidak bisa dibuka peramban.
        ->and($p['bukti_lain'][0]['tautan'])->toContain('signature=')
        ->and($p['bukti_lain'][0]['urutan'])->toBe(2);
});

it('memakai lembar pertama sebagai bukti utama kalau slotnya masih kosong', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    // Hanya bukti_lain yang dikirim, tanpa 'bukti'.
    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp', 'nominal' => 500_000,
        'bukti_lain' => [UploadedFile::fake()->image('satu.jpg')],
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();

    /*
     | Pembayaran berbukti satu lembar harus tersimpan PERSIS seperti sebelum
     | kolom bukti_lain ada. Kalau lembar tunggal mendarat di daftar tambahan
     | sementara slot utamanya kosong, setiap pembacaan `bukti` di seluruh
     | laporan — termasuk hitungan "bayar tanpa bukti" — berubah artinya.
     */
    expect($bayar->bukti)->not->toBeNull()
        ->and($bayar->bukti_lain)->toBeNull()
        ->and(RekapRab::untuk($rab->fresh())['bayar_tanpa_bukti'])->toBe(0);
});

it('menambahkan lembar pada pembayaran lama tanpa mengarsipkan yang sudah ada', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp', 'nominal' => 500_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();
    $utama = $bayar->bukti;

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id.'/lampiran', [
        'bukti_lain' => [UploadedFile::fake()->image('nota.jpg')],
    ], kepalaRekap())->assertCreated();

    $bayar = $bayar->fresh();

    // Inilah seluruh guna jalur ini: lembar utamanya TIDAK bergeser dan tidak
    // masuk riwayat, sehingga tidak ada bukti yang menghilang dari layar.
    expect($bayar->bukti)->toBe($utama)
        ->and($bayar->semua_bukti)->toHaveCount(2)
        ->and(RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0]['bukti_diganti'])->toBe(0);
});

it('melepas satu lembar tanpa membuang berkasnya dari cakram', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
        'bukti_lain' => [UploadedFile::fake()->image('nota.jpg')],
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();
    $nota = $bayar->bukti_lain[0];

    $this->deleteJson('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id.'/lampiran',
        ['jalur' => $nota], kepalaRekap())->assertOk();

    $bayar = $bayar->fresh();

    expect($bayar->bukti_lain)->toBeNull()
        ->and(collect($bayar->bukti_riwayat)->pluck('jalur'))->toContain($nota);

    // Berkasnya tetap ada, sama seperti saat pembayarannya dihapus.
    Storage::disk('rahasia')->assertExists(str_replace('/storage/', '', $nota));

    /*
     | Dan hitungan "pernah diganti n×" TIDAK naik. Angka itu dipakai saat
     | catatan uang dipersoalkan — melepas lampiran yang salah foto bukan
     | penggantian bukti, dan menaikkannya membuat pembayaran yang bersih
     | terbaca seperti pernah diutak-atik.
     */
    expect(RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0]['bukti_diganti'])->toBe(0);
});

it('menaikkan lembar berikutnya saat lembar utama yang dilepas', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => UploadedFile::fake()->image('salah.jpg'),
        'bukti_lain' => [UploadedFile::fake()->image('benar.jpg')],
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();
    $nota = $bayar->bukti_lain[0];

    $this->deleteJson('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id.'/lampiran',
        ['jalur' => $bayar->bukti], kepalaRekap())->assertOk();

    $bayar = $bayar->fresh();

    /*
     | Pembayaran yang masih punya kertas tidak boleh terbaca sebagai "belum
     | ada bukti" — itu angka yang dibaca sebagai "tidak bisa
     | dipertanggungjawabkan saat ditanya".
     */
    expect($bayar->bukti)->toBe($nota)
        ->and($bayar->bukti_lain)->toBeNull()
        ->and(RekapRab::untuk($rab->fresh())['bayar_tanpa_bukti'])->toBe(0);
});

it('menolak melepas jalur yang bukan lembar pembayaran itu', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'dp', 'nominal' => 500_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();

    // Jalur asing — termasuk yang mencoba keluar dari foldernya.
    $this->deleteJson('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id.'/lampiran',
        ['jalur' => '/storage/bukti-bayar/../../.env'], kepalaRekap())->assertNotFound();

    expect($bayar->fresh()->bukti)->not->toBeNull()
        ->and($bayar->fresh()->bukti_riwayat)->toBeNull();
});

it('menolak lembar yang melewati batas satu pembayaran', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    /*
     | Yang dijaga batas ini bukan kerapian melainkan unggahannya: lima gambar
     | 4 MB sudah 20 MB dalam satu permintaan, dan hosting memutusnya tanpa
     | pesan yang bisa dibaca admin.
     */
    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => UploadedFile::fake()->image('1.jpg'),
        'bukti_lain' => collect(range(2, 6))
            ->map(fn ($n) => UploadedFile::fake()->image($n.'.jpg'))->all(),
    ], array_merge(kepalaRekap(), ['Accept' => 'application/json']))
        ->assertStatus(422)->assertJsonValidationErrors('bukti_lain');

    expect(RabRealisasiBayar::count())->toBe(0);
});

it('menghitung sisa tempat dari lembar yang sudah menempel', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => UploadedFile::fake()->image('1.jpg'),
        'bukti_lain' => collect(range(2, 5))
            ->map(fn ($n) => UploadedFile::fake()->image($n.'.jpg'))->all(),
    ], kepalaRekap())->assertCreated();

    $bayar = RabRealisasiBayar::first();

    // Sudah lima lembar: jalur lampiran harus menolak, bukan menyimpan
    // diam-diam lembar keenam.
    $this->post('/api/v1/rab/'.$rab->id.'/rekap/bayar/'.$bayar->id.'/lampiran', [
        'bukti_lain' => [UploadedFile::fake()->image('6.jpg')],
    ], array_merge(kepalaRekap(), ['Accept' => 'application/json']))
        ->assertStatus(422)->assertJsonValidationErrors('bukti_lain');

    expect($bayar->fresh()->semua_bukti)->toHaveCount(5);
});

it('mencatat pengeluaran luar RAB dengan beberapa lembar kwitansi sekali jalan', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ganti ban bocor', 'kategori' => 'lainnya', 'nominal' => 350_000,
        'bayar_jenis' => 'pelunasan', 'bayar_nominal' => 350_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
        'bukti_lain' => [UploadedFile::fake()->image('nota-bengkel.jpg')],
    ], kepalaRekap())->assertCreated();

    expect(RabRealisasiBayar::first()->semua_bukti)->toHaveCount(2);
});

it('menolak lembar kwitansi tambahan tanpa pembayaran yang dibuktikannya', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();

    /*
     | Aturannya sama dengan kwitansi tunggal: pembayaran boleh tanpa bukti,
     | bukti tidak boleh tanpa pembayaran. Selembar kertas tanpa pembayaran
     | yang dibuktikannya tidak punya tempat tinggal di layar mana pun.
     */
    $this->post('/api/v1/rab/'.$rab->id.'/rekap/luar', [
        'nama' => 'Ganti ban bocor', 'kategori' => 'lainnya', 'nominal' => 350_000,
        'bukti_lain' => [UploadedFile::fake()->image('nota-bengkel.jpg')],
    ], array_merge(kepalaRekap(), ['Accept' => 'application/json']))
        ->assertStatus(422)->assertJsonValidationErrors('bayar_nominal');

    expect(RabBiaya::count())->toBe(0);
});

/* ===================== UNDUH LEMBAR BUKTI ===================== */

it('mengirim alamat unduh terpisah yang ikut ditandatangani', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000, 'tanggal' => '2026-11-02',
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
        'bukti_lain' => [UploadedFile::fake()->image('nota.jpg')],
    ], kepalaRekap())->assertCreated();

    $p = RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0];

    /*
     | Alamat unduhnya DITANDATANGANI sendiri, bukan alamat biasa yang
     | ditempeli "?unduh=1" di lemon: tanda tangannya menutupi seluruh query,
     | jadi parameter yang ditambahkan sesudahnya justru membatalkannya — dan
     | gejalanya 403, bukan "unduhan gagal".
     */
    expect($p['bukti_unduh'])->toContain('unduh=1')->toContain('signature=')
        ->and($p['bukti_lain'][0]['unduh'])->toContain('unduh=1')->toContain('signature=');

    // Namanya memberi tahu ini bukti apa; nama tersimpannya UUID yang
    // sebulan kemudian tidak berarti apa pun.
    expect(urldecode($p['bukti_unduh']))->toContain('bukti-pelunasan-2026-11-02-lembar-1.webp');
});

it('mengunduh berkasnya sebagai lampiran, bukan menampilkannya', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000, 'tanggal' => '2026-11-02',
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertCreated();

    $p = RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0];

    // Alamat biasa MENAMPILKAN — itu yang dipakai pratinjau dan kaca
    // pembesar di lemon; sekali ia berubah jadi unduhan, mengklik
    // pratinjaunya memenuhi folder unduhan admin tanpa ada yang meminta.
    $lihat = $this->get($p['bukti'])->assertOk();

    expect($lihat->headers->get('content-disposition'))->toStartWith('inline;');

    $this->get($p['bukti_unduh'])->assertOk()
        ->assertDownload('bukti-pelunasan-2026-11-02-lembar-1.webp');
});

it('menolak alamat unduh yang parameternya ditempel sesudah ditandatangani', function () {
    Storage::fake('rahasia');
    $rab = rabRekap();
    $b = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->post('/api/v1/rab/'.$rab->id.'/rekap/biaya/'.$b->id.'/bayar', [
        'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
    ], kepalaRekap())->assertCreated();

    $p = RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0];

    // Inilah sebabnya alamat unduhnya dikirim terpisah dari sini, bukan
    // dirakit di lemon.
    $this->get($p['bukti'].'&unduh=1')->assertForbidden();
});

/* ================ SIMPAN BANYAK BARIS SEKALI JALAN ================ */

it('menyimpan tagihan banyak baris dalam satu permintaan', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $bus = biayaRekap($rab, 'Bus Pariwisata', 3_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya-massal", ['baris' => [
            ['biaya_id' => $hotel->id, 'tagihan' => 7_000_000, 'pic' => 'Berto'],
            ['biaya_id' => $bus->id, 'tagihan' => 3_200_000, 'catatan' => 'naik karena tol'],
        ]])
        ->assertOk()
        ->assertJsonPath('pesan', '2 baris disimpan.');

    expect(RabRealisasi::where('rab_biaya_id', $hotel->id)->first()->tagihan)->toBe(7_000_000)
        ->and(RabRealisasi::where('rab_biaya_id', $bus->id)->first()->catatan)->toBe('naik karena tol');
});

it('menolak seluruh kiriman kalau satu barisnya bukan milik RAB ini', function () {
    /*
     | Melewati diam-diam baris asing membuat "2 baris disimpan" berkata
     | benar untuk pekerjaan yang separuhnya hilang — dan yang hilang adalah
     | angka yang menentukan untung.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $lain = biayaRekap(rabRekap(), 'Hotel RAB lain', 5_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya-massal", ['baris' => [
            ['biaya_id' => $hotel->id, 'tagihan' => 7_000_000],
            ['biaya_id' => $lain->id, 'tagihan' => 1],
        ]])
        ->assertNotFound();

    // Tidak satu pun tersimpan: pemeriksaannya selesai sebelum penyimpanan.
    expect(RabRealisasi::where('rab_biaya_id', $hotel->id)->exists())->toBeFalse();
});

it('mengosongkan tagihan lewat jalur massal mengembalikan baris ke belum direkap', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya-massal", ['baris' => [
            ['biaya_id' => $hotel->id, 'tagihan' => null],
        ]])->assertOk();

    expect(RabRealisasi::where('rab_biaya_id', $hotel->id)->first()->tagihan)->toBeNull();
});

/* ================ MENGUBAH YANG SUDAH TERCATAT ================ */

it('mengubah nominal pembayaran tanpa menyentuh buktinya', function () {
    /*
     | Sebelum jalur ini ada, satu digit salah ketik hanya bisa diperbaiki
     | dengan menghapus pembayarannya — dan buktinya ikut lepas, jadi seluruh
     | kwitansinya harus diunggah ulang. Yang terjadi di lapangan: angkanya
     | dibiarkan salah.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $realisasi = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    $bayar = RabRealisasiBayar::create([
        'realisasi_id' => $realisasi->id, 'jenis' => 'dp',
        'nominal' => 5_000_000, 'tanggal' => '2026-11-02',
        'bukti' => '/storage/bukti-bayar/a.webp',
    ]);

    $this->withHeaders(kepalaRekap())
        ->patchJson("/api/v1/rab/{$rab->id}/rekap/bayar/{$bayar->id}", [
            'jenis' => 'pelunasan', 'nominal' => 7_000_000, 'catatan' => 'salah ketik',
        ])->assertOk();

    $bayar->refresh();
    expect($bayar->nominal)->toBe(7_000_000)
        ->and($bayar->jenis)->toBe('pelunasan')
        ->and($bayar->catatan)->toBe('salah ketik')
        // Buktinya tidak ikut diarsipkan: mengganti lembar punya jalur
        // sendiri, dan menumpangkannya di sini membuat "perbaiki nominal"
        // diam-diam juga berarti "arsipkan bukti".
        ->and($bayar->bukti)->toBe('/storage/bukti-bayar/a.webp')
        ->and($bayar->bukti_riwayat)->toBeEmpty();
});

it('menolak mengubah pembayaran milik RAB lain', function () {
    $rab = rabRekap();
    $lain = rabRekap();
    $biaya = biayaRekap($lain, 'Hotel RAB lain', 5_000_000);
    $realisasi = RabRealisasi::create(['rab_biaya_id' => $biaya->id, 'tagihan' => 5_000_000]);
    $bayar = RabRealisasiBayar::create([
        'realisasi_id' => $realisasi->id, 'jenis' => 'dp', 'nominal' => 1_000_000,
    ]);

    $this->withHeaders(kepalaRekap())
        ->patchJson("/api/v1/rab/{$rab->id}/rekap/bayar/{$bayar->id}", [
            'jenis' => 'dp', 'nominal' => 999,
        ])->assertNotFound();

    expect($bayar->fresh()->nominal)->toBe(1_000_000);
});

it('mengubah pengeluaran luar RAB menggeser tagihan, bukan modal rencana', function () {
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/luar", [
            'nama' => 'Ban bocor', 'kategori' => 'lainnya', 'nominal' => 350_000,
        ])->assertCreated();

    $luar = RabBiaya::where('di_luar_rab', true)->firstOrFail();

    $this->withHeaders(kepalaRekap())
        ->patchJson("/api/v1/rab/{$rab->id}/rekap/luar/{$luar->id}", [
            'nama' => 'Ban bocor + tambal', 'kategori' => 'transportasi', 'nominal' => 420_000,
        ])->assertOk();

    $luar->refresh();
    expect($luar->nama)->toBe('Ban bocor + tambal')
        ->and($luar->kategori)->toBe('transportasi')
        // Harga satuannya TETAP nol: itu yang menjaga modal rencana tidak
        // bergeser sedikit pun oleh pengeluaran yang tak pernah ada di RAB.
        ->and((int) $luar->harga_satuan)->toBe(0)
        ->and(RabRealisasi::where('rab_biaya_id', $luar->id)->first()->tagihan)->toBe(420_000);

    $rekap = RekapRab::untuk($rab->fresh());
    expect($rekap['rab_total'])->toBe(8_000_000);
});

it('menolak mengubah baris RAB biasa lewat jalur pengeluaran luar RAB', function () {
    /*
     | Baris RAB yang sebenarnya diubah di layar penyusun. Mengubahnya dari
     | rekap berarti menggeser penawaran yang sudah ditandatangani pelanggan
     | dari tempat yang tidak memperlihatkan akibatnya.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->patchJson("/api/v1/rab/{$rab->id}/rekap/luar/{$hotel->id}", [
            'nama' => 'Hotel yang diam-diam diubah', 'kategori' => 'akomodasi', 'nominal' => 1,
        ])->assertNotFound();

    expect($hotel->fresh()->nama)->toBe('Hotel Fave');
});

/* ================ PER VENDOR & CETAKANNYA ================ */

it('menjumlahkan utang per vendor, bukan cuma per kategori', function () {
    /*
     | Per kategori menjawab "uangnya habis ke mana"; itu pertanyaan laporan.
     | Pertanyaan hariannya lain: "siapa yang belum dilunasi". Vendor yang
     | sama bisa muncul di dua kategori, dan selama rekapnya hanya per
     | kategori, utang ke satu orang tidak pernah berdiri sebagai satu angka.
     */
    $rab = rabRekap();
    $vendor = Vendor::create(['nama' => 'PO Sumber Alam', 'jenis' => 'transportasi']);

    $bus = biayaRekap($rab, 'Bus besar', 5_000_000, ['vendor_id' => $vendor->id, 'kategori' => 'transportasi']);
    $elf = biayaRekap($rab, 'Elf tambahan', 2_000_000, ['vendor_id' => $vendor->id, 'kategori' => 'lainnya']);
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    foreach ([[$bus, 5_000_000, 3_000_000], [$elf, 2_000_000, 0], [$hotel, 8_000_000, 8_000_000]] as [$b, $tagihan, $bayar]) {
        $r = RabRealisasi::create(['rab_biaya_id' => $b->id, 'tagihan' => $tagihan]);

        if ($bayar > 0) {
            RabRealisasiBayar::create([
                'realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => $bayar,
            ]);
        }
    }

    $vendorRekap = collect(RekapRab::untuk($rab->fresh())['per_vendor']);
    $po = $vendorRekap->firstWhere('vendor', 'PO Sumber Alam');

    expect($po['tagihan'])->toBe(7_000_000)
        ->and($po['dibayar'])->toBe(3_000_000)
        ->and($po['kurang_bayar'])->toBe(4_000_000)
        ->and($po['jumlah_baris'])->toBe(2)
        ->and($po['lunas'])->toBeFalse()
        // Yang utangnya paling besar berdiri paling atas: daftar menurut
        // abjad cuma indeks, bukan urutan kerja.
        ->and($vendorRekap->first()['vendor'])->toBe('PO Sumber Alam')
        ->and($vendorRekap->firstWhere('label', 'Tanpa vendor')['lunas'])->toBeTrue();
});

it('mencetak rekap pengeluaran sebagai dokumen tersendiri, bukan RAB rencana', function () {
    /*
     | Yang dibawa ke rapat keuangan adalah realisasi. Selama satu-satunya
     | cetakan adalah RAB internal, angka RENCANA yang dibacakan sebagai
     | realisasi — dan selisihnya adalah uang.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $realisasi = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create([
        'realisasi_id' => $realisasi->id, 'jenis' => 'dp', 'nominal' => 5_000_000,
    ]);

    [$view, $data] = BerkasRab::bahan($rab->fresh(), 'rekap');
    $html = view($view, $data)->render();

    expect($view)->toBe('pdf.rab-rekap')
        ->and($html)->toContain('REKAP PENGELUARAN')
        ->and($html)->toContain('Rp 7.000.000')
        ->and($html)->toContain('Rp 5.000.000')
        ->and($html)->toContain('KURANG Rp 2.000.000')
        // Dokumen internal: tandanya ikut tercetak supaya tidak terkirim ke
        // pelanggan karena salah pilih lampiran.
        ->and($html)->toContain('DOKUMEN INTERNAL')
        // Rekap per vendor ikut tercetak: itu halaman yang dibawa saat
        // menagih dan membayar, bukan rekap per kategori.
        ->and($html)->toContain('siapa yang masih harus dibayar');
});

it('melayani jenis=rekap di jalur pdf yang sama', function () {
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $balasan = $this->withHeaders(kepalaRekap())->get("/api/v1/rab/{$rab->id}/pdf?jenis=rekap");

    $balasan->assertOk()->assertHeader('content-type', 'application/pdf');
    expect($balasan->headers->get('content-disposition'))->toContain('rekap-pengeluaran');
});

/* ================ KWITANSI BERUPA PDF ================ */

it('menerima kwitansi PDF dan menyimpannya apa adanya', function () {
    /*
     | Vendor besar — hotel berjaringan, bus PO — mengirim invoice sebagai
     | PDF. Ditolak dengan "harus berupa gambar", yang terjadi kemudian:
     | admin memotret layar laptopnya sendiri, dan yang tersimpan sebagai
     | bukti adalah foto miring sebuah monitor.
     */
    Storage::fake('rahasia');

    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->post("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}/bayar", [
            'jenis' => 'pelunasan', 'nominal' => 7_000_000,
            'bukti' => UploadedFile::fake()->create('invoice.pdf', 120, 'application/pdf'),
        ])->assertCreated();

    $bayar = RabRealisasiBayar::firstOrFail();

    // Bukan .webp: kwitansi PDF yang dinamai .webp adalah berkas yang tidak
    // mau dibuka aplikasi mana pun di komputer admin.
    expect($bayar->bukti)->toEndWith('.pdf');
    Storage::disk('rahasia')->assertExists(BerkasRahasia::relatif($bayar->bukti));
});

it('menyebut jenis tiap lembar supaya lemon tidak menebaknya dari alamat', function () {
    /*
     | Alamat bertanda tangan tidak berakhiran nama berkas, jadi tebakan
     | apa pun di lemon salah — dan <img> yang menunjuk PDF cuma
     | menghasilkan ikon gambar rusak.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $realisasi = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    $bayar = RabRealisasiBayar::create([
        'realisasi_id' => $realisasi->id, 'jenis' => 'pelunasan', 'nominal' => 7_000_000,
        'bukti' => '/storage/bukti-bayar/a.webp',
        'bukti_lain' => ['/storage/bukti-bayar/invoice.pdf'],
    ]);

    $p = RekapRab::untuk($rab->fresh())['baris'][0]['bayar'][0];

    expect($p['bukti_jenis'])->toBe('gambar')
        ->and($p['bukti_lain'][0]['jenis'])->toBe('pdf')
        // Akhiran nama unduhannya ikut lembar ITU, bukan lembar utama.
        ->and($p['bukti_lain'][0]['unduh'])->toContain('.pdf');
});

it('tetap menolak berkas yang bukan gambar maupun PDF', function () {
    Storage::fake('rahasia');

    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->post("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}/bayar", [
            'jenis' => 'pelunasan', 'nominal' => 7_000_000,
            'bukti' => UploadedFile::fake()->create('rekap.xlsx', 50),
        ])->assertStatus(422);
});

it('menyebut siapa yang mengisi tagihan dan kapan', function () {
    /*
     | Pembayaran sudah punya "oleh" sejak awal; angka TAGIHAN — yang justru
     | menentukan untung nyata — tidak pernah menyebut siapa pun. Saat
     | angkanya dipersoalkan berminggu kemudian, tidak ada yang bisa ditanya.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}", ['tagihan' => 7_000_000])
        ->assertOk();

    $baris = RekapRab::untuk($rab->fresh())['baris'][0];

    expect($baris['oleh'])->not->toBeNull()
        ->and($baris['diperbarui_teks'])->not->toBeNull();
});

/* ================ PEMASUKAN LAIN: FEE, KOMISI, CASHBACK ================ */

it('mencatat fee vendor sebagai pemasukan, bukan sebagai potongan tagihan', function () {
    /*
     | Fee booking 300rb dari kolam renang. Godaannya menurunkan tagihan
     | vendor sebesar itu — angkanya jadi benar, tetapi tagihan di layar
     | lalu tidak sama lagi dengan angka di invoice, dan selisih itulah yang
     | paling menyulitkan saat catatannya dipersoalkan berbulan kemudian.
     */
    $rab = rabRekap();
    $kolam = biayaRekap($rab, 'BJ Pool', 2_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $kolam->id, 'tagihan' => 2_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan', 'nominal' => 2_000_000]);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/pemasukan", [
            'nama' => 'Fee booking BJ Pool', 'nominal' => 300_000, 'tanggal' => '2026-11-03',
        ])->assertCreated();

    $rekap = RekapRab::untuk($rab->fresh());
    $baris = $rekap['baris'][0];

    expect($rekap['pemasukan_total'])->toBe(300_000)
        // Tagihan vendor TIDAK tersentuh: invoice tetap tercatat apa adanya.
        ->and($baris['tagihan'])->toBe(2_000_000)
        ->and($baris['dibayar'])->toBe(2_000_000)
        // Dan barisnya tetap LUNAS. Dicatat sebagai refund, baris ini akan
        // berteriak "kurang Rp 300.000" pada vendor yang justru memberi
        // kita uang.
        ->and($baris['lunas'])->toBeTrue()
        ->and($baris['kurang_bayar'])->toBe(0);
});

it('pemasukan lain menaikkan untung nyata tanpa menyentuh hemat atau penawaran', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 8_000_000]);

    $sebelum = RekapRab::untuk($rab->fresh());

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/pemasukan", [
            'nama' => 'Komisi resto', 'nominal' => 500_000,
        ])->assertCreated();

    $sesudah = RekapRab::untuk($rab->fresh());

    expect($sesudah['untung_nyata'])->toBe($sebelum['untung_nyata'] + 500_000)
        /*
         | Yang TIDAK boleh bergerak. "Hemat" berarti vendor menagih lebih
         | murah daripada rencana — bukan kita menerima uang; dan harga jual
         | serta untung rencana adalah isi penawaran yang sudah
         | ditandatangani pelanggan.
         */
        ->and($sesudah['hemat'])->toBe($sebelum['hemat'])
        ->and($sesudah['rab_total'])->toBe($sebelum['rab_total'])
        ->and($sesudah['harga_jual'])->toBe($sebelum['harga_jual'])
        ->and($sesudah['untung_rencana'])->toBe($sebelum['untung_rencana'])
        ->and($sesudah['tagihan_total'])->toBe($sebelum['tagihan_total'])
        ->and($sesudah['kurang_bayar'])->toBe($sebelum['kurang_bayar']);
});

it('menerima fee dari pihak yang tidak punya baris di RAB sama sekali', function () {
    /*
     | Justru ini sebabnya jalur ini ada: resto yang memberi komisi padahal
     | makan siangnya bukan baris tersendiri. Tidak ada tagihan yang bisa
     | diturunkan, jadi sebelum ini uangnya hilang dari laporan.
     */
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/pemasukan", [
            'nama' => 'Komisi Resto Pawon', 'nominal' => 150_000,
        ])->assertCreated();

    expect(RabPemasukan::where('rab_id', $rab->id)->first()->vendor_id)->toBeNull();
});

it('menyimpan bukti terima berlembar-lembar di cakram rahasia', function () {
    Storage::fake('rahasia');

    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())
        ->post("/api/v1/rab/{$rab->id}/rekap/pemasukan", [
            'nama' => 'Fee booking BJ Pool', 'nominal' => 300_000,
            'bukti' => UploadedFile::fake()->image('kwitansi.jpg'),
            'bukti_lain' => [UploadedFile::fake()->create('invoice.pdf', 80, 'application/pdf')],
        ])->assertCreated();

    $p = RabPemasukan::firstOrFail();

    expect($p->semua_bukti)->toHaveCount(2)
        ->and($p->bukti_lain[0])->toEndWith('.pdf');

    $muatan = RekapRab::untuk($rab->fresh())['pemasukan'][0];
    expect($muatan['bukti_jumlah'])->toBe(2)
        ->and($muatan['bukti_lain'][0]['jenis'])->toBe('pdf')
        // Alamatnya bertanda tangan: kwitansi fee memuat nama dan nominal.
        ->and($muatan['bukti'])->toContain('signature');
});

it('mengubah pemasukan menambah lembar, tidak membuang yang lama', function () {
    Storage::fake('rahasia');

    $rab = rabRekap();
    $p = RabPemasukan::create([
        'rab_id' => $rab->id, 'nama' => 'Fee booking', 'nominal' => 300_000,
        'bukti' => '/storage/bukti-bayar/a.webp',
    ]);

    $this->withHeaders(kepalaRekap())
        ->post("/api/v1/rab/{$rab->id}/rekap/pemasukan/{$p->id}", [
            '_method' => 'PATCH', 'nama' => 'Fee booking BJ Pool', 'nominal' => 350_000,
            'bukti_lain' => [UploadedFile::fake()->image('nota.jpg')],
        ])->assertOk();

    $p->refresh();
    expect($p->nama)->toBe('Fee booking BJ Pool')
        ->and($p->nominal)->toBe(350_000)
        // Lembar lama tetap jadi lembar utama.
        ->and($p->bukti)->toBe('/storage/bukti-bayar/a.webp')
        ->and($p->semua_bukti)->toHaveCount(2);
});

it('menolak pemasukan milik RAB lain', function () {
    $rab = rabRekap();
    $p = RabPemasukan::create([
        'rab_id' => rabRekap()->id, 'nama' => 'Fee RAB lain', 'nominal' => 100_000,
    ]);

    $this->withHeaders(kepalaRekap())
        ->deleteJson("/api/v1/rab/{$rab->id}/rekap/pemasukan/{$p->id}")
        ->assertNotFound();

    expect(RabPemasukan::find($p->id))->not->toBeNull();
});

it('melepas satu lembar bukti pemasukan tanpa menghapus berkasnya', function () {
    $rab = rabRekap();
    $p = RabPemasukan::create([
        'rab_id' => $rab->id, 'nama' => 'Fee booking', 'nominal' => 300_000,
        'bukti' => '/storage/bukti-bayar/a.webp',
        'bukti_lain' => ['/storage/bukti-bayar/b.webp'],
    ]);

    $this->withHeaders(kepalaRekap())
        ->deleteJson("/api/v1/rab/{$rab->id}/rekap/pemasukan/{$p->id}/lembar",
            ['jalur' => '/storage/bukti-bayar/b.webp'])
        ->assertOk();

    $p->refresh();
    expect($p->semua_bukti)->toHaveCount(1)
        ->and(collect($p->bukti_riwayat)->first()['aksi'])->toBe('buang');
});

it('mencetak pemasukan lain di PDF rekap', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 8_000_000]);
    RabPemasukan::create([
        'rab_id' => $rab->id, 'nama' => 'Fee booking BJ Pool',
        'nominal' => 300_000, 'tanggal' => '2026-11-03',
    ]);

    [$view, $data] = BerkasRab::bahan($rab->fresh(), 'rekap');
    $html = view($view, $data)->render();

    expect($html)
        ->toContain('Pemasukan lain')
        ->toContain('Fee booking BJ Pool')
        ->toContain('Rp 300.000')
        // Disebut di kartu untung juga: tanpa itu, selisih antara untung
        // rencana dan untung nyata terbaca seperti salah hitung.
        ->toContain('termasuk pemasukan lain');
});

/* ================ DAFTAR TUNGGAKAN ================ */

it('menghitung uang yang menggantung, bukan cuma baris yang belum diisi', function () {
    /*
     | Daftar yang hanya menghitung baris menyamakan trip yang kurang satu
     | tiket parkir dengan trip yang belum melunasi hotel delapan juta.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 5_000_000]);

    $t = RekapRab::tunggakan()->firstWhere('kode', $rab->kode);

    expect($t['kurang_bayar'])->toBe(2_000_000)
        ->and($t['tanpa_bukti'])->toBe(1)
        ->and($t['belum_direkap'])->toBe(0)
        ->and($t['umur_hari'])->toBeGreaterThan(0);
});

it('tetap mendaftar trip yang sudah direkap penuh tetapi belum lunas', function () {
    /*
     | Dengan saringan lama, trip yang semua tagihannya sudah dicatat tetapi
     | hotelnya belum dilunasi justru HILANG dari daftar — persis pada saat
     | ia paling perlu dilihat.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 1_000_000,
        'bukti' => '/storage/bukti-bayar/a.webp']);

    $daftar = RekapRab::tunggakan();

    expect($daftar->firstWhere('kode', $rab->kode))->not->toBeNull()
        ->and($daftar->firstWhere('kode', $rab->kode)['lengkap'])->toBeTrue();
});

it('tidak mendaftar trip yang rekapnya sudah beres sepenuhnya', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create(['realisasi_id' => $r->id, 'jenis' => 'pelunasan',
        'nominal' => 7_000_000, 'bukti' => '/storage/bukti-bayar/a.webp']);

    expect(RekapRab::tunggakan()->firstWhere('kode', $rab->kode))->toBeNull();
});

/* ============ DOKUMEN TAGIHAN & JATUH TEMPO ============ */

it('melampirkan invoice vendor pada tagihannya, terpisah dari bukti bayar', function () {
    /*
     | Bukti pembayaran membuktikan uangnya KELUAR; dokumen ini membuktikan
     | kenapa segitu. Selama hanya ada yang pertama, angka tagihan di rekap
     | tidak punya apa pun di belakangnya selain ingatan orang yang
     | mengetiknya.
     */
    Storage::fake('rahasia');

    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    RabRealisasiBayar::create([
        'realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 2_000_000,
        'bukti' => '/storage/bukti-bayar/transfer.webp',
    ]);

    $this->withHeaders(kepalaRekap())
        ->post("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}/dokumen", [
            'bukti_lain' => [UploadedFile::fake()->create('invoice.pdf', 90, 'application/pdf')],
        ])->assertCreated();

    $baris = RekapRab::untuk($rab->fresh())['baris'][0];

    expect($baris['dokumen_jumlah'])->toBe(1)
        ->and($baris['dokumen_jenis'])->toBe('pdf')
        // Bukti pembayarannya TIDAK tersentuh: dua jalur, dua arti.
        ->and($baris['bayar'][0]['bukti_jumlah'])->toBe(1)
        ->and($baris['tanpa_bukti'])->toBe(0);
});

it('melepas lembar dokumen tanpa menghapus berkasnya', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create([
        'rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000,
        'bukti' => '/storage/bukti-bayar/inv1.webp',
        'bukti_lain' => ['/storage/bukti-bayar/inv2.webp'],
    ]);

    $this->withHeaders(kepalaRekap())
        ->deleteJson("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}/dokumen",
            ['jalur' => '/storage/bukti-bayar/inv2.webp'])
        ->assertOk();

    $r = RabRealisasi::firstOrFail();
    expect($r->semua_bukti)->toHaveCount(1)
        ->and(collect($r->bukti_riwayat)->first()['aksi'])->toBe('buang');
});

it('menghitung sisa hari jatuh tempo, dan diam kalau sudah lunas', function () {
    /*
     | Tanggal sendirian harus dihitung dulu di kepala sebelum artinya
     | terasa. Dan tanggal pada tagihan yang SUDAH lunas bukan peringatan,
     | cuma catatan sejarah — menandainya merah membuat layar penuh merah
     | yang tidak menuntut apa-apa.
     */
    $rab = rabRekap();

    $belum = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    RabRealisasi::create([
        'rab_biaya_id' => $belum->id, 'tagihan' => 7_000_000,
        'jatuh_tempo' => now()->subDays(3)->toDateString(),
    ]);

    $lunas = biayaRekap($rab, 'Bus', 3_000_000);
    $rl = RabRealisasi::create([
        'rab_biaya_id' => $lunas->id, 'tagihan' => 3_000_000,
        'jatuh_tempo' => now()->subDays(10)->toDateString(),
    ]);
    RabRealisasiBayar::create(['realisasi_id' => $rl->id, 'jenis' => 'pelunasan', 'nominal' => 3_000_000]);

    $baris = collect(RekapRab::untuk($rab->fresh())['baris']);

    expect($baris->firstWhere('nama', 'Hotel Fave')['sisa_tempo'])->toBe(-3)
        ->and($baris->firstWhere('nama', 'Bus')['sisa_tempo'])->toBeNull();

    // Dan daftar tunggakan menghitungnya: satu-satunya hal di sana yang
    // punya tenggat dari luar.
    expect(RekapRab::tunggakan()->firstWhere('kode', $rab->kode)['lewat_tempo'])->toBe(1);
});

it('menyimpan jatuh tempo lewat jalur simpan baris maupun massal', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $bus = biayaRekap($rab, 'Bus', 3_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}",
            ['tagihan' => 7_000_000, 'jatuh_tempo' => '2026-12-20'])
        ->assertOk();

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya-massal", ['baris' => [
            ['biaya_id' => $bus->id, 'tagihan' => 3_000_000, 'jatuh_tempo' => '2026-12-25'],
        ]])->assertOk();

    expect(RabRealisasi::where('rab_biaya_id', $hotel->id)->first()->jatuh_tempo->toDateString())
        ->toBe('2026-12-20')
        ->and(RabRealisasi::where('rab_biaya_id', $bus->id)->first()->jatuh_tempo->toDateString())
        ->toBe('2026-12-25');
});

/* ================ KUNCI REKAP: TUTUP BUKU ================ */

it('menolak perubahan apa pun pada rekap yang sudah ditutup', function () {
    /*
     | Status RAB berhenti di "Selesai", dan sesudah itu angka rekapnya
     | tetap bisa diubah siapa saja kapan saja — berbulan sesudah
     | laporannya dibacakan. Jejak auditnya ada, penguncinya tidak.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $r = RabRealisasi::create(['rab_biaya_id' => $hotel->id, 'tagihan' => 7_000_000]);
    $bayar = RabRealisasiBayar::create([
        'realisasi_id' => $r->id, 'jenis' => 'dp', 'nominal' => 2_000_000,
    ]);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/kunci")->assertOk();

    // 423 Locked, bukan 403: yang menolak bukan izin orangnya melainkan
    // keadaan datanya.
    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}", ['tagihan' => 1])
        ->assertStatus(423);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}/bayar",
            ['jenis' => 'pelunasan', 'nominal' => 5_000_000])
        ->assertStatus(423);

    $this->withHeaders(kepalaRekap())
        ->patchJson("/api/v1/rab/{$rab->id}/rekap/bayar/{$bayar->id}",
            ['jenis' => 'dp', 'nominal' => 9_000_000])
        ->assertStatus(423);

    $this->withHeaders(kepalaRekap())
        ->deleteJson("/api/v1/rab/{$rab->id}/rekap/bayar/{$bayar->id}")
        ->assertStatus(423);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/pemasukan", ['nama' => 'Fee', 'nominal' => 1000])
        ->assertStatus(423);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/luar", ['nama' => 'Ban', 'kategori' => 'lainnya', 'nominal' => 1000])
        ->assertStatus(423);

    // Tidak satu pun berubah.
    expect($r->fresh()->tagihan)->toBe(7_000_000)
        ->and($bayar->fresh()->nominal)->toBe(2_000_000)
        ->and(RabPemasukan::count())->toBe(0);
});

it('tetap boleh DIBACA dan dicetak saat terkunci', function () {
    /*
     | Yang dikunci perubahannya, bukan laporannya. Rekap yang ditutup
     | justru rekap yang paling sering dibuka orang lain.
     */
    $rab = rabRekap();
    biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())->postJson("/api/v1/rab/{$rab->id}/rekap/kunci")->assertOk();

    $this->withHeaders(kepalaRekap())->getJson("/api/v1/rab/{$rab->id}/rekap")
        ->assertOk()->assertJsonPath('data.terkunci', true);

    $this->withHeaders(kepalaRekap())->get("/api/v1/rab/{$rab->id}/pdf?jenis=rekap")->assertOk();
});

it('membuka kunci diizinkan, tetapi selalu berjejak', function () {
    /*
     | Larangan yang tidak bisa ditembus pada akhirnya ditembus lewat basis
     | data, dan di sana tidak ada jejak sama sekali.
     */
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())->postJson("/api/v1/rab/{$rab->id}/rekap/kunci")->assertOk();
    $this->withHeaders(kepalaRekap())->deleteJson("/api/v1/rab/{$rab->id}/rekap/kunci")->assertOk();

    expect($rab->fresh()->rekap_terkunci)->toBeFalse();

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/biaya/{$hotel->id}", ['tagihan' => 7_000_000])
        ->assertOk();

    expect(JejakAudit::where('ringkasan', 'like', '%buka kunci rekap%')->exists())->toBeTrue();
});

/* ============ SATU TRANSFER UNTUK BEBERAPA TAGIHAN ============ */

it('membayar beberapa tagihan sekali jalan dengan satu bukti', function () {
    /*
     | Tanpa jalur ini, satu transfer untuk hotel dan bus harus dicatat
     | sebagai dua pembayaran dengan bukti yang SAMA diunggah dua kali. Yang
     | terjadi kemudian: buktinya hanya ditempel di salah satu, dan yang
     | satunya tercatat tanpa bukti.
     */
    Storage::fake('rahasia');

    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $bus = biayaRekap($rab, 'Bus', 3_000_000);

    $this->withHeaders(kepalaRekap())
        ->post("/api/v1/rab/{$rab->id}/rekap/bayar-massal", [
            'jenis' => 'pelunasan', 'tanggal' => '2026-11-05',
            'catatan' => 'satu transfer BCA',
            'baris' => [
                ['biaya_id' => $hotel->id, 'nominal' => 7_000_000],
                ['biaya_id' => $bus->id, 'nominal' => 3_000_000],
            ],
            'bukti' => UploadedFile::fake()->image('transfer.jpg'),
        ])->assertCreated()
        ->assertJsonPath('pesan', '2 tagihan dibayar Rp 10.000.000 beserta buktinya.');

    $bayar = RabRealisasiBayar::all();

    expect($bayar)->toHaveCount(2)
        ->and($bayar->pluck('nominal')->sort()->values()->all())->toBe([3_000_000, 7_000_000]);

    /*
     | Satu berkas, DUA pembayaran menunjuk jalur yang sama. Menyimpannya
     | berulang membuat satu bukti transfer berdiri sebagai dua berkas
     | berbeda di cakram, dan melepas salah satunya terasa seperti melepas
     | bukti yang lain.
     */
    expect($bayar->pluck('bukti')->unique())->toHaveCount(1)
        ->and(Storage::disk('rahasia')->allFiles())->toHaveCount(1);
});

it('menolak seluruh pembayaran massal kalau satu barisnya bukan milik RAB ini', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);
    $lain = biayaRekap(rabRekap(), 'Hotel RAB lain', 5_000_000);

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/bayar-massal", [
            'jenis' => 'pelunasan',
            'baris' => [
                ['biaya_id' => $hotel->id, 'nominal' => 7_000_000],
                ['biaya_id' => $lain->id, 'nominal' => 1],
            ],
        ])->assertNotFound();

    // Separuh pembayaran yang tercatat lebih buruk daripada tidak sama
    // sekali: yang hilang tidak kelihatan dari mana pun.
    expect(RabRealisasiBayar::count())->toBe(0);
});

it('menolak pembayaran massal pada rekap yang sudah ditutup', function () {
    $rab = rabRekap();
    $hotel = biayaRekap($rab, 'Hotel Fave', 8_000_000);

    $this->withHeaders(kepalaRekap())->postJson("/api/v1/rab/{$rab->id}/rekap/kunci")->assertOk();

    $this->withHeaders(kepalaRekap())
        ->postJson("/api/v1/rab/{$rab->id}/rekap/bayar-massal", [
            'jenis' => 'pelunasan',
            'baris' => [['biaya_id' => $hotel->id, 'nominal' => 1_000_000]],
        ])->assertStatus(423);

    expect(RabRealisasiBayar::count())->toBe(0);
});
