<?php

use App\Http\Controllers\Api\Blog\ArtikelController;
use App\Http\Controllers\Api\Blog\KategoriArtikelController;
use App\Http\Controllers\Api\Etalase\EtalaseController;
use App\Http\Controllers\Api\Etalase\ProvinsiController;
use App\Http\Controllers\Api\FindYourJourney\KatalogController;
use App\Http\Controllers\Api\FindYourJourney\PesertaController;
use App\Http\Controllers\Api\Kontak\PesanController;
use App\Http\Controllers\Api\OpenTrip\AngsuranController;
use App\Http\Controllers\Api\OpenTrip\PembatalanController;
use App\Http\Controllers\Api\OpenTrip\PembayaranController;
use App\Http\Controllers\Api\OpenTrip\PendaftaranController;
use App\Http\Controllers\Api\OpenTrip\SetoranController;
use App\Http\Controllers\Api\PaketWisata\DaftarTungguController;
use App\Http\Controllers\Api\PaketWisata\KeuntunganController;
use App\Http\Controllers\Api\PaketWisata\PaketWisataController;
use App\Http\Controllers\Api\PaketWisata\PembagianController;
use App\Http\Controllers\Api\PaketWisata\PromoRombonganController;
use App\Http\Controllers\Api\PaketWisata\RombonganController;
use App\Http\Controllers\Api\Pelanggan\PelangganController;
use App\Http\Controllers\Api\Pelanggan\SaldoController;
use App\Http\Controllers\Api\Rab\HariLiburController;
use App\Http\Controllers\Api\Rab\KeuanganTripController;
use App\Http\Controllers\Api\Rab\MasterHargaController;
use App\Http\Controllers\Api\Rab\MusimHargaController;
use App\Http\Controllers\Api\Rab\RabController;
use App\Http\Controllers\Api\Rab\RealisasiController;
use App\Http\Controllers\Api\Rab\VendorController;
use App\Http\Controllers\Api\Rujukan\KodeRujukanController;
use App\Http\Controllers\Api\SewaKendaraan\BagianPemeriksaanController;
use App\Http\Controllers\Api\SewaKendaraan\KatalogKendaraanController;
use App\Http\Controllers\Api\SewaKendaraan\KendaraanController;
use App\Http\Controllers\Api\SewaKendaraan\KeuntunganSewaController;
use App\Http\Controllers\Api\SewaKendaraan\PenyewaanController;
use App\Http\Controllers\Api\SewaKendaraan\VendorSewaController;
use App\Http\Controllers\Api\Umum\DashboardController;
use App\Http\Controllers\Api\Umum\JejakAuditController;
use App\Http\Controllers\Api\Umum\KalenderController;
use App\Http\Controllers\Api\Umum\MetaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Dashboard Orcha
|--------------------------------------------------------------------------
|
| Dipakai dashboard admin Phoenix supaya admin cukup satu kali login. Basis
| datanya tetap di sini; Phoenix hanya menggambar tampilannya.
|
| Semua jalur dijaga kunci rahasia (header X-Orcha-Key) dan dibatasi 120
| permintaan per menit per IP. Hak akses per admin tetap urusan Phoenix —
| di sisi Orcha, siapa pun yang memegang kunci dianggap sudah berwenang.
|
| Controllernya dikelompokkan per fitur, sama seperti berkas Blade.
|
*/

/*
| SATU-SATUNYA jalur API yang terbuka untuk umum.
|
| Halaman "Find Your Journey" adalah berkas HTML statis di public/ — tidak
| melewati Laravel, jadi tidak punya sesi maupun token CSRF dan tidak bisa
| memakai jalur berkunci di bawah. Kuncinya pun tidak boleh ditanam di sana:
| berkasnya terbuka untuk siapa saja yang membuka halaman.
|
| Gantinya dijaga berlapis: dibatasi laju per IP lewat pembatas BERNAMA
| (lihat AppServiceProvider), divalidasi ketat, dan hanya bisa MENULIS satu
| jenis data. Membacanya tetap lewat jalur berkunci.
*/
Route::post('/find-your-journey/peserta', [PesertaController::class, 'simpan'])
    ->middleware('throttle:fyj-simpan');

/*
| Katalog destinasi & paket untuk halaman yang sama. Terbuka karena isinya
| sudah terbuka: nama destinasi, fotonya, dan paket yang berstatus tayang
| beserta harganya — semuanya sudah tampil di situs untuk umum. Yang TIDAK
| ada di sini data peserta; membacanya tetap lewat jalur berkunci di bawah.
*/
Route::get('/find-your-journey/katalog', KatalogController::class)
    ->middleware('throttle:fyj-katalog');

Route::prefix('v1')
    ->middleware(['kunci.orcha', 'throttle:120,1'])
    ->group(function () {
        /* ------------------ FIND YOUR JOURNEY (baca) ------------------ */
        Route::get('/find-your-journey/peserta', [PesertaController::class, 'index']);

        /*
         | Satu peserta, dikunci VOUCHER.
         |
         | Didaftarkan SESUDAH rute daftarnya dan dengan pembatas pola, supaya
         | "/peserta" sendiri tidak pernah ikut tertangkap sebagai voucher
         | kosong. Polanya sama dengan yang divalidasi saat menyimpan.
         */
        Route::get('/find-your-journey/peserta/{voucher}', [PesertaController::class, 'tampil'])
            ->where('voucher', 'ORCHA-[A-Z0-9]{3,16}');

        /* ---------------- FIND YOUR JOURNEY (tindak lanjut) ----------------
         |
         | Dua-duanya MENULIS, dan dua-duanya di jalur berkunci — berbeda dari
         | simpan() yang memang harus terbuka untuk halaman statis di booth.
         | Yang boleh menandai "sudah dihubungi" staf kami, bukan pengunjung.
         */
        Route::post('/find-your-journey/peserta/{voucher}/dihubungi', [PesertaController::class, 'dihubungi'])
            ->where('voucher', 'ORCHA-[A-Z0-9]{3,16}');
        Route::patch('/find-your-journey/peserta/{voucher}/catatan', [PesertaController::class, 'catatan'])
            ->where('voucher', 'ORCHA-[A-Z0-9]{3,16}');

        /*
         | Satu panggilan, satu baris riwayat.
         |
         | POST, bukan PATCH, dan itu bukan selera: yang dikirim BUKAN keadaan
         | baru si peserta melainkan peristiwa baru yang menimpanya. PATCH ke
         | alamat yang sama dua kali dengan badan yang sama seharusnya tidak
         | mengubah apa pun — sedangkan dua panggilan telepon yang hasilnya
         | kebetulan sama memang dua panggilan, dan keduanya wajib tercatat.
         */
        Route::post('/find-your-journey/peserta/{voucher}/tindak-lanjut', [PesertaController::class, 'tindakLanjut'])
            ->where('voucher', 'ORCHA-[A-Z0-9]{3,16}');

        /*
         | Memeriksa voucher tanpa memakainya.
         |
         | Berkunci, bukan terbuka: kalau siapa pun bisa menanyakan "kode ini
         | sah atau tidak", penebak kode punya alat uji yang rapi dan tanpa
         | batas — dan setiap kode yang terjawab "sah" bisa langsung ditukar
         | di loket oleh orang yang bukan pemiliknya.
         */
        Route::get('/find-your-journey/voucher/{kode}', [PesertaController::class, 'voucher'])
            ->where('kode', 'ORCHA-[A-Za-z0-9]{3,16}');

        /* ------------------------------- UMUM ------------------------------- */
        Route::get('/ping', [MetaController::class, 'ping']);
        Route::get('/menu', [MetaController::class, 'menu']);
        Route::get('/rujukan', [MetaController::class, 'rujukan']);
        Route::get('/dashboard', DashboardController::class);

        /*
         | Agenda untuk Kalender Kegiatan di lemon.
         |
         | Keberangkatan rombongan dan penyewaan kendaraan dalam satu rentang
         | tanggal. Lemon menggambarnya di kalendernya sendiri; di sini cuma
         | datanya. Sengaja TIDAK di-paginasi — kalender yang menerima halaman
         | pertama saja akan diam-diam menyembunyikan keberangkatan.
         */
        Route::get('/kalender', KalenderController::class);

        /*
         | Jejak audit — HANYA membaca.
         |
         | Tidak ada endpoint untuk menyunting atau menghapusnya. Catatan audit
         | yang bisa dihapus lewat API bukan catatan audit: ia cuma daftar yang
         | kebetulan berisi kejadian, dan baris yang pertama dihapus justru
         | yang paling perlu dibaca.
         */
        Route::get('/jejak-audit', [JejakAuditController::class, 'index']);
        Route::get('/jejak-audit/admin', [JejakAuditController::class, 'admin']);
        Route::get('/jejak-audit/aksi', [JejakAuditController::class, 'aksi']);

        /* ----------------------------- OPEN TRIP ----------------------------- */
        Route::get('/pendaftaran', [PendaftaranController::class, 'index']);

        /*
         | Mendaftarkan rombongan dari sisi admin.
         |
         | Private trip dan study tour tidak pernah lewat formulir publik —
         | harganya dirundingkan dan seluruh percakapannya di WhatsApp. Tetapi
         | begitu disepakati, rombongannya harus masuk sistem: tanpa itu ia
         | tidak punya kode pemesanan, tidak bisa mengisi riwayat kesehatan,
         | tidak masuk manifes, dan tidak terhitung di laporan keuntungan.
         */
        Route::post('/pendaftaran', [PendaftaranController::class, 'store']);

        /*
         | Menandai keadaan beberapa pendaftaran sekaligus.
         |
         | SEBELUM /{pendaftaran}: tanpa ini "status-massal" terbaca sebagai
         | nomor pendaftaran, sama seperti "perhatian" di bawah.
         */
        Route::patch('/pendaftaran/status-massal', [PendaftaranController::class, 'statusMassal']);
        // Sebelum /{pendaftaran}: tanpa ini "perhatian" terbaca sebagai nomor.
        Route::get('/pendaftaran/perhatian', [PendaftaranController::class, 'perhatian']);

        /*
         | Angka yang akan dibekukan, dihitung sebelum apa pun disimpan.
         |
         | Dipakai borang "daftarkan rombongan" supaya total yang dibacakan
         | admin ke pelanggan sama dengan yang ditagihkan — termasuk promo
         | rombongan dan potongan rujukan, dua hal yang tidak bisa diketahui
         | lemon dari daftar paket.
         |
         | Sebelum /{pendaftaran}, dengan alasan yang sama seperti "perhatian".
         */
        Route::get('/pendaftaran/perkiraan', [PendaftaranController::class, 'perkiraan']);
        Route::get('/pendaftaran/{pendaftaran}', [PendaftaranController::class, 'show']);
        Route::get('/pendaftaran/{pendaftaran}/riwayat-kesehatan', [PendaftaranController::class, 'riwayatKesehatan']);
        Route::patch('/pendaftaran/{pendaftaran}/status', [PendaftaranController::class, 'ubahStatus']);

        /*
         | Membetulkan data pendaftaran, termasuk MEMINDAHKAN rombongannya.
         |
         | Sesudah /status dan /peserta dengan sengaja — rute tanpa akhiran
         | yang didaftarkan lebih dulu tetap aman karena akhirannya lebih
         | panjang, tetapi urutan ini membuat yang membaca berkas rute melihat
         | ketiganya berdampingan dan tahu bahwa yang ini mencakup sisanya.
         */
        Route::patch('/pendaftaran/{pendaftaran}', [PendaftaranController::class, 'update']);

        /*
         | Menghapus pendaftaran — hanya untuk kiriman ganda dan salah masuk.
         |
         | Yang uangnya sudah pernah masuk ditolak di pengendalinya, bukan di
         | sini: alasannya perlu disampaikan sebagai kalimat yang bisa dibaca
         | admin, dan rute yang tidak ada hanya memulangkan 404 yang terbaca
         | sebagai aplikasi rusak.
         */
        Route::delete('/pendaftaran/{pendaftaran}', [PendaftaranController::class, 'destroy']);

        /*
         | Menggabungkan dua pendaftaran yang sebenarnya satu rombongan.
         |
         | Terjadi tiap kali pemesan mengisi borang dua kali. Menghapus salah
         | satunya bukan jalan keluar begitu uangnya sudah masuk — dan biasanya
         | memang sudah.
         */
        Route::post('/pendaftaran/{pendaftaran}/gabungkan', [PendaftaranController::class, 'gabungkan']);

        /*
         | Pindah paket: open trip jadi private trip, atau sebaliknya.
         |
         | Jalur tersendiri, BUKAN lewat PATCH /pendaftaran — yang itu sengaja
         | menolak pindah paket, dan penolakannya tetap benar: mengubah paket
         | diam-diam lewat borang data pemesan akan menggeser tagihan tanpa
         | ada yang memutuskannya.
         |
         | Kodenya dipertahankan, jadi bukti pembayaran, angsuran, dan
         | kwitansi yang menempel padanya tidak perlu dipindahkan sama sekali.
         */
        Route::get('/pendaftaran/{pendaftaran}/rab-cocok', [PendaftaranController::class, 'rabCocok']);
        Route::post('/pendaftaran/{pendaftaran}/pindah-paket', [PendaftaranController::class, 'pindahPaket']);
        // Melengkapi nama peserta yang belum didata — dari sisi admin, karena
        // pemesan tidak selalu bisa diminta mengisi ulang lewat website.
        Route::patch('/pendaftaran/{pendaftaran}/peserta', [PendaftaranController::class, 'ubahPeserta']);
        // Surat pernyataan penggantian peserta (DOCX) — masih disunting pemesan
        // sebelum ditandatangani, jadi bukan PDF.
        Route::get('/pendaftaran/{pendaftaran}/surat-penggantian', [PendaftaranController::class, 'suratPenggantian']);
        // Surat yang sudah ditandatangani, kembali ke sistem lewat admin.
        Route::post('/pendaftaran/{pendaftaran}/surat-penggantian-ttd', [PendaftaranController::class, 'unggahSuratPenggantian']);
        Route::delete('/pendaftaran/{pendaftaran}/surat-penggantian-ttd', [PendaftaranController::class, 'hapusSuratPenggantian']);
        Route::get('/pendaftaran/{pendaftaran}/kwitansi', [PendaftaranController::class, 'kwitansi']);

        /*
         | Surat tagihan — pasangan kwitansi, bukan penggantinya.
         |
         | Kwitansi menjawab "berapa yang sudah dibayar"; yang ini menjawab
         | "berapa yang harus saya cairkan sekarang", dan angkanya dipilih
         | admin (?jenis=dp|pelunasan|angsuran|sebagian&nominal=...). Bendahara
         | sekolah tidak bisa mengajukan pencairan untuk "seluruh sisanya" bila
         | yang disepakati lewat telepon cuma dua juta dulu.
         */
        Route::get('/pendaftaran/{pendaftaran}/tagihan', [PendaftaranController::class, 'tagihan']);

        Route::get('/pembayaran', [PembayaranController::class, 'index']);
        // Sebelum /{pembayaran}: tanpa ini "menunggu" terbaca sebagai nomor.
        Route::get('/pembayaran/menunggu', [PembayaranController::class, 'menunggu']);
        Route::get('/pembayaran/{pembayaran}', [PembayaranController::class, 'show']);
        Route::patch('/pembayaran/{pembayaran}/status', [PembayaranController::class, 'ubahStatus']);

        /*
         | Bukti susulan untuk catatan pembayaran yang sudah ada.
         |
         | Admin yang lupa melampirkannya sebelumnya hanya punya dua pilihan,
         | dan dua-duanya buruk: mencatat ulang — yang menghitung uangnya dua
         | kali — atau membiarkannya tanpa gambar untuk ditelusuri.
         |
         | POST, bukan PATCH: kirimannya multipart, dan sebagian server
         | menolak badan multipart pada PATCH.
         */
        Route::post('/pembayaran/{pembayaran}/bukti', [PembayaranController::class, 'unggahBukti']);

        /*
         | Pembayaran yang diterima admin sendiri, tanpa lewat formulir publik.
         |
         | Private trip dan study tour mentransfer lalu mengabari lewat
         | WhatsApp, kadang tanpa tangkapan layar. Yang memastikan uangnya
         | masuk adalah admin yang membuka mutasi rekening — dan sampai
         | sekarang tidak ada tempat mencatat pemeriksaan itu.
         */
        Route::post('/pendaftaran/{pendaftaran}/pembayaran', [PembayaranController::class, 'catatManual']);

        /*
         | Admin membuatkan halaman bayar DOKU untuk pelanggan.
         |
         | Pasangan dari catatManual di atas, dan kebalikannya. Yang itu
         | mencatat uang yang SUDAH masuk lewat transfer manual; yang ini
         | membukakan jalan supaya uangnya masuk sendiri lewat gerbang, tanpa
         | ada yang perlu mencocokkan mutasi rekening belakangan.
         |
         | Tidak mencatat pembayaran apa pun. Yang mencatat tetap notifikasi
         | DOKU, lewat jalur yang sama dengan pembayaran dari halaman publik.
         */
        Route::post('/pendaftaran/{pendaftaran}/bayar-doku', [PembayaranController::class, 'bayarDoku']);

        /*
         | Membayar dari titipan saldo pemesannya.
         |
         | Jalur sendiri, bukan lewat /pembayaran: yang ini juga MENUTUP baris
         | titipannya. Lewat jalur manual, admin harus ingat menutupnya di
         | layar lain — dan titipan yang sudah terpakai tetap tampil sebagai
         | uang yang masih bisa dipakai.
         */
        Route::post('/pendaftaran/{pendaftaran}/pakai-saldo', [PembayaranController::class, 'pakaiSaldo']);

        /*
         | Menyimpan KELEBIHAN bayar pesanan ini jadi titipan — satu tekan.
         |
         | Pintu ketiga untuk satu persoalan, dan bukan pengulangan: dua yang
         | sudah ada menumpang pada sebuah keputusan admin (menerima bukti,
         | menyelesaikan pembatalan), sedangkan kelebihan paling sering lahir
         | tanpa keputusan apa pun. Transfer yang dicatat admin sendiri lahir
         | langsung 'diterima' dan tidak pernah lewat penjaga di ubahStatus().
         |
         | Nominalnya TIDAK diterima dari badan permintaan — dihitung di
         | controller. Angka utang yang boleh dikirim pemanggil adalah utang
         | yang bisa ditulis siapa pun atas nama pelanggan mana pun.
         */
        Route::post('/pendaftaran/{pendaftaran}/titipkan-kelebihan', [PembayaranController::class, 'titipkanKelebihan']);

        /*
         | Setoran per PESERTA: siapa di rombongan yang sudah menyetor ke
         | panitianya.
         |
         | Pembukuan panitia, BUKAN pembayaran kepada kami — uangnya masih di
         | tangan panitia sampai ia mentransfernya, dan transfer itulah yang
         | dicatat lewat /pembayaran. Karena itu rutenya terpisah: dua hal yang
         | dijumlahkan jadi satu membuat laporan mengakui uang yang belum
         | pernah masuk rekening.
         */
        Route::get('/pendaftaran/{pendaftaran}/setoran', [SetoranController::class, 'index']);
        Route::post('/pendaftaran/{pendaftaran}/setoran', [SetoranController::class, 'store']);
        /*
         | {setoran} TANPA :id, dan itu disengaja.
         |
         | Bentuk bersarang dengan kunci eksplisit ({setoran:id}) menyuruh
         | Laravel menyaring anaknya lewat relasi bernama setorans() di
         | pendaftaran — dan penyaringan itu TIDAK BISA bekerja di sini, sebab
         | sambungannya lewat KODE pendaftaran, bukan id. Hasilnya galat
         | "Call to undefined method", bukan 404 yang dimaksud.
         |
         | Yang menahan setoran pesanan lain terhapus lewat alamat ini adalah
         | pemeriksaan di controller-nya, dan itu memang tempatnya: nomor di
         | alamat bisa diganti siapa pun yang bisa memanggil API.
         */
        Route::delete('/pendaftaran/{pendaftaran}/setoran/{setoran}', [SetoranController::class, 'destroy']);

        /*
         | Rencana angsuran.
         |
         | Berapa kali ditentukan sistem — endpoint show menyebutkan yang
         | diizinkan BERIKUT nominalnya, supaya admin bisa menyebut angkanya
         | saat berbicara dengan pelanggan. store menolak jumlah di luar itu,
         | bukan hanya layarnya: batasnya bergantung pada tanggal berangkat,
         | dan tanggal itu bisa berubah antara layar dibuka dan tombol ditekan.
         */
        Route::get('/pendaftaran/{pendaftaran}/angsuran', [AngsuranController::class, 'show']);
        Route::post('/pendaftaran/{pendaftaran}/angsuran', [AngsuranController::class, 'store']);
        Route::delete('/pendaftaran/{pendaftaran}/angsuran', [AngsuranController::class, 'destroy']);

        Route::get('/pembatalan', [PembatalanController::class, 'index']);
        // Sebelum /{pembatalan}: tanpa ini "perhatian" terbaca sebagai nomor.
        Route::get('/pembatalan/perhatian', [PembatalanController::class, 'perhatian']);
        // Sama alasannya: "ringkasan" bukan nomor.
        Route::get('/pembatalan/ringkasan', [PembatalanController::class, 'ringkasan']);
        Route::get('/pembatalan/{pembatalan}', [PembatalanController::class, 'show']);
        Route::patch('/pembatalan/{pembatalan}/status', [PembatalanController::class, 'ubahStatus']);
        // POST, bukan PATCH: badannya multipart (bukti transfer ikut).
        Route::post('/pembatalan/{pembatalan}/pengembalian', [PembatalanController::class, 'catatPengembalian']);

        /* --------------------------- SEWA KENDARAAN --------------------------- */
        Route::get('/penyewaan', [PenyewaanController::class, 'index']);
        /*
         | Mencatat penyewaan yang disepakati lewat telepon atau WhatsApp.
         |
         | Sebelumnya penyewaan hanya bisa lahir dari borang publik, sehingga
         | admin harus mengisikan borang itu atas nama pelanggannya — tercatat
         | dengan IP kantor, kena pembatas laju pengunjung umum, dan pelanggan
         | menerima surel yang tidak pernah ia minta.
         */
        Route::post('/penyewaan', [PenyewaanController::class, 'store']);
        // Sebelum /{penyewaan}: tanpa ini "perhatian" terbaca sebagai nomor.
        Route::get('/penyewaan/perhatian', [PenyewaanController::class, 'perhatian']);
        // Juga sebelum /{penyewaan}, dan karena alasan yang sama.
        Route::get('/penyewaan/cek-bentrok', [PenyewaanController::class, 'cekBentrok']);
        // Juga sebelum /{penyewaan}, dan karena alasan yang sama.
        Route::get('/penyewaan/rekap-pembatalan', [PenyewaanController::class, 'rekapPembatalan']);

        // Bagian kendaraan yang diperiksa saat serah terima — dulu dipatok di
        // config, sekarang dikelola admin sendiri.
        Route::get('/bagian-pemeriksaan', [BagianPemeriksaanController::class, 'index']);
        Route::post('/bagian-pemeriksaan', [BagianPemeriksaanController::class, 'store']);
        Route::patch('/bagian-pemeriksaan/{bagian}', [BagianPemeriksaanController::class, 'update']);
        Route::delete('/bagian-pemeriksaan/{bagian}', [BagianPemeriksaanController::class, 'destroy']);
        Route::get('/penyewaan/{penyewaan}', [PenyewaanController::class, 'show']);
        // SEBELUM /{penyewaan}: tanpa ini "status-massal" terbaca sebagai
        // nomor pesanan dan permintaannya berakhir 404.
        Route::patch('/penyewaan/status-massal', [PenyewaanController::class, 'statusMassal']);
        Route::patch('/penyewaan/{penyewaan}', [PenyewaanController::class, 'update']);
        Route::patch('/penyewaan/{penyewaan}/status', [PenyewaanController::class, 'ubahStatus']);
        Route::patch('/penyewaan/{penyewaan}/vendor', [PenyewaanController::class, 'vendor']);
        /*
         | Siapa saja yang sudah ditanya untuk pesanan ini. POST dipakai untuk
         | menanya DAN memperbarui jawabannya: satu baris per (pesanan, vendor),
         | jadi tidak ada id yang perlu diketahui pemanggil untuk memperbarui —
         | yang menentukan barisnya adalah pasangan itu sendiri.
         */
        Route::post('/penyewaan/{penyewaan}/penawaran', [PenyewaanController::class, 'catatPenawaran']);
        Route::delete('/penyewaan/{penyewaan}/penawaran/{penawaran}', [PenyewaanController::class, 'hapusPenawaran']);
        /*
         | Vendor SEWA KENDARAAN — daftarnya sendiri, bukan /vendor milik RAB.
         |
         | Dipisah 22 Des 2026 atas permintaan pemilik proyek. Dua daftar yang
         | dipakai dua orang untuk dua pekerjaan berbeda; digabung, admin sewa
         | menggulir melewati vendor dokumentasi dan asuransi sementara admin
         | RAB melihat pemilik armada yang tidak pernah ia pakai.
         */
        Route::get('/vendor-sewa', [VendorSewaController::class, 'index']);
        Route::post('/vendor-sewa', [VendorSewaController::class, 'store']);
        /*
         | SEBELUM /vendor-sewa/{vendor}: rute berparameter yang terdaftar
         | lebih dulu akan membaca "unit" sebagai nomor vendor, dan
         | permintaannya berakhir 404.
         */
        Route::get('/vendor-sewa/unit/{kendaraan}', [VendorSewaController::class, 'perUnit']);
        Route::get('/vendor-sewa/{vendor}/rincian', [VendorSewaController::class, 'rincian']);
        /*
         | Satu jalan untuk menambah DAN memperbarui harga: barisnya
         | ditentukan pasangan (vendor, unit), jadi tidak ada id yang perlu
         | diketahui pemanggil lebih dulu — dan tidak ada tebakan "sudah ada
         | atau belum" yang salah tepat saat dua admin menyimpan bersamaan.
         */
        Route::post('/vendor-sewa/{vendor}/harga', [VendorSewaController::class, 'simpanHarga']);
        Route::delete('/vendor-sewa/{vendor}/harga/{harga}', [VendorSewaController::class, 'hapusHarga']);
        Route::patch('/vendor-sewa/{vendor}', [VendorSewaController::class, 'update']);
        Route::delete('/vendor-sewa/{vendor}', [VendorSewaController::class, 'destroy']);

        Route::patch('/penyewaan/{penyewaan}/serah-terima', [PenyewaanController::class, 'serahTerima']);
        Route::get('/penyewaan/{penyewaan}/kwitansi', [PenyewaanController::class, 'kwitansi']);
        /*
         | Surat tagihan sewa: lembar yang dibawa penyewa — atau bendahara
         | kantornya — untuk mencairkan uang, dan pasangan kwitansi di atas.
         | ?jenis=dp|pelunasan|angsuran|sebagian (&nominal= untuk 'sebagian').
         */
        Route::get('/penyewaan/{penyewaan}/tagihan', [PenyewaanController::class, 'tagihan']);
        Route::post('/penyewaan/{penyewaan}/berkas-jaminan', [PenyewaanController::class, 'berkasJaminan']);

        /*
         | Uang masuk untuk sewa kendaraan, dicatat admin sendiri.
         |
         | Pasangan dari /pendaftaran/{pendaftaran}/pembayaran, dan sengaja
         | memakai controller yang SAMA: badannya satu, cuma bentuk balasannya
         | yang berbeda. Sebelum ini tidak ada jalur mana pun yang bisa
         | mencatat pembayaran sewa — satu-satunya cara uang sewa tercatat
         | adalah penyewa mengunggah buktinya sendiri di borang publik.
         */
        Route::post('/penyewaan/{penyewaan}/pembayaran', [PembayaranController::class, 'catatManualSewa']);
        // Mesinnya (MulaiPembayaranDoku) sudah menerima penyewaan sejak lama;
        // yang belum ada cuma pintunya.
        Route::post('/penyewaan/{penyewaan}/bayar-doku', [PembayaranController::class, 'bayarDokuSewa']);

        /*
         | Membayar sewa dari titipan saldo penyewanya.
         |
         | Pasangan dari /pendaftaran/{pendaftaran}/pakai-saldo, yang sudah
         | ada lebih dulu. Titipan tidak mengenal jenis pesanan — ia uang
         | pelanggan yang sudah di kas kami, dikenali lewat nomor WhatsApp
         | saja — tetapi sampai pintu ini ada, ia hanya bisa dipakai untuk
         | trip. Penyewa yang punya titipan tetap harus membayar penuh
         | sementara uangnya sendiri menganggur.
         */
        Route::post('/penyewaan/{penyewaan}/pakai-saldo', [PembayaranController::class, 'pakaiSaldoSewa']);

        // Pasangan dari /pendaftaran/{pendaftaran}/titipkan-kelebihan.
        // Sewa dan trip dihitung TagihanPesanan yang sama; yang berbeda cuma
        // model yang diikat routernya.
        Route::post('/penyewaan/{penyewaan}/titipkan-kelebihan', [PembayaranController::class, 'titipkanKelebihanSewa']);

        /*
         | Rencana angsuran untuk SEWA — controller yang sama dengan trip.
         |
         | RencanaAngsuran sudah menerima PenyewaanKendaraan sejak lama;
         | sekali lagi yang belum ada cuma pintunya. Controller kedua berarti
         | dua tempat yang menolak dengan kalimat berbeda untuk sebab yang
         | sama, dan bedanya tidak akan ketahuan sampai admin membaca keduanya
         | pada hari yang sama.
         |
         | Syaratnya pun sama persis dan datang dari satu tempat
         | (orcha.pembayaran.angsuran.tangga): minimal sejuta untuk 3 termin,
         | sepuluh juta untuk 5.
         */
        Route::get('/penyewaan/{penyewaan}/angsuran', [AngsuranController::class, 'showSewa']);
        Route::post('/penyewaan/{penyewaan}/angsuran', [AngsuranController::class, 'storeSewa']);
        Route::delete('/penyewaan/{penyewaan}/angsuran', [AngsuranController::class, 'destroySewa']);

        Route::get('/kendaraan', [KendaraanController::class, 'index']);
        Route::get('/kendaraan/{kendaraan}', [KendaraanController::class, 'show']);
        Route::post('/kendaraan', [KendaraanController::class, 'store']);
        Route::match(['put', 'post'], '/kendaraan/{kendaraan}', [KendaraanController::class, 'update']);
        // Pemeriksaan mandiri sesudah perbaikan — terpisah dari serah terima,
        // karena yang mencatatnya pemilik unit, bukan penyewa yang mengembalikan.
        Route::patch('/kendaraan/{kendaraan}/kondisi', [KendaraanController::class, 'ubahKondisi']);
        Route::delete('/kendaraan/{kendaraan}', [KendaraanController::class, 'destroy']);

        // Katalog merek & model: tambahan admin sendiri. Menghapus entri di sini
        // tidak menghapus kendaraan apa pun.
        Route::post('/katalog-kendaraan', [KatalogKendaraanController::class, 'store']);
        Route::delete('/katalog-kendaraan/{katalog}', [KatalogKendaraanController::class, 'destroy']);

        /* ------------------------------ KONTAK ------------------------------ */
        Route::get('/pesan', [PesanController::class, 'index']);
        // Sebelum /{pesan}: tanpa ini "perhatian" terbaca sebagai nomor.
        Route::get('/pesan/perhatian', [PesanController::class, 'perhatian']);
        // Dan sebelum /{pesan} juga, dengan alasan yang sama persis.
        Route::post('/pesan/massal', [PesanController::class, 'massal']);
        Route::get('/pesan/{pesan}', [PesanController::class, 'show']);
        Route::patch('/pesan/{pesan}/dibaca', [PesanController::class, 'tandaiDibaca']);

        /*
         | Tindak lanjut, ditambahkan 31 Des 2026. Sampai saat itu satu-satunya
         | yang bisa dicatat dari sebuah pesan adalah "sudah dibaca" — dan
         | kotak masuk yang semuanya sudah dibaca tidak membedakan yang sudah
         | DIJAWAB dari yang cuma dibuka lalu ditutup.
         */
        Route::patch('/pesan/{pesan}/dibalas', [PesanController::class, 'tandaiDibalas']);
        Route::patch('/pesan/{pesan}/catatan', [PesanController::class, 'catatan']);
        Route::patch('/pesan/{pesan}/tangani', [PesanController::class, 'tangani']);
        Route::patch('/pesan/{pesan}/arsip', [PesanController::class, 'arsip']);
        Route::patch('/pesan/{pesan}/pulihkan', [PesanController::class, 'pulihkan']);

        /* ---------------------------- PAKET WISATA ----------------------------
         | Gambar ikut sebagai multipart pada permintaan yang sama. Pembaruan
         | memakai POST + _method=PUT karena PHP tidak menguraikan multipart
         | pada permintaan PUT.
         */
        // Keuntungan: rekapnya utuh, rinciannya berhalaman.
        /*
         | RAB & itinerary private trip.
         |
         | /rab/katalog WAJIB terdaftar sebelum /rab/{rab}: rute berparameter
         | yang terdaftar lebih dulu menelan rute bernama — jebakan yang sudah
         | pernah kena dua kali di aplikasi ini.
         */
        // Vendor sebelum master harga: kontaknya dipakai master harga DAN
        // baris biaya RAB, jadi ia bagian dari kosakata yang sama.
        Route::get('/vendor', [VendorController::class, 'index']);
        Route::post('/vendor', [VendorController::class, 'store']);
        // Sebelum /vendor/{vendor}: rute berparameter yang terdaftar lebih
        // dulu menelan rute bernama.
        Route::get('/vendor/kontak-tercecer', [VendorController::class, 'kontakTercecer']);
        Route::get('/vendor/pdf', [VendorController::class, 'pdf']);
        Route::get('/vendor/{vendor}/rincian', [VendorController::class, 'rincian']);
        Route::post('/vendor/{vendor}/gabung', [VendorController::class, 'gabung']);
        Route::post('/vendor/{vendor}/pasang', [VendorController::class, 'pasang']);
        Route::patch('/vendor/{vendor}', [VendorController::class, 'update']);
        Route::delete('/vendor/{vendor}', [VendorController::class, 'destroy']);

        /*
         | Hari libur nasional — daftar kecil yang menentukan tarif akhir
         | pekan. /banyak WAJIB sebelum /{libur}: rute berparameter yang
         | terdaftar lebih dulu akan menelan "banyak" sebagai sebuah id.
         */
        Route::get('/hari-libur', [HariLiburController::class, 'index']);
        Route::post('/hari-libur/banyak', [HariLiburController::class, 'banyak']);
        Route::post('/hari-libur', [HariLiburController::class, 'store']);
        Route::patch('/hari-libur/{libur}', [HariLiburController::class, 'update']);
        Route::delete('/hari-libur/{libur}', [HariLiburController::class, 'destroy']);

        /*
         | Musim harga — Nataru, Lebaran, long weekend.
         |
         | Terpisah dari hari-libur dan memang bukan hal yang sama: hari libur
         | hanya berkata "perlakukan seperti akhir pekan", musim punya
         | ANGKANYA SENDIRI per baris harga.
         */
        Route::get('/musim-harga', [MusimHargaController::class, 'index']);
        Route::post('/musim-harga', [MusimHargaController::class, 'store']);
        Route::get('/musim-harga/{musim}/isi', [MusimHargaController::class, 'isi']);
        Route::get('/musim-harga/{musim}/calon', [MusimHargaController::class, 'calon']);
        Route::post('/musim-harga/{musim}/pasang', [MusimHargaController::class, 'pasang']);
        Route::patch('/musim-harga/{musim}', [MusimHargaController::class, 'update']);
        Route::delete('/musim-harga/{musim}', [MusimHargaController::class, 'destroy']);

        Route::get('/master-harga', [MasterHargaController::class, 'index']);
        // Sebelum /master-harga/{master}: rute berparameter yang terdaftar
        // lebih dulu menelan rute bernama.
        Route::get('/master-harga/pdf', [MasterHargaController::class, 'pdf']);
        Route::post('/master-harga/massal', [MasterHargaController::class, 'massal']);
        Route::post('/master-harga/massal/{batch}/batal', [MasterHargaController::class, 'batalkanMassal']);
        Route::post('/master-harga/banyak', [MasterHargaController::class, 'banyak']);
        Route::post('/master-harga/salin-provinsi', [MasterHargaController::class, 'salinProvinsi']);
        Route::get('/master-harga/id-cocok', [MasterHargaController::class, 'idCocok']);
        Route::get('/master-harga/riwayat', [MasterHargaController::class, 'riwayatSemua']);
        Route::post('/master-harga', [MasterHargaController::class, 'store']);
        Route::get('/master-harga/{master}/riwayat', [MasterHargaController::class, 'riwayat']);
        Route::get('/master-harga/{master}/dipakai', [MasterHargaController::class, 'dipakaiDi']);
        Route::get('/master-harga/{master}', [MasterHargaController::class, 'show']);
        Route::patch('/master-harga/{master}', [MasterHargaController::class, 'update']);
        Route::delete('/master-harga/{master}', [MasterHargaController::class, 'destroy']);

        Route::get('/rab', [RabController::class, 'index']);
        Route::get('/rab/katalog', [RabController::class, 'katalog']);
        // Pencarian tempat lintas provinsi, dari katalog destinasi DAN
        // master harga sekaligus — lihat RabController::cariTempat().
        Route::get('/rab/cari-tempat', [RabController::class, 'cariTempat']);
        Route::get('/rab/sumber-itinerary', [RabController::class, 'sumberItinerary']);
        // Trip selesai yang rekap pengeluarannya belum beres. DI SINI, bukan
        // di bawah: /rab/{rab} yang terdaftar lebih dulu akan menelannya dan
        // mencoba memuat RAB berkode "rekap-tunggakan".
        Route::get('/rab/rekap-tunggakan', [RealisasiController::class, 'tunggakan']);

        /*
         | RAB disetujui yang belum dipakai rombongan mana pun — dipakai
         | layar "Daftarkan Rombongan" di lemon.
         |
         | DI SINI, di atas /rab/{rab}: rute berparameter yang terdaftar
         | lebih dulu akan menelannya dan mencoba memuat RAB berkode
         | "siap-pendaftaran".
         */
        Route::get('/rab/siap-pendaftaran', [RabController::class, 'siapPendaftaran']);

        /*
         | Laporan keuangan trip: rencana lawan kenyataan.
         |
         | Jalur sendiri, bukan tempelan di /rab. Dua alasan: isinya untung
         | perusahaan — di lemon ia dijaga izin milik bagian keuangan — dan
         | pertanyaannya memang lain, yaitu "berapa yang benar-benar masuk
         | dari pendaftaran", bukan "berapa harga di penawaran".
         |
         | Di ATAS /rab/{rab}: "keuangan-trip" bukan angka, tetapi menaruhnya
         | di sini membuat urutan yang terbaca sama dengan urutan yang
         | berlaku.
         */
        Route::get('/rab/keuangan-trip', [KeuanganTripController::class, 'index']);
        Route::get('/rab/keuangan-trip/{rab}', [KeuanganTripController::class, 'show'])->whereNumber('rab');
        Route::delete('/rab/templat/{templat}', [RabController::class, 'hapusTemplat']);
        Route::post('/rab', [RabController::class, 'store']);
        // Penanda versi saja — diambil berkala oleh layar yang terbuka.
        // Namanya /penanda, bukan /versi: alamat itu sudah dipakai riwayat
        // versi penawaran.
        Route::get('/rab/{rab}/penanda', [RabController::class, 'penanda']);
        Route::get('/rab/{rab}', [RabController::class, 'show']);
        Route::patch('/rab/{rab}', [RabController::class, 'update']);
        Route::delete('/rab/{rab}', [RabController::class, 'destroy']);
        Route::match(['put', 'patch'], '/rab/{rab}/itinerary', [RabController::class, 'simpanItinerary']);
        Route::post('/rab/{rab}/biaya', [RabController::class, 'tambahBiaya']);
        Route::patch('/rab/{rab}/biaya/{biaya}', [RabController::class, 'ubahBiaya']);
        Route::delete('/rab/{rab}/biaya/{biaya}', [RabController::class, 'hapusBiaya']);
        Route::post('/rab/{rab}/biaya/{biaya}/ke-master', [RabController::class, 'keMaster']);
        Route::post('/rab/{rab}/biaya/urutkan', [RabController::class, 'urutkanBiaya']);
        Route::post('/rab/{rab}/tarik-biaya', [RabController::class, 'tarikBiaya']);
        Route::get('/rab/{rab}/pdf', [RabController::class, 'pdf']);
        Route::post('/rab/{rab}/jadikan-pendaftaran', [RabController::class, 'jadikanPendaftaran']);
        Route::post('/rab/{rab}/jadikan-paket', [RabController::class, 'jadikanPaket']);
        Route::post('/rab/{rab}/salin', [RabController::class, 'salin']);
        /*
         | Rekap pengeluaran sesudah trip jalan.
         |
         | /rab/rekap-tunggakan WAJIB sebelum /rab/{rab}: rute berparameter
         | yang terdaftar lebih dulu menelan rute bernama — jebakan yang
         | sudah pernah kena dua kali di aplikasi ini.
         */
        Route::get('/rab/{rab}/rekap', [RealisasiController::class, 'index']);
        // Tutup buku rekap. Membuka kuncinya DIIZINKAN tetapi selalu
        // berjejak: larangan yang tidak bisa ditembus pada akhirnya
        // ditembus lewat basis data, dan di sana tidak ada jejak.
        Route::post('/rab/{rab}/rekap/kunci', [RealisasiController::class, 'kunciRekap']);
        Route::delete('/rab/{rab}/rekap/kunci', [RealisasiController::class, 'bukaKunciRekap']);
        Route::post('/rab/{rab}/rekap/biaya/{biaya}', [RealisasiController::class, 'simpan']);
        // Banyak baris sekali jalan — "Simpan semua" di layar rekap.
        Route::post('/rab/{rab}/rekap/biaya-massal', [RealisasiController::class, 'simpanMassal']);
        // Dokumen TAGIHAN vendor — invoice/penawaran. Beda arti dari bukti
        // pembayaran: yang satu membuktikan uangnya keluar, yang satu
        // membuktikan kenapa segitu.
        Route::post('/rab/{rab}/rekap/biaya/{biaya}/dokumen', [RealisasiController::class, 'tambahDokumen']);
        Route::delete('/rab/{rab}/rekap/biaya/{biaya}/dokumen', [RealisasiController::class, 'hapusDokumen']);
        Route::post('/rab/{rab}/rekap/biaya/{biaya}/bayar', [RealisasiController::class, 'tambahBayar']);
        // Satu transfer untuk beberapa tagihan sekaligus; buktinya disimpan
        // sekali lalu ditempelkan ke tiap pembayaran.
        Route::post('/rab/{rab}/rekap/bayar-massal', [RealisasiController::class, 'bayarMassal']);
        Route::post('/rab/{rab}/rekap/bayar/{bayar}/bukti', [RealisasiController::class, 'gantiBukti']);
        // Lembar TAMBAHAN, bukan pengganti: satu kali uang keluar bisa punya
        // kwitansi, nota, dan bukti transfer sekaligus.
        Route::post('/rab/{rab}/rekap/bayar/{bayar}/lampiran', [RealisasiController::class, 'tambahLampiran']);
        Route::delete('/rab/{rab}/rekap/bayar/{bayar}/lampiran', [RealisasiController::class, 'hapusLampiran']);
        Route::patch('/rab/{rab}/rekap/bayar/{bayar}', [RealisasiController::class, 'ubahBayar']);
        Route::delete('/rab/{rab}/rekap/bayar/{bayar}', [RealisasiController::class, 'hapusBayar']);
        // Pengeluaran tak terduga yang tidak pernah ada di RAB.
        /*
         | Pemasukan lain: fee booking, komisi resto, cashback vendor. Uang
         | yang MASUK karena trip berjalan — satu-satunya angka di rekap yang
         | arahnya ke dalam.
         */
        Route::post('/rab/{rab}/rekap/pemasukan', [RealisasiController::class, 'tambahPemasukan']);
        Route::patch('/rab/{rab}/rekap/pemasukan/{pemasukan}', [RealisasiController::class, 'ubahPemasukan']);
        Route::delete('/rab/{rab}/rekap/pemasukan/{pemasukan}/lembar', [RealisasiController::class, 'lepasLembarPemasukan']);
        Route::delete('/rab/{rab}/rekap/pemasukan/{pemasukan}', [RealisasiController::class, 'hapusPemasukan']);

        Route::post('/rab/{rab}/rekap/luar', [RealisasiController::class, 'tambahLuar']);
        Route::patch('/rab/{rab}/rekap/luar/{biaya}', [RealisasiController::class, 'ubahLuar']);
        Route::delete('/rab/{rab}/rekap/luar/{biaya}', [RealisasiController::class, 'hapusLuar']);

        Route::get('/rab/{rab}/versi', [RabController::class, 'versi']);
        Route::post('/rab/{rab}/versi/{versi}/pulihkan', [RabController::class, 'pulihkanVersi']);
        Route::post('/rab/{rab}/simpan-templat', [RabController::class, 'simpanTemplat']);
        Route::post('/rab/{rab}/kirim-email', [RabController::class, 'kirimEmail']);

        Route::get('/keuntungan', [KeuntunganController::class, 'index']);
        Route::get('/keuntungan/rincian', [KeuntunganController::class, 'rincian']);
        // Laporan keuntungan SEWA KENDARAAN — bentuknya sama, sumbernya beda.
        Route::get('/keuntungan-sewa', [KeuntunganSewaController::class, 'index']);
        Route::get('/keuntungan-sewa/rincian', [KeuntunganSewaController::class, 'rincian']);

        Route::get('/saran', [PaketWisataController::class, 'saran']);
        Route::post('/saran', [PaketWisataController::class, 'simpanSaran']);
        Route::delete('/saran/{saran}', [PaketWisataController::class, 'hapusSaran']);

        Route::get('/paket-wisata', [PaketWisataController::class, 'index']);
        Route::get('/paket-wisata/{paket}', [PaketWisataController::class, 'show']);
        Route::post('/paket-wisata', [PaketWisataController::class, 'store']);
        Route::match(['put', 'post'], '/paket-wisata/{paket}', [PaketWisataController::class, 'update']);
        Route::delete('/paket-wisata/{paket}', [PaketWisataController::class, 'destroy']);

        // Duplikat seluruh paket. Didaftarkan SEBELUM rute {paket} yang
        // berpola bebas tidak akan menelannya — '/salin' di ujung membuatnya
        // tidak ambigu — tetapi tetap ditaruh dekat saudaranya supaya
        // terbaca sebagai satu kelompok.
        Route::post('/paket-wisata/{paket}/salin', [PaketWisataController::class, 'salin']);

        /*
         | Tanggal keberangkatan: satu paket boleh dijual untuk beberapa
         | tanggal dengan isi yang sama. Bersarang di bawah paketnya supaya
         | kepemilikannya terbaca dari alamatnya sendiri.
         */
        Route::post('/paket-wisata/{paket}/keberangkatan', [PaketWisataController::class, 'tambahKeberangkatan']);
        Route::post('/paket-wisata/{paket}/keberangkatan/{keberangkatan}/salin', [PaketWisataController::class, 'salinKeberangkatan']);
        Route::match(['put', 'post'], '/paket-wisata/{paket}/keberangkatan/{keberangkatan}', [PaketWisataController::class, 'ubahKeberangkatan']);
        Route::delete('/paket-wisata/{paket}/keberangkatan/{keberangkatan}', [PaketWisataController::class, 'hapusKeberangkatan']);

        /* -------------------------------- BLOG --------------------------------
         | Dipakai layar Blog di mode Orcha pada lemon.
         |
         | Daftarnya sengaja memuat draf juga — admin justru sedang mengerjakan
         | itu. Penyaring status disediakan sebagai pilihan, bukan penyaring
         | bawaan yang tersembunyi.
         */
        // Rubrik dikelola admin sendiri, seperti kategori blog Phoenix.
        Route::get('/kategori-artikel', [KategoriArtikelController::class, 'index']);
        Route::post('/kategori-artikel', [KategoriArtikelController::class, 'store']);
        Route::delete('/kategori-artikel/{kategori}', [KategoriArtikelController::class, 'destroy']);

        // Sebelum /{artikel}: tanpa ini "slug" terbaca sebagai nomor artikel.
        Route::get('/artikel/slug', [ArtikelController::class, 'slug']);
        Route::get('/artikel', [ArtikelController::class, 'index']);
        /*
         | {artikel:id}, bukan {artikel}.
         |
         | Artikel::getRouteKeyName() mengembalikan 'slug' demi alamat publik
         | yang enak dibaca. Untuk jalur admin itu justru berbahaya: slug ikut
         | berubah begitu judulnya disunting, sehingga lemon yang menyimpan slug
         | akan menjawab 404 pada permintaan berikutnya. Nomor id tidak pernah
         | berubah.
         */
        Route::get('/artikel/{artikel:id}', [ArtikelController::class, 'show']);
        Route::post('/artikel', [ArtikelController::class, 'store']);
        Route::match(['put', 'post'], '/artikel/{artikel:id}', [ArtikelController::class, 'update']);
        Route::delete('/artikel/{artikel:id}', [ArtikelController::class, 'destroy']);

        /* ------------------------------ ETALASE ------------------------------ */
        /*
         | Kuncinya {destinasi:id}, BUKAN slug.
         |
         | Halaman publik memakai slug supaya alamatnya terbaca manusia dan
         | mesin pencari, jadi getRouteKeyName() model ini mengembalikan 'slug'.
         | Tetapi lemon memanggil API ini dengan id — itu yang ia simpan dan
         | tampilkan di daftarnya — sehingga tanpa :id di sini seluruh
         | penyuntingan destinasi dari lemon menjawab "tidak ditemukan".
         |
         | Pola yang sama dipakai artikel blog, dengan alasan yang bersaudara:
         | yang dipegang admin bukan slug.
         */
        Route::get('/destinasi', [EtalaseController::class, 'destinasi']);
        Route::get('/destinasi/{destinasi:id}', [EtalaseController::class, 'satuDestinasi']);
        // Provinsi tambahan: daftar bawaan boleh dilengkapi tanpa menunggu rilis.
        // Usulan provinsi dari nama destinasi — hasilnya boleh kosong.
        Route::get('/cari-lokasi', [ProvinsiController::class, 'cariLokasi']);
        Route::post('/daerah', [ProvinsiController::class, 'simpanDaerah']);
        Route::delete('/daerah/{daerah}', [ProvinsiController::class, 'hapusDaerah']);
        Route::post('/katalog-destinasi', [ProvinsiController::class, 'simpanKatalogDestinasi']);
        Route::patch('/katalog-destinasi/{katalog}', [ProvinsiController::class, 'ubahKatalogDestinasi']);
        Route::delete('/katalog-destinasi/{katalog}', [ProvinsiController::class, 'hapusKatalogDestinasi']);
        Route::post('/wilayah', [ProvinsiController::class, 'simpanWilayah']);
        Route::delete('/wilayah/{wilayah}', [ProvinsiController::class, 'hapusWilayah']);
        Route::post('/provinsi', [ProvinsiController::class, 'store']);
        Route::delete('/provinsi/{provinsi}', [ProvinsiController::class, 'destroy']);
        /*
         | Tingkat promo rombongan.
         |
         | Angka-angka ini yang paling sering diutak-atik — mengikuti musim
         | liburan, sisa kursi, dan tawaran pesaing. Selama masih di berkas
         | config, tiap perubahan kecil berarti menunggu ada yang menyunting
         | kode dan menaikkannya ke server.
         */
        /*
         | Peminat yang menunggu kursi terbuka.
         |
         | Sistem mengabari mereka sendiri saat kursi dilepas, tetapi admin
         | tetap perlu melihat daftarnya: untuk tahu seberapa besar permintaan
         | yang tertahan pada satu trip, dan untuk menghubungi yang tidak
         | mencantumkan surel — nomor WhatsApp yang wajib di formulir, bukan
         | surelnya.
         */
        /*
         | Pembagian kursi kendaraan & kamar, per ROMBONGAN.
         |
         | Bukan di bawah /paket-wisata/{paket}/keberangkatan/{keberangkatan}
         | seperti rute penyuntingan tanggalnya. Yang membuka layar ini datang
         | dari sebuah pendaftaran ("rombongan 4–6 Des"), dan hanya tahu nomor
         | keberangkatannya — memaksa nomor paketnya ikut berarti lemon
         | memanggil satu jalur tambahan hanya untuk merakit alamat.
         */
        /*
         | Satu rombongan dari sudut KEBERANGKATANNYA, bukan dari sudut
         | pesanan — berikut absensi hari H.
         |
         | Seluruh layar yang sudah ada menyusun data menurut pendaftaran: satu
         | baris satu pemesanan. Yang tidak terjawab di mana pun adalah
         | pertanyaan tour leader di parkiran — "rombongan 4–6 Desember itu
         | siapa saja, dari belasan pemesanan, dan siapa yang sudah naik".
         | Sampai hari ini jawabannya di kertas, dan peserta yang tertinggal
         | baru diketahui setelah bus jalan.
         */
        Route::get('/keberangkatan/{keberangkatan:id}/rombongan', [RombonganController::class, 'index']);

        /*
         | Satu panggilan SATU ORANG, bukan penyimpanan seluruh daftar.
         |
         | Yang memakainya berdiri di parkiran dengan satu tangan, bergerak,
         | jaringannya buruk. Kiriman yang memuat seluruh rombongan berarti
         | satu kali gagal mengirim membatalkan sepuluh centang yang sudah ia
         | kerjakan — dan ia tidak akan tahu yang mana.
         */
        Route::post('/keberangkatan/{keberangkatan:id}/absensi', [RombonganController::class, 'absen']);

        Route::get('/keberangkatan/{keberangkatan:id}/pembagian', [PembagianController::class, 'index']);
        Route::patch('/keberangkatan/{keberangkatan:id}/pembagian', [PembagianController::class, 'simpan']);
        Route::post('/keberangkatan/{keberangkatan:id}/pembagian/otomatis', [PembagianController::class, 'otomatis']);

        /*
         | Mengembalikan pembagian ke potret sebelumnya.
         |
         | Satu tekanan "bagi otomatis" dengan centang timpa menghapus satu jam
         | penyusunan tangan, dan hasilnya tetap terlihat rapi — jadi tanpa
         | jalan pulang, kesalahannya baru ketahuan di hari keberangkatan.
         */
        Route::post('/keberangkatan/{keberangkatan:id}/pembagian/kembalikan', [PembagianController::class, 'kembalikan']);
        Route::patch('/keberangkatan/{keberangkatan:id}/fasilitas', [PembagianController::class, 'fasilitas']);

        Route::get('/daftar-tunggu', [DaftarTungguController::class, 'index']);
        // Hitungan untuk penanda di bilah samping lemon.
        Route::get('/daftar-tunggu/perhatian', [DaftarTungguController::class, 'perhatian']);

        /*
         | Menambah orang ke antrean dari sisi admin.
         |
         | Borang publik hanya terbuka pada paket yang kuotanya habis; yang
         | menelepon kantor tidak punya jalan masuk sama sekali.
         */
        Route::post('/daftar-tunggu', [DaftarTungguController::class, 'store']);

        // Catatan tindak lanjut: apa yang dikatakan orangnya di telepon.
        Route::patch('/daftar-tunggu/{tunggu:id}/catatan', [DaftarTungguController::class, 'catatan']);
        /*
         | Menandai bahwa orangnya sudah dihubungi lewat WhatsApp.
         |
         | Dipanggil saat admin menekan tombol WhatsApp di barisnya, bukan
         | lewat tombol tersendiri: langkah tambahan yang harus diingat adalah
         | langkah yang akhirnya terlewat.
         */
        Route::post('/daftar-tunggu/{tunggu:id}/dihubungi', [DaftarTungguController::class, 'dihubungi']);

        /*
         | Menahan kursi satu rombongan untuk orang yang mengantre.
         |
         | Dicatat sesaat SEBELUM admin membuka WhatsApp: yang menahan admin
         | kedua menawarkan kursi yang sama adalah catatan niatnya, bukan
         | balasan yang belum tentu datang.
         */
        Route::post('/daftar-tunggu/{tunggu:id}/tawarkan', [DaftarTungguController::class, 'tawarkan']);
        Route::delete('/daftar-tunggu/{tunggu:id}/tawarkan', [DaftarTungguController::class, 'lepasTawaran']);
        Route::delete('/daftar-tunggu/{tunggu:id}', [DaftarTungguController::class, 'destroy']);

        Route::get('/promo-rombongan', [PromoRombonganController::class, 'index']);
        // Sebelum /{tingkat:id}: rute bernama yang terdaftar belakangan akan
        // ditelan pola berparameter di atasnya.
        Route::get('/promo-rombongan/saran', [PromoRombonganController::class, 'saran']);
        Route::post('/promo-rombongan', [PromoRombonganController::class, 'store']);
        Route::match(['put', 'post'], '/promo-rombongan/{tingkat:id}', [PromoRombonganController::class, 'update']);
        Route::delete('/promo-rombongan/{tingkat:id}', [PromoRombonganController::class, 'destroy']);

        /*
         | Kode rujukan. Tidak ada destroy — kode yang dihapus memutus jejak
         | pendaftaran yang sudah memakainya, dan komisi yang belum dibayarkan
         | ikut hilang bersamanya. Yang tersedia mematikannya.
         */
        Route::get('/kode-rujukan', [KodeRujukanController::class, 'index']);
        Route::get('/kode-rujukan/{rujukan:id}/pemakaian', [KodeRujukanController::class, 'pemakaian']);
        Route::post('/kode-rujukan', [KodeRujukanController::class, 'store']);
        Route::match(['put', 'post'], '/kode-rujukan/{rujukan:id}', [KodeRujukanController::class, 'update']);
        Route::post('/kode-rujukan/bayar/{pendaftaran:id}', [KodeRujukanController::class, 'bayar']);

        /*
         | Pelanggan — orang, bukan pesanan. Disusun dari pendaftaran dan
         | penyewaan; tidak ada tabelnya sendiri.
         */
        Route::get('/pelanggan', [PelangganController::class, 'index']);
        Route::post('/pelanggan/kode-rujukan', [PelangganController::class, 'buatkanKode']);

        /*
         | Titipan saldo: uang pelanggan yang sudah masuk tetapi belum
         | terpakai.
         |
         | Tabelnya berdiri sejak November 2026 dan selama ini HANYA DITULIS
         | (oleh perpindahan paket yang kelebihan bayar), tidak pernah dibaca.
         | Rute-rute ini yang membuatnya bisa dilihat, dicatat tangan, dan
         | dibetulkan — pemakaiannya ada di jalur pembayaran pendaftaran
         | dan penyewaan.
         */
        Route::get('/saldo', [SaldoController::class, 'index']);
        Route::post('/saldo', [SaldoController::class, 'store']);
        Route::delete('/saldo/{saldo:id}', [SaldoController::class, 'destroy']);

        /*
         | Membetulkan titipan yang salah catat — TANPA nominalnya.
         |
         | Yang paling sering salah dan paling mahal nomor WhatsApp-nya: satu
         | digit meleset berarti titipannya menempel pada orang yang tidak
         | pernah menitipkan apa-apa, dan pemilik yang benar dianggap tidak
         | punya titipan SELAMANYA — pencariannya juga lewat nomor, jadi tidak
         | ada jalur mana pun yang bisa menemukannya kembali.
         |
         | Nominalnya sengaja di luar jangkauan rute ini; yang salah ketik
         | dihapus lalu dicatat ulang, supaya nominal lamanya tercatat di
         | jejak audit dan tidak bisa menyaru sebagai pengurangan diam-diam.
         */
        Route::match(['put', 'patch'], '/saldo/{saldo:id}', [SaldoController::class, 'update']);

        /*
         | Akhir KETIGA sebuah titipan: dikembalikan jadi uang.
         |
         | Bukan `destroy` dengan nama lain. Yang dihapus adalah salah catat —
         | uang yang tidak pernah ada; yang dikembalikan adalah uang yang
         | BENAR-BENAR keluar dari rekening kantor, dan barisnya satu-satunya
         | yang menjelaskan transfer keluar itu di mutasi bank. Sebelum rute
         | ini ada, admin mengerjakannya dengan `destroy` — dan jejaknya
         | hilang bersama barisnya.
         */
        Route::post('/saldo/{saldo:id}/kembalikan', [SaldoController::class, 'kembalikan']);

        /*
         | Akhir KEEMPAT: dilimpahkan ke orang lain, atas izin pemiliknya.
         |
         | Joko punya titipan, saudaranya Biwi punya pesanan SENDIRI, dan
         | Joko memperbolehkan titipannya dipakai Biwi. Titipan terikat ke
         | nomor WhatsApp, jadi tanpa rute ini pesanan Biwi dijawab "tidak
         | ada titipan saldo atas nomor WhatsApp pemesan ini" — dan admin
         | memilih salah satu dari dua jalan pintas yang merusak: menulis
         | nomor Joko sebagai kontak Biwi, atau mencatat titipan kedua tanpa
         | menutup yang pertama.
         |
         | BUKAN kode klaim. Kode adalah surat bawa — siapa pun yang
         | membacanya membelanjakan uang Joko, dan ia tidak bisa dicabut
         | setelah terlihat. Yang dipagari di sini bukti izinnya (wajib,
         | tangkapan percakapan atau surat), dan pemiliknya dikabari supaya
         | bisa membantah selagi uangnya masih bisa dipulangkan.
         */
        Route::post('/saldo/{saldo:id}/limpahkan', [SaldoController::class, 'limpahkan']);

        /*
         | Memulangkannya. Yang dikirim baris PENERIMA, bukan pemberinya —
         | itu baris yang sedang ditatap admin saat ia memutuskan bahwa
         | titipan ini tidak seharusnya ada di sana.
         |
         | POST, bukan DELETE: tidak ada yang dihapus. Barisnya tetap, dan
         | yang terjadi pelimpahan BALIK lewat jalur yang sama.
         */
        Route::post('/saldo/{saldo:id}/batal-limpahan', [SaldoController::class, 'batalLimpahan']);

        Route::post('/destinasi', [EtalaseController::class, 'simpanDestinasi']);
        Route::match(['put', 'post'], '/destinasi/{destinasi:id}', [EtalaseController::class, 'perbaruiDestinasi']);
        Route::delete('/destinasi/{destinasi:id}', [EtalaseController::class, 'hapusDestinasi']);

        Route::get('/testimoni', [EtalaseController::class, 'testimoni']);
        Route::post('/testimoni', [EtalaseController::class, 'simpanTestimoni']);
        Route::match(['put', 'post'], '/testimoni/{testimoni}', [EtalaseController::class, 'perbaruiTestimoni']);
        Route::delete('/testimoni/{testimoni}', [EtalaseController::class, 'hapusTestimoni']);

        /*
         | Menyetujui atau menolak testimoni yang dikirim pelanggan.
         |
         | Terpisah dari perbaruiTestimoni: yang ini keputusan tayang/tidak,
         | bukan penyuntingan isi. Menggabungkannya berarti tiap persetujuan
         | ikut mengirim seluruh isi testimoni kembali ke server — dan isi yang
         | ikut terkirim adalah isi yang bisa berubah tanpa disengaja.
         */
        Route::match(['put', 'patch'], '/testimoni/{testimoni}/status', [EtalaseController::class, 'ubahStatusTestimoni']);

        Route::get('/partner', [EtalaseController::class, 'partner']);
        Route::post('/partner', [EtalaseController::class, 'simpanPartner']);
        Route::match(['put', 'post'], '/partner/{partner}', [EtalaseController::class, 'perbaruiPartner']);
        Route::delete('/partner/{partner}', [EtalaseController::class, 'hapusPartner']);

        Route::get('/galeri', [EtalaseController::class, 'galeri']);
        Route::post('/galeri', [EtalaseController::class, 'simpanGaleri']);
        Route::match(['put', 'post'], '/galeri/{galeri}', [EtalaseController::class, 'perbaruiGaleri']);
        Route::delete('/galeri/{galeri}', [EtalaseController::class, 'hapusGaleri']);
    });
