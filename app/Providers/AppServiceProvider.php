<?php

namespace App\Providers;

use App\Services\Penerjemah;
use App\Services\Penerjemah\PenerjemahDeepL;
use App\Services\Penerjemah\PenerjemahMati;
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
    }
}
