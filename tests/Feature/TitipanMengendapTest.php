<?php

/*
| Titipan yang MENGENDAP: masih bisa dipakai, tapi sudah lama diam.
|
| Sampai 28 Desember 2026 tidak ada satu pun tempat yang menengoknya. Dan
| justru karena titipan tidak pernah hangus, ia juga tidak pernah mengganggu
| siapa pun — ia cuma duduk di sana. Satu-satunya yang akhirnya menanyakannya
| adalah pelanggan, setengah tahun kemudian, kepada admin yang tidak tahu
| apa-apa dan tidak punya tempat untuk memeriksanya.
|
| Angka ini membalik urutannya: KAMI yang menanyakan lebih dulu.
|
| Yang TIDAK dibangun, dan sengaja: titipan mengendap tidak hangus, tidak
| dipotong biaya administrasi, dan tidak dipindahkan ke mana pun. Ini uang
| orang. Yang berubah cuma: ia jadi kelihatan.
*/

use App\Models\Pelanggan\SaldoPelanggan;

function tmgKepala(): array
{
    config()->set('orcha.api.kunci', 'kunci-uji-mengendap');
    config()->set('orcha.api.ip_diizinkan', []);

    return ['X-Orcha-Key' => 'kunci-uji-mengendap', 'Accept' => 'application/json'];
}

/** created_at WAJIB lewat forceFill: create() membuangnya diam-diam. */
function tmgTitipan(int $nominal, int $umurHari, string $wa = '081234567890'): SaldoPelanggan
{
    $saldo = SaldoPelanggan::create([
        'whatsapp' => $wa, 'nama' => 'Bu Eva', 'nominal' => $nominal,
        'asal_kode' => 'OT-2412-ABCDEF',
    ]);

    $saat = now()->subDays($umurHari);
    $saldo->forceFill(['created_at' => $saat, 'updated_at' => $saat])->save();

    return $saldo->fresh();
}

test('yang lebih tua daripada ambangnya terhitung mengendap, yang lebih muda tidak', function () {
    config()->set('orcha.titipan.mengendap_hari', 90);

    tmgTitipan(1_000_000, 120, '081111111111');   // mengendap
    tmgTitipan(500_000, 90, '082222222222');      // tepat di ambang: ikut
    tmgTitipan(750_000, 30, '083333333333');      // masih baru

    $balas = $this->getJson('/api/v1/saldo', tmgKepala())->assertOk();

    expect($balas->json('meta.ringkasan.mengendap_jumlah'))->toBe(2);
    expect($balas->json('meta.ringkasan.mengendap_nominal'))->toBe(1500000);
    expect($balas->json('meta.ringkasan.mengendap_hari'))->toBe(90);

    // Yang tersedia tetap SELURUHNYA — mengendap adalah irisan, bukan
    // keadaan keempat. Titipan yang mengendap masih bisa dipakai.
    expect($balas->json('meta.ringkasan.tersedia_nominal'))->toBe(2250000);
});

test('yang sudah terpakai atau sudah dikembalikan TIDAK pernah terhitung mengendap', function () {
    /*
     | Penjaga yang paling mudah salah, dan merugikan ke dua arah: baris
     | yang sudah berakhir akan membuat angka peringatan terus naik untuk
     | uang yang sudah tidak kami pegang — dan admin yang menelepon
     | pelanggan untuk titipan yang sudah dia terima kehilangan muka,
     | lalu berhenti memercayai angkanya.
     */
    config()->set('orcha.titipan.mengendap_hari', 90);

    $terpakai = tmgTitipan(1_000_000, 200, '081111111111');
    $terpakai->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-XYZXYZ']);

    $dikembalikan = tmgTitipan(2_000_000, 300, '082222222222');
    $dikembalikan->update([
        'dikembalikan_pada' => now(), 'dikembalikan_nominal' => 2_000_000,
        'dikembalikan_cara' => 'transfer', 'dikembalikan_ke' => 'BCA 123 a.n. Eva',
    ]);

    $balas = $this->getJson('/api/v1/saldo', tmgKepala())->assertOk();

    expect($balas->json('meta.ringkasan.mengendap_jumlah'))->toBe(0);
    expect($balas->json('meta.ringkasan.mengendap_nominal'))->toBe(0);
});

test('daftarnya bisa disaring keadaan=mengendap', function () {
    config()->set('orcha.titipan.mengendap_hari', 90);

    $lama = tmgTitipan(1_000_000, 150, '081111111111');
    tmgTitipan(750_000, 10, '082222222222');

    $balas = $this->getJson('/api/v1/saldo?keadaan=mengendap', tmgKepala())->assertOk();

    expect($balas->json('data'))->toHaveCount(1);
    expect($balas->json('data.0.id'))->toBe($lama->id);
    expect($balas->json('data.0.mengendap'))->toBeTrue();
    expect($balas->json('data.0.umur_hari'))->toBe(150);
});

test('tiap baris membawa umurnya sendiri, supaya layar tidak menghitungnya ulang', function () {
    /*
     | Dikirim dari server, bukan dihitung di Blade dari dibuat_pada: dua
     | tempat yang menghitung umur yang sama akan menghitungnya berbeda
     | begitu salah satunya lupa soal zona waktu — dan yang dibaca admin
     | lalu bukan angka yang dipakai menyusun peringatannya.
     */
    config()->set('orcha.titipan.mengendap_hari', 90);

    tmgTitipan(500_000, 45);

    $balas = $this->getJson('/api/v1/saldo', tmgKepala())->assertOk();

    expect($balas->json('data.0.umur_hari'))->toBe(45);
    expect($balas->json('data.0.mengendap'))->toBeFalse();
});

test('ambangnya dari config, bukan angka yang diketik di kode', function () {
    /*
     | Diperiksa dengan benar-benar MENGUBAHNYA. Penjaga yang cuma membaca
     | config lalu membandingkannya dengan dirinya sendiri hijau walau
     | kodenya mengetik 90 di tempat lain.
     */
    tmgTitipan(1_000_000, 45, '081111111111');

    config()->set('orcha.titipan.mengendap_hari', 30);
    expect($this->getJson('/api/v1/saldo', tmgKepala())->json('meta.ringkasan.mengendap_jumlah'))->toBe(1);

    config()->set('orcha.titipan.mengendap_hari', 60);
    expect($this->getJson('/api/v1/saldo', tmgKepala())->json('meta.ringkasan.mengendap_jumlah'))->toBe(0);
});

test('baris yang sudah berakhir tidak membawa umur — null, bukan nol', function () {
    // Nol terbaca sebagai "baru dibuat hari ini" dan akan ditampilkan
    // sebagai lencana "0 hari" pada baris yang sudah selesai.
    $saldo = tmgTitipan(500_000, 120);
    $saldo->update(['terpakai_pada' => now(), 'terpakai_kode' => 'OT-2512-AAAAAA']);

    $balas = $this->getJson('/api/v1/saldo?keadaan=terpakai', tmgKepala())->assertOk();

    expect($balas->json('data.0.umur_hari'))->toBeNull();
    expect($balas->json('data.0.mengendap'))->toBeFalse();
});
