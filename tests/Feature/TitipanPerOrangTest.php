<?php

/*
| Daftar titipan dikelompokkan PER ORANG.
|
| Daftar per-baris menjawab "titipan mana ini" — pertanyaan yang muncul saat
| satu baris sedang dipersoalkan. Tetapi pertanyaan yang muncul saat layarnya
| DIBUKA selalu yang lain: siapa saja yang punya titipan di kami, dan berapa.
|
| Dengan daftar per-baris, satu orang yang titipannya terpecah empat kali —
| tiap pemakaian sebagian melahirkan baris sisa — memakan empat baris dari
| sepuluh, dan admin yang menghitung "berapa orang" dari layar itu SELALU
| salah hitung ke atas. Yang dihubungi lalu salah orang, atau dihubungi dua
| kali untuk uang yang sama.
*/

use App\Models\Pelanggan\SaldoPelanggan;

function tpoKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-per-orang');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-per-orang', 'Accept' => 'application/json'];
}

/** created_at WAJIB lewat forceFill: create() membuangnya diam-diam. */
function tpoTitipan(string $wa, int $nominal, int $umurHari, ?string $nama = 'Bu Eva'): SaldoPelanggan
{
    $saldo = SaldoPelanggan::create([
        'whatsapp' => $wa, 'nama' => $nama, 'nominal' => $nominal,
        'asal_kode' => 'OT-2412-ABCDEF',
    ]);

    $saat = now()->subDays($umurHari);
    $saldo->forceFill(['created_at' => $saat, 'updated_at' => $saat])->save();

    return $saldo->fresh();
}

test('empat baris milik satu orang jadi SATU baris, dengan totalnya', function () {
    /*
     | Inti seluruh berkas ini. Empat baris sisa hasil pemecahan adalah satu
     | orang dan satu kewajiban — bukan empat.
     */
    tpoTitipan('081234567890', 500_000, 100);
    tpoTitipan('081234567890', 300_000, 60);
    tpoTitipan('081234567890', 200_000, 30);
    tpoTitipan('081234567890', 1_000_000, 10);
    tpoTitipan('082222222222', 750_000, 5, 'Pak Hari');

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(2);
    expect($balas->json('meta.total'))->toBe(2);

    // Diurutkan yang terbanyak lebih dulu.
    expect($balas->json('data.0.whatsapp'))->toBe('081234567890');
    expect($balas->json('data.0.nominal'))->toBe(2000000);
    expect($balas->json('data.0.nominal_teks'))->toBe('Rp 2.000.000');
    expect($balas->json('data.0.baris'))->toBe(4);
});

test('umur yang dibacakan umur titipan TERTUANYA, bukan yang terbaru', function () {
    /*
     | Yang menentukan siapa dihubungi lebih dulu bukan nominal terbesar,
     | melainkan yang paling lama menunggu tanpa tahu. Memakai yang terbaru
     | membuat orang yang titipan tertuanya sudah setahun terlihat baru
     | saja menitipkan — tepat orang yang paling perlu dihubungi.
     */
    config()->set('orcha.titipan.mengendap_hari', 90);

    tpoTitipan('081234567890', 500_000, 365);
    tpoTitipan('081234567890', 300_000, 3);

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk();

    expect($balas->json('data.0.umur_hari'))->toBe(365);
    expect($balas->json('data.0.mengendap'))->toBeTrue();
});

test('namanya dari baris TERBARU, bukan yang terakhir menurut abjad', function () {
    /*
     | Orang yang sama ditulis "Eva", "eva", dan "Bu Eva" oleh tiga admin
     | berbeda. MAX(nama) memilih yang terakhir menurut abjad — yaitu "eva",
     | hanya karena huruf kecil berada di belakang. Yang paling mungkin
     | benar adalah yang DITULIS TERAKHIR: admin yang mencatat paling baru
     | adalah yang paling baru bicara dengan orangnya.
     */
    tpoTitipan('081234567890', 500_000, 100, 'Eva');
    tpoTitipan('081234567890', 300_000, 50, 'eva');
    tpoTitipan('081234567890', 200_000, 5, 'Bu Eva Rahmawati');

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk();

    expect($balas->json('data.0.nama'))->toBe('Bu Eva Rahmawati');
});

test('yang sudah terpakai atau dikembalikan TIDAK ikut dijumlahkan', function () {
    /*
     | Kalau ikut, angkanya terbaca sebagai "uang yang kami pegang" padahal
     | uangnya sudah tidak ada — dan itu angka yang dipakai memutuskan.
     */
    tpoTitipan('081234567890', 500_000, 30);

    $terpakai = tpoTitipan('081234567890', 900_000, 40);
    $terpakai->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-AAAAAA']);

    $kembali = tpoTitipan('081234567890', 700_000, 50);
    $kembali->update([
        'dikembalikan_pada' => now(), 'dikembalikan_nominal' => 700_000,
        'dikembalikan_cara' => 'transfer', 'dikembalikan_ke' => 'BCA 123 a.n. Eva',
    ]);

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(1);
    expect($balas->json('data.0.nominal'))->toBe(500000);
    expect($balas->json('data.0.baris'))->toBe(1);
});

test('orang yang SELURUH titipannya sudah habis tidak muncul sama sekali', function () {
    // Baris bernominal nol di daftar per-orang terbaca sebagai "masih punya
    // titipan" dan membuat admin menghubunginya untuk uang yang tidak ada.
    $habis = tpoTitipan('081234567890', 500_000, 30);
    $habis->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-AAAAAA']);

    tpoTitipan('082222222222', 750_000, 5, 'Pak Hari');

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(1);
    expect($balas->json('data.0.whatsapp'))->toBe('082222222222');
});

test('pencariannya tetap jalan, lewat nomor maupun nama', function () {
    tpoTitipan('081234567890', 500_000, 30, 'Bu Eva');
    tpoTitipan('082222222222', 750_000, 5, 'Pak Hari');

    // Nomor yang diketik dengan tanda hubung — bentuk yang tersalin dari
    // WhatsApp, dan yang paling mungkin diketik admin.
    $a = $this->getJson('/api/v1/saldo?kelompok=orang&cari=0812-3456-7890', tpoKepala())->assertOk();
    expect($a->json('data'))->toHaveCount(1);
    expect($a->json('data.0.whatsapp'))->toBe('081234567890');

    $b = $this->getJson('/api/v1/saldo?kelompok=orang&cari=Hari', tpoKepala())->assertOk();
    expect($b->json('data'))->toHaveCount(1);
    expect($b->json('data.0.whatsapp'))->toBe('082222222222');
});

test('daftar per-baris TIDAK berubah bentuknya — jalur lamanya tetap apa adanya', function () {
    /*
     | Penjaga kemunduran. Daftar per-orang adalah jalur TAMBAHAN; layar dan
     | pemanggil yang sudah ada membaca bentuk per-baris, dan bentuk yang
     | berubah diam-diam akan membuat kolom-kolomnya kosong tanpa galat.
     */
    tpoTitipan('081234567890', 500_000, 30);
    tpoTitipan('081234567890', 300_000, 10);

    $balas = $this->getJson('/api/v1/saldo', tpoKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(2);
    expect($balas->json('data.0'))->toHaveKeys(['id', 'nominal_teks', 'asal_kode', 'keadaan']);
    expect($balas->json('meta.ringkasan.tersedia_nominal'))->toBe(800000);
});

test('berhalaman seperti daftar lain, dan totalnya jumlah ORANG bukan jumlah baris', function () {
    /*
     | Total yang menghitung baris akan membuat penunjuk halaman mengatakan
     | "1-10 dari 40" untuk daftar yang isinya 12 orang — dan halaman kedua
     | kosong.
     */
    foreach (range(1, 12) as $i) {
        $wa = '08120000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
        tpoTitipan($wa, 100_000 * $i, $i);
        tpoTitipan($wa, 50_000, $i);   // tiap orang punya DUA baris
    }

    // per_halaman diminta kecil dengan sengaja: bawaannya 25, jadi 12 orang
    // muat dalam satu halaman dan penjaganya tidak akan membuktikan apa pun.
    $balas = $this->getJson('/api/v1/saldo?kelompok=orang&per_halaman=10', tpoKepala())->assertOk();

    expect($balas->json('meta.total'))->toBe(12);
    expect($balas->json('meta.per_halaman'))->toBe(10);
    expect($balas->json('data'))->toHaveCount(10);
    expect($balas->json('meta.halaman_terakhir'))->toBe(2);

    // Halaman kedua benar-benar berisi sisanya, bukan kosong.
    $kedua = $this->getJson('/api/v1/saldo?kelompok=orang&per_halaman=10&page=2', tpoKepala())
        ->assertOk();

    expect($kedua->json('data'))->toHaveCount(2);
});

test('ketiga angkanya MENJUMLAH sendiri: pernah = sisa + terpakai + dikembalikan', function () {
    /*
     | Lahir dari selisih yang benar-benar dipersoalkan pemilik proyek
     | 29 Des 2026: layar menyebut "punya titipan Rp 3.575.000", sementara
     | menjumlah tangan baris-baris titipan orang yang sama memberi
     | Rp 6.800.000. Keduanya benar — yang satu uang yang MASIH dipegang,
     | yang satu seluruh yang pernah masuk — tetapi layar hanya menyebut
     | satu, jadi yang menghitung tangan menyimpulkan layarnya salah.
     |
     | Angkanya ditata persis seperti data yang diperiksa waktu itu: satu
     | setoran utuh, lalu satu setoran yang terpecah karena sebagian dipakai.
     */
    tpoTitipan('081234567890', 3_400_000, 57);

    $dipakai = tpoTitipan('081234567890', 3_225_000, 41);
    $dipakai->update(['terpakai_pada' => now()->subDays(41), 'terpakai_kode' => 'OT-1911-QQ55TT']);

    tpoTitipan('081234567890', 175_000, 41);

    $balas = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk();
    $orang = $balas->json('data.0');

    expect($orang['nominal'])->toBe(3_575_000);
    expect($orang['terpakai'])->toBe(3_225_000);
    expect($orang['dikembalikan'])->toBe(0);
    expect($orang['pernah'])->toBe(6_800_000);

    // Inti penjaganya: ketiganya harus menutup, bukan sekadar ada.
    expect($orang['pernah'])
        ->toBe($orang['nominal'] + $orang['terpakai'] + $orang['dikembalikan']);

    // Dan teksnya ikut, supaya layar tidak perlu memformat ulang sendiri.
    expect($orang['pernah_teks'])->toBe('Rp 6.800.000');
    expect($orang['terpakai_teks'])->toBe('Rp 3.225.000');
});

test('uang yang DIKEMBALIKAN ikut terhitung di pernah, terpisah dari terpakai', function () {
    /*
     | Dua jalan keluar yang sangat berbeda artinya: terpakai berarti uangnya
     | jadi pembayaran pesanan lain, dikembalikan berarti uangnya ditransfer
     | balik. Menggabungkan keduanya jadi satu angka "sudah tidak ada"
     | membuat admin tidak bisa menjawab "sudah kami kirim balik belum?" —
     | pertanyaan yang justru paling sering ditanyakan pelanggan.
     */
    tpoTitipan('081234567890', 200_000, 20);

    $kembali = tpoTitipan('081234567890', 800_000, 30);
    $kembali->update([
        'dikembalikan_pada' => now()->subDays(25), 'dikembalikan_nominal' => 800_000,
        'dikembalikan_cara' => 'transfer', 'dikembalikan_ke' => 'BCA 123 a.n. Eva',
    ]);

    $orang = $this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())
        ->assertOk()->json('data.0');

    expect($orang['nominal'])->toBe(200_000);
    expect($orang['dikembalikan'])->toBe(800_000);
    expect($orang['terpakai'])->toBe(0);
    expect($orang['pernah'])->toBe(1_000_000);
});

test('riwayatnya milik ORANG yang sedang dilihat, bukan milik semua orang', function () {
    /*
     | Kueri riwayat berdiri sendiri — tanpa tersedia(), dan tanpa
     | groupBy/whereIn yang benar ia akan menjumlah SELURUH tabel lalu
     | menempelkan angka yang sama ke tiap baris. Gejalanya paling jahat:
     | angkanya kelihatan masuk akal, cuma terlalu besar, dan tidak ada yang
     | curiga sampai ada yang menghitung tangan.
     */
    tpoTitipan('081234567890', 100_000, 10, 'Bu Eva');
    $pakaiEva = tpoTitipan('081234567890', 400_000, 12, 'Bu Eva');
    $pakaiEva->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-AAAAAA']);

    tpoTitipan('082222222222', 70_000, 8, 'Pak Hari');
    $pakaiHari = tpoTitipan('082222222222', 9_000_000, 9, 'Pak Hari');
    $pakaiHari->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-BBBBBB']);

    $data = collect($this->getJson('/api/v1/saldo?kelompok=orang', tpoKepala())->assertOk()->json('data'))
        ->keyBy('whatsapp');

    expect($data['081234567890']['pernah'])->toBe(500_000);
    expect($data['081234567890']['terpakai'])->toBe(400_000);
    expect($data['082222222222']['pernah'])->toBe(9_070_000);
    expect($data['082222222222']['terpakai'])->toBe(9_000_000);
});

test('saat dicari lewat ASAL PESANAN, riwayatnya tetap menutup', function () {
    /*
     | Saringan pencarian dipakai dua kali — sekali untuk sisa, sekali untuk
     | riwayat. Yang membuktikan pemakaian kedua itu perlu BUKAN pencarian
     | lewat nama atau nomor: keduanya sudah dibatasi `whereIn` nomor, jadi
     | mencabut saringannya tidak mengubah apa pun (dicoba, mutannya hijau).
     |
     | Yang menentukan adalah pencarian lewat ASAL PESANAN, karena satu orang
     | bisa punya titipan dari DUA pesanan. Tanpa saringan yang sama di kueri
     | riwayat, layar akan menampilkan sisa dari satu pesanan bersama riwayat
     | dari seluruh pesanan orang itu — dan jumlahnya berhenti menutup tepat
     | saat admin sedang menelusuri satu pesanan, satu-satunya saat angka ini
     | dibaca sungguh-sungguh.
     */
    $pesananIni = 'OT-2412-ABCDEF';
    $pesananLain = 'OT-9999-ZZZZZZ';

    tpoTitipan('081234567890', 100_000, 10, 'Bu Eva');

    $dipakai = tpoTitipan('081234567890', 400_000, 12, 'Bu Eva');
    $dipakai->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-AAAAAA']);

    // Pesanan LAIN milik orang yang sama. Nominalnya sengaja besar supaya
    // kebocoran berapa pun langsung kelihatan di angkanya.
    tpoTitipan('081234567890', 500_000, 8, 'Bu Eva')->update(['asal_kode' => $pesananLain]);

    $lainDipakai = tpoTitipan('081234567890', 2_000_000, 9, 'Bu Eva');
    $lainDipakai->update([
        'asal_kode' => $pesananLain,
        'terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-BBBBBB',
    ]);

    $orang = $this->getJson('/api/v1/saldo?kelompok=orang&cari='.$pesananIni, tpoKepala())
        ->assertOk()->json('data.0');

    expect($orang['nominal'])->toBe(100_000);
    expect($orang['terpakai'])->toBe(400_000);
    expect($orang['pernah'])->toBe(500_000);
    expect($orang['pernah'])
        ->toBe($orang['nominal'] + $orang['terpakai'] + $orang['dikembalikan']);
});
