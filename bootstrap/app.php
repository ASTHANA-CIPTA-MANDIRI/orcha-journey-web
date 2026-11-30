<?php

use App\Http\Middleware\AturBahasa;
use App\Http\Middleware\HeaderKeamanan;
use App\Http\Middleware\PeriksaKunciApi;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'kunci.orcha' => PeriksaKunciApi::class,
            'bahasa' => AturBahasa::class,
        ]);

        /*
         | Tiap halaman web MENYEBUTKAN bahasanya, tidak mewarisi.
         |
         | Sebelum ini hanya grup /en yang memasang 'bahasa'; halaman Indonesia
         | bergantung pada APP_LOCALE yang kebetulan 'id'. Satu setLocale('en')
         | yang tertinggal dari permintaan lain — atau APP_LOCALE yang berganti
         | di satu lingkungan — membuat SELURUH halaman Indonesia menyajikan
         | teks Inggris tanpa satu pun galat. Terlihat 30 Nov 2026 saat uji yang
         | memuat /en lalu halaman Indonesia pada proses yang sama: kartunya
         | berbunyi "Minimal berangkat 6 people".
         |
         | Ditaruh di grup web, jadi 'bahasa:en' milik grup /en tetap menang
         | karena middleware grup berjalan sesudah ini.
         */
        $middleware->appendToGroup('web', AturBahasa::class);

        // Header keamanan untuk SELURUH jawaban, termasuk berkas dan API —
        // bukan hanya halaman web. Lihat alasannya di kelasnya.
        $middleware->append(HeaderKeamanan::class);

        /*
         | Notifikasi DOKU dikecualikan dari CSRF.
         |
         | Token CSRF melekat pada sesi peramban, dan yang memanggil alamat ini
         | adalah server DOKU dari luar — ia tidak punya sesi, tidak pernah
         | memuat halaman kita, dan tidak mungkin membawa token apa pun.
         |
         | Yang menggantikan perlindungannya bukan ketiadaan: tiap notifikasi
         | membawa tanda tangan HMAC-SHA256 yang dihitung dengan Secret Key
         | DOKU, dan DokuNotifikasiController menolak apa pun yang tanda
         | tangannya tidak cocok sebelum satu baris pun ditulis.
         */
        $middleware->validateCsrfTokens(except: [
            'pembayaran/doku/notifikasi',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
