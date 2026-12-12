<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\OpenTrip\SetoranPeserta;
use App\Models\PaketWisata\TravelPackage;
use App\Support\SetoranRombongan;
use App\Support\TagihanPesanan;

/**
 * Setoran per peserta: siapa di rombongan yang sudah menyetor ke panitianya.
 *
 * Pertanyaan ini ditanyakan setiap hari pada rombongan study tour dan sebelum
 * ini tidak punya tempat di mana pun. Yang tersimpan hanya uang yang sampai ke
 * KAMI — "transfer Rp 20.000.000 dari panitia" — sementara yang ditanyakan
 * bendahara kelas adalah "Rani sudah bayar belum?".
 *
 * Yang dijaga PALING KERAS di berkas ini: setoran TIDAK PERNAH mengurangi
 * tagihan. Uangnya masih di tangan panitia, dan laporan yang mengakui uang
 * orang lain adalah cacat yang paling sulit ditemukan belakangan — angkanya
 * kelihatan masuk akal.
 */
const KUNCI_SETORAN = 'kunci-rahasia-setoran-peserta';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_SETORAN);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaSetoran(): array
{
    return ['X-Orcha-Key' => KUNCI_SETORAN, 'Accept' => 'application/json'];
}

function pendaftaranSetoran(array $ubah = [], int $dibayar = 0): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Study Tour SMA Negeri 2', 'category' => 'study_tour',
        'price' => 1000000, 'minimal_peserta' => 6,
    ]);

    $daftar = PendaftaranOpenTrip::create(array_merge([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Bu Rini (panitia)', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 4, 'harga_jual' => 1000000,
        'tanggal_berangkat' => now()->addMonths(2)->toDateString(),
        'daftar_peserta' => [
            ['nama' => 'Rani'], ['nama' => 'Bima'],
            ['nama' => 'Sari'], ['nama' => 'Dika'],
        ],
    ], $ubah));

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $daftar->kode, 'jenis' => 'dp', 'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Bu Rini', 'status' => 'diterima',
        ]);
    }

    return $daftar->fresh();
}

function setor(PendaftaranOpenTrip $daftar, string $nama, int $nominal): SetoranPeserta
{
    return SetoranPeserta::create([
        'kode_pendaftaran' => $daftar->kode,
        'nama_peserta' => $nama,
        'nominal' => $nominal,
        'tanggal' => now()->toDateString(),
    ]);
}

// ======================= YANG PALING MENENTUKAN =======================

it('TIDAK PERNAH mengurangi tagihan pesanan', function () {
    $daftar = pendaftaranSetoran();

    $sebelum = TagihanPesanan::untuk($daftar, hanyaDiterima: true);

    setor($daftar, 'Rani', 1000000);
    setor($daftar, 'Bima', 1000000);

    $sesudah = TagihanPesanan::untuk($daftar->fresh(), hanyaDiterima: true);

    /*
     | Uangnya masih di tangan panitia. Menjumlahkannya ke pembayaran berarti
     | sisa tagihan turun tanpa satu rupiah pun masuk rekening kami — dan
     | tagihan yang turun sendiri adalah uang yang berhenti ditagih.
     */
    expect($sesudah['sudah'])->toBe($sebelum['sudah']);
    expect($sesudah['sisa'])->toBe($sebelum['sisa']);
    expect($sesudah['lunas'])->toBeFalse();
});

it('menyebut selisih antara yang terkumpul panitia dan yang sampai ke kami', function () {
    // Perkara yang paling sering terjadi: panitia yakin sudah mengumpulkan
    // hampir semuanya, kami mencatat baru separuh, dan keduanya benar.
    $daftar = pendaftaranSetoran(dibayar: 1200000);
    setor($daftar, 'Rani', 1000000);
    setor($daftar, 'Bima', 1000000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());

    expect($ringkas['terkumpul'])->toBe(2000000);
    expect($ringkas['sampai_ke_kami'])->toBe(1200000);
    expect($ringkas['di_tangan_panitia'])->toBe(800000);
});

it('tidak menyembunyikan keadaan ketika yang disetor panitia LEBIH dari yang tercatat terkumpul', function () {
    $daftar = pendaftaranSetoran(dibayar: 3000000);
    setor($daftar, 'Rani', 1000000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());

    /*
     | Minus, bukan nol. Panitia yang sudah mentransfer lebih banyak daripada
     | yang tercatat terkumpul berarti ada setoran yang belum dicatat — itu
     | keterangan yang berguna. Memotongnya ke nol membuat keadaan itu
     | terlihat persis seperti keadaan seimbang.
     */
    expect($ringkas['di_tangan_panitia'])->toBe(-2000000);
});

// ======================= SIAPA YANG BELUM =======================

it('menjawab siapa yang belum menyetor sama sekali', function () {
    $daftar = pendaftaranSetoran();
    setor($daftar, 'Rani', 500000);
    setor($daftar, 'Bima', 1000000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());

    // Pertanyaan yang paling sering diajukan, dan jawabannya tidak menuntut
    // satu pun asumsi tentang harga per orang.
    expect($ringkas['belum_setor'])->toBe(2);
    expect($ringkas['sudah_setor'])->toBe(2);

    $belum = collect($ringkas['peserta'])->where('belum_setor', true)->pluck('nama')->all();
    expect($belum)->toBe(['Sari', 'Dika']);
});

it('menjumlahkan beberapa kali setor dari satu orang', function () {
    $daftar = pendaftaranSetoran();
    setor($daftar, 'Rani', 300000);
    setor($daftar, 'Rani', 400000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());
    $rani = collect($ringkas['peserta'])->firstWhere('nama', 'Rani');

    expect($rani['terkumpul'])->toBe(700000);
    expect($rani['kali'])->toBe(2);
    expect($rani['belum_setor'])->toBeFalse();
});

it('membaca nama dengan ejaan beda huruf besar dan spasi sebagai satu orang', function () {
    // "Rani " dan "rani" adalah satu anak yang sama. Panitia yang mengetik
    // dua-duanya akan melihatnya sebagai dua orang yang masing-masing baru
    // menyetor separuh — lalu menagih anak yang sudah lunas.
    $daftar = pendaftaranSetoran();
    setor($daftar, 'Rani ', 300000);
    setor($daftar, 'rani', 400000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());
    $rani = collect($ringkas['peserta'])->firstWhere('nama', 'Rani');

    expect($rani['terkumpul'])->toBe(700000);
    expect($ringkas['luar_daftar'])->toBe([]);
});

it('tetap menyebut setoran yang namanya tidak ada di daftar peserta', function () {
    $daftar = pendaftaranSetoran();
    setor($daftar, 'Rani', 500000);
    setor($daftar, 'Anak Baru', 600000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());

    /*
     | Muncul dari dua keadaan yang sama-sama nyata: nama peserta diganti
     | setelah setorannya dicatat, dan panitia salah ketik. Membuangnya dari
     | hitungan membuat totalnya tidak pernah cocok dengan isi tabelnya — dan
     | yang mencari sebabnya tidak punya satu pun petunjuk.
     */
    expect($ringkas['luar_daftar'])->toHaveCount(1);
    expect($ringkas['luar_daftar'][0]['nama'])->toBe('Anak Baru');
    expect($ringkas['terkumpul'])->toBe(1100000);
});

it('menyebut jatah rata sebagai ancar-ancar, bukan sebagai dasar lunas', function () {
    $daftar = pendaftaranSetoran();
    setor($daftar, 'Rani', 100000);

    $ringkas = SetoranRombongan::untuk($daftar->fresh());
    $rani = collect($ringkas['peserta'])->firstWhere('nama', 'Rani');

    // 4 × 1.000.000 dibagi 4 orang.
    expect($ringkas['jatah_rata'])->toBe(1000000);

    /*
     | Rani baru menyetor seratus ribu dari jatah sejuta, TETAPI barisnya tidak
     | menyatakan ia "belum lunas" — hanya "sudah setor". Rombongan dengan
     | pendamping gratis atau peserta berharga beda membuat pembagian rata itu
     | salah untuk sebagian orang, dan menandai seseorang belum lunas
     | berdasarkan angka yang salah lebih buruk daripada tidak menandai apa pun.
     */
    expect($rani['belum_setor'])->toBeFalse();
    expect($rani)->not->toHaveKey('lunas');
});

// ======================= LEWAT API =======================

it('mencatat setoran lewat API beserta ringkasan yang sudah ikut terbarui', function () {
    $daftar = pendaftaranSetoran();

    $balas = $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/setoran', [
        'nama_peserta' => 'Rani',
        'nominal' => 500000,
        'tanggal' => now()->toDateString(),
        'cara' => 'tunai',
    ], kepalaSetoran());

    $balas->assertStatus(201);
    expect($balas->json('data.baris.nominal_teks'))->toBe('Rp 500.000');
    // Ringkasannya ikut supaya layar tidak menembak dua kali untuk satu
    // tekanan tombol, dan angka di kartunya tidak tertinggal satu langkah.
    expect($balas->json('data.ringkasan.terkumpul'))->toBe(500000);
    expect($balas->json('data.ringkasan.belum_setor'))->toBe(3);
});

it('menolak setoran nol dan tanggal yang belum terjadi', function () {
    $daftar = pendaftaranSetoran();

    // Setoran nol tidak menyetor apa pun tetapi ikut menandai pesertanya
    // "sudah setor" — jawaban yang salah untuk pertanyaan utama layar ini.
    $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/setoran', [
        'nama_peserta' => 'Rani', 'nominal' => 0, 'tanggal' => now()->toDateString(),
    ], kepalaSetoran())->assertStatus(422)->assertJsonValidationErrors(['nominal']);

    $this->postJson('/api/v1/pendaftaran/'.$daftar->id.'/setoran', [
        'nama_peserta' => 'Rani', 'nominal' => 500000,
        'tanggal' => now()->addWeek()->toDateString(),
    ], kepalaSetoran())->assertStatus(422)->assertJsonValidationErrors(['tanggal']);
});

it('menghapus setoran yang salah catat', function () {
    $daftar = pendaftaranSetoran();
    $satu = setor($daftar, 'Rani', 500000);

    $balas = $this->deleteJson(
        '/api/v1/pendaftaran/'.$daftar->id.'/setoran/'.$satu->id, [], kepalaSetoran(),
    );

    $balas->assertOk();
    expect($balas->json('data.ringkasan.terkumpul'))->toBe(0);
    expect(SetoranPeserta::find($satu->id))->toBeNull();
});

it('tidak bisa menghapus setoran milik pesanan lain lewat alamat pesanan ini', function () {
    $punya = pendaftaranSetoran();
    $lain = pendaftaranSetoran();
    $satu = setor($lain, 'Rani', 500000);

    // Nomor di alamat bisa diganti siapa pun yang bisa memanggil API; yang
    // menahannya pemeriksaan di server, bukan bentuk tautan di layar.
    $this->deleteJson(
        '/api/v1/pendaftaran/'.$punya->id.'/setoran/'.$satu->id, [], kepalaSetoran(),
    )->assertStatus(404);

    expect(SetoranPeserta::find($satu->id))->not->toBeNull();
});

it('mengirim riwayat setoran terbaru lebih dulu', function () {
    $daftar = pendaftaranSetoran();
    SetoranPeserta::create(['kode_pendaftaran' => $daftar->kode, 'nama_peserta' => 'Rani',
        'nominal' => 100000, 'tanggal' => now()->subWeek()->toDateString()]);
    SetoranPeserta::create(['kode_pendaftaran' => $daftar->kode, 'nama_peserta' => 'Bima',
        'nominal' => 200000, 'tanggal' => now()->toDateString()]);

    $balas = $this->getJson('/api/v1/pendaftaran/'.$daftar->id.'/setoran', kepalaSetoran());

    $balas->assertOk();
    expect(collect($balas->json('data.riwayat'))->pluck('nama_peserta')->all())
        ->toBe(['Bima', 'Rani']);
});

it('setoran pesanan lain tidak ikut terhitung', function () {
    $punya = pendaftaranSetoran();
    $lain = pendaftaranSetoran();
    setor($lain, 'Rani', 900000);

    $ringkas = SetoranRombongan::untuk($punya->fresh());

    expect($ringkas['terkumpul'])->toBe(0);
    expect($ringkas['belum_setor'])->toBe(4);
});

it('menolak permintaan tanpa kunci', function () {
    $daftar = pendaftaranSetoran();

    $this->getJson('/api/v1/pendaftaran/'.$daftar->id.'/setoran')->assertStatus(401);
});

// ======================= DI LAYAR DETAIL =======================

it('ringkasan setoran ikut di detail pendaftaran, tanpa riwayat transaksinya', function () {
    $daftar = pendaftaranSetoran(dibayar: 1000000);
    setor($daftar, 'Rani', 500000);

    $balas = $this->getJson('/api/v1/pendaftaran/'.$daftar->id, kepalaSetoran());

    $balas->assertOk();
    expect($balas->json('data.setoran.terkumpul'))->toBe(500000);
    expect($balas->json('data.setoran.belum_setor'))->toBe(3);
    expect($balas->json('data.setoran.peserta'))->toHaveCount(4);

    /*
     | Riwayat tiap kali setor TIDAK ikut: rombongan 45 orang yang menyetor dua
     | kali masing-masing berarti 90 baris terkirim di setiap pembukaan
     | halaman, untuk daftar yang tidak tampil sebelum ada yang mengetuknya.
     */
    expect($balas->json('data.setoran'))->not->toHaveKey('riwayat');
});
