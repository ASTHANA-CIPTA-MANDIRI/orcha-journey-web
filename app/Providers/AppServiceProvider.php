<?php

namespace App\Providers;

use App\Services\Penerjemah;
use App\Services\Penerjemah\PenerjemahDeepL;
use App\Services\Penerjemah\PenerjemahMati;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         | Penerjemah isi katalog.
         |
         | Yang dipasang bergantung pada ada-tidaknya kunci penyedia. Tanpa
         | kunci, yang terpasang PenerjemahMati — bukan galat, melainkan
         | keadaan normal: isi katalog tetap Bahasa Indonesia di halaman /en.
         |
         | Diikat di register(), bukan di boot(), supaya tersedia bagi job
         | yang dijalankan pekerja antrean.
         */
        $this->app->bind(Penerjemah::class, function () {
            return filled(config('orcha.terjemahan.deepl_kunci'))
                ? new PenerjemahDeepL
                : new PenerjemahMati;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        /*
         | Pembatas laju BERNAMA untuk kiriman peserta Find Your Journey.
         |
         | Harus bernama, bukan `throttle:30,1` polos. Pembatas tanpa nama
         | memakai satu penghitung per IP untuk SELURUH rute yang memakainya,
         | sehingga lalu lintas di satu halaman bisa mengunci halaman lain
         | tanpa hubungan apa pun — dan gejalanya cuma 429 yang tidak
         | menyebut sebabnya.
         |
         | Angkanya longgar karena halaman ini dipakai bergantian di booth
         | pameran: banyak pengunjung, satu jaringan, satu alamat IP. Terlalu
         | ketat berarti peserta ke sekian ditolak padahal tidak melakukan
         | apa-apa yang salah.
         */
        RateLimiter::for('fyj-simpan', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));

        /*
         | Katalog Find Your Journey. Hanya BACA, dan isinya memang sudah
         | terbuka di situs — tapi halaman booth mengambilnya sekali lalu
         | menyimpannya di localStorage, jadi lalu lintas wajarnya sangat
         | kecil. Batas longgar supaya beberapa tablet di satu pameran
         | (satu IP lewat wifi yang sama) tidak saling menghabiskan jatah.
         */
        RateLimiter::for('fyj-katalog', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }
}
