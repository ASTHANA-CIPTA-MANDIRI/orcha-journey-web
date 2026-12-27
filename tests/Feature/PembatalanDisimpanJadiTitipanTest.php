<?php

/*
| Dana pembatalan yang DISIMPAN jadi titipan, bukan ditransfer balik.
|
| Jalur ini sudah DISEBUT-SEBUT di dua docblock — SaldoController dan
| PakaiSaldo sama-sama menamai "pembatalan yang dananya dipilih disimpan"
| sebagai salah satu asal titipan — padahal tidak pernah dibangun. Kolom
| pengembaliannya cuma bank, nomor rekening, atas nama, dan bukti transfer.
| Yang ada selama ini kalimatnya, bukan jalurnya.
|
| Akibatnya di meja kerja: pelanggan yang bilang "uangnya simpan saja, saya
| ikut trip bulan depan" tidak punya tempat di sistem. Admin mencatatnya di
| buku, atau mentransfer balik lalu menerima transfer yang sama dua minggu
| kemudian — dua biaya admin untuk uang yang tidak pernah perlu bergerak.
|
| Yang dijaga di sini ARITMETIKANYA dan PENOLAKANNYA, bukan kalimatnya.
*/

use App\Mail\PemberitahuanFormulir;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\Pembatalan;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Support\PakaiSaldo;
use Illuminate\Support\Facades\Mail;

function ptpKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-titipan-batal');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-titipan-batal', 'Accept' => 'application/json'];
}

function ptpPembatalan(int $dibayar = 1_500_000): Pembatalan
{
    $paket = TravelPackage::create([
        'name' => 'Trip Uji Titipan', 'category' => 'open_trip', 'status' => 'terbit',
        'price' => 1_000_000, 'tanggal_berangkat' => now()->addDays(30)->toDateString(),
        'kuota' => 20,
    ]);

    $pendaftaran = PendaftaranOpenTrip::create([
        'nama' => 'Budi Santoso', 'whatsapp' => '081234567890', 'jumlah_peserta' => 2,
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ]);

    if ($dibayar > 0) {
        KonfirmasiPembayaran::create([
            'kode' => $pendaftaran->kode, 'jenis' => 'dp', 'nominal' => $dibayar,
            'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
            'atas_nama_pengirim' => 'Budi Santoso', 'status' => 'diterima',
        ]);
    }

    return Pembatalan::create([
        'kode_pendaftaran' => $pendaftaran->kode,
        'nama_pemohon' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'email' => 'budi@contoh.test',
        'alasan' => 'kondisi_kesehatan',
        'jumlah_dibatalkan' => 2,
        'bank' => 'BCA', 'nomor_rekening' => '1234567890',
        'atas_nama_rekening' => 'Budi Santoso',
        'status' => 'disetujui',
    ]);
}

it('menyimpan dananya jadi titipan tanpa menuntut bukti transfer', function () {
    /*
     | Bukti transfer tidak bisa dilampirkan karena tidak ada transfer yang
     | terjadi. Pagar bukti yang ikut berlaku di jalur ini membuat pilihan
     | "simpan" mustahil dipakai sama sekali — dan admin kembali ke buku.
     */
    $pembatalan = ptpPembatalan();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 900_000,
            'dikembalikan_pada' => now()->toDateString(),
            'cara' => 'saldo',
        ])->assertOk();

    $titipan = SaldoPelanggan::sole();

    expect((int) $titipan->nominal)->toBe(900_000);
    expect($titipan->whatsapp)->toBe('081234567890');
    // Asalnya pesanan yang dibatalkan: itu yang ditelusuri admin saat
    // pelanggan menanyakannya kembali.
    expect($titipan->asal_kode)->toBe($pembatalan->kode_pendaftaran);
    expect($titipan->terpakai_pada)->toBeNull();

    $segar = $pembatalan->fresh();
    expect($segar->cara_pengembalian)->toBe('saldo');
    expect($segar->saldo_id)->toBe($titipan->id);
    expect((int) $segar->nominal_dikembalikan)->toBe(900_000);
});

it('menganggap pengembalian lewat titipan sudah TERCATAT walau tanpa bukti', function () {
    /*
     | pengembalianTercatat() memagari status 'dana_dikirim'. Kalau ia tetap
     | menuntut bukti transfer, pembatalan yang dananya sudah dititipkan
     | terbaca SELAMANYA sebagai "belum dikembalikan" — dan admin mencari
     | transfer yang memang tidak pernah ada.
     */
    $pembatalan = ptpPembatalan();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 900_000,
            'dikembalikan_pada' => now()->toDateString(),
            'cara' => 'saldo',
        ])->assertOk();

    expect($pembatalan->fresh()->pengembalianTercatat())->toBeTrue();

    // Dan status dana_dikirim kini boleh dipasang.
    $this->withHeaders(ptpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'dana_dikirim'])
        ->assertOk();

    expect($pembatalan->fresh()->status)->toBe('dana_dikirim');
});

it('TETAP menuntut bukti transfer pada jalur transfer biasa', function () {
    // Pagar lama tidak boleh ikut longgar hanya karena ada jalur kedua.
    // Pengembalian tanpa bukti tidak bisa dibantahkan saat ditagih dua kali.
    $pembatalan = ptpPembatalan();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 900_000,
            'dikembalikan_pada' => now()->toDateString(),
        ])->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(0);
    expect($pembatalan->fresh()->nominal_dikembalikan)->toBeNull();
});

it('menolak menitipkan nominal yang terlalu kecil', function () {
    // Titipan nol tidak menitipkan apa pun, tetapi tetap muncul di daftar
    // sebagai janji kepada pelanggan — dan janji itu yang dibaca saat ia
    // menagih. Pagar yang sama dengan pencatatan titipan manual.
    $pembatalan = ptpPembatalan();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 0,
            'dikembalikan_pada' => now()->toDateString(),
            'cara' => 'saldo',
        ])->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(0);
});

it('tidak menitipkan lebih dari yang boleh dikembalikan', function () {
    /*
     | Pagar nominal yang sudah ada harus berlaku di jalur ini juga. Titipan
     | yang melampaui uang yang pernah masuk adalah uang yang tidak pernah
     | ada — dan ia akan ditagih sungguhan, karena titipan itu janji.
     */
    $pembatalan = ptpPembatalan(1_500_000);

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 9_000_000,
            'dikembalikan_pada' => now()->toDateString(),
            'cara' => 'saldo',
        ])->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(0);
});

it('titipannya bisa langsung dipakai pemohon lewat nomor WhatsApp-nya', function () {
    /*
     | Penjaga ujung-ke-ujung. Titipan yang tercatat tetapi tidak bisa
     | ditemukan oleh alur pakai-titipan adalah persis keadaan yang membuat
     | tabel ini ada: uang pelanggan tercatat rapi tanpa seorang pun yang
     | bisa memakainya.
     */
    $pembatalan = ptpPembatalan();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 900_000,
            'dikembalikan_pada' => now()->toDateString(),
            'cara' => 'saldo',
        ])->assertOk();

    // Pesanan BARU atas nomor yang sama.
    $paket = TravelPackage::create([
        'name' => 'Trip Berikutnya', 'category' => 'open_trip', 'status' => 'terbit',
        'price' => 1_000_000, 'tanggal_berangkat' => now()->addDays(60)->toDateString(),
        'kuota' => 20,
    ]);

    $baru = PendaftaranOpenTrip::create([
        'nama' => 'Budi Santoso', 'whatsapp' => '081234567890', 'jumlah_peserta' => 2,
        'travel_package_id' => $paket->id, 'nama_paket' => $paket->name,
        'harga_jual' => 1_000_000,
        'tanggal_berangkat' => $paket->tanggal_berangkat,
    ])->fresh();

    $ringkas = PakaiSaldo::ringkas($baru);

    expect($ringkas['nominal'])->toBe(900_000);
    expect($ringkas['jumlah'])->toBe(1);
    expect($ringkas['bisa_dipakai'])->toBe(900_000);
});

it('mengabari pelanggan bahwa dananya DISIMPAN, bukan ditransfer', function () {
    /*
     | Surat yang salah di sini merugikan sungguhan: pelanggan yang menerima
     | "Dana Sudah Kami Kirim" akan menunggu mutasi yang tidak akan pernah
     | muncul, lalu menagih — dan yang menerima tagihannya admin yang tidak
     | tahu suratnya salah.
     |
     | Surat inilah yang membuat titipannya ada dalam ingatan DUA pihak.
     | Selama ini hanya kantor yang tahu, dan kantor lupa.
     */
    Mail::fake();

    $pembatalan = ptpPembatalan();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", [
            'nominal_dikembalikan' => 900_000,
            'dikembalikan_pada' => now()->toDateString(),
            'cara' => 'saldo',
        ])->assertOk();

    // Mail::assertSent() gagal sendiri kalau tidak ada surat sama sekali,
    // jadi jumlahnya ditegaskan lebih dulu — penjaga yang isinya benar tetapi
    // suratnya tidak pernah berangkat tidak boleh lolos.
    Mail::assertSentCount(2);

    // Judulnya yang diperiksa: itu yang dibaca pelanggan di daftar suratnya,
    // sebelum ia membuka apa pun.
    $judul = [];
    Mail::assertSent(PemberitahuanFormulir::class, function ($surat) use (&$judul) {
        $judul[] = $surat->envelope()->subject;

        return true;
    });

    $semua = implode(' | ', $judul);

    expect($semua)->toContain('Titipan');
    expect($semua)->not->toContain('Dikirim');
    expect($semua)->not->toContain('Sudah Kami Kirim');
});

it('TIDAK menganggap tercatat kalau barisnya bertanda titipan tanpa titipannya', function () {
    /*
     | Keadaan yang paling berbahaya di seluruh jalur ini, dan ia LOLOS dari
     | enam penjaga di atas: baris pembatalan bertanda cara_pengembalian
     | 'saldo' tetapi saldo_id-nya kosong. Artinya titipannya tidak pernah
     | lahir — entah karena transaksinya setengah jalan, entah karena ada
     | yang menyunting barisnya langsung di basis data.
     |
     | Kalau itu dianggap "sudah dikembalikan", uang pelanggan hilang dari
     | DUA tempat sekaligus: tidak di rekeningnya, dan tidak di daftar
     | titipan. Tidak ada satu pun layar yang akan menampilkannya lagi.
     |
     | Ditemukan oleh mutasi, bukan oleh pembacaan: mengganti pemeriksaan
     | saldo_id jadi `return true` tidak memerahkan satu pun uji sebelumnya.
     */
    $pembatalan = ptpPembatalan();

    $pembatalan->forceFill([
        'nominal_dikembalikan' => 900_000,
        'dikembalikan_pada' => now()->toDateString(),
        'cara_pengembalian' => 'saldo',
        'saldo_id' => null,
    ])->save();

    expect($pembatalan->fresh()->pengembalianTercatat())->toBeFalse();

    // Dan status 'dana_dikirim' tetap tertolak — itulah gunanya pagar ini.
    $this->withHeaders(ptpKepala())
        ->patchJson("/api/v1/pembatalan/{$pembatalan->id}/status", ['status' => 'dana_dikirim'])
        ->assertStatus(422);

    expect($pembatalan->fresh()->status)->toBe('disetujui');
});

it('menolak menitipkan dua kali untuk pembatalan yang sama', function () {
    /*
     | Tombolnya ditekan dua kali — karena lambat, karena ragu, karena dua
     | admin membuka layar yang sama. Tanpa pagar ini lahir DUA baris titipan
     | bernilai penuh untuk satu pembatalan: uang yang tidak pernah ada,
     | tercatat sebagai janji kepada pelanggan, dan janji itulah yang dibaca
     | saat ia menagih.
     |
     | Ditolak, bukan diam-diam dilewati: admin harus tahu bahwa titipannya
     | memang sudah ada, bukan mengira tekanannya tidak tersimpan lalu
     | mencoba cara lain.
     */
    $pembatalan = ptpPembatalan();

    $muatan = [
        'nominal_dikembalikan' => 900_000,
        'dikembalikan_pada' => now()->toDateString(),
        'cara' => 'saldo',
    ];

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", $muatan)->assertOk();

    $this->withHeaders(ptpKepala())
        ->postJson("/api/v1/pembatalan/{$pembatalan->id}/pengembalian", $muatan)->assertStatus(422);

    expect(SaldoPelanggan::count())->toBe(1);
    expect((int) SaldoPelanggan::sum('nominal'))->toBe(900_000);
});
