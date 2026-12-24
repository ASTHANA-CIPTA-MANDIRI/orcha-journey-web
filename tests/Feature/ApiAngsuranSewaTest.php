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
    $ambang = (int) collect(config('orcha.pembayaran.angsuran.tangga_sewa'))->min('min_total');

    expect($ambang)->toBe(1_000_000);

    // Tepat di ambang: boleh. Perbatasan diuji di perbatasannya, bukan di
    // tengah rentang — ">=" yang keliru jadi ">" hanya terlihat di sini.
    $pas = sewaAngsuran($ambang, 60);

    $this->getJson('/api/v1/penyewaan/'.$pas->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.boleh_diangsur', true)
        /*
         | LIMA CICILAN, enam termin — dan keduanya ditegaskan, karena
         | keduanya dikirim dan dua layar membaca yang berbeda.
         |
         | Uang muka terhitung termin pertama dan BUKAN cicilan: "dp tidak di
         | hitung sebagai cicilan", 22 Des 2026. Trip pada total yang sama
         | tetap berhenti di tiga termin; penjaganya di ApiAngsuranTest.
         |
         | Enam puluh hari menyisakan ruang kalender untuk sembilan termin,
         | jadi yang membatasi di sini benar-benar tangga harganya.
         */
        ->assertJsonPath('data.maks_termin', 6)
        ->assertJsonPath('data.maks_cicilan', 5)
        ->assertJsonPath('data.min_termin', 3)
        ->assertJsonPath('data.min_cicilan', 2)
        /*
         | Pilihannya PERSIS 2x, 3x, 4x, 5x cicilan — itu yang disebut pemilik
         | proyek, dan "1x cicilan" sengaja tidak ada: uang muka lalu sisanya
         | sekali lagi sudah punya bentuknya sendiri (DP, lalu Pelunasan).
         */
        ->assertJsonPath('data.pilihan', fn ($p) => collect($p)->pluck('jumlah_cicilan')->all() === [2, 3, 4, 5]);

    // Serupiah di bawahnya: tidak, dan alasannya disebut.
    $kurang = sewaAngsuran($ambang - 1, 60);

    $data = $this->getJson('/api/v1/penyewaan/'.$kurang->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data');

    expect($data['boleh_diangsur'])->toBeFalse()
        ->and($data['alasan'])->toContain('di bawah ambang angsuran')
        ->and($data['alasan'])->toContain('Rp 1.000.000');
});

test('sewa besar berhenti di 5 termin, tidak menaik lagi', function () {
    /*
     | Dulu uji ini bernama "tangga yang sama dengan trip" dan itu BENAR
     | sampai 22 Des 2026: satu tangga untuk dua jenis pesanan, dan dua belas
     | juta membuka 5 termin lewat jenjang sepuluh juta.
     |
     | Sejak tangga sewa dipisah, angkanya tetap 5 tetapi SEBABNYA berganti —
     | sekarang 5 adalah atapnya, dicapai sudah sejak sejuta. Namanya ikut
     | diganti karena nama yang menyebut sebab yang sudah tidak berlaku lebih
     | menyesatkan daripada tidak ada nama: yang membacanya nanti akan
     | menyimpulkan kedua tangga masih satu.
     */
    $besar = sewaAngsuran(12_000_000, 120);

    $this->getJson('/api/v1/penyewaan/'.$besar->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.maks_cicilan', 5)
        ->assertJsonPath('data.maks_termin', 6);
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

    /*
     | ENAM, karena lima sudah BOLEH sejak tangga sewa dipisah 22 Des 2026.
     | Angka yang diminta di sini harus satu di atas batasnya, kalau tidak
     | ujinya berhenti menguji penolakan dan mulai menguji penerimaan —
     | diam-diam, sambil tetap hijau kalau penolakannya ikut longgar.
     |
     | Kalendernya sengaja lapang (90 hari = ruang 13 termin) supaya yang
     | menolak benar-benar tangganya.
     */
    $this->withHeaders(kepalaAngsuranSewa())
        ->postJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', ['jumlah_termin' => 7])
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'maksimal 6 termin'));

    /*
     | Dan LANTAInya ditolak juga, di endpoint — bukan cuma tidak ditawarkan
     | di layar. Muatan bisa dikirim tanpa pernah melewati layar mana pun,
     | dan "uang muka + 1 cicilan" yang lolos dari pintu ini akan terbit
     | sebagai jadwal yang tidak pernah ada tombolnya.
     */
    $this->withHeaders(kepalaAngsuranSewa())
        ->postJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', ['jumlah_termin' => 2])
        ->assertStatus(422)
        ->assertJsonPath('pesan', fn ($p) => str_contains($p, 'Minimal 3'));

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
     | Perbatasannya PINDAH ke dua hari sejak jarak minimalnya dicabut
     | (22 Des 2026). Mulai lusa: tenggat H+2, termin pertama besok, tersisa
     | satu hari — cuma satu tanggal untuk ditempati, sedangkan cicilan
     | paling sedikit dua. Tiga hari sudah boleh, dan itu diuji di bawah.
     |
     | Yang menolak di sini kalendernya, bukan aturan: tidak ada dua tanggal
     | berbeda sebelum unitnya berangkat.
     */
    $mepet = sewaAngsuran(5_000_000, 2);

    $data = $this->getJson('/api/v1/penyewaan/'.$mepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data');

    expect($data['boleh_diangsur'])->toBeFalse()
        ->and($data['alasan'])->toContain('Waktunya cuma cukup untuk 1 cicilan')
        // Dan BUKAN aturan jarak: sewa tidak punya jarak minimal lagi, dan
        // aturan palsu membuat admin menggeser tanggal yang tidak menolak.
        ->and($data['alasan'])->not->toContain('jarak minimal');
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
     | Dibuktikan di perbatasannya, dan perbatasannya sudah PINDAH dua kali
     | pada 22 Des 2026: jarak sewa turun 14 → 7, lalu dicabut sama sekali.
     | Tanpa jarak minimal, yang membatasi tinggal banyaknya HARI — jadi
     | perbatasan lima-harinya diuji di tempat yang paling sempit.
     |
     | Mulai 3 hari lagi: tenggat = H+3, termin pertama besok (H+1), tersedia
     | 2 hari → 3 termin. Kalau lima hari itu masih dipotong, tenggatnya
     | jatuh SEBELUM termin pertama dan yang muat cuma 1.
     */
    $sewa = sewaAngsuran(5_000_000, 3);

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

    // Tiga termin, bukan dua: lantai termin trip naik ke 3 pada 24 Des 2026,
    // dan susun() memulangkan [] di bawah lantainya. Yang diuji di sini
    // TENGGATNYA, jadi jumlah terminnya cuma harus sah.
    $jadwal = RencanaAngsuran::susun($trip, 3);
    $hari = (int) config('orcha.pembayaran.pelunasan_hari_sebelum');

    expect(end($jadwal)['jatuh_tempo']->toDateString())
        ->toBe($trip->tanggal_berangkat->copy()->subDays($hari)->toDateString());
});

test('tanpa jarak minimal: sewa yang mulai 3 hari lagi sudah bisa dicicil', function () {
    /*
     | Permintaan pemilik proyek 22 Des 2026, sesudah diberi tahu bahwa jarak
     | 14 hari membuat cicilan sewa praktis tidak pernah tersedia: "buat jarak
     | antar termin khusus sewa 7 hari".
     |
     | Permintaan pemilik proyek 22 Des 2026, sesudah membaca penolakan pada
     | sewa yang mulai 8 hari lagi: "untuk cicilan jangan berikan jarak
     | minimal".
     |
     | Perbatasannya diuji, bukan tengah rentangnya. Mulai 3 hari lagi:
     | tenggat = H+3 (hari unit diserahkan), termin pertama besok (H+1),
     | tersisa 2 hari → 3 termin = uang muka + 2 cicilan, lantai sewa.
     |
     | Dengan jarak tujuh, intdiv(2, 7) + 1 = 1 dan pilihannya kelabu; dengan
     | empat belas pun sama. Jadi uji ini merah kalau jaraknya kembali.
     */
    $sewa = sewaAngsuran(5_000_000, 3);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.boleh_diangsur', true)
        ->assertJsonPath('data.maks_termin', 3)
        ->assertJsonPath('data.maks_cicilan', 2);

    // Dan terminnya benar-benar bisa diterbitkan, bukan cuma ditawarkan:
    // yang terakhir mendarat tepat di hari unit diserahkan.
    $jadwal = RencanaAngsuran::susun($sewa, 3);

    expect($jadwal)->toHaveCount(3)
        ->and(end($jadwal)['jatuh_tempo']->toDateString())
        ->toBe($sewa->tanggal_mulai->toDateString())
        /*
         | Dan tanggalnya BERBEDA satu sama lain. Tanpa jarak minimal, dua
         | cicilan yang jatuh di hari yang sama adalah bentuk gagal yang
         | paling mungkin — dan ia tidak akan membuat apa pun merah, cuma
         | menghasilkan dua tagihan yang mustahil dibedakan penyewa.
         */
        ->and(collect($jadwal)->pluck('jatuh_tempo')->map->toDateString()->unique())
        ->toHaveCount(3);
});

test('sewa yang cuma muat SATU cicilan ditolak, dan alasannya menyebut angkanya', function () {
    /*
     | Akibat langsung dari lantai 2 cicilan, dan yang paling mudah terbaca
     | sebagai kemunduran kalau kalimatnya diam: mulai 8 hari lagi dulu masih
     | menawarkan "uang muka + 1 cicilan". Sekarang tidak.
     |
     | Bukan karena tidak ada ruang — ruangnya ada, cukup untuk satu. Admin
     | berhak membaca bedanya, kalau tidak ia menyangka kalendernya salah
     | hitung lalu menggeser tanggal sewa untuk memperbaiki hal yang tidak
     | rusak.
     */
    $sewa = sewaAngsuran(5_000_000, 2);

    $data = $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data');

    expect($data['boleh_diangsur'])->toBeFalse()
        ->and($data['pilihan'])->toBe([])
        ->and($data['alasan'])->toContain('cuma cukup untuk 1 cicilan')
        ->and($data['alasan'])->toContain('paling sedikit 2');
});

test('trip juga tanpa jarak minimal, tapi kuncinya tetap TERPISAH dari sewa', function () {
    /*
     | Dua hal dijaga sekaligus, dan yang kedua yang mudah hilang.
     |
     | Pertama: trip ikut dicabut jaraknya (24 Des 2026, permintaan pemilik
     | proyek "jangan berikan jarak, aturannya sama seperti cicilan di catat
     | sewa"). Perbatasan yang dipakai di sini persis yang dilaporkan: trip
     | berangkat 20 hari lagi, tenggat H-5 = H+15, termin pertama besok,
     | tersedia 14 hari. Dengan jarak empat belas itu TEPAT satu jarak → 2
     | termin alias 1 cicilan, di bawah lantainya, dan rombongan yang lolos
     | tangga harganya tetap ditolak. Tanpa jarak, tangga harganya yang
     | menentukan: 3.
     |
     | Kedua — dan inilah sebabnya uji ini tidak dihapus walaupun kedua
     | nilainya kini sama: jaraknya masih dibaca dari DUA kunci config di
     | dalam satu metode yang melayani kedua jenis pesanan. Selama nilainya
     | kebetulan sama, cabang yang keliru tidak terlihat dari nilainya. Jadi
     | kunci trip digeser di tempat, dan sewa harus TIDAK ikut bergeser.
     | Tanpa ini, menggabungkan kedua kunci kelak lolos tanpa satu uji merah,
     | dan menaikkan jarak trip akan diam-diam menaikkan jarak sewa.
     */
    $trip = PendaftaranOpenTrip::create([
        'nama' => 'Rina', 'whatsapp' => '0813', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Dieng',
        'tanggal_berangkat' => now()->addDays(20)->toDateString(),
    ])->fresh();

    $sewa = sewaAngsuran(5_000_000, 20);

    expect(RencanaAngsuran::jarakHari($trip))->toBe(1)
        ->and(RencanaAngsuran::jarakHari($sewa))->toBe(1)
        // Yang dulu ditolak karena jaraknya, sekarang dibatasi tangga harga —
        // dan tangga trip ikut naik ke enam pada 24 Des 2026.
        ->and(RencanaAngsuran::maksTermin($trip))->toBe(6);

    // Kunci TRIP digeser; sewa membaca kuncinya sendiri dan tidak bergerak.
    config(['orcha.pembayaran.angsuran.jarak_hari' => 9]);

    expect(RencanaAngsuran::jarakHari($trip))->toBe(9)
        ->and(RencanaAngsuran::jarakHari($sewa))->toBe(1)
        // 14 hari tersedia dibagi jarak 9 = satu jarak → 2 termin.
        ->and(RencanaAngsuran::maksTermin($trip))->toBe(2);
});

test('alasan penolakan TIDAK menyebut jarak minimal — sewa maupun trip', function () {
    /*
     | Angka yang disebut harus angka yang menolak. Pesannya dulu membaca
     | kunci config trip langsung, jadi sewa yang ditolak karena jaraknya
     | tujuh hari tetap berbunyi "minimal 14 hari" — admin membacanya lalu
     | menunda pesanan seminggu lebih lama daripada perlu, atau menyimpulkan
     | cicilan sewa tidak mungkin sama sekali.
     |
     | Sejak 24 Des 2026 trip pun tanpa jarak minimal, jadi kalimat jaraknya
     | harus hilang di KEDUA jalur. Yang menolak sekarang murni kalendernya,
     | dan menyebut aturan yang sudah tidak ada membuat admin menggeser
     | tanggal untuk memenuhi syarat yang tidak pernah diperiksa.
     */
    $mepet = sewaAngsuran(5_000_000, 2);

    $alasan = $this->getJson('/api/v1/penyewaan/'.$mepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasan)->not->toContain('jarak minimal')
        ->and($alasan)->not->toContain('14 hari');

    // Trip yang berangkat 6 hari lagi: tetap ditolak, tapi oleh KALENDERNYA.
    $tripMepet = PendaftaranOpenTrip::create([
        'nama' => 'Joko', 'whatsapp' => '0814', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Bromo',
        'tanggal_berangkat' => now()->addDays(6)->toDateString(),
    ])->fresh();

    $alasanTrip = $this->getJson('/api/v1/pendaftaran/'.$tripMepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasanTrip)->not->toContain('jarak minimal')
        ->and($alasanTrip)->not->toContain('14 hari')
        // Tanggalnya tetap disebut — itu yang dicocokkan admin.
        ->and($alasanTrip)->toContain('Pelunasannya jatuh tempo');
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
    $mepet = sewaAngsuran(5_000_000, 2);

    $alasan = $this->getJson('/api/v1/penyewaan/'.$mepet->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->json('data.alasan');

    expect($alasan)
        // Kata patokannya KHAS SEWA: "mulai", bukan "jatuh tempo pelunasan".
        ->toContain('Sewanya mulai ')
        ->toContain($mepet->tanggal_mulai->translatedFormat('j F Y'))
        // Sisa harinya disebut angka, supaya bisa dicocokkan sendiri.
        ->toContain('tinggal 1 hari');

    /*
     | Trip memakai kata yang BERBEDA, dan itu bukan selera: tenggat trip
     | jatuh beberapa hari SEBELUM berangkat, jadi "tripnya mulai" akan
     | menyebut tanggal yang bukan tanggal yang menolaknya.
     |
     | Berangkatnya 6 hari lagi, bukan 10: sejak jarak trip dicabut (24 Des
     | 2026) sepuluh hari sudah MUAT, dan pesanan yang diterima tidak punya
     | kalimat penolakan untuk diperiksa kata-katanya.
     */
    $trip = PendaftaranOpenTrip::create([
        'nama' => 'Joko', 'whatsapp' => '0814', 'jumlah_peserta' => 2,
        'harga_jual' => 2_500_000, 'nama_paket' => 'Bromo',
        'tanggal_berangkat' => now()->addDays(6)->toDateString(),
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

test('lantai termin TERPISAH juga, dan "1x" tidak ditawarkan ke dua-duanya', function () {
    /*
     | Langkah terakhir yang menyamakan aturan cicilan trip dengan sewa.
     | Ditanyakan tiga kali selama putaran 23-24 Des 2026 dan dijawab pemilik
     | proyek: "ya sama kan dengan sewa".
     |
     | Lantainya 3 = uang muka + 2 cicilan. Satu cicilan saja sudah punya
     | bentuknya sendiri yang lebih sederhana — DP, lalu Pelunasan — dan
     | menawarkannya lagi di bawah nama "cicilan 1x" berarti dua jalan untuk
     | satu hal, yang satu menyeret jadwal plus pengingat.
     |
     | DUA KUNCI, bukan satu, dan ini ketiga kalinya pola yang sama muncul
     | hari ini (sesudah jarak_hari dan tangga). Begitu dua kunci berisi nilai
     | yang sama, penjaga yang membandingkan NILAI berhenti menjaga: cabang
     | yang keliru tidak terlihat dari nilainya, dan menggabungkan kuncinya
     | lolos tanpa satu uji merah. Jadi kunci trip digeser DI TEMPAT, lalu
     | sewa dituntut tidak ikut bergerak.
     */
    $trip = new PendaftaranOpenTrip;
    $sewa = new PenyewaanKendaraan;

    expect(RencanaAngsuran::minTermin($trip))->toBe(3)
        ->and(RencanaAngsuran::minTermin($sewa))->toBe(3);

    config(['orcha.pembayaran.angsuran.min_termin' => 5]);

    expect(RencanaAngsuran::minTermin($trip))->toBe(5)
        ->and(RencanaAngsuran::minTermin($sewa))->toBe(3);

    /*
     | Dan tidak pernah di bawah 2, berapa pun isi confignya. Satu termin
     | bukan angsuran, itu pembayaran biasa — kalau ia sampai lolos, jadwal
     | "cicilan" yang terbit cuma berisi uang muka dan tidak ada sisanya.
     */
    config(['orcha.pembayaran.angsuran.min_termin' => 0]);

    expect(RencanaAngsuran::minTermin($trip))->toBe(2);
});

test('tangga sewa TERPISAH dari trip, walaupun isinya kini sama persis', function () {
    /*
     | Riwayatnya dua langkah, dan langkah kedualah sebabnya uji ini harus
     | berubah bentuk:
     |
     | 22 Des 2026, "boleh di cicil nya sampai 5x" — sewa dinaikkan ke enam
     | termin dan trip SENGAJA ditinggal di tiga, dengan alasan trip dibayar
     | lewat rombongan yang satu orang menalangi dulu.
     |
     | 24 Des 2026, "kenapa cicilan cuma 2x, seharusnya kan maksimal 5x" —
     | alasan itu dicabut pemilik proyek sendiri, dan trip menyusul ke enam.
     |
     | Sejak itu kedua tangga berisi hal yang sama, dan di situlah penjaga
     | lama berhenti menjaga: ia membandingkan NILAI, dan nilai yang kebetulan
     | sama tidak bisa membuktikan apa pun tentang kunci mana yang dibaca.
     | Menggabungkan kedua kunci akan lolos tanpa satu uji merah, dan sejak
     | itu mengubah salah satunya diam-diam mengubah yang lain — padahal yang
     | membatasi keduanya dihitung dari tanggal yang berbeda.
     |
     | Jadi yang diperiksa sekarang PERILAKUNYA: kunci trip digeser di tempat,
     | dan sewa harus tidak ikut bergeser.
     |
     | Instance TANPA disimpan sudah cukup — yang ditanyakan tangga() cuma
     | jenis pesanannya, dan uji yang menyentuh basis data untuk pertanyaan
     | yang tidak menyentuhnya cuma jadi lambat.
     */
    $sewa = RencanaAngsuran::tangga(new PenyewaanKendaraan);
    $trip = RencanaAngsuran::tangga(new PendaftaranOpenTrip);

    expect(collect($sewa)->max('maks_termin'))->toBe(6)
        ->and(collect($sewa)->min('min_total'))->toBe(1_000_000)
        // Trip menyusul ke angka yang sama, 24 Des 2026.
        ->and(collect($trip)->max('maks_termin'))->toBe(6)
        ->and(collect($trip)->min('min_total'))->toBe(1_000_000);

    // Kunci TRIP digeser; sewa membaca kuncinya sendiri dan tidak bergerak.
    config()->set('orcha.pembayaran.angsuran.tangga', [
        ['min_total' => 5_000_000, 'maks_termin' => 2],
    ]);

    expect(collect(RencanaAngsuran::tangga(new PendaftaranOpenTrip))->max('maks_termin'))->toBe(2)
        ->and(collect(RencanaAngsuran::tangga(new PenyewaanKendaraan))->max('maks_termin'))->toBe(6)
        ->and(RencanaAngsuran::ambangHarga(new PenyewaanKendaraan))->toBe(1_000_000)
        ->and(RencanaAngsuran::ambangHarga(new PendaftaranOpenTrip))->toBe(5_000_000);

    /*
     | Config yang belum diperbarui di satu lingkungan tidak boleh berarti
     | "tidak ada sewa yang bisa diangsur sama sekali" — itu kemunduran diam
     | yang baru ketahuan dari admin yang menelepon.
     |
     | Diperiksa dengan tangga trip yang sudah digeser di atas, jadi
     | jatuhnya ke sana benar-benar terlihat: kalau ia diam-diam memakai
     | kuncinya sendiri, jawabannya 6 dan bukan 2.
     */
    config()->set('orcha.pembayaran.angsuran.tangga_sewa', []);

    expect(collect(RencanaAngsuran::tangga(new PenyewaanKendaraan))->max('maks_termin'))->toBe(2);
});

test('rencana yang sudah berlaku ikut menyebut jumlah CICILANnya', function () {
    /*
     | Satu rencana dibacakan ke penyewa lewat telepon ("jadi dicicil 3 kali
     | ya pak"), dan angka yang dibacakan harus datang dari sini — bukan dari
     | pengurangan satu yang diulang di tiap layar. Dua layar lemon membaca
     | rencana yang sama; satu yang lupa mengurangi sudah cukup untuk
     | menjanjikan satu cicilan lebih banyak daripada yang akan ditagih.
     */
    $sewa = sewaAngsuran(5_000_000, 90);

    $this->withHeaders(kepalaAngsuranSewa())
        ->postJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', ['jumlah_termin' => 4])
        ->assertStatus(201)
        ->assertJsonPath('data.jumlah_termin', 4)
        ->assertJsonPath('data.jumlah_cicilan', 3);

    $this->getJson('/api/v1/penyewaan/'.$sewa->id.'/angsuran', kepalaAngsuranSewa())
        ->assertOk()
        ->assertJsonPath('data.rencana.jumlah_cicilan', 3);
});
