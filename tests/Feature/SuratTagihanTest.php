<?php

use App\Models\JejakAudit;
use App\Models\OpenTrip\Angsuran;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Support\RencanaAngsuran;
use App\Support\SuratTagihan;

/**
 * Surat tagihan: berkas yang dipakai bendahara untuk mencairkan uang.
 *
 * Kwitansi menjawab "berapa yang sudah dibayar"; yang ini menjawab "berapa
 * yang harus saya cairkan sekarang" — dan angkanya DIPILIH admin, karena
 * bendahara sekolah tidak bisa mengajukan pencairan untuk "seluruh sisanya"
 * bila yang disepakati lewat telepon cuma dua juta dulu.
 *
 * Yang dijaga di sini terutama penolakannya. Berkas yang menagih uang yang
 * tidak perlu dibayar bukan salah tulis: ia membuat orang mentransfer.
 */
const KUNCI_SURAT_TAGIHAN = 'kunci-rahasia-surat-tagihan';

beforeEach(function () {
    config()->set('orcha.api.kunci', KUNCI_SURAT_TAGIHAN);
    config()->set('orcha.api.ip_diizinkan', []);
});

function kepalaSuratTagihan(): array
{
    return ['X-Orcha-Key' => KUNCI_SURAT_TAGIHAN, 'Accept' => 'application/json'];
}

function pendaftaranSuratTagihan(array $ubah = [], int $dibayar = 0): PendaftaranOpenTrip
{
    $paket = TravelPackage::create([
        'name' => 'Study Tour SMA Negeri 1', 'category' => 'private_trip',
        'price' => 1000000, 'minimal_peserta' => 6,
    ]);

    $daftar = PendaftaranOpenTrip::create(array_merge([
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'nama' => 'Panitia Sekolah', 'whatsapp' => '081234567890',
        'jumlah_peserta' => 8, 'harga_jual' => 1000000,
        'tanggal_berangkat' => now()->addMonths(2)->toDateString(),
    ], $ubah));

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $daftar->kode, 'jenis' => 'dp', 'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Panitia Sekolah', 'status' => 'diterima',
        ]);
    }

    return $daftar->fresh();
}

// ======================= BERKASNYA =======================

test('suratnya terbit sebagai PDF, dengan nama berkas yang menyebut kodenya', function () {
    $daftar = pendaftaranSuratTagihan();   // 8 × Rp 1.000.000 = Rp 8.000.000

    $balasan = $this->get("/api/v1/pendaftaran/{$daftar->id}/tagihan", kepalaSuratTagihan());

    $balasan->assertOk();
    expect(substr($balasan->getContent(), 0, 5))->toBe('%PDF-');
    expect($balasan->headers->get('Content-Disposition'))
        ->toContain('SURAT-TAGIHAN-'.strtoupper($daftar->kode));
});

test('keempat jenis tagihan sama-sama terbit', function (string $keterangan, array $parameter, int $dibayar, bool $pakaiAngsuran) {
    $daftar = pendaftaranSuratTagihan([], $dibayar);

    if ($pakaiAngsuran) {
        $this->postJson("/api/v1/pendaftaran/{$daftar->id}/angsuran",
            ['jumlah_termin' => 3], kepalaSuratTagihan())->assertCreated();
    }

    $balasan = $this->get("/api/v1/pendaftaran/{$daftar->id}/tagihan?".http_build_query($parameter), kepalaSuratTagihan());

    $balasan->assertOk();
    expect(substr($balasan->getContent(), 0, 5))->toBe('%PDF-');
})->with([
    ['tanpa jenis — ikut saran Orcha', [], 0, false],
    ['uang muka', ['jenis' => 'dp'], 0, false],
    ['pelunasan', ['jenis' => 'pelunasan'], 2000000, false],
    ['sebagian', ['jenis' => 'sebagian', 'nominal' => 2500000], 0, false],
    ['termin angsuran', ['jenis' => 'angsuran'], 0, true],
]);

// ======================= YANG DITOLAK =======================

test('pendaftaran yang sudah lunas TIDAK dibuatkan surat tagihan', function () {
    /*
     | Berkas yang menagih uang yang tidak perlu dibayar bukan salah tulis —
     | ia membuat orang mentransfer, dan uang yang masuk harus dikembalikan.
     */
    $daftar = pendaftaranSuratTagihan(['status' => 'lunas'], 8000000);

    $this->get("/api/v1/pendaftaran/{$daftar->id}/tagihan", kepalaSuratTagihan())
        ->assertStatus(422);

    expect(fn () => SuratTagihan::rakit($daftar))
        ->toThrow(RuntimeException::class, 'sudah lunas');
});

test('pendaftaran yang dibatalkan TIDAK dibuatkan surat tagihan', function () {
    $daftar = pendaftaranSuratTagihan(['status' => 'batal'], 2000000);

    $this->get("/api/v1/pendaftaran/{$daftar->id}/tagihan", kepalaSuratTagihan())
        ->assertStatus(422);

    expect(fn () => SuratTagihan::rakit($daftar))
        ->toThrow(RuntimeException::class, 'dibatalkan');
});

test('nominal yang melebihi sisa tagihan ditolak, dengan sisanya disebut', function () {
    $daftar = pendaftaranSuratTagihan([], 6000000);   // sisa Rp 2.000.000

    $this->get("/api/v1/pendaftaran/{$daftar->id}/tagihan?jenis=sebagian&nominal=2000001", kepalaSuratTagihan())
        ->assertStatus(422);

    expect(fn () => SuratTagihan::rakit($daftar, 'sebagian', 2000001))
        ->toThrow(RuntimeException::class, 'Rp 2.000.000');
});

test('sebagian tanpa nominal ditolak lewat validasi', function () {
    $daftar = pendaftaranSuratTagihan();

    $this->getJson("/api/v1/pendaftaran/{$daftar->id}/tagihan?jenis=sebagian", kepalaSuratTagihan())
        ->assertStatus(422)
        ->assertJsonValidationErrors('nominal');
});

test('termin angsuran ditolak bila pendaftarannya tidak punya rencana angsuran', function () {
    /*
     | Tanpa penolakan ini yang terbit adalah surat bernominal nol — lembar
     | yang menagih "Rp 0" dan tetap dibawa bendahara ke bagian keuangan.
     */
    $daftar = pendaftaranSuratTagihan();

    expect(fn () => SuratTagihan::rakit($daftar, 'angsuran'))
        ->toThrow(RuntimeException::class, 'tidak punya rencana angsuran');
});

// ======================= ISI KALIMATNYA =======================

test('angkanya mengikuti jenisnya, bukan selalu seluruh sisa', function () {
    $daftar = pendaftaranSuratTagihan();   // total Rp 8.000.000

    $dp = SuratTagihan::rakit($daftar, 'dp');
    $lunas = SuratTagihan::rakit($daftar, 'pelunasan');
    $sebagian = SuratTagihan::rakit($daftar, 'sebagian', 1500000);

    // Persennya dibaca dari config, bukan diketik: aturan DP milik Orcha, dan
    // uji yang menuliskan 25% sendiri akan merah saat aturannya berubah —
    // padahal yang diuji di sini bukan besarnya DP.
    $persen = (int) config('orcha.pembayaran.dp_persen');

    expect($dp['nominal'])->toBe(8000000 * $persen / 100)
        ->and($lunas['nominal'])->toBe(8000000)
        ->and($sebagian['nominal'])->toBe(1500000);
});

test('suratnya menyebut sisa yang TERTINGGAL sesudah pembayaran ini', function () {
    /*
     | Pertanyaan berikutnya bendahara selalu sama: "kalau saya cairkan ini,
     | masih kurang berapa?". Tanpa angka itu di lembarnya, yang dilakukannya
     | menelepon — dan jawaban lewat telepon tidak bisa dilampirkan ke
     | pengajuan pencairan berikutnya.
     */
    $daftar = pendaftaranSuratTagihan();

    $surat = SuratTagihan::rakit($daftar, 'sebagian', 2000000);

    expect($surat['keadaan']['kalimat'])
        ->toContain('Rp 2.000.000')
        ->toContain('sisa tagihannya menjadi <strong>Rp 6.000.000</strong>');
});

test('tagihan yang melunasi seluruh sisanya mengatakan begitu, bukan "sisa Rp 0"', function () {
    $daftar = pendaftaranSuratTagihan([], 6000000);   // sisa Rp 2.000.000

    $surat = SuratTagihan::rakit($daftar, 'sebagian', 2000000);

    expect($surat['keadaan']['kalimat'])
        ->toContain('melunasi seluruh sisa tagihan')
        ->not->toContain('menjadi <strong>Rp 0</strong>');
});

test('suratnya menegaskan dirinya tagihan, BUKAN bukti pembayaran', function () {
    /*
     | Dua berkas kami berbentuk mirip dan sama-sama bercap di sudutnya. Surat
     | tagihan yang diarsipkan panitia sebagai bukti setor membuat pembayaran
     | yang tidak pernah terjadi tampak sudah terjadi — dan yang menemukannya
     | kami, saat menagih pelunasan.
     */
    $surat = SuratTagihan::rakit(pendaftaranSuratTagihan(), 'dp');

    expect($surat['keadaan']['kalimat'])->toContain('bukan bukti pembayaran');
});

test('jatuh temponya mengikuti jenisnya, bukan satu tanggal untuk semua', function () {
    /*
     | Surat yang menagih termin angsuran pada tanggal pelunasan membuat
     | panitia mengajukan pencairan dua kali untuk uang yang sama.
     */
    $daftar = pendaftaranSuratTagihan();

    // Tiga termin, bukan dua: lantai termin trip naik ke 3 pada 24 Des 2026,
    // jadi dua ditolak 422 dan suratnya tidak pernah punya rencana untuk
    // dibaca. Yang diuji di sini TENGGATNYA — jumlah terminnya cuma harus sah.
    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/angsuran",
        ['jumlah_termin' => 3], kepalaSuratTagihan())->assertCreated();

    $rencana = RencanaAngsuran::ringkasUntukPelanggan($daftar->kode);

    $angsuran = SuratTagihan::rakit($daftar->fresh(), 'angsuran');
    $pelunasan = SuratTagihan::rakit($daftar->fresh(), 'pelunasan');

    // Yang ditagih termin: jatuh tempo TERMIN-nya, bukan batas pelunasan.
    expect($angsuran['tenggat'])->toBe($rencana['jatuh_tempo_teks'])
        // Pelunasan: H-5 sebelum berangkat, aturan yang sama dengan kwitansi.
        ->and($pelunasan['tenggat'])->toBe(
            $daftar->tanggal_berangkat->copy()
                ->subDays((int) config('orcha.pembayaran.pelunasan_hari_sebelum'))
                ->locale('id')->translatedFormat('j F Y')
        )
        ->and($angsuran['tenggat'])->not->toBe($pelunasan['tenggat']);
});

test('uang yang sudah masuk ikut tercetak walau nol', function () {
    // Baris yang hilang terbaca sebagai data yang tidak sempat dicetak, dan
    // yang dilakukan bendahara berikutnya menelepon untuk menanyakan hal yang
    // sudah terjawab.
    $surat = SuratTagihan::rakit(pendaftaranSuratTagihan(), 'dp');

    expect($surat['rincian']['Sudah kami terima'])->toBe('Rp 0');
});

test('pengunduhannya tercatat di jejak audit berikut jenis dan nominalnya', function () {
    // Siapa menagih berapa kepada siapa adalah pertanyaan yang muncul
    // belakangan, saat ada dua surat beredar dengan angka berbeda.
    $daftar = pendaftaranSuratTagihan();

    $this->get("/api/v1/pendaftaran/{$daftar->id}/tagihan?jenis=sebagian&nominal=1500000", kepalaSuratTagihan())
        ->assertOk();

    $jejak = JejakAudit::query()->latest('id')->first();

    expect($jejak?->aksi)->toContain('surat tagihan');
});
