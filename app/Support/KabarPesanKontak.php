<?php

namespace App\Support;

use App\Models\Kontak\PesanKontak;
use Illuminate\Support\Str;

/**
 * Kabar untuk pesan yang baru masuk lewat formulir kontak.
 *
 * Sampai 31 Desember 2026 formulir kontak adalah SATU-SATUNYA formulir di
 * Orcha yang tidak memberi tahu siapa pun. Pendaftaran, penyewaan,
 * pembatalan, dan pembayaran semuanya memanggil KirimPemberitahuan; pesan
 * kontak tidak. Akibatnya pesan baru hanya ketahuan kalau ada yang kebetulan
 * membuka lemon — dan pertanyaan "masih ada kursi untuk tanggal 20?" yang
 * dibaca tiga hari kemudian sudah bukan pertanyaan lagi, melainkan
 * pelanggan yang pergi.
 *
 * Dua penerima, dua kepentingan yang berbeda:
 *
 *  1. Kotak kantor — perlu tahu ada pekerjaan masuk, lengkap dengan isi
 *     pesannya supaya bisa dinilai mendesak atau tidak tanpa membuka lemon.
 *  2. Pengirimnya — perlu pegangan bahwa pesannya benar-benar masuk.
 *     Satu-satunya bukti yang ia punya sekarang adalah tulisan di layar yang
 *     hilang begitu tabnya ditutup, dan yang ragu akan mengirim ulang pesan
 *     yang sama dua tiga kali.
 *
 * Aturan yang diwarisi dari KirimPemberitahuan dan TIDAK boleh dilanggar:
 * kegagalan mengirim surat tidak boleh membatalkan apa yang sudah dikerjakan
 * pengirim. Pesannya sudah tersimpan sebelum ini dipanggil.
 */
class KabarPesanKontak
{
    public static function masuk(PesanKontak $pesan): void
    {
        /*
         | Isi pesannya IKUT di surat kantor, dipotong 600 huruf.
         |
         | Tanpa isinya, suratnya cuma berbunyi "ada pesan baru dari Pak Dedi"
         | dan tetap menuntut seseorang membuka lemon untuk tahu mendesak atau
         | tidak — yaitu persis pekerjaan yang ingin dihemat. Dipotong karena
         | formulirnya mengizinkan 2000 huruf dan surat pemberitahuan bukan
         | tempat membaca esai; yang panjang toh dibuka di lemon.
         */
        $rincian = array_filter([
            'Nama' => $pesan->nama,
            'WhatsApp' => $pesan->whatsapp,
            'Email' => $pesan->email,
            'Keperluan' => $pesan->keperluan_label,
            'Masuk' => $pesan->created_at?->translatedFormat('l, j F Y · H:i').' WIB',
            'Isi pesan' => Str::limit((string) $pesan->pesan, 600),
        ], fn ($nilai) => filled($nilai));

        /*
         | "Kode"-nya nomor pesan, bukan kode pesanan.
         |
         | Pesan kontak memang tidak punya kode — ia belum jadi pesanan apa
         | pun. Tetapi KirimPemberitahuan memakai kode itu sebagai pokok judul
         | surat dan sebagai penanda di log, dan surat tanpa penanda tidak
         | bisa dicocokkan dengan barisnya di lemon saat ada yang bertanya
         | "yang mana".
         */
        $penanda = 'PESAN-'.$pesan->id;

        KirimPemberitahuan::kirim(
            'Pesan Kontak Baru',
            $penanda,
            $rincian,
            null,
            pelanggan: new SalinanPelanggan(
                email: $pesan->email,
                judul: 'Pesan Anda Sudah Kami Terima',

                /*
                 | Menyebut JANJI yang bisa ditepati, dan menyebut jalan yang
                 | lebih cepat. Janji "dibalas secepatnya" tidak berarti apa
                 | pun; yang ditulis di halaman Kontak adalah 08.00–21.00 WIB,
                 | jadi itu yang disebut di sini supaya keduanya tidak
                 | berbeda.
                 */
                langkah: 'Pesan Anda masuk ke kotak masuk kami dan akan dibalas lewat WhatsApp '
                    .'pada jam kerja, setiap hari 08.00–21.00 WIB. Kalau mendesak, silakan '
                    .'langsung menghubungi WhatsApp kami di nomor yang tertera di halaman Kontak — '
                    .'tidak perlu menunggu balasan surat ini.',

                // Alamat email pengirim ikut dikembalikan ke dirinya sendiri
                // tidak ada gunanya; yang berguna isi pesannya, sebagai bukti
                // apa yang ia tulis.
                rincian: array_filter([
                    'Keperluan' => $pesan->keperluan_label,
                    'Masuk' => $pesan->created_at?->translatedFormat('l, j F Y · H:i').' WIB',
                    'Isi pesan' => Str::limit((string) $pesan->pesan, 600),
                ], fn ($nilai) => filled($nilai)),
            ),
        );
    }
}
