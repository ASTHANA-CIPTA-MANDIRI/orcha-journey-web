<?php

/**
 * Menu "Find Your Journey" dan halaman statisnya.
 *
 * Halaman ini BUKAN halaman Blade. Isinya satu berkas HTML utuh berdiri
 * sendiri — lengkap dengan <head>, font, gaya, dan skripnya sendiri — yang
 * harus tersaji SAMA PERSIS seperti aslinya. Karena itu ia diletakkan di
 * public/ dan disajikan langsung oleh peladen web, tanpa melewati Laravel:
 * begitu dibungkus layout situs, isinya tidak lagi sama.
 *
 * Akibatnya ia tidak bisa diuji lewat $this->get() — rute Laravel tidak
 * mengenalnya. Yang diperiksa di sini: berkasnya ada, isinya belum berubah,
 * dan menunya menunjuk ke alamat yang benar.
 */
$berkasFyj = [
    'index.html', 'bg.jpg', 'bingung.png', 'globe.png',
    'logo.png', 'map.txt', 'mapc.txt', 'nyam.png', 'selfie.png',
];

test('semua berkas halaman Find Your Journey ada di public', function (string $nama) {
    expect(file_exists(public_path('find-your-journey/'.$nama)))->toBeTrue(
        "Berkas find-your-journey/$nama hilang. Halaman akan terbuka tanpa peta, ".
        'maskot, atau logo — dan tidak ada galat yang menyebut sebabnya.'
    );
})->with($berkasFyj);

test('isi halaman belum berubah tanpa disengaja', function () {
    /*
     | Sidik jari isi berkas. Halaman ini diminta tersaji sama persis seperti
     | aslinya, jadi perubahan sekecil apa pun harus ketahuan — termasuk
     | perubahan tak sengaja oleh editor, pemformat otomatis, atau penyalinan
     | ulang yang meleset.
     |
     | DUA perbedaan dari berkas asli memang disengaja:
     |
     | 1. Jalur penyimpanan peserta. Aslinya menyimpan lewat fasilitas basis
     |    data claude.ai, yang tidak ada di situs Orcha — akibatnya seluruh
     |    data jatuh ke localStorage peramban masing-masing pengunjung dan
     |    tidak satu pun bisa dikumpulkan staf. Sekarang dikirim ke
     |    /api/find-your-journey/peserta.
     | 2. Tombol "Kembali ke situs" di kepala halaman. Halaman ini berdiri
     |    sendiri di luar layout situs; tanpa tautan itu pengunjung yang
     |    membukanya dari menu hanya bisa kembali lewat tombol kembali
     |    peramban — yang di layar sentuh booth tidak selalu ada.
     |
     | 15 Des 2026 ditambahkan perbaikan tata letak — DIMINTA pemilik proyek,
     | semuanya lahir dari cacat yang terukur, bukan dari selera:
     |
     | 3. Kartu pos naik ke pita atas dan lebarnya ditahan 230px. Sebelumnya
     |    ia menimpa maskot: 223x103 px di lebar 1440, 252x90 px di 1280.
     | 4. Maskot layar pembuka turun di >=761px. Badan orca memotong nama kota
     |    titik berangkat — "Yogyakarta" terbaca "Yogy" di 1440x900.
     | 5. Di <=760px maskot pindah ke kiri (kartu tetap di kanan). Sebelumnya
     |    keduanya tindih 80x164 px di 390px.
     | 6. Ikon kendaraan digeser 42px ke kiri pin SAAT PARKIR saja, supaya
     |    badannya tidak menutupi nama kota (terukur 23% di 1440).
     | 7. Kompas disembunyikan di <=760px — panel menimbunnya seluruhnya.
     | 8. Maskot mengecil di layar <=760px yang tingginya <=820px, supaya
     |    halaman tidak menggulir hanya untuk pita kosong.
     | 9. Gambar kartu Yogyakarta diganti Tugu Pal Putih. Sebelumnya gambar
     |    senja berpohon cemara yang tidak menyebut Jogja sama sekali.
     | 10. Nama tujuan tidak lagi ditulis di judul pertanyaan saat tombol
     |    ditekan, melainkan saat kendaraannya MENDARAT. Terukur: nama muncul
     |    3 ms sesudah klik sementara pesawatnya baru mendarat 3,7 detik
     |    kemudian, jadi perjalanannya terbaca seperti melompat. Selama
     |    terbang judulnya "Menuju singgahan N dari 5…".
     |
     | 15 Des 2026, putaran kedua — DIMINTA pemilik proyek: halaman ini harus
     | benar-benar membantu orang MEMILIH destinasi, bukan selalu berakhir di
     | tempat yang sama. Ini perubahan ALUR, satu-satunya sejauh ini:
     |
     | 11. Titik singgah dan destinasi akhir tidak lagi tetap. Katalog 25
     |     wilayah se-Indonesia (Sabang sampai Raja Ampat) menggantikan daftar
     |     tujuh tujuan yang dipatok di kode. Rutenya disusun dari jawaban
     |     kuis: tiap wilayah punya bobot E/F/K/T, dan yang dipilih adalah
     |     yang paling cocok dengan jawaban. Sebelumnya semua pengunjung
     |     mendarat di Karimunjawa lalu berakhir di tempat yang sama, jadi
     |     kuisnya tidak mengubah apa pun selain nama tipe pelancong.
     | 12. Jarak ikut diperhitungkan untuk SINGGAHAN, tidak untuk tujuan
     |     AKHIR. Tanpa itu rutenya melompat Sabang -> Wakatobi -> Bandung,
     |     yang tidak terbaca sebagai perjalanan. Tujuan akhir sengaja
     |     mengabaikan jarak: itu jawaban yang dicari pengunjung, bukan
     |     tetangga terdekat dari singgahan terakhir.
     | 13. Layar baru "#pilih": sesudah tiba di wilayah terakhir, pengunjung
     |     memilih SATU tempat di wilayah itu (mis. Banyuwangi -> Kawah Ijen,
     |     Baluran, De Djawatan, Pulau Merah, ...). Pilihannya ikut tersimpan
     |     ke /api/find-your-journey/peserta sebagai "wilayah" + "tempat".
     |     Layar ini muncul SEBELUM formulir data diri — permintaan pemilik
     |     proyek, supaya orang sudah punya jawaban sebelum diminta nomornya.
     | 14. Sepuluh gambar kartu umum (pantai, karst, gunung, kawah, terjun,
     |     danau, savana, kota, sawah, karang) dipakai bergantian menurut
     |     JENIS tempatnya. 25 gambar khusus berarti 25 kesempatan menggambar
     |     sesuatu yang keliru, sementara kartunya hanya tampil ~4 detik
     |     selebar 230px.
     |
     | 15–16 Des 2026, putaran ketiga — DIMINTA pemilik proyek ("kerjakan
     | semua") sesudah pemeriksaan menemukan bahwa katalog di putaran kedua
     | berdiri sendiri, terputus dari data Orcha:
     |
     | 15. Katalog wilayah & tempat kini DISAMBUNGKAN ke data sungguhan lewat
     |     /api/find-your-journey/katalog. Halaman tetap memegang koordinat dan
     |     bobot E/F/K/T (basis data tidak punya keduanya), tapi destinasi AKHIR
     |     hanya boleh jatuh ke wilayah yang ada di katalog Orcha atau punya
     |     paket. Menyebut tempat yang tidak dilayani berarti staf booth tidak
     |     punya apa pun untuk ditindaklanjuti. Wilayah di luar katalog masih
     |     boleh jadi SINGGAHAN — singgahan cuma pemandangan, bukan tawaran.
     | 16. Tanjung Puting ditambahkan (wilayah ke-26). Orcha MENJUALNYA
     |     sementara peta tidak mengenalnya sama sekali — persis cacat yang
     |     dicari: katalog kedua yang tertinggal dari katalog pertama.
     | 17. Dua pertanyaan kendala (lama & anggaran) di layar #batas, sesudah
     |     kuis selera dan SEBELUM destinasi akhir dipilih. Lima pertanyaan
     |     lama semuanya soal selera; selera menentukan arah, bukan kelayakan.
     |     Bulan keberangkatan SENGAJA tidak ditanyakan — formulir data diri
     |     sudah menanyakannya.
     | 18. Perjalanan 1–2 hari tidak boleh menyeberang pulau. Aturan pertama
     |     memakai jarak lurus dan MELESET: Tanjung Puting lolos di 5,3 derajat
     |     padahal perlu terbang ke Pangkalan Bun lalu naik klotok berjam-jam.
     | 19. Layar hasil menjawab tiga pertanyaan yang dulu dijawab staf dengan
     |     menebak: kenapa ke sana, paket Orcha mana (nama, durasi, harga,
     |     tautan — dari data sungguhan), dan apa alternatifnya. Kalau tidak
     |     ada paket tetap, itu DIKATAKAN beserta jalan keluarnya.
     | 20. Layar hasil dipadatkan dan jadi satu kolom di 761–1100px. Terukur:
     |     empat keterangan baru membuat panelnya 816px → 983px di 1280x900,
     |     dan tombol "Selesai" jatuh di bawah lipatan.
     | 21. Tiket voucher memakai flex-wrap. Terukur di 390px: kolom kodenya
     |     150px sementara "ORCHA-ASV9G" butuh 181px, jadi kode yang harus
     |     ditunjukkan ke staf terpotong. Titik putus @media yang dikarang
     |     sempat dicoba dan meleset di 430px.
     | 22. Keterangan foto diturunkan dari destinasinya, dan gambar kartu
     |     dipisah dari latar penuh layar. Ketahuan dengan MELIHAT tangkapan
     |     layar — ketujuh angka tata letak semuanya nol.
     | 23. Tabel peserta di layar booth ikut memuat wilayah & tempat. Keduanya
     |     sudah terkirim ke server sejak putaran kedua tapi tidak terlihat di
     |     tablet booth.
     | 24. Timer layar hasil 50 → 90 detik, karena isinya bertambah empat
     |     keterangan dan sebuah voucher yang perlu difoto.
     |
     | Selain itu, tidak ada teks maupun alur kuis yang diubah.
     |
     | Sidik jari berkas ASLI dari artifact, untuk rujukan bila suatu saat
     | perlu dibandingkan:
     | 450468b791ea8f769a577181dd2300810467e51ae5cdd9497d7ab659e0cf88da
     |
     | Kalau halamannya memang SENGAJA diperbarui lagi, ganti nilai di bawah
     | dengan sidik jari yang baru. Ujinya memang dimaksudkan memaksa
     | penggantian itu dilakukan sadar, bukan diam-diam.
     */
    $sidik = '221db14f0d8fa50c2d261b679fda42c6894f3bcb49688fb4b2758bf1b489e24d';

    expect(hash_file('sha256', public_path('find-your-journey/index.html')))->toBe($sidik);
});

test('halaman disajikan mentah, tanpa sintaks Blade', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    /*
     | Berkas di public/ TIDAK pernah dikompilasi Blade. Kalau suatu saat ada
     | yang menyisipkan {{ ... }} atau @include ke dalamnya, tulisan itu akan
     | tercetak mentah di layar pengunjung — bukan galat, hanya halaman yang
     | terlihat rusak.
     */
    expect($isi)->not->toContain('{{')
        ->and($isi)->not->toContain('@include')
        ->and($isi)->not->toContain('@php');

    // Utuh: berkas yang terpotong saat disalin tetap "ada" tapi tak berguna.
    expect(str_starts_with(trim($isi), '<!DOCTYPE html>'))->toBeTrue();
    expect(str_contains($isi, '</html>'))->toBeTrue();
});

test('menu header memuat Find Your Journey dengan garis miring di ujung', function () {
    $menu = menuHeader($this->get(route('home'))->getContent());

    expect($menu)->toContain('Find Your Journey');

    /*
     | Garis miring di ujung WAJIB. Halamannya memanggil gambar dan peta
     | dengan jalur relatif (logo.png, map.txt, selfie.png); tanpa garis
     | miring, peramban mencarinya di AKAR situs dan halaman terbuka tanpa
     | maskot, tanpa peta, dan tanpa satu pun galat yang menyebut sebabnya.
     */
    expect($menu)->toContain('href="/find-your-journey/"')
        ->and($menu)->not->toContain('href="/find-your-journey"');
});

test('jalur relatif di halaman tetap relatif', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    // Inilah yang membuat garis miring di menu jadi penentu.
    expect($isi)->toContain('src="logo.png"')
        ->and($isi)->toContain('fetch("mapc.txt")')
        ->and($isi)->toContain('fetch("map.txt")');
});

test('ada jalan pulang ke situs dari halaman kuis', function () {
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    /*
     | Halaman ini berdiri sendiri di luar layout situs: tidak ada bilah
     | navigasi, tidak ada logo yang bisa diklik. Tanpa tautan ini pengunjung
     | yang membukanya dari menu hanya bisa kembali lewat tombol kembali
     | peramban — dan di layar sentuh booth tombol itu tidak selalu ada.
     */
    expect($isi)->toContain('class="pulang" href="/"');
    expect($isi)->toContain('Kembali ke situs');

    // Sasaran sentuh 44px, sama dengan tombol lain di halaman ini.
    expect($isi)->toContain('.pulang{flex:none;display:inline-flex;align-items:center;gap:8px;min-height:44px');

    /*
     | Di layar sempit tinggal panahnya. Teksnya menggencet rel rute sampai
     | titik-titiknya saling menempel dan tidak lagi terbaca sebagai kemajuan.
     */
    expect($isi)->toContain('.pulang-teks{display:none}');
});

test('aturan ponsel tidak tersangkut di blok bersyarat tinggi layar', function () {
    /*
     | Cacat nyata, 15 Des 2026. Satu aturan untuk layar PENDEK disisipkan ke
     | TENGAH blok @media(max-width:760px) dengan menutup blok itu lebih awal.
     | Akibatnya seluruh aturan ponsel sesudah titik sisip — letak kartu pos,
     | penyembunyian cap "Start", lebar logo kepala — ikut tersyarat
     | max-height:820px. Di jendela setinggi 821px semuanya mati sekaligus:
     | kartu pos melompat ke posisi desktop dan menimpa rel rute perjalanan.
     |
     | Yang membuatnya jahat: di layar yang lebih pendek halamannya BENAR, jadi
     | pengukuran di 390x844 maupun 572x790 sama-sama hijau. Hanya satu pita
     | tinggi tertentu yang rusak.
     |
     | Yang diperiksa: aturan ponsel yang menentukan LETAK tidak boleh berada
     | di dalam blok @media yang menyebut tinggi layar.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    // Komentar dibuang DULU. Komentar di berkas itu menjelaskan cacat ini dan
    // ikut menuliskan "@media(max-width:760px)" di dalam kalimatnya — tanpa
    // dibuang, pengurai di bawah menganggapnya awal blok dan memungut potongan
    // berkas yang bukan aturan apa pun.
    $isi = preg_replace('#/\*.*?\*/#s', '', $isi);

    // Kumpulkan setiap blok @media beserta syaratnya, dengan menghitung kurung
    // — bukan regex: isinya sendiri penuh kurung kurawal.
    $blok = [];
    $pos = 0;
    while (($awal = strpos($isi, '@media', $pos)) !== false) {
        $buka = strpos($isi, '{', $awal);
        $syarat = trim(substr($isi, $awal + 6, $buka - $awal - 6));
        $dalam = 1;
        $i = $buka + 1;
        while ($i < strlen($isi) && $dalam > 0) {
            if ($isi[$i] === '{') {
                $dalam++;
            } elseif ($isi[$i] === '}') {
                $dalam--;
            }
            $i++;
        }
        $blok[] = ['syarat' => $syarat, 'isi' => substr($isi, $buka + 1, $i - $buka - 2)];
        $pos = $i;
    }

    // Penjaga yang lolos hampa tidak menjaga apa pun.
    expect(count($blok))->toBeGreaterThanOrEqual(3);

    $wajibLebarSaja = [
        '.postcard .stamp{display:none}' => 'penyembunyian cap "Start" pada kartu pos',
        'top:96px' => 'letak kartu pos di ponsel',
        'header img{width:88px}' => 'lebar logo di kepala halaman',
        '.pulang-teks{display:none}' => 'penyingkatan tombol "Kembali ke situs"',
    ];

    foreach ($wajibLebarSaja as $potongan => $sebut) {
        $ketemu = false;
        foreach ($blok as $b) {
            if (! str_contains($b['isi'], $potongan)) {
                continue;
            }
            $ketemu = true;
            expect(str_contains($b['syarat'], 'height'))->toBeFalse(
                "Aturan ponsel untuk $sebut berada di dalam @media {$b['syarat']} — ".
                'ia menyebut tinggi layar, jadi aturannya mati di jendela yang '.
                'lebih tinggi dan tata letaknya melompat ke bentuk desktop.'
            );
        }
        expect($ketemu)->toBeTrue("Aturan ponsel untuk $sebut tidak ditemukan sama sekali.");
    }
});

test('halaman mengambil katalognya dari API, bukan dari daftar di dalam dirinya', function () {
    /*
     | Pangkal seluruh perubahan 15 Des 2026 putaran ketiga. Sebelumnya katalog
     | destinasi diketik di dalam berkas ini, jadi halaman bisa menjanjikan
     | tempat yang Orcha tidak melayani, dan destinasi baru yang ditambahkan
     | admin tidak pernah sampai ke sini.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(str_contains($isi, '/api/find-your-journey/katalog'))->toBeTrue(
        'halaman tidak lagi memanggil endpoint katalog — katalognya kembali terkunci di dalam berkas'
    );

    // Dipanggil saat halaman dimuat, bukan cuma didefinisikan lalu tak dipakai.
    expect(preg_match('/^\s*ambilKatalog\(\);/m', $isi))->toBe(1);
});

test('halaman tetap jalan ketika katalog tidak terjangkau', function () {
    /*
     | Layar booth tidak boleh mati karena satu permintaan HTTP gagal — jaringan
     | pameran memang buruk. Pengambilnya WAJIB punya penangkap galat, dan
     | wilayah bawaannya WAJIB tetap ada sebagai cadangan.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(preg_match('/async function ambilKatalog\(\)\{.*?catch\(_\)\{\}\}/s', $isi))->toBe(1);
    expect(substr_count($isi, 'const WILAYAH=['))->toBe(1);
});

test('keterangan foto tidak menyebut tempat yang dipatok', function () {
    /*
     | Cacat nyata, ketahuan dengan MELIHAT tangkapan layar — ketujuh angka
     | tata letak semuanya nol. Kalimat kreditnya dulu dipatok "Foto: Pulau
     | Padar, Labuan Bajo", benar selama hanya Labuan Bajo yang punya foto.
     | Begitu foto diambil dari katalog Orcha, belasan wilayah punya gambar dan
     | halaman menamai tebing Padar sebagai "Nusa Penida".
     | Keterangan foto yang salah lebih buruk daripada tidak ada keterangan: ia
     | menamai tempat yang keliru kepada orang yang sedang memutuskan mau ke mana.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(preg_match('/\$\("credit"\)\.textContent\s*=\s*"Foto: Pulau Padar/', $isi))->toBe(0,
        'kredit foto kembali dipatok ke satu tempat'
    );
    expect(str_contains($isi, '`Foto: ${d.name} · Orcha Journey`'))->toBeTrue();
});

test('gambar kartu dan latar penuh layar adalah DUA hal berbeda', function () {
    /*
     | Keduanya sempat memakai satu nama kunci (photo) dan hasilnya salah:
     | latar penuh layar cuma punya satu berkas — bg.jpg, foto Pulau Padar —
     | sementara gambar kartu kini datang dari katalog. Satu nama untuk dua
     | benda berbeda berarti salah satunya pasti tampil di tempat yang keliru.
     |
     | Jadi: katalog hanya boleh mengisi `kartu`, dan hanya `photo` yang boleh
     | menyalakan latar penuh layar.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(str_contains($isi, 'w.kartu=k.destinasi[i].foto'))->toBeTrue();
    expect(str_contains($isi, 'w.photo=k.destinasi[i].foto'))->toBeFalse(
        'katalog kembali menimpa latar penuh layar'
    );
    expect(str_contains($isi, 'const gbr=d.kartu||d.photo'))->toBeTrue();

    // Hanya SATU wilayah yang punya latar penuh layar, dan itu berkas bg.jpg.
    expect(substr_count($isi, 'photo:"bg.jpg"'))->toBe(1);
});

test('"Belum tahu" pada pertanyaan kendala TIDAK menyaring apa pun', function () {
    /*
     | Nilainya 0, dan 0 harus berarti "jangan saring" — bukan nol hari dan
     | bukan nol rupiah. Diperlakukan sebagai angka sungguhan, ia menyaring
     | habis setiap paket dan menampilkan layar kosong justru kepada orang yang
     | paling butuh saran.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(str_contains($isi, '["Belum tahu",0]'))->toBeTrue();
    // Penjaganya ada di kedua tempat yang memakai angka itu.
    expect(str_contains($isi, 'if(batas.hari<=0)return true'))->toBeTrue();
    expect(str_contains($isi, 'batas.dana<=0||'))->toBeTrue();
    expect(str_contains($isi, 'batas.hari<=0||'))->toBeTrue();
});

test('perjalanan 1-2 hari tidak boleh menyeberang pulau', function () {
    /*
     | Cacat nyata yang ditemukan dengan menjalankan alurnya, bukan dengan
     | membacanya: aturan pertama memakai jarak lurus (8 derajat), dan Tanjung
     | Puting lolos di 5,3 derajat — padahal ke sana berarti terbang ke
     | Pangkalan Bun lalu naik klotok berjam-jam. Yang menentukan bukan panjang
     | garisnya, melainkan harus menyeberang atau tidak.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(str_contains($isi, 'if(batas.hari<=2)return w.pulau==="jawa"||w.pulau==="bali"'))->toBeTrue();
    // Aturan jarak lurus yang lama tidak boleh hidup lagi.
    expect(str_contains($isi, 'const jangkauan='))->toBeFalse();
});

test('setiap wilayah punya tempat yang bisa dipilih', function () {
    /*
     | Layar "mau ke mana dulu?" dirender dari daftar tempat wilayah terakhir.
     | Wilayah tanpa tempat membuat layar itu TERBUKA KOSONG — dan layar kosong
     | di booth terbaca sebagai aplikasi rusak, bukan sebagai "tidak ada data".
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    preg_match_all('/\n \{id:"[a-z]+",/', $isi, $wilayah);
    preg_match_all('/\n  tempat:\[/', $isi, $tempat);

    expect(count($wilayah[0]))->toBeGreaterThanOrEqual(26);
    expect(count($tempat[0]))->toBe(count($wilayah[0]),
        'ada wilayah tanpa daftar tempat — layar pilih tempat akan terbuka kosong'
    );
});

test('tabel peserta di layar booth memuat wilayah dan tempat', function () {
    /*
     | Keduanya sudah dikirim ke server sejak katalog destinasi ada, tapi tabel
     | di halaman ini tidak memuatnya — jadi staf yang membuka "Lihat data
     | peserta" di tablet booth tidak bisa melihat jawaban yang baru saja
     | diberikan pengunjung di depannya. Datanya aman, cuma tidak terlihat di
     | tempat yang paling berguna.
     */
    $isi = file_get_contents(public_path('find-your-journey/index.html'));

    expect(str_contains($isi, '["wilayah","Wilayah"]'))->toBeTrue();
    expect(str_contains($isi, '["tempat","Tempat"]'))->toBeTrue();

    // Judul kolomnya ikut, kalau tidak jumlah sel dan jumlah judul bergeser.
    preg_match('/<thead><tr>(.*?)<\/tr><\/thead>/s', $isi, $kepala);
    expect($kepala[1] ?? '')->toContain('<th>Wilayah</th>')
        ->and($kepala[1] ?? '')->toContain('<th>Tempat</th>');

    preg_match('/const COLS=\[(.*?)\];/s', $isi, $kolom);
    expect(substr_count($kolom[1] ?? '', '['))->toBe(substr_count($kepala[1] ?? '', '<th>'),
        'jumlah kolom data tidak sama dengan jumlah judul kolom'
    );
});
