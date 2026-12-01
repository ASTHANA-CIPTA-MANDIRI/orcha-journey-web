<?php

namespace App\Support;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 | Satu-satunya tempat yang tahu halaman mana punya kembaran berbahasa
 | Inggris, dan di alamat mana.
 |
 | Aturannya satu baris: rute Inggris bernama sama dengan rute Indonesianya,
 | hanya berawalan "en." — jadi tidak ada daftar padanan yang harus dirawat
 | terpisah dan tidak mungkin melenceng diam-diam. Rute yang belum punya
 | kembaran cukup tidak didaftarkan di grup /en, dan padanan() memulangkan
 | null dengan sendirinya.
 |
 | Itu disengaja: selama terjemahannya dikerjakan bertahap, pemilih bahasa
 | HANYA muncul di halaman yang memang sudah ada versi Inggrisnya. Tombol
 | yang membawa ke halaman berbahasa Indonesia — atau ke halaman setengah
 | jadi — lebih buruk daripada tidak ada tombol sama sekali.
 */
class Bahasa
{
    public const INDONESIA = 'id';

    public const INGGRIS = 'en';

    public static function kini(): string
    {
        return app()->getLocale();
    }

    public static function inggris(): bool
    {
        return self::kini() === self::INGGRIS;
    }

    /** Kode bahasa satunya: 'en' saat halaman ini Indonesia, dan sebaliknya. */
    public static function lawan(): string
    {
        return self::inggris() ? self::INDONESIA : self::INGGRIS;
    }

    /** Nama rute kembarannya, apa pun itu sudah terdaftar atau belum. */
    public static function namaRuteLawan(?string $nama): ?string
    {
        if (! $nama) {
            return null;
        }

        return self::inggris() ? Str::after($nama, 'en.') : 'en.'.$nama;
    }

    /**
     * Alamat sebuah rute dalam bahasa halaman yang SEDANG dibuka.
     *
     * Dipakai lewat penolong global tautan() supaya markahnya tetap terbaca.
     * Rute yang belum punya kembaran Inggris dilayani alamat Indonesianya —
     * itu satu-satunya yang ada, dan menautkannya ke /en yang belum terdaftar
     * hanya akan memberi 404.
     */
    /**
     * Apakah halaman yang sedang dibuka salah satu dari rute ini?
     *
     * Memeriksa nama Indonesianya SEKALIGUS kembaran "en."-nya. Halaman
     * Inggris punya nama rute sendiri (kontak → en.kontak), jadi
     * request()->routeIs('kontak') tidak pernah benar di /en — dan penanda
     * halaman aktif di menu mati sama sekali di SELURUH halaman Inggris.
     * Tidak ada galat yang menandainya: menunya tetap tergambar, hanya saja
     * tidak satu pun butirnya pernah menyala.
     */
    public static function diRute(string ...$nama): bool
    {
        $semua = [];

        foreach ($nama as $satu) {
            $semua[] = $satu;
            $semua[] = 'en.'.$satu;
        }

        return request()->routeIs(...$semua);
    }

    public static function tautan(string $nama, mixed $parameter = []): string
    {
        if (self::inggris() && Route::has('en.'.$nama)) {
            return route('en.'.$nama, $parameter);
        }

        return route($nama, $parameter);
    }

    /**
     * Alamat halaman yang SAMA dalam bahasa satunya, atau null kalau halaman
     * ini belum punya versi terjemahannya.
     *
     * Parameter rutenya ikut dibawa, jadi /paket/{uuid} berpindah ke paket
     * yang sama — bukan kembali ke daftar.
     */
    public static function padanan(): ?string
    {
        $rute = request()->route();

        if (! $rute) {
            return null;
        }

        $lawan = self::namaRuteLawan($rute->getName());

        if (! $lawan || ! Route::has($lawan)) {
            return null;
        }

        return route($lawan, $rute->parameters());
    }
}
