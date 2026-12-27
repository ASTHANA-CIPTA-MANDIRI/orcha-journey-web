<?php

namespace App\Support;

use App\Models\OpenTrip\Pembatalan;

/**
 * Kabar ke pemohon saat keputusan pembatalan diambil dan saat dananya dikirim.
 *
 * Sebelum ini pemohon mendapat satu surat — tanda terima saat mengajukan —
 * lalu tidak ada apa pun lagi. Keputusannya, angkanya, dan tanggal transfernya
 * hanya ada di WhatsApp yang diketik admin satu per satu, kalau sempat. Yang
 * tidak sempat tidak pernah ketahuan: pemohon yang tidak dikabari menunggu,
 * lalu menagih, dan yang menerima tagihannya admin lain yang tidak tahu
 * apa-apa.
 *
 * Alamat emailnya memang tidak selalu ada — borangnya tidak mewajibkannya.
 * Yang tanpa email tetap dikabari lewat WhatsApp seperti biasa; surat ini
 * TAMBAHAN, bukan pengganti. Karena itu pula kegagalan mengirim tidak pernah
 * menggagalkan penyimpanan: KirimPemberitahuan mencatatnya di log, dan
 * keputusan yang sudah diambil tidak boleh batal hanya karena server surat
 * sedang mati.
 */
class KabarPembatalan
{
    /** Status yang pantas dikabari. Sisanya langkah dalam, bukan kabar. */
    private const DIKABARI = ['disetujui', 'ditolak'];

    public static function keputusan(Pembatalan $pembatalan, ?string $sebelum = null): void
    {
        if (! in_array($pembatalan->status, self::DIKABARI, true)) {
            return;
        }

        // Status yang disimpan ulang tanpa berubah tidak mengirim surat
        // kedua. Admin membetulkan catatan pada pengajuan yang sudah
        // diputuskan adalah hal yang sering, dan tiap simpan yang berbunyi
        // di kotak masuk pemohon membuat suratnya berhenti dibaca.
        if ($sebelum === $pembatalan->status) {
            return;
        }

        if (blank($pembatalan->email)) {
            return;
        }

        $ditolak = $pembatalan->status === 'ditolak';

        $perkiraan = PerkiraanPotongan::untuk(
            $pembatalan->pesanan(),
            $pembatalan->potongan_ditetapkan,
            $pembatalan->jumlah_dibatalkan,
        );

        /*
         | Pengajuan yang DITOLAK tidak pernah menyebut angka pengembalian.
         | Menyebutnya berarti menjanjikan yang tidak akan datang — aturan yang
         | sama sudah berlaku pada pesan WhatsApp-nya, dan dua saluran yang
         | mengatakan hal berbeda tentang uang yang sama adalah cara tercepat
         | kehilangan kepercayaan.
         */
        $rincian = array_filter([
            'Kode pesanan' => $pembatalan->kode_pendaftaran,
            'Keputusan' => $pembatalan->status_label,
            'Sudah dibayar' => $ditolak ? null : ($perkiraan['dibayar_teks'] ?? null),
            'Potongan' => $ditolak ? null : ($perkiraan['potongan_teks'] ?? null),
            'Dikembalikan' => $ditolak ? null : ($perkiraan['kembali_teks'] ?? null),
        ], fn ($nilai) => filled($nilai));

        KirimPemberitahuan::kirim(
            $ditolak ? 'Pembatalan Tidak Disetujui' : 'Pembatalan Disetujui',
            $pembatalan->kode_pendaftaran,
            $rincian,
            $pembatalan->catatan_admin,
            pelanggan: new SalinanPelanggan(
                email: $pembatalan->email,
                judul: $ditolak
                    ? 'Pengajuan Pembatalan Anda Belum Dapat Disetujui'
                    : 'Pengajuan Pembatalan Anda Disetujui',
                langkah: $ditolak
                    ? 'Bila ada yang ingin ditanyakan, silakan balas WhatsApp kami. Pesanan Anda '
                        .'tetap berjalan seperti semula.'
                    : 'Dana dikirim ke rekening yang Anda cantumkan paling lambat '
                        .config('orcha.pengembalian.proses_hari_kerja').' hari kerja sejak hari ini. '
                        .'Kami mengirim kabar lagi begitu transfernya benar-benar berangkat.',
                rincian: $rincian,
            ),
        );
    }

    /** Kabar bahwa uangnya benar-benar sudah berangkat. */
    public static function danaDikirim(Pembatalan $pembatalan): void
    {
        if (blank($pembatalan->email)) {
            return;
        }

        // Rp 0 tidak punya transfer untuk dikabarkan, dan surat berjudul
        // "Dana Sudah Dikirim" berisi Rp 0 adalah kabar yang menyakitkan
        // sekaligus membingungkan.
        if ((int) $pembatalan->nominal_dikembalikan <= 0) {
            return;
        }

        $rincian = [
            'Kode pesanan' => $pembatalan->kode_pendaftaran,
            'Nominal dikirim' => 'Rp '.number_format((int) $pembatalan->nominal_dikembalikan, 0, ',', '.'),
            'Tanggal transfer' => $pembatalan->dikembalikan_pada?->translatedFormat('j F Y'),
            'Ke rekening' => trim($pembatalan->bank.' '.$pembatalan->nomor_rekening
                .' a.n. '.$pembatalan->atas_nama_rekening),
        ];

        KirimPemberitahuan::kirim(
            'Pengembalian Dana Dikirim',
            $pembatalan->kode_pendaftaran,
            $rincian,
            $pembatalan->catatan_admin,
            pelanggan: new SalinanPelanggan(
                email: $pembatalan->email,
                judul: 'Pengembalian Dana Sudah Kami Kirim',
                langkah: 'Dana sudah kami transfer ke rekening di atas. Bila dalam 1x24 jam belum '
                    .'masuk, balas WhatsApp kami dengan menyebutkan kode pesanan Anda.',
                rincian: $rincian,
            ),
        );
    }

    /**
     * Dananya DISIMPAN sebagai titipan, bukan ditransfer balik.
     *
     * Surat tersendiri, bukan danaDikirim() dengan kalimat ditukar. Yang
     * membedakannya bukan gaya bahasa melainkan apa yang harus dilakukan
     * penerimanya: pada transfer ia menunggu mutasi dan mengadu kalau tidak
     * masuk; di sini tidak ada mutasi yang akan pernah muncul, dan menunggu
     * adalah hal yang paling tidak boleh ia lakukan.
     *
     * Justru surat inilah yang membuat titipannya ada dalam ingatan DUA
     * pihak. Selama ini hanya kantor yang tahu — dan kantor lupa.
     */
    public static function danaDisimpan(Pembatalan $pembatalan): void
    {
        if (blank($pembatalan->email)) {
            return;
        }

        // Titipan nol tidak menitipkan apa pun; suratnya cuma membingungkan.
        if ((int) $pembatalan->nominal_dikembalikan <= 0) {
            return;
        }

        $rincian = [
            'Kode pesanan' => $pembatalan->kode_pendaftaran,
            'Nominal dititipkan' => 'Rp '.number_format((int) $pembatalan->nominal_dikembalikan, 0, ',', '.'),
            'Dicatat pada' => $pembatalan->dikembalikan_pada?->translatedFormat('j F Y'),
            // Nomor WhatsApp-nya DISEBUT, karena itulah kunci titipannya:
            // yang memakainya nanti harus memesan dengan nomor yang sama.
            'Atas nomor' => $pembatalan->whatsapp,
        ];

        KirimPemberitahuan::kirim(
            'Dana Pembatalan Disimpan Sebagai Titipan',
            $pembatalan->kode_pendaftaran,
            $rincian,
            $pembatalan->catatan_admin,
            pelanggan: new SalinanPelanggan(
                email: $pembatalan->email,
                judul: 'Dana Anda Kami Simpan Sebagai Titipan',
                langkah: 'Uangnya TIDAK kami transfer balik — atas permintaan Anda, kami simpan '
                    .'sebagai titipan dan bisa dipakai untuk pemesanan berikutnya. Sebutkan kode '
                    .'pesanan di atas saat memesan lagi, dan pesan dengan nomor WhatsApp yang sama. '
                    .'Kalau Anda berubah pikiran dan ingin uangnya dikirim ke rekening, balas '
                    .'WhatsApp kami kapan saja.',
                rincian: $rincian,
            ),
        );
    }
}
