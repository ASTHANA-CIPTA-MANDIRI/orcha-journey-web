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
