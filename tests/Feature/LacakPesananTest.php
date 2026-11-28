<?php

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use Livewire\Volt\Volt;

/**
 * "Pesanan saya sekarang bagaimana?"
 *
 * Pelanggan hanya menerima surat dua kali — saat mengirim formulir dan saat
 * pembayarannya diperiksa. Di antara keduanya ia buta, sehingga tiap
 * pertanyaan itu berubah jadi percakapan WhatsApp yang harus dijawab manusia
 * satu per satu, padahal jawabannya sudah tersimpan seluruhnya.
 */
beforeEach(function () {
    $this->pendaftaran = PendaftaranOpenTrip::create([
        'nama' => 'Budi Santoso',
        'whatsapp' => '081234567890',
        'jumlah_peserta' => 2,
        'nama_paket' => 'Open Trip Banyuwangi',
        'tanggal_berangkat' => now()->addMonth()->toDateString(),
        'status' => 'dp_masuk',
    ]);
});

test('halaman lacak pesanan bisa dibuka publik', function () {
    $this->get(route('lacak-pesanan'))
        ->assertOk()
        ->assertSee('Lacak Pesanan')
        ->assertSee('Kode pesanan');
});

test('kode dan nomor yang cocok menampilkan status pesanan', function () {
    Volt::test('public.open-trip.lacak-pesanan')
        ->set('kode', $this->pendaftaran->kode)
        ->set('empatDigit', '7890')
        ->call('lihat')
        ->assertSee('DP Masuk')
        ->assertSee('Budi Santoso')
        ->assertSee('Open Trip Banyuwangi')
        // Statusnya diterjemahkan jadi kalimat, bukan cuma lencana. "DP Masuk"
        // tidak memberi tahu apa yang harus dikerjakan berikutnya.
        ->assertSee('kursi Anda terkunci');
});

test('halaman lacak menampilkan bukti yang sudah dikirim beserta statusnya', function () {
    KonfirmasiPembayaran::create([
        'kode' => $this->pendaftaran->kode,
        'jenis' => 'dp',
        'nominal' => 500000,
        'tanggal_transfer' => now()->toDateString(),
        'bank_pengirim' => 'BCA',
        'atas_nama_pengirim' => 'Budi Santoso',
        'status' => 'ditolak',
        'catatan_admin' => 'Nominalnya kurang Rp 50.000 dari uang muka.',
    ]);

    /*
     | Alasan penolakan ikut ditampilkan. Tanpa itu pelanggan cuma tahu
     | "ditolak" tanpa tahu harus berbuat apa — dan satu-satunya jalan
     | mengetahuinya adalah bertanya lewat WhatsApp, yang berarti alasan yang
     | sudah ditulis admin harus ditulis ulang oleh manusia lain.
     */
    Volt::test('public.open-trip.lacak-pesanan')
        ->set('kode', $this->pendaftaran->kode)
        ->set('empatDigit', '7890')
        ->call('lihat')
        ->assertSee('Rp 500.000')
        ->assertSee('Nominalnya kurang Rp 50.000 dari uang muka.');
});

test('halaman lacak menyebut peserta yang belum mengisi formulir kesehatan', function () {
    // Kolomnya daftar_peserta; `peserta` adalah aksesor yang membacanya.
    $this->pendaftaran->update([
        'daftar_peserta' => [['nama' => 'Budi Santoso'], ['nama' => 'Siti Aminah']],
    ]);

    /*
     | Namanya disebut satu per satu, bukan cuma "1 dari 2 sudah". Angka saja
     | memaksa ketua rombongan menanyai semua anggotanya lagi untuk tahu siapa
     | yang belum.
     */
    Volt::test('public.open-trip.lacak-pesanan')
        ->set('kode', $this->pendaftaran->kode)
        ->set('empatDigit', '7890')
        ->call('lihat')
        ->assertSee('Siti Aminah')
        ->assertSee('Belum mengisi');
});

test('nomor yang salah tidak membuka apa pun', function () {
    /*
     | Halaman ini menampilkan lebih banyak daripada halaman mana pun — status,
     | tagihan, riwayat pembayaran, nama peserta — jadi justru di sini
     | penjagaannya paling penting.
     */
    Volt::test('public.open-trip.lacak-pesanan')
        ->set('kode', $this->pendaftaran->kode)
        ->set('empatDigit', '0000')
        ->call('lihat')
        ->assertDontSee('Budi Santoso')
        ->assertDontSee('Open Trip Banyuwangi')
        ->assertSee('tidak cocok');
});

test('tautan berparameter kode saja tidak membuka pesanan', function () {
    // Tautan ikut tersalin ke mana-mana; yang memegangnya belum tentu
    // pemesannya.
    $this->get(route('lacak-pesanan', ['kode' => $this->pendaftaran->kode]))
        ->assertOk()
        ->assertDontSee('Budi Santoso')
        ->assertDontSee('DP Masuk');
});

test('hasil lacak tersusun dua kolom, dan tagihan selalu sebelum formulir kesehatan', function () {
    /*
     | Hasil pencarian ini lima panel. Satu lajur sempit di tengah layar lebar
     | berarti menggulung berlayar-layar untuk membaca yang sebagian besar muat
     | berdampingan — dan yang paling dicari, SISA TAGIHAN, justru paling jauh
     | dari mata saat halaman pertama terbuka.
     |
     | Yang dijaga di sini bukan rupanya melainkan URUTAN MARKAHNYA, karena
     | itulah yang menentukan apa yang dibaca lebih dulu di layar sempit:
     | tagihan HARUS mendahului formulir kesehatan. Menaruh kesiapan peserta di
     | atasnya memaksa orang menggulungnya dulu untuk melihat sisa utangnya.
     |
     | Di layar lebar urutan itu tidak terasa — kolom uang menempati dua baris
     | di sebelah kanan — jadi kekeliruannya hanya terlihat di ponsel, tempat
     | yang paling jarang diperiksa.
     */
    /*
     | Harga jualnya diisi DI SINI. Pendaftaran bawaan berkas ini dibuat tanpa
     | harga, dan TagihanPesanan::untuk() memulangkan array kosong untuk
     | pesanan yang memang belum berharga — panel tagihannya tidak tergambar
     | sama sekali, dan ujinya merah sambil menunjuk urutan yang sebenarnya
     | tidak salah.
     */
    $this->pendaftaran->update(['harga_jual' => 785_000]);

    $isi = Volt::test('public.open-trip.lacak-pesanan')
        ->set('kode', $this->pendaftaran->kode)
        ->set('empatDigit', '7890')
        ->call('lihat')
        ->html();

    $tagihan = strpos($isi, 'Tagihan.');
    $kesehatan = strpos($isi, 'Formulir kesehatan.');

    expect($tagihan)->not->toBeFalse('panel tagihan tidak tergambar')
        ->and($kesehatan)->not->toBeFalse('panel formulir kesehatan tidak tergambar')
        ->and($tagihan)->toBeLessThan($kesehatan);

    // Dan petaknya memang dua kolom, bukan satu lajur.
    $blade = preg_replace(
        ['/\{\{--.*?--\}\}/s', '#/\*.*?\*/#s'],
        '',
        file_get_contents(resource_path('views/livewire/public/open-trip/lacak-pesanan.blade.php'))
    );

    expect($blade)->toContain('lg:grid-cols-12')
        ->and($blade)->toContain('lg:col-span-7')
        ->and($blade)->toContain('lg:col-span-5')
        // Kolom uang menempati DUA baris supaya kesiapan peserta kembali ke
        // bawah kartu status di layar lebar, tanpa menyisakan bidang kosong.
        ->and($blade)->toContain('lg:row-span-2')
        ->and($blade)->not->toContain('max-w-3xl');
});
