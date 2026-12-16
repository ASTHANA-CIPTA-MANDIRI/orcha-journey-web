<?php

namespace App\Http\Controllers\Api\FindYourJourney;

use App\Http\Controllers\Controller;
use App\Models\Etalase\DestinationPopuler;
use App\Models\PaketWisata\TravelPackage;
use Illuminate\Http\JsonResponse;

/**
 * Katalog untuk halaman "Find Your Journey".
 *
 * Halaman itu berkas HTML statis di public/ dan dulu memuat katalognya
 * SENDIRI: 25 wilayah dan ~175 tempat diketik langsung di dalam berkasnya.
 * Akibatnya dua hal yang sama-sama merugikan:
 *
 * 1. Halaman bisa menjanjikan destinasi yang Orcha belum tentu melayani.
 *    Pengunjung booth diberi nama tempat, lalu staf tidak punya paket apa pun
 *    untuk ditindaklanjuti. Janji yang tidak bisa ditepati lebih buruk
 *    daripada tidak menjanjikan apa-apa.
 * 2. Destinasi dan paket BARU yang ditambahkan admin tidak pernah sampai ke
 *    halaman ini. Katalog kedua yang bisa berbeda isi adalah katalog yang
 *    AKAN berbeda isi.
 *
 * Endpoint ini sumber kebenarannya. Isinya persis yang sudah tampil di situs
 * untuk umum — nama destinasi, fotonya, dan paket yang berstatus tayang
 * beserta harganya — jadi membukanya tanpa kunci tidak membocorkan apa pun.
 * Data peserta TIDAK ada di sini; itu tetap lewat jalur berkunci.
 *
 * Halaman menyimpan hasilnya di localStorage dan tetap jalan dengan katalog
 * bawaannya bila endpoint ini tidak terjangkau — layar booth tidak boleh mati
 * hanya karena jaringan pameran sedang buruk.
 */
class KatalogController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'destinasi' => $this->destinasi(),
            'paket' => $this->paket(),
        ]);
    }

    /**
     * Destinasi populer: nama, wilayah, dan FOTONYA.
     *
     * Fotonya yang paling berharga di sini. Halaman memakai ilustrasi umum
     * per jenis tempat (pantai, karst, gunung…), dan untuk singgahan itu
     * cukup — kartunya cuma tampil beberapa detik. Untuk destinasi AKHIR,
     * yang kini menjadi jawaban utama halaman ini, ilustrasi umum berarti
     * pengunjung melihat "sebuah pantai", bukan tempat yang baru saja
     * direkomendasikan kepadanya.
     */
    private function destinasi(): array
    {
        return DestinationPopuler::query()
            ->orderBy('destination_name')
            ->get(['destination_name', 'slug', 'wilayah', 'provinsi', 'daerah', 'main_photo'])
            ->map(fn (DestinationPopuler $d) => [
                'nama' => $d->destination_name,
                'slug' => $d->slug,
                'wilayah' => $d->wilayah,
                'provinsi' => $d->provinsi,
                'daerah' => $d->daerah,
                'foto' => $d->main_photo,
            ])
            ->all();
    }

    /**
     * Paket yang BENAR-BENAR bisa dibeli hari ini.
     *
     * Dipakai scopeTayang(), bukan where('status','terbit'): keadaan tayang
     * dihitung dari status, jendela penayangan, DAN keberangkatan yang masih
     * menerima pendaftar. Paket yang sudah lewat tanggalnya tidak boleh
     * muncul sebagai jawaban — pengunjung akan menagihnya ke staf booth.
     */
    private function paket(): array
    {
        return TravelPackage::query()
            ->tayang()
            ->orderBy('price')
            ->get(['uuid', 'name', 'category', 'duration', 'price', 'destination_list', 'foto'])
            ->map(fn (TravelPackage $p) => [
                'nama' => $p->name,
                'kategori' => $p->category,
                'durasi' => $p->duration,
                'hari' => $this->lamaHari($p->duration),
                'harga' => (int) $p->price,
                'tempat' => $this->tempat($p->destination_list),
                'tautan' => '/paket/'.$p->uuid,
                'foto' => $p->foto,
            ])
            ->all();
    }

    /**
     * Lama trip dalam HARI, diambil dari teks durasi.
     *
     * Kolom duration berisi kalimat bebas ("3 hari 2 malam", "1 hari ·
     * berangkat tiap Sabtu", "2 hari 1 malam · maks. 7 orang"), jadi tidak
     * bisa dibandingkan sebagai angka. Halaman butuh angkanya untuk menyaring
     * menurut berapa lama pengunjung punya waktu: keluarga dengan libur dua
     * hari tidak boleh diantar ke Raja Ampat.
     *
     * Yang tidak terbaca dikembalikan null, BUKAN 0 — nol akan lolos semua
     * saringan "muat dalam N hari" dan justru menampilkan paket terpanjang
     * kepada orang yang paling sedikit waktunya.
     */
    private function lamaHari(?string $durasi): ?int
    {
        if (blank($durasi)) {
            return null;
        }

        return preg_match('/(\d+)\s*hari/i', $durasi, $cocok)
            ? (int) $cocok[1]
            : null;
    }

    /**
     * Nama tempat di dalam satu paket.
     *
     * destination_list dicatat dalam DUA bentuk sepanjang umur tabel ini:
     * deretan teks biasa, dan deretan objek {nama: …} dari penyunting yang
     * lebih baru. Keduanya masih ada di basis data, jadi keduanya dibaca.
     * Memilih salah satu saja membuat sebagian paket tampil tanpa satu pun
     * tempat — dan paket tanpa tempat tidak akan pernah cocok dengan
     * destinasi mana pun.
     */
    private function tempat(mixed $daftar): array
    {
        if (is_string($daftar)) {
            $daftar = json_decode($daftar, true);
        }

        if (! is_array($daftar)) {
            return [];
        }

        return collect($daftar)
            ->map(fn ($t) => is_array($t) ? ($t['nama'] ?? $t['name'] ?? null) : $t)
            ->filter(fn ($t) => filled($t) && is_string($t))
            ->map(fn (string $t) => trim($t))
            ->unique()
            ->values()
            ->all();
    }
}
