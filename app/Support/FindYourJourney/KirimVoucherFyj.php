<?php

namespace App\Support\FindYourJourney;

use App\Models\FindYourJourney\Peserta;
use App\Support\KirimPemberitahuan;
use App\Support\SalinanPelanggan;
use Illuminate\Support\Facades\Cache;

/**
 * Mengirimkan kode voucher ke surel peserta kuis.
 *
 * Surel peserta dikumpulkan sejak hari pertama dan tidak pernah dipakai untuk
 * apa pun. Akibatnya satu-satunya pegangan peserta atas kodenya adalah FOTO
 * LAYAR yang diambilnya di booth — dan foto itu hilang di antara ratusan foto
 * lain di galerinya. Yang datang menagih potongan tanpa bisa menyebut kodenya
 * tidak bisa dilayani siapa pun, dan dari sisi kami ia terlihat seperti orang
 * yang mengarang.
 *
 * DIBATASI PER ALAMAT, dan itu yang membuatnya aman dikirim dari endpoint
 * publik. simpan() terbuka untuk umum dengan batas 30 kiriman per menit per
 * IP; tanpa batas kedua di sini, satu orang bisa mengirim tiga puluh peserta
 * karangan per menit yang semuanya beralamat surel korban — dan server kami
 * yang mengirimkan spamnya. Batasnya per ALAMAT, bukan per IP, karena justru
 * alamat korban yang harus dilindungi.
 */
class KirimVoucherFyj
{
    public static function kirim(Peserta $peserta): bool
    {
        if (blank($peserta->email) || ! filter_var($peserta->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $kunci = 'fyj.voucher.surel.'.sha1(mb_strtolower($peserta->email));

        /*
         | Satu surat per alamat per jam.
         |
         | Bukan "satu selamanya": peserta yang sungguh mengisi dua kali di
         | pameran berbeda berhak atas kedua kodenya, dan satu jam sudah
         | cukup lama untuk membuat pengiriman massal tidak ada gunanya.
         */
        if (Cache::has($kunci)) {
            return false;
        }

        Cache::put($kunci, true, now()->addHour());

        $berlaku = (int) config('orcha.voucher_fyj.berlaku_hari', 0);
        $mulai = $peserta->diisi_pada ?? $peserta->created_at ?? now();

        $rincian = array_filter([
            'Kode voucher' => $peserta->voucher,
            'Nama' => $peserta->nama,
            'Tipe pelancong' => $peserta->tipe,
            'Destinasi pilihanmu' => $peserta->tempat ?: $peserta->wilayah,
            'Berlaku sampai' => $berlaku > 0
                ? $mulai->copy()->addDays($berlaku)->timezone(config('app.timezone'))->translatedFormat('d F Y')
                : null,
        ], fn ($n) => filled($n));

        return KirimPemberitahuan::kePelangganSaja(
            new SalinanPelanggan(
                email: $peserta->email,
                judul: 'Kode voucher Find Your Journey',
                /*
                 | Langkahnya menyebut APA YANG HARUS DILAKUKAN dengan kodenya,
                 | bukan ucapan terima kasih. Surat yang tidak menyebutkan cara
                 | memakainya akan diarsipkan dan tidak pernah dibuka lagi.
                 |
                 | Nilai potongannya SENGAJA tidak disebutkan di sini: selama
                 | pemilik belum menetapkannya, menyebut angka berarti
                 | menjanjikan sesuatu yang belum tentu diberikan di loket.
                 */
                langkah: 'Sebutkan kode ini saat memesan trip — lewat WhatsApp atau di halaman pendaftaran. '
                    .'Berlaku untuk satu pendaftaran saja, jadi simpan baik-baik.',
                rincian: $rincian,
            ),
            $peserta->voucher,
        );
    }
}
