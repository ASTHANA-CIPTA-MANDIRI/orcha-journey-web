<?php

use App\Http\Controllers\BerkasRahasiaController;
use App\Http\Controllers\CronController;
use App\Http\Controllers\OpenTrip\BerkasPelangganController;
use App\Http\Controllers\Pembayaran\DokuNotifikasiController;
use App\Http\Controllers\PetaSitusController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;
use Livewire\Volt\Volt;

/*
|--------------------------------------------------------------------------
| Halaman Publik
|--------------------------------------------------------------------------
|
| Berkas Blade-nya dikelompokkan per fitur di resources/views/livewire/public,
| jadi nama komponen Volt mengikuti nama foldernya.
|
*/
Volt::route('/', 'public.beranda.index')->name('home');
Volt::route('/tentang-kami', 'public.tentang-kami.index')->name('tentang-kami');

// Paket wisata
Volt::route('/paket/{paket:uuid}', 'public.paket-wisata.detail')->name('paket-detail');
Volt::route('/paket-wisata/{kategori?}', 'public.paket-wisata.index')->name('paket-wisata');

// Sewa kendaraan — rute /pesan didaftarkan lebih dulu agar tidak tertangkap
// oleh parameter {jenis} di bawahnya.
Volt::route('/sewa-kendaraan/pesan', 'public.sewa-kendaraan.pemesanan')->name('sewa-kendaraan.pesan');
Volt::route('/sewa-kendaraan/{jenis?}', 'public.sewa-kendaraan.index')->name('sewa-kendaraan');

/*
 | Blog.
 |
 | Rute detail didaftarkan LEBIH DULU daripada /blog supaya keduanya tidak
 | saling menutupi, dan kuncinya slug — bukan uuid seperti paket — karena
 | alamat artikel dibaca manusia dan mesin pencari. Alasannya ditulis lengkap
 | di migrasi tbl_artikel.
 */
Volt::route('/blog/{artikel:slug}', 'public.blog.detail')->name('blog.detail');
Volt::route('/blog', 'public.blog.index')->name('blog');

/*
 | Destinasi.
 |
 | Halaman per destinasi didaftarkan LEBIH DULU daripada /destinasi, dengan
 | alasan yang sama seperti blog di atas. Kuncinya slug: nama destinasi justru
 | yang diketik orang di mesin pencari, jadi ia harus terbaca di alamatnya.
 |
 | Panel detail di halaman daftar TIDAK digantikan — lihat alasannya di sana.
 | Yang ini untuk yang datang dari luar: mesin pencari dan tautan yang
 | dibagikan, keduanya butuh alamat yang berdiri sendiri.
 */
Volt::route('/destinasi/{destinasi:slug}', 'public.destinasi.detail')->name('destinasi.detail');

// Destinasi, testimoni, kontak
Volt::route('/destinasi', 'public.destinasi.index')->name('destinasi');
Volt::route('/testimoni', 'public.testimoni.index')->name('testimoni');
Volt::route('/kontak', 'public.kontak.index')->name('kontak');

// Open trip: pendaftaran, riwayat kesehatan, pembatalan
Volt::route('/pendaftaran-open-trip', 'public.open-trip.pendaftaran')->name('pendaftaran-open-trip');
Volt::route('/riwayat-kesehatan', 'public.open-trip.riwayat-kesehatan')->name('riwayat-kesehatan');
/*
 | Lacak pesanan.
 |
 | Menjawab "pesanan saya sekarang bagaimana?" — pertanyaan yang selama ini
 | hanya bisa dijawab manusia lewat WhatsApp, padahal jawabannya sudah
 | tersimpan seluruhnya.
 */
Volt::route('/lacak-pesanan', 'public.open-trip.lacak-pesanan')->name('lacak-pesanan');

Volt::route('/pembatalan', 'public.open-trip.pembatalan')->name('pembatalan');
Volt::route('/konfirmasi-pembayaran', 'public.open-trip.konfirmasi-pembayaran')->name('konfirmasi-pembayaran');

/*
 | Pembayaran lewat gerbang DOKU.
 |
 | Dua alamat untuk dua arah yang berbeda, dan perbedaannya penting:
 |
 |   /pembayaran-selesai dibuka PELANGGAN sesudah ia kembali dari halaman
 |   DOKU. Ia tidak boleh dipercaya untuk menentukan apa pun — orang bisa
 |   membukanya tanpa pernah membayar sepeser pun, dan yang paling wajar
 |   dilakukan sesudah membayar justru menutup tab sebelum sempat kembali.
 |   Halaman ini hanya MELAPORKAN status yang sudah tercatat.
 |
 |   /pembayaran/doku/notifikasi dipanggil SERVER DOKU, dan itulah yang
 |   benar-benar mencatat pembayarannya. Tanda tangan di headernya yang
 |   membuatnya boleh dipercaya, bukan alamatnya.
 */
Volt::route('/pembayaran-selesai', 'public.open-trip.pembayaran-selesai')->name('pembayaran-selesai');

Route::post('/pembayaran/doku/notifikasi', DokuNotifikasiController::class)
    // Dibatasi supaya alamat yang terbuka ini tidak bisa dipakai membanjiri
    // server dengan tanda tangan asal-asalan. Angkanya longgar terhadap
    // pemakaian yang wajar: DOKU mengirim satu notifikasi per pembayaran,
    // ditambah pengulangan bila jawabannya gagal.
    ->middleware('throttle:60,1')
    ->name('pembayaran.doku.notifikasi');

/*
 | Berkas yang boleh dibuka pelanggan sendiri dari tautan WhatsApp.
 |
 | Satu rute pendek untuk semua jenisnya. Alamat bertanda tangan Laravel benar,
 | tetapi panjangnya lebih dari 200 karakter — di gelembung percakapan ia patah
 | ke banyak baris dan lebih tampak seperti tautan sampah daripada berkas resmi,
 | dan pelanggan yang melihatnya cenderung curiga alih-alih mengetuk.
 |
 | Kodenya acak dan berumur, disimpan di tbl_tautan_pendek: kode yang bisa
 | dihitung ulang dari nomor pendaftaran berarti bisa ditebak, sementara
 | berkasnya memuat nama, nomor telepon, dan rincian biaya seseorang.
 */
Route::get('/t/{kode}', [BerkasPelangganController::class, 'pendek'])
    ->name('tautan.pendek');

// Halaman informasi & ketentuan
/*
| Peta situs dibuat saat diminta, bukan berkas statis yang harus diingat untuk
| ditulis ulang tiap kali paket bertambah atau dihapus.
*/
/*
 | Bukti transfer & berkas jaminan.
 |
 | Alamatnya bertanda tangan dan kedaluwarsa; berkasnya sendiri ada di disk
 | privat, di luar public/storage. Sebelum ini keduanya bisa diambil siapa pun
 | yang memegang alamatnya, tanpa login dan tanpa batas waktu.
 |
 | Jalurnya memakai .* supaya garis miring di dalamnya ikut tertangkap
 | ("bukti-bayar/x.webp"), bukan terpotong di ruas pertama.
 */
Route::get('/berkas-rahasia/{jalur}', BerkasRahasiaController::class)
    ->where('jalur', '.*')
    ->middleware('signed')
    ->name('berkas.rahasia');

Route::get('/sitemap.xml', PetaSitusController::class)->name('peta-situs');

Volt::route('/faq', 'public.informasi.faq')->name('faq');
Volt::route('/syarat-ketentuan', 'public.informasi.syarat-ketentuan')->name('syarat-ketentuan');
Volt::route('/ketentuan-pembayaran', 'public.informasi.ketentuan-pembayaran')->name('ketentuan-pembayaran');
Volt::route('/kebijakan-pengembalian', 'public.informasi.kebijakan-pengembalian')->name('kebijakan-pengembalian');
Volt::route('/kebijakan-privasi', 'public.informasi.kebijakan-privasi')->name('kebijakan-privasi');

/*
|--------------------------------------------------------------------------
| Halaman Berbahasa Inggris
|--------------------------------------------------------------------------
|
| Alamatnya berawalan /en, meniru situs PT Asthana Cipta Mandiri. Bahasanya
| ditentukan ALAMAT, bukan sesi — alasannya lengkap di App\Http\Middleware\
| AturBahasa, intinya: mesin pencari tidak punya sesi, jadi halaman Inggris
| yang hanya hidup di sesi tidak pernah masuk hasil pencarian sama sekali.
|
| Namanya sengaja sama persis dengan rute Indonesianya, hanya berawalan
| "en.". App\Support\Bahasa memakai aturan itu untuk menemukan kembaran
| sebuah halaman tanpa daftar padanan terpisah yang harus dirawat.
|
| DAFTAR INI SENGAJA PENDEK. Halaman ditambahkan ke sini HANYA setelah
| seluruh teksnya benar-benar punya terjemahan di lang/en.json. Mendaftarkan
| halaman yang belum diterjemahkan membuat /en menyajikan halaman berbahasa
| Indonesia dengan alamat Inggris — itu lebih buruk daripada tidak ada
| halaman Inggrisnya, karena pengunjung dan mesin pencari sama-sama ditipu.
|
| Pemilih bahasa di bilah menu ikut aturan yang sama: ia tidak muncul di
| halaman yang belum punya kembaran.
*/
Route::prefix('en')->name('en.')->middleware('bahasa:en')->group(function () {
    /*
     | Jalurnya berbahasa Inggris juga, bukan /en/tentang-kami.
     |
     | Alamat ikut dibaca mesin pencari dan ikut dibaca manusia sebelum
     | mengklik. Alamat Indonesia di halaman Inggris membuat keduanya ragu
     | halaman apa yang akan terbuka. Situs Asthana pun begitu: /en/about/,
     | bukan /en/tentang/.
     |
     | Nama parameter {kategori} TIDAK ikut diterjemahkan, dan nilainya pun
     | tetap open-trip/private-trip/study-tour: yang membacanya kode, dan
     | menggandakan nilainya berarti dua daftar yang harus dijaga cocok.
     */
    Volt::route('/', 'public.beranda.index')->name('home');
    Volt::route('/about-us', 'public.tentang-kami.index')->name('tentang-kami');
    Volt::route('/tour-packages/{kategori?}', 'public.paket-wisata.index')->name('paket-wisata');
    Volt::route('/contact', 'public.kontak.index')->name('kontak');
    Volt::route('/faq', 'public.informasi.faq')->name('faq');

    /*
     | Halaman detail didaftarkan LEBIH DULU daripada daftarnya, alasan yang
     | sama persis seperti di sisi Indonesianya di atas: tanpa itu /blog
     | menelan /blog/{slug}.
     */
    Volt::route('/destinations/{destinasi:slug}', 'public.destinasi.detail')->name('destinasi.detail');
    Volt::route('/destinations', 'public.destinasi.index')->name('destinasi');
    Volt::route('/blog/{artikel:slug}', 'public.blog.detail')->name('blog.detail');
    Volt::route('/blog', 'public.blog.index')->name('blog');
    Volt::route('/testimonials', 'public.testimoni.index')->name('testimoni');
    Volt::route('/vehicle-rental/{jenis?}', 'public.sewa-kendaraan.index')->name('sewa-kendaraan');

    Volt::route('/terms', 'public.informasi.syarat-ketentuan')->name('syarat-ketentuan');
    Volt::route('/payment-terms', 'public.informasi.ketentuan-pembayaran')->name('ketentuan-pembayaran');
    Volt::route('/refund-policy', 'public.informasi.kebijakan-pengembalian')->name('kebijakan-pengembalian');
    Volt::route('/privacy-policy', 'public.informasi.kebijakan-privasi')->name('kebijakan-privasi');

    Volt::route('/packages/{paket:uuid}', 'public.paket-wisata.detail')->name('paket-detail');
    Volt::route('/track-order', 'public.open-trip.lacak-pesanan')->name('lacak-pesanan');
    Volt::route('/pay', 'public.open-trip.konfirmasi-pembayaran')->name('konfirmasi-pembayaran');
    Volt::route('/payment-status', 'public.open-trip.pembayaran-selesai')->name('pembayaran-selesai');
    Volt::route('/cancellation', 'public.open-trip.pembatalan')->name('pembatalan');

    /*
     | /pesan didaftarkan LEBIH DULU daripada {jenis?} di atasnya? Tidak perlu:
     | jalur Inggrisnya berbeda (/book-vehicle vs /vehicle-rental/{jenis?}),
     | jadi keduanya tidak mungkin saling menelan.
     */
    Volt::route('/book-vehicle', 'public.sewa-kendaraan.pemesanan')->name('sewa-kendaraan.pesan');
    Volt::route('/register', 'public.open-trip.pendaftaran')->name('pendaftaran-open-trip');
    Volt::route('/health-form', 'public.open-trip.riwayat-kesehatan')->name('riwayat-kesehatan');
});

/*
|--------------------------------------------------------------------------
| Panel Admin Bawaan (DIMATIKAN)
|--------------------------------------------------------------------------
|
| Pengelolaan Orcha sudah pindah ke dashboard lemon (Phoenix) supaya admin
| cukup satu akun. Halaman login, daftar, dan /admin/* di sini tidak lagi
| tersedia — termasuk /login yang dulu ada di alamat ini.
|
| Berkas komponennya sengaja dibiarkan. Untuk menyalakannya kembali sementara
| (mis. lemon sedang bermasalah), setel ORCHA_ADMIN_BAWAAN=true di .env lalu
| jalankan `php artisan optimize:clear`.
|
*/
if (config('orcha.admin_bawaan')) {
    Route::middleware(['auth'])->group(function () {
        Volt::route('/admin/dashboard', 'admin.dashboard.index')->name('dashboard');

        // Pesanan yang masuk dari website
        Volt::route('/admin/pendaftaran', 'admin.pendaftaran.index')->name('admin.pendaftaran');
        Volt::route('/admin/penyewaan', 'admin.penyewaan.index')->name('admin.penyewaan');
        Volt::route('/admin/pembatalan', 'admin.pembatalan.index')->name('admin.pembatalan');
        Volt::route('/admin/pesan', 'admin.pesan.index')->name('admin.pesan');

        // Paket wisata
        Volt::route('/admin/paket-wisata', 'admin.paket-wisata.index');
        Volt::route('/admin/paket-wisata/create', 'admin.paket-wisata.create');
        Volt::route('/admin/paket-wisata/{package}/edit', 'admin.paket-wisata.edit');

        // Sewa kendaraan (tambah/ubah lewat modal di halaman index)
        Volt::route('/admin/sewa-kendaraan', 'admin.sewa-kendaraan.index');

        // Destinasi populer
        Volt::route('/admin/destinasi', 'admin.destinasi.index');

        // Testimoni & partner
        Volt::route('/admin/testimoni', 'admin.testimoni.index');
        Volt::route('/admin/testimoni/create', 'admin.testimoni.create');
        Volt::route('/admin/testimoni/{testimonial}/edit', 'admin.testimoni.edit');
        Volt::route('/admin/partner', 'admin.partner.index');

        Route::redirect('settings', 'settings/profile');

        Volt::route('settings/profile', 'settings.profile')->name('profile.edit');
        Volt::route('settings/password', 'settings.password')->name('password.edit');
        Volt::route('settings/appearance', 'settings.appearance')->name('appearance.edit');

        Volt::route('settings/two-factor', 'settings.two-factor')
            ->middleware(
                when(
                    Features::canManageTwoFactorAuthentication()
                        && Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword'),
                    ['password.confirm'],
                    [],
                ),
            )
            ->name('two-factor.show');
    });

    require __DIR__.'/auth.php';
}

/*
 | Jaring pengaman penjadwal: dipicu layanan cron eksternal bila cron hPanel
 | mati. Nonaktif selama CRON_TOKEN belum diisi.
 */
Route::get('/cron/run/{token}', CronController::class)->name('cron.run');
