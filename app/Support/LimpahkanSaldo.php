<?php

namespace App\Support;

use App\Models\Pelanggan\SaldoPelanggan;
use Illuminate\Support\Facades\DB;

/**
 * Memindahkan titipan dari satu orang ke orang lain, atas izin pemiliknya.
 *
 * Keadaannya nyata dan sering: Joko punya titipan, saudaranya Biwi punya
 * pesanan SENDIRI, dan Joko memperbolehkan titipannya dipakai Biwi. Titipan
 * terikat ke nomor WhatsApp (PakaiSaldo::untuk mencarinya lewat
 * `milik($pendaftaran->whatsapp)`), jadi tanpa kelas ini pesanan atas nomor
 * Biwi dijawab "tidak ada titipan saldo atas nomor WhatsApp pemesan ini" dan
 * admin terpaksa memilih salah satu dari dua jalan pintas yang merusak:
 * menulis nomor Joko sebagai kontak Biwi (data kontak rusak, semua kabar
 * salah alamat), atau mencatat titipan baru atas nama Biwi tanpa menutup
 * punya Joko (uang yang cuma ada sekali tercatat dua kali).
 *
 * EMPAT HAL YANG MENENTUKAN, semuanya soal uang:
 *
 *   1. Barisnya TIDAK dipindah. Baris pemberi ditutup apa adanya, baris
 *      penerima LAHIR BARU, dan sisa pemberi — kalau yang dilimpahkan cuma
 *      sebagian — berdiri sebagai baris ketiga. Doktrin tabel ini sejak awal:
 *      nominal baris lama tidak pernah diubah, karena justru angka semula
 *      itu yang dipersoalkan pelanggan setengah tahun kemudian.
 *
 *   2. Jejaknya DUA ARAH. Baris pemberi menyimpan ke siapa uangnya pergi;
 *      baris penerima menyimpan dari siapa uangnya datang. Satu arah saja
 *      sudah cukup untuk basis data dan tidak cukup untuk meja kerja: yang
 *      bertanya bisa Joko ("titipan saya ke mana") maupun Biwi ("uang ini
 *      dari siapa"), dan keduanya dicari lewat nomornya masing-masing.
 *
 *   3. Nomor penerima tidak boleh sama dengan nomor pemberi. Bukan
 *      kecerewetan: pelimpahan ke diri sendiri menutup satu baris dan
 *      membuka satu baris yang isinya sama persis — tidak ada yang berubah
 *      selain riwayat jadi lebih panjang, dan admin yang salah ketik satu
 *      digit tidak akan pernah tahu bahwa ia salah.
 *
 *   4. Pembatalan BUKAN membuka kembali baris yang sudah ditutup, melainkan
 *      pelimpahan BALIK lewat jalur yang sama persis. Membuka kembali baris
 *      yang sudah ditutup berarti ada keadaan di mana `dilimpahkan_pada`
 *      kembali null — dan sejak itu tidak ada satu pun kolom di tabel ini
 *      yang bisa dipercaya sebagai final.
 *
 * Yang TIDAK dikerjakan di sini: izin dari pemiliknya. Berkas buktinya
 * disimpan sebagai jalur dan kewajibannya dipagari di lapisan HTTP, karena
 * pembatalan memang tidak memerlukannya.
 */
class LimpahkanSaldo
{
    /**
     * @param  int|null  $diminta  null = seluruh baris
     * @return array{
     *     sumber: SaldoPelanggan,
     *     penerima: SaldoPelanggan,
     *     sisa: SaldoPelanggan|null,
     *     nominal: int,
     * }
     *
     * @throws \RuntimeException untuk keadaan yang bisa dijelaskan ke admin
     */
    public static function jalankan(
        SaldoPelanggan $sumber,
        string $keWhatsapp,
        string $keNama,
        ?int $diminta = null,
        ?string $bukti = null,
        ?string $oleh = null,
        ?string $catatan = null,
        bool $pembatalan = false,
    ): array {
        $tujuan = NomorTelepon::angka($keWhatsapp);

        if ($tujuan === '') {
            throw new \RuntimeException('Nomor WhatsApp penerimanya belum diisi.');
        }

        if ($tujuan === NomorTelepon::angka((string) $sumber->whatsapp)) {
            throw new \RuntimeException(
                'Nomor penerimanya sama dengan nomor pemilik titipan ini — '
                .'periksa lagi, kemungkinan ada satu digit yang keliru.'
            );
        }

        self::pastikanMasihTerbuka($sumber);

        $pakai = $diminta ?? (int) $sumber->nominal;

        if ($pakai < 1000) {
            throw new \RuntimeException('Sebutkan dulu berapa yang dilimpahkan, minimal Rp 1.000.');
        }

        if ($pakai > (int) $sumber->nominal) {
            throw new \RuntimeException(
                'Titipan ini cuma '.RincianBiaya::rupiah((int) $sumber->nominal)
                .' — yang dilimpahkan jangan lebih dari itu.'
            );
        }

        return DB::transaction(function () use ($sumber, $tujuan, $keNama, $pakai, $bukti, $oleh, $catatan, $pembatalan) {
            /*
             | Dikunci dan DIBACA ULANG di dalam kunci.
             |
             | Pagar di atas membaca keadaan sebelum kunci dipegang. Dua admin
             | yang membuka baris yang sama lalu melimpahkannya dalam detik
             | yang sama akan sama-sama lolos pagar itu, dan tanpa pembacaan
             | ulang di sini titipan Rp 2.000.000 melahirkan DUA baris
             | penerima masing-masing Rp 2.000.000 — dua juta di antaranya
             | uang yang tidak pernah ada. Galat seperti itu tidak melempar
             | apa pun; ia cuma membuat laporan tidak bisa dijelaskan.
             */
            $baris = SaldoPelanggan::query()->whereKey($sumber->getKey())->lockForUpdate()->first();

            if ($baris === null) {
                throw new \RuntimeException('Titipannya sudah tidak ada. Buka ulang halamannya.');
            }

            self::pastikanMasihTerbuka($baris, didalamKunci: true);

            if ($pakai > (int) $baris->nominal) {
                throw new \RuntimeException('Titipannya berubah barusan. Buka ulang halamannya.');
            }

            $sisaNominal = (int) $baris->nominal - $pakai;

            $baris->update([
                'dilimpahkan_pada' => now(),
                'dilimpahkan_nominal' => $pakai,
                'dilimpahkan_ke' => $tujuan,
                'dilimpahkan_ke_nama' => mb_substr(trim($keNama), 0, 120) ?: null,
                'dilimpahkan_bukti' => $bukti,
                'dilimpahkan_oleh' => $oleh,
            ]);

            /*
             | Baris penerima membawa `asal_kode` yang SAMA.
             |
             | Bukan kode pesanan Biwi, dan bukan dikosongkan: yang
             | menelusurinya nanti tetap harus sampai ke pesanan yang
             | MELAHIRKAN uangnya. Pesanan Biwi belum tentu ada saat
             | pelimpahannya dicatat, dan kalau nanti ada, ia akan tercatat
             | di `terpakai_kode` — tempatnya memang di sana.
             */
            $penerima = SaldoPelanggan::create([
                'whatsapp' => $tujuan,
                'nama' => mb_substr(trim($keNama), 0, 120) ?: null,
                'nominal' => $pakai,
                'asal_kode' => $baris->asal_kode,
                'alasan' => mb_substr(self::alasanPenerima($baris, $pakai, $catatan, $pembatalan), 0, 191),
                'limpahan_dari_id' => (int) $baris->id,
                'limpahan_dari' => $baris->whatsapp,
                'limpahan_dari_nama' => $baris->nama,
                'dicatat_oleh' => $oleh,
            ]);

            /*
             | Sisanya berdiri sebagai baris BARU, bukan nominal baris lama
             | yang dikurangi — sama dengan jalur dipakai dan dikembalikan.
             */
            $sisa = null;

            if ($sisaNominal > 0) {
                $sisa = SaldoPelanggan::create([
                    'whatsapp' => $baris->whatsapp,
                    'nama' => $baris->nama,
                    'nominal' => $sisaNominal,
                    'asal_kode' => $baris->asal_kode,
                    'alasan' => mb_substr(
                        'Sisa titipan setelah '.RincianBiaya::rupiah($pakai).' dilimpahkan ke '
                        .(trim($keNama) !== '' ? trim($keNama) : $tujuan),
                        0,
                        191,
                    ),
                    'dicatat_oleh' => $oleh,
                ]);
            }

            return [
                'sumber' => $baris->fresh(),
                'penerima' => $penerima,
                'sisa' => $sisa,
                'nominal' => $pakai,
            ];
        });
    }

    /**
     * Membatalkan sebuah pelimpahan: uangnya dipulangkan ke pemberinya.
     *
     * Barisnya BUKAN dibuka kembali — lihat butir 4 di docblock kelas ini.
     * Yang dijalankan pelimpahan balik lewat jalur yang sama persis, jadi
     * seluruh pagar, kunci, dan doktrin "baris tidak pernah diubah" berlaku
     * tanpa satu pun pengecualian baru.
     *
     * Buktinya tidak diminta: yang perlu dibuktikan adalah bahwa uang orang
     * BERPINDAH, dan membatalkan justru mengembalikannya ke tempat semula.
     *
     * @param  SaldoPelanggan  $penerima  baris hasil pelimpahan, milik Biwi
     * @return array{sumber: SaldoPelanggan, penerima: SaldoPelanggan, sisa: SaldoPelanggan|null, nominal: int}
     *
     * @throws \RuntimeException
     */
    public static function batalkan(SaldoPelanggan $penerima, ?string $oleh = null): array
    {
        if (! $penerima->dari_limpahan) {
            throw new \RuntimeException(
                'Titipan ini bukan hasil pelimpahan, jadi tidak ada pelimpahan yang bisa dibatalkan.'
            );
        }

        $asal = SaldoPelanggan::query()->whereKey($penerima->limpahan_dari_id)->first();

        if ($asal === null) {
            throw new \RuntimeException(
                'Baris asal pelimpahannya tidak ketemu. Pulangkan dengan melimpahkannya kembali secara biasa.'
            );
        }

        /*
         | Dipagari di sini, bukan dibiarkan jatuh ke pagar umum.
         |
         | Pagar umum akan bilang "titipan ini sudah dipakai di OT-…", yang
         | benar tetapi tidak menjawab pertanyaan admin. Yang perlu ia tahu:
         | uangnya sudah jadi pembayaran pesanan Biwi, jadi yang harus
         | dibatalkan pembayarannya — bukan pelimpahannya.
         */
        if ($penerima->terpakai) {
            throw new \RuntimeException(
                'Titipan limpahan ini sudah dipakai di '.$penerima->terpakai_kode
                .' — uangnya sudah jadi pembayaran, jadi pelimpahannya tidak bisa dibatalkan lagi. '
                .'Yang perlu dibatalkan adalah pembayaran di pesanan itu.'
            );
        }

        return self::jalankan(
            sumber: $penerima,
            keWhatsapp: (string) $penerima->limpahan_dari,
            keNama: (string) ($penerima->limpahan_dari_nama ?? $asal->nama ?? ''),
            diminta: (int) $penerima->nominal,
            bukti: null,
            oleh: $oleh,
            catatan: null,
            pembatalan: true,
        );
    }

    /** @throws \RuntimeException */
    private static function pastikanMasihTerbuka(SaldoPelanggan $baris, bool $didalamKunci = false): void
    {
        if ($baris->terpakai) {
            throw new \RuntimeException(
                'Titipan ini sudah dipakai di '.$baris->terpakai_kode
                .' — uangnya sudah jadi pembayaran, jadi tidak ada yang bisa dilimpahkan. '
                .'Yang perlu dibatalkan adalah pembayaran di pesanan itu.'
            );
        }

        if ($baris->dikembalikan) {
            throw new \RuntimeException(
                'Titipan ini sudah dikembalikan '
                .RincianBiaya::rupiah((int) $baris->dikembalikan_nominal)
                .' pada '.$baris->dikembalikan_pada?->locale('id')->translatedFormat('j F Y')
                .' — uangnya sudah keluar dari rekening.'
            );
        }

        if ($baris->dilimpahkan) {
            throw new \RuntimeException(
                $didalamKunci
                    ? 'Titipannya baru saja dilimpahkan dari tempat lain. Buka ulang halamannya.'
                    : 'Titipan ini sudah dilimpahkan '
                        .RincianBiaya::rupiah((int) $baris->dilimpahkan_nominal)
                        .' ke '.($baris->dilimpahkan_ke_nama ?: $baris->dilimpahkan_ke)
                        .' pada '.$baris->dilimpahkan_pada?->locale('id')->translatedFormat('j F Y').'.'
            );
        }
    }

    private static function alasanPenerima(
        SaldoPelanggan $pemberi,
        int $nominal,
        ?string $catatan,
        bool $pembatalan,
    ): string {
        $siapa = trim((string) ($pemberi->nama ?? '')) !== ''
            ? $pemberi->nama.' ('.$pemberi->whatsapp.')'
            : (string) $pemberi->whatsapp;

        if ($pembatalan) {
            return 'Pelimpahan '.RincianBiaya::rupiah($nominal).' dari '.$siapa.' dibatalkan';
        }

        $teks = 'Limpahan dari '.$siapa.', atas izin pemiliknya';

        return trim((string) $catatan) !== ''
            ? $teks.' — '.trim((string) $catatan)
            : $teks;
    }
}
