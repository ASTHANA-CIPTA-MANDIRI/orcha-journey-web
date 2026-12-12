<?php

use App\Models\JejakAudit;
use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PembayaranDoku;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use Illuminate\Support\Facades\Http;

/**
 * Admin membuatkan halaman bayar DOKU untuk pelanggan, dari lemon.
 *
 * Alurnya: pelanggan bertanya lewat WhatsApp, admin menjawab "mau bayar lewat
 * apa?", lalu membuatkan tagihannya di sini dan mengirimkan tautannya. Yang
 * dijaga uji ini adalah hal-hal yang membedakannya dari tombol bayar publik:
 * channel-nya DIKUNCI, dan penguncian itu harus bertahan saat tagihan dipakai
 * ulang.
 */
function kepalaDoku(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-doku');

    return ['X-Orcha-Key' => 'kunci-uji-doku', 'Accept' => 'application/json'];
}

function dokuJawab(string $url = 'https://sandbox.doku.com/checkout/link/abc'): void
{
    Http::fake([
        'api-sandbox.doku.com/*' => Http::response([
            'response' => ['payment' => [
                'url' => $url, 'token_id' => 'token-uji', 'expired_date' => '20261231120000',
            ]],
        ], 200),
    ]);
}

function rombonganDoku(): PendaftaranOpenTrip
{
    return PendaftaranOpenTrip::create([
        'nama' => 'Bu Sri', 'whatsapp' => '081234567890', 'email' => 'sri@contoh.test',
        'jumlah_peserta' => 4, 'harga_jual' => 2000000, 'nama_paket' => 'Open Trip Bromo',
        'tanggal_berangkat' => now()->addMonth()->toDateString(), 'status' => 'baru',
    ])->fresh();
}

beforeEach(function () {
    config()->set('doku.aktif', true);
    config()->set('doku.lingkungan', 'sandbox');
    config()->set('doku.client_id', 'BRN-0227-UJI');
    config()->set('doku.secret_key', 'SK-UJI-RAHASIA');
});

test('channel yang dipilih admin benar-benar dikirim ke DOKU', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'VIRTUAL_ACCOUNT_BCA'], kepalaDoku())
        ->assertCreated()
        ->assertJsonPath('data.metode', 'VIRTUAL_ACCOUNT_BCA')
        ->assertJsonPath('data.metode_label', 'Virtual Account BCA')
        ->assertJsonPath('data.url', 'https://sandbox.doku.com/checkout/link/abc');

    /*
     | Diperiksa di BADAN PERMINTAAN, bukan cuma di jawaban kita sendiri.
     |
     | Seluruh gunanya fitur ini ada di satu medan: payment_method_types.
     | Tanpa medan itu sampai ke DOKU, pelanggan tetap menerima halaman berisi
     | semua channel — persis keadaan sebelum fitur ini ada — sementara layar
     | admin menyatakan "VA BCA" dengan yakin. Tidak ada galat di mana pun.
     */
    Http::assertSent(function ($permintaan) {
        $badan = $permintaan->data();

        return str_contains($permintaan->url(), '/checkout/v1/payment')
            && ($badan['payment']['payment_method_types'] ?? null) === ['VIRTUAL_ACCOUNT_BCA'];
    });
});

test('tanpa memilih channel, halaman DOKU tetap menawarkan semuanya', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp'], kepalaDoku())
        ->assertCreated()
        ->assertJsonPath('data.metode', null);

    Http::assertSent(fn ($permintaan) => str_contains($permintaan->url(), '/checkout/v1/payment')
        && ! array_key_exists('payment_method_types', $permintaan->data()['payment']));
});

test('berganti channel membuat tagihan BARU, bukan memulangkan yang lama', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'VIRTUAL_ACCOUNT_BCA'], kepalaDoku())->assertCreated();

    /*
     | Inilah yang paling mudah luput.
     |
     | MulaiPembayaranDoku sengaja memakai ulang tagihan yang masih hidup —
     | pesanan, jenis, dan pokok yang sama tidak boleh melahirkan dua Virtual
     | Account sekaligus. Tetapi pelanggan yang tadi menjawab "BCA" lalu
     | berganti pikiran ke QRIS memenuhi ketiga syarat itu persis. Tanpa
     | channel ikut jadi syarat setara, yang diterima admin adalah tautan BCA
     | yang sama, dan tidak ada apa pun di layar yang menerangkan kenapa
     | QRIS-nya tidak muncul.
     */
    $jawaban = $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'QRIS'], kepalaDoku())->assertCreated();

    expect($jawaban->json('data.metode'))->toBe('QRIS')
        ->and(PembayaranDoku::where('kode', $daftar->kode)->count())->toBe(2);
});

test('channel yang sama memakai ulang tagihan yang masih hidup', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $satu = $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'QRIS'], kepalaDoku())->assertCreated();

    $dua = $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'QRIS'], kepalaDoku())->assertCreated();

    // Nominalnya ikut sama: kode uniknya tidak diacak ulang, jadi angka yang
    // sudah terlanjur disalin pelanggan ke m-banking tetap berlaku.
    expect($dua->json('data.invoice'))->toBe($satu->json('data.invoice'))
        ->and($dua->json('data.nominal'))->toBe($satu->json('data.nominal'))
        ->and(PembayaranDoku::where('kode', $daftar->kode)->count())->toBe(1);
});

test('channel di luar daftar ditolak sebelum DOKU dipanggil', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'ONLINE_TO_OFFLINE_ALFA'], kepalaDoku())
        ->assertStatus(422);

    Http::assertNothingSent();
});

test('DOKU yang dimatikan menjawab dengan kalimat, bukan galat server', function () {
    config()->set('doku.aktif', false);
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'QRIS'], kepalaDoku())
        ->assertStatus(422)
        ->assertJsonPath('pesan', 'Pembayaran lewat DOKU sedang tidak aktif di server ini.');
});

test('pesanan yang sudah lunas dijawab apa adanya, bukan 500', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    KonfirmasiPembayaran::create([
        'kode' => $daftar->kode, 'jenis' => 'pelunasan', 'nominal' => 8000000,
        'tanggal_transfer' => now()->toDateString(), 'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Bu Sri', 'status' => 'diterima',
    ]);

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'pelunasan', 'metode' => 'QRIS'], kepalaDoku())
        ->assertStatus(422);
});

test('pembuatan halaman bayar tercatat di jejak audit', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'metode' => 'VIRTUAL_ACCOUNT_BCA'], kepalaDoku())->assertCreated();

    /*
     | Dicatat karena ia menyentuh uang orang lain: tautan bayar membawa nama
     | dan nomor telepon pemesan, dan yang membuatnya adalah admin, bukan
     | pelanggan. Pertanyaan "siapa yang membuatkan tagihan ini" harus bisa
     | dijawab setahun kemudian.
     */
    expect(JejakAudit::where('aksi', 'buatkan halaman bayar DOKU')->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Setoran sebagian: nominal yang disebut panitia sendiri
|--------------------------------------------------------------------------
|
| dp, pelunasan, dan angsuran nominalnya dihitung Orcha — dan memang harus
| begitu. Yang tidak punya tempat di ketiganya: panitia yang menyetor "dua
| juta dulu, sisanya minggu depan" di luar jadwal angsuran apa pun. Sebelum
| ini jalan satu-satunya transfer manual, lalu dicocokkan sendiri dengan
| mutasi rekening — yaitu pekerjaan yang justru hendak dihapus Bantu Bayar.
*/

test('nominal yang disebut admin ditagihkan apa adanya, berikut kode uniknya', function () {
    dokuJawab();
    $daftar = rombonganDoku();   // 4 peserta × Rp 2.000.000 = Rp 8.000.000

    $jawaban = $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian', 'nominal' => 2000000], kepalaDoku())
        ->assertCreated()
        ->assertJsonPath('data.jenis', 'sebagian')
        ->assertJsonPath('data.jenis_label', 'Pembayaran Sebagian')
        ->assertJsonPath('data.nominal_pokok', 2000000);

    // Kode unik DITAMBAHKAN, sama seperti jenis lain — itu yang membuat
    // pembayarannya bisa dikenali, dan ia tidak mengurangi tagihan.
    $kodeUnik = $jawaban->json('data.kode_unik');
    expect($kodeUnik)->toBeGreaterThanOrEqual(500)
        ->and($jawaban->json('data.nominal'))->toBe(2000000 + $kodeUnik);

    // Nomor tagihannya terbaca tanpa membuka barisnya: satu pesanan bisa
    // meninggalkan beberapa setoran sebagian.
    expect($jawaban->json('data.invoice'))->toContain('-SB-');

    Http::assertSent(fn ($permintaan) => str_contains($permintaan->url(), '/checkout/v1/payment')
        && $permintaan->data()['order']['amount'] === 2000000 + $kodeUnik);
});

test('nominal yang melebihi sisa tagihan DITOLAK, dengan sisanya disebut', function () {
    /*
     | Yang dicegah di sini bukan galat teknis melainkan kelebihan bayar yang
     | lahir dari ketikan admin sendiri: uang yang sudah masuk gerbang tidak
     | bisa ditarik kembali, ia harus dikembalikan atau disimpan jadi saldo —
     | dua pekerjaan tambahan untuk satu digit yang kelewat.
     */
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian', 'nominal' => 9000000], kepalaDoku())
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($pesan) => str_contains($pesan, 'Rp 8.000.000')
            && str_contains($pesan, 'pelunasan'));

    expect(PembayaranDoku::count())->toBe(0);
    Http::assertNothingSent();
});

test('sisa tagihan dihitung sesudah uang yang sudah masuk, bukan dari total', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    KonfirmasiPembayaran::create([
        'kode' => $daftar->kode, 'jenis' => 'dp', 'kanal' => 'transfer',
        'nominal' => 6000000, 'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA', 'atas_nama_pengirim' => 'Bu Sri', 'status' => 'diterima',
    ]);

    // Sisanya Rp 2.000.000: yang pas boleh, yang lebih sepeser pun tidak.
    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian', 'nominal' => 2000000], kepalaDoku())->assertCreated();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian', 'nominal' => 2000001], kepalaDoku())->assertStatus(422);
});

test('sebagian tanpa nominal ditolak sebelum menyentuh DOKU', function () {
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian'], kepalaDoku())
        ->assertStatus(422)
        ->assertJsonValidationErrors('nominal');

    Http::assertNothingSent();
});

test('nominal yang kelewat kecil ditolak', function () {
    // Di bawah seribu rupiah, kode uniknya lebih besar daripada pokoknya —
    // dan DOKU sendiri menolak nominal sekecil itu.
    dokuJawab();
    $daftar = rombonganDoku();

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian', 'nominal' => 500], kepalaDoku())
        ->assertStatus(422)
        ->assertJsonValidationErrors('nominal');
});

test('nominal yang dikirim pada jenis lain TIDAK menimpa angka hitungan Orcha', function () {
    /*
     | Penjagaan yang paling mudah hilang: begitu endpoint-nya menerima
     | nominal, lemon yang keliru mengirimkannya pada jenis 'dp' bisa
     | menentukan sendiri besar uang mukanya. Nominal hanya berlaku untuk
     | 'sebagian'; di jenis lain ia diabaikan, bukan dipakai.
     */
    dokuJawab();
    $daftar = rombonganDoku();

    // Persennya dibaca dari config, bukan diketik: aturan DP milik Orcha, dan
    // yang diuji di sini bukan besarnya DP melainkan bahwa angka dari
    // pemanggil TIDAK dipakai.
    $dp = 8000000 * (int) config('orcha.pembayaran.dp_persen') / 100;

    $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'dp', 'nominal' => 1000], kepalaDoku())
        ->assertCreated()
        ->assertJsonPath('data.nominal_pokok', (int) $dp);
});

test('setoran sebagian yang dibayar tercatat sebagai pembayaran sebagian, bukan DP', function () {
    /*
     | Yang dibaca admin berikutnya adalah daftar Uang Masuk. Setoran di luar
     | jadwal yang tercatat sebagai "Uang Muka (DP)" membuat satu pesanan
     | tampak punya dua DP — dan yang memeriksanya kemudian tidak punya cara
     | tahu mana yang sebenarnya uang muka.
     */
    dokuJawab();
    $daftar = rombonganDoku();

    $jawaban = $this->postJson("/api/v1/pendaftaran/{$daftar->id}/bayar-doku",
        ['jenis' => 'sebagian', 'nominal' => 2000000], kepalaDoku())->assertCreated();

    $bayar = PembayaranDoku::where('invoice', $jawaban->json('data.invoice'))->firstOrFail();

    expect($bayar->jenis)->toBe('sebagian');
    expect(config('orcha.jenis_pembayaran')[$bayar->jenis])->toBe('Pembayaran Sebagian');
});
