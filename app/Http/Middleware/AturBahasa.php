<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/*
 | Menetapkan bahasa halaman dari ALAMATNYA, bukan dari sesi.
 |
 | Dipakai begini: ->middleware('bahasa:en') pada grup rute berawalan /en.
 |
 | Alasan memilih alamat, bukan sesi atau cookie:
 |
 | 1. Mesin pencari tidak punya sesi. Kalau bahasanya disimpan di sesi,
 |    Google hanya pernah melihat satu versi — yang Indonesia — dan halaman
 |    Inggrisnya tidak pernah ada di hasil pencarian. Seluruh gunanya hilang.
 |
 | 2. Tautan yang dibagikan jadi jujur. Orang yang mengirim /en/ ke temannya
 |    tahu temannya akan melihat halaman yang sama, bukan halaman yang
 |    bahasanya bergantung pada apa yang pernah diklik si penerima.
 |
 | 3. Cache halaman tidak perlu tahu bahasa. Satu alamat = satu isi.
 |
 | Situs PT Asthana Cipta Mandiri memakai pola yang sama (/en/), dan itu
 | memang yang diminta ditiru.
 */
class AturBahasa
{
    public function handle(Request $request, Closure $next, string $bahasa = 'id'): Response
    {
        app()->setLocale($bahasa);

        return $next($request);
    }
}
