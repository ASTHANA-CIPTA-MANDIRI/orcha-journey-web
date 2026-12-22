<?php

use App\Models\OpenTrip\Angsuran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\RencanaAngsuran;
use App\Support\TagihanPesanan;

/*
 | Cicilan untuk SEWA KENDARAAN.
 |
 | Permintaan pemilik proyek 22 Des 2026: "untuk pembayaran yang dibantu admin
 | — transfer atau DOKU — DP-nya sama seperti pendaftaran trip yaitu 30%, dan
 | bisa dibuat cicilan juga, minimal total 1 juta baru bisa cicilan".
 |
 | Dua-duanya sudah ADA mesinnya dan tidak perlu ditulis ulang:
 |
 |   DP 30% — TagihanPesanan::persenDp() memulangkan
 |   orcha.pembayaran.dp_persen untuk pesanan apa pun yang bukan study tour,
 |   penyewaan termasuk. Yang kurang bukan hitungannya melainkan JALANNYA:
 |   lemon tidak pernah menyebut angkanya, jadi admin memilih "uang muka"
 |   tanpa tahu berapa yang akan ditagihkan.
 |
 |   AMBANG SATU JUTA — orcha.pembayaran.angsuran.tangga sudah menyebutnya
 |   sejak 28 Nov 2026, dan RencanaAngsuran sudah menerima PenyewaanKendaraan
 |   sejak lama. Yang belum ada cuma pintunya: AngsuranController hanya
 |   menerima PendaftaranOpenTrip, dan tidak ada rute /penyewaan/{id}/angsuran.
 |
 | Jadi yang dibangun putaran ini pintunya, bukan aturannya — dan uji di bawah
 | menjaga supaya aturannya tetap SATU, bukan disalin ke jalur kedua.
 */

function kepalaAngsuranSewa(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-angsuran-sewa');

    return ['X-Orcha-Key' => 'kunci-uji-angsuran-sewa', 'Accept' => 'application/json'];
}

function sewaAngsuran(int $biaya, int $mulaiHariLagi): PenyewaanKendaraan
{
    return PenyewaanKendaraan::create([
        'nama' => 'Budi Santoso', 'whatsapp' => '081234567890', 'car_id' => 1,
        'nama_kendaraan' => 'Hiace Premio', 'transmisi' => 'Manual',
        'satuan' => 'hari', 'durasi' => 3,
        'tanggal_mulai' => now()->addDays($mulaiHariLagi)->toDateString(),
        'jam_mulai' => '08:00', 'dengan_sopir' => true, 'lokasi_antar' => 'Jogja',
        'estimasi_biaya' => $biaya, 'status' => 'baru',
    ])->fresh();
}

test('DP sewa 30 persen, angka yang sama dengan pendaftaran trip', function () {
    /*
     | Inti permintaannya, dan dijaga dari CONFIG — bukan dari angka 30 yang
     | diketik di uji. Kalau suatu hari persennya diubah, yang harus berubah
     | satu baris di config; uji yang memaku 30 justru memaksa orang mengubah
     | dua tempat, dan tempat kedua itulah yang terlupa.
     */
    $sewa = sewaAngsuran(5_000_000, 60);
    $persen = (int) config('orcha.pembayaran.dp_persen');

    $tagihan = TagihanPesanan::untuk($sewa);

    expect($persen)->toBe(30)
        ->and($tagihan['dp_persen'])->toBe($persen)
        ->and($tagihan['dp'])->toBe((int) round(5_000_000 * $persen / 100))
        ->and($tagihan['dp_teks'])->toBe('Rp 1.500.000');
});

test('DP sewa ikut dikirim ke lemon lewat tagihan pesanan', function () {
    /*
     | Lemon tidak boleh menghitung 30% sendiri. Dua tempat yang menghitung
     | uang muka adalah dua tempat yang bisa berbeda, dan yang membacanya
     | lewat WhatsApp tidak punya cara tahu mana yang benar.
     */
    $sewa = sewaAngsuran(5_000_000, 60);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id, kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.tagihan.dp', 1_500_000)
        ->assertJsonPath('data.tagihan.dp_persen', 30)
        ->assertJsonPath('data.tagihan.dp_teks', 'Rp 1.500.000');
});

test('sewa sejuta ke atas boleh dicicil, di bawahnya tidak', function () {
    /*
     | Ambangnya dibaca dari config, bukan dituliskan di sini — pesan
     | penolakan pun merakit kalimatnya dari min('min_total'), jadi tidak ada
     | angka kedua yang bisa ketinggalan diubah.
     */
    $ambang = (int) collect(config('orcha.pembayaran.angsuran.tangga'))->min('min_total');

    expect($ambang)->toBe(1_000_000);

    // Tepat di ambang: boleh. Perbatasan diuji di perbatasannya, bukan di
    // tengah rentang — ">=" yang keliru jadi ">" hanya terlihat di sini.
    $pas = sewaAngsuran($ambang, 60);

    $this->getJson('/api/v1/penyewaan/'.$pas->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.boleh_diangsur', true)
        ->assertJsonPath('data.maks_termin', 3);

    // Serupiah di bawahnya: tidak, dan alasannya disebut.
    $kurang = sewaAngsuran($ambang - 1, 60);

    $data = $this->getJson('/api/v1/penyewaan/'.$kurang->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data');

    expect($data['boleh_diangsur'])->toBeFalse()
        ->and($data['alasan'])->toContain('di bawah ambang angsuran')
        ->and($data['alasan'])->toContain('Rp 1.000.000');
});

test('tangga yang sama dengan trip: sepuluh juta membuka 5 termin', function () {
    // Satu tangga untuk dua jenis pesanan. Tangga kedua berarti dua aturan
    // yang suatu hari berbeda, dan bedanya baru ketahuan dari keluhan.
    $besar = sewaAngsuran(12_000_000, 120);

    $this->getJson('/api/v1/penyewaan/'.$besar->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.maks_termin', 5);
});

test('termin pertama sebesar UANG MUKA 30 persen, bukan sepertiga rata', function () {
    /*
     | Unit ditahan setelah uang muka masuk. Termin pertama yang lebih kecil
     | berarti unit tertahan berhari-hari oleh pembayaran seuprit — persis
     | hal yang membuat nominal bebas ditolak, cuma pindah tempat.
     */
    $sewa = sewaAngsuran(5_000_000, 90);

    $data = $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data');

    $tiga = collect($data['pilihan'])->firstWhere('jumlah_termin', 3);

    expect($tiga['termin'][0]['nominal'])->toBe(1_500_000)
        // Dan jumlah seluruh terminnya PAS dengan totalnya: pembulatan ke
        // ribuan diserap termin terakhir, bukan dibiarkan jadi selisih receh
        // yang baru ketahuan saat penyewa melunasi.
        ->and(collect($tiga['termin'])->sum('nominal'))->toBe(5_000_000);
});

test('rencana cicilan sewa dibuat, dibaca lagi, lalu dibatalkan', function () {
    $sewa = sewaAngsuran(5_000_000, 90);

    $this->withHeaders(kepalaAngsuranSewa())
        ->postJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', ['jumlah_termin' => 3])
        ->assertCreated()
        ->assertJsonPath('data.jumlah_termin', 3);

    /*
     | Totalnya ikut TERSIMPAN, dan itu bukan basa-basi.
     |
     | RencanaAngsuran dulu menyimpan $pesanan->omzet — atribut yang TIDAK
     | ADA pada PenyewaanKendaraan. Yang keluar bukan rencana tanpa total
     | melainkan galat basis data mentah (kolomnya NOT NULL), dan yang
     | dibaca admin "SQLSTATE[23000]". Tidak ada yang merah sebelum jalur ini
     | dibuka karena tidak satu pun rencana sewa pernah terbit.
     */
    $rencana = Angsuran::aktifUntuk($sewa->kode);

    expect($rencana)->not->toBeNull()
        ->and($rencana->total)->toBe(5_000_000);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.rencana.jumlah_termin', 3)
        ->assertJsonPath('data.rencana.termin.0.status', 'menunggu');

    $this->withHeaders(kepalaAngsuranSewa())
        ->deleteJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran')
        ->assertOk()
        // Kalimat penutupnya menyebut patokan SEWA, bukan "sebelum
        // berangkat": tidak ada yang berangkat di pesanan sewa, dan kalimat
        // yang tidak cocok dengan pesanannya membuat admin ragu ia sedang
        // melihat layar yang benar.
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'unit diserahkan'));

    expect(Angsuran::aktifUntuk($sewa->kode))->toBeNull();
});

test('jumlah termin di luar yang diizinkan ditolak SERVER, bukan cuma layar', function () {
    /*
     | Batas terminnya bergantung pada tanggal mulai sewa, dan tanggal itu
     | bisa berubah antara layar dibuka dan tombol ditekan. Layar boleh
     | dilewati; endpoint tidak.
     */
    $sewa = sewaAngsuran(5_000_000, 90);

    $this->withHeaders(kepalaAngsuranSewa())
        ->postJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', ['jumlah_termin' => 5])
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'Maksimal 3'));

    expect(Angsuran::aktifUntuk($sewa->kode))->toBeNull();
});

test('sewa yang mulainya sudah dekat tidak bisa dicicil', function () {
    /*
     | Bukan karena harganya — lima juta jauh di atas ambang. Karena
     | KALENDERNYA: tidak ada jarak untuk satu termin pun sebelum unitnya
     | diserahkan, dan biaya operasionalnya sudah keluar sebelum itu.
     |
     | Ini batasan yang paling mudah terlupa, dan akibat melupakannya bukan
     | penyewa tertolong melainkan unit yang berangkat belum dibayar.
     |
     | Tujuh hari adalah PERBATASANNYA sejak jaraknya turun ke tujuh: tenggat
     | H+7, termin pertama besok, tersedia 6 hari — kurang sehari dari satu
     | jarak. Delapan hari sudah boleh, dan itu diuji di bawah.
     */
    $mepet = sewaAngsuran(5_000_000, 7);

    $data = $this->getJson('/api/v1/penyewaan/'.$mepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data');

    expect($data['boleh_diangsur'])->toBeFalse()
        ->and($data['alasan'])->toContain('tenggat pelunasan tidak cukup');
});

test('tenggat sewa SAAT UNIT DISERAHKAN, bukan H-5 seperti trip', function () {
    /*
     | config('orcha.pembayaran.pelunasan_sewa_kendaraan') sudah menyebutnya
     | "saat unit diserahkan" sejak lama, tapi RencanaAngsuran memotong 5 hari
     | untuk kedua jenis pesanan. Tidak ada yang merah karena tidak satu pun
     | rencana angsuran sewa pernah terbit — jalurnya memang belum ada.
     |
     | Lima hari itu menentukan: ia selisih antara "3 termin muat" dan
     | "cuma 2".
     |
     | Dibuktikan di perbatasannya, dan perbatasannya PINDAH saat jarak sewa
     | turun dari 14 ke 7 hari (22 Des 2026). Dulu 29 hari; dengan jarak
     | tujuh, 29 hari lolos juga kalau lima harinya masih dipotong — ujinya
     | tetap hijau sambil berhenti membuktikan apa pun.
     |
     | Sekarang: mulai 15 hari lagi. Tenggat = H+15, termin pertama besok
     | (H+1), tersedia 14 hari = tepat dua jarak tujuh → 3 termin. Kalau lima
     | hari itu masih dipotong, tersedia 9 hari dan yang muat cuma 2.
     */
    $sewa = sewaAngsuran(5_000_000, 15);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.maks_termin', 3);

    // Dan termin terakhirnya mendarat TEPAT di hari unit diserahkan.
    $jadwal = RencanaAngsuran::susun($sewa, 3);

    expect(end($jadwal)['jatuh_tempo']->toDateString())
        ->toBe($sewa->tanggal_mulai->toDateString());
});

test('trip TIDAK ikut berubah: tenggatnya tetap H-5 sebelum berangkat', function () {
    /*
     | Pembanding, dan wajib ada: perubahan tenggat sewa dikerjakan di metode
     | yang dipakai KEDUA jenis pesanan. Tanpa penjaga ini, cabang yang
     | keliru memindahkan tenggat trip pun lolos tanpa satu uji merah.
     */
    $trip = PendaftaranOpenTrip::create([
        'nama' => 'Siti', 'whatsapp' => '0812', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Bromo',
        'tanggal_berangkat' => now()->addDays(60)->toDateString(),
    ])->fresh();

    $jadwal = RencanaAngsuran::susun($trip, 2);
    $hari = (int) config('orcha.pembayaran.pelunasan_hari_sebelum');

    expect(end($jadwal)['jatuh_tempo']->toDateString())
        ->toBe($trip->tanggal_berangkat->copy()->subDays($hari)->toDateString());
});

test('jarak antar termin sewa TUJUH hari: mulai 8 hari lagi sudah bisa dicicil', function () {
    /*
     | Permintaan pemilik proyek 22 Des 2026, sesudah diberi tahu bahwa jarak
     | 14 hari membuat cicilan sewa praktis tidak pernah tersedia: "buat jarak
     | antar termin khusus sewa 7 hari".
     |
     | Perbatasannya diuji, bukan tengah rentangnya. Mulai 8 hari lagi:
     | tenggat = H+8 (hari unit diserahkan), termin pertama besok (H+1),
     | tersedia 7 hari = TEPAT satu jarak → 2 termin.
     |
     | Dengan jarak empat belas, intdiv(7, 14) + 1 = 1 dan pilihannya kelabu —
     | jadi uji ini merah kalau angkanya kembali ikut trip.
     */
    $sewa = sewaAngsuran(5_000_000, 8);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.boleh_diangsur', true)
        ->assertJsonPath('data.maks_termin', 2);

    // Dan terminnya benar-benar bisa diterbitkan, bukan cuma ditawarkan:
    // yang terakhir mendarat tepat di hari unit diserahkan.
    $jadwal = RencanaAngsuran::susun($sewa, 2);

    expect($jadwal)->toHaveCount(2)
        ->and(end($jadwal)['jatuh_tempo']->toDateString())
        ->toBe($sewa->tanggal_mulai->toDateString());
});

test('jarak trip TIDAK ikut turun: tetap empat belas hari', function () {
    /*
     | Pembanding, dan wajib ada: jaraknya dipisah di dalam metode yang
     | dipakai KEDUA jenis pesanan. Cabang yang keliru — atau satu kunci
     | config yang diubah alih-alih ditambah — menurunkan jarak trip pun
     | tanpa satu uji merah.
     |
     | Perbatasan trip: berangkat 20 hari lagi, tenggat H-5 = H+15, termin
     | pertama besok, tersedia 14 hari = tepat satu jarak empat belas → 2
     | termin. Kalau trip ikut turun ke tujuh, 14 hari jadi dua jarak dan
     | jawabannya 3.
     */
    $trip = PendaftaranOpenTrip::create([
        'nama' => 'Rina', 'whatsapp' => '0813', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Dieng',
        'tanggal_berangkat' => now()->addDays(20)->toDateString(),
    ])->fresh();

    expect(RencanaAngsuran::maksTermin($trip))->toBe(2)
        ->and(RencanaAngsuran::jarakHari($trip))->toBe(14)
        ->and(RencanaAngsuran::jarakHari(sewaAngsuran(5_000_000, 20)))->toBe(7);
});

test('alasan penolakan sewa menyebut TUJUH hari, bukan angka trip', function () {
    /*
     | Angka yang disebut harus angka yang menolak. Pesannya dulu membaca
     | kunci config trip langsung, jadi sewa yang ditolak karena jaraknya
     | tujuh hari tetap berbunyi "minimal 14 hari" — admin membacanya lalu
     | menunda pesanan seminggu lebih lama daripada perlu, atau menyimpulkan
     | cicilan sewa tidak mungkin sama sekali.
     */
    $mepet = sewaAngsuran(5_000_000, 5);

    $alasan = $this->getJson('/api/v1/penyewaan/'.$mepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasan)->toContain('minimal 7 hari')
        ->and($alasan)->not->toContain('14 hari');

    // Pembanding: trip yang ditolak karena kalender tetap menyebut 14.
    $tripMepet = PendaftaranOpenTrip::create([
        'nama' => 'Joko', 'whatsapp' => '0814', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Bromo',
        'tanggal_berangkat' => now()->addDays(6)->toDateString(),
    ])->fresh();

    $alasanTrip = $this->getJson('/api/v1/pendaftaran/'.$tripMepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasanTrip)->toContain('minimal 14 hari');
});

test('jalur angsuran sewa tetap berkunci', function () {
    // Rencana pembayaran adalah informasi pesanan orang. Tanpa kunci, siapa
    // pun yang menebak nomornya bisa membacanya — dan membuatkannya.
    $sewa = sewaAngsuran(5_000_000, 90);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', ['Accept' => 'application/json'])
        ->assertStatus(401);

    $this->postJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran',
        ['jumlah_termin' => 3], ['Accept' => 'application/json'])
        ->assertStatus(401);
});

test('alasan penolakan menyebut TANGGALNYA, bukan cuma aturannya', function () {
    /*
     | Dilaporkan pemilik proyek 22 Des 2026: "untuk termin nya di mana?".
     |
     | Pilihan cicilannya tidak hilang — ia memang disembunyikan untuk pesanan
     | yang tidak memenuhi syarat, dan kalimat penolakannya sudah tampil. Yang
     | kurang: kalimat itu cuma menyebut ATURAN ("butuh jarak minimal 7 hari")
     | tanpa satu pun angka yang bisa dicocokkan admin.
     |
     | Dan di layar sewa salah-bacanya hampir pasti: yang tertulis besar di
     | sana "ditunggu kembali", sedangkan tenggat yang menolak adalah tanggal
     | MULAI sewanya. Admin yang mencocokkan dua tanggal itu akan menyimpulkan
     | kalimatnya salah, lalu mencari pilihan yang disangkanya hilang.
     |
     | Jadi yang dijaga di sini bukan kerapian kalimat: ia yang menentukan
     | apakah admin berhenti mencari atau terus mengira layarnya rusak.
     */
    $mepet = sewaAngsuran(5_000_000, 4);

    $alasan = $this->getJson('/api/v1/penyewaan/'.$mepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasan)
        // Aturannya tetap disebut — penjaga lama bergantung padanya.
        ->toContain('minimal 7 hari')
        // Kata patokannya KHAS SEWA: "mulai", bukan "jatuh tempo pelunasan".
        ->toContain('Sewanya mulai ')
        ->toContain($mepet->tanggal_mulai->translatedFormat('j F Y'))
        // Sisa harinya disebut angka, supaya bisa dicocokkan sendiri.
        ->toContain('tinggal 3 hari');

    /*
     | Trip memakai kata yang BERBEDA, dan itu bukan selera: tenggat trip
     | jatuh beberapa hari SEBELUM berangkat, jadi "tripnya mulai" akan
     | menyebut tanggal yang bukan tanggal yang menolaknya.
     */
    $trip = PendaftaranOpenTrip::create([
        'nama' => 'Joko', 'whatsapp' => '0814', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Bromo',
        'tanggal_berangkat' => now()->addDays(10)->toDateString(),
    ])->fresh();

    expect($this->getJson('/api/v1/pendaftaran/'.$trip->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()->json('data.alasan'))
        ->toContain('Pelunasannya jatuh tempo ')
        ->not->toContain('Sewanya mulai');
});

test('tenggat yang sudah lewat tidak berbunyi "tinggal minus sekian hari"', function () {
    /*
     | Keadaan yang sah: pesanan yang sewanya sudah mulai tapi belum lunas.
     | "Tinggal -3 hari" adalah kalimat yang membuat orang berhenti membaca
     | dan bertanya — dan yang bertanya tentang kalimatnya berhenti membaca
     | isinya.
     */
    $lewat = sewaAngsuran(5_000_000, -3);

    $alasan = $this->getJson('/api/v1/penyewaan/'.$lewat->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasan)->toContain('tenggatnya sudah lewat')
        ->not->toContain('tinggal -');
});
