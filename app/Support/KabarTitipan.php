<?php

namespace App\Support;

use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\PenyewaanKendaraan;

/**
 * Kabar ke pelanggan tentang TITIPANNYA: dicatat, dipakai, dikembalikan.
 *
 * Sampai 28 Desember 2026 pelanggan TIDAK PERNAH diberi tahu bahwa ia punya
 * titipan di kami. Uangnya tercatat rapi di tabel, terlihat oleh admin, dan
 * sama sekali tidak ada dalam ingatan orang yang uangnya. Akibatnya nyata dan
 * selalu satu arah merugikannya: ia menyetor ULANG penuh untuk perjalanan
 * berikutnya sementara titipannya menggantung — dan yang bisa mengingatkannya
 * cuma admin yang kebetulan menangani waktu itu. Begitu admin itu libur,
 * uangnya hilang dari ingatan organisasi, dan yang tersisa cuma baris di
 * basis data yang tidak pernah ditagih siapa-siapa.
 *
 * Surat inilah yang membuat titipannya ada dalam ingatan DUA pihak.
 *
 * TIGA HAL YANG MENENTUKAN:
 *
 *   1. Emailnya DITURUNKAN dari pesanan asalnya, bukan disimpan di baris
 *      titipan. Tabel titipan sengaja cuma memegang nomor WhatsApp sebagai
 *      kunci (nama ditulis berbeda-beda, nomornya satu), dan menambah kolom
 *      email berarti ada dua tempat yang bisa berbeda untuk alamat orang yang
 *      sama. Yang dipakai alamat pada pesanan yang MELAHIRKAN uangnya — itu
 *      alamat yang paling bisa dibuktikan sebagai miliknya.
 *
 *   2. Surat ini TAMBAHAN, bukan pengganti WhatsApp. Banyak pemesan tidak
 *      meninggalkan email; yang tanpa email tetap dikabari seperti biasa.
 *      Karena itu tidak adanya email bukan galat — ia cuma berarti suratnya
 *      tidak dikirim.
 *
 *   3. Kegagalan mengirim TIDAK PERNAH menggagalkan pencatatannya.
 *      KirimPemberitahuan mencatat kegagalan di log, dan uang yang sudah
 *      berpindah tidak boleh batal tercatat hanya karena server surat mati.
 */
class KabarTitipan
{
    /**
     * Alamat email pemilik titipan, dari pesanan yang melahirkan uangnya.
     *
     * Dicari lewat KODE pesanan, bukan lewat nomor WhatsApp. Nomor yang sama
     * bisa memesan berkali-kali dengan alamat yang berbeda-beda (dipesankan
     * orang kantor, lalu dipesan sendiri), dan yang benar adalah alamat pada
     * pesanan yang uangnya menjadi titipan ini.
     */
    public static function emailDari(?string $kode): ?string
    {
        if (blank($kode)) {
            return null;
        }

        $email = PendaftaranOpenTrip::query()->where('kode', $kode)->value('email')
            ?: PenyewaanKendaraan::query()->where('kode', $kode)->value('email');

        return blank($email) ? null : (string) $email;
    }

    /**
     * Titipannya DICATAT — uang Anda ada di kami.
     *
     * Surat yang paling menentukan dari ketiganya, karena ia yang mengubah
     * titipan dari catatan sepihak jadi kesepakatan. Yang dibacakan: berapa,
     * dari pesanan mana, dan ATAS NOMOR BERAPA — nomor itulah kunci yang
     * harus ia pakai saat memesan lagi.
     */
    public static function dicatat(SaldoPelanggan $saldo): void
    {
        $email = self::emailDari($saldo->asal_kode);

        if ($email === null || (int) $saldo->nominal <= 0) {
            return;
        }

        /*
         | Dua baris yang SAMA di tabel, dua surat yang berbeda isinya — dan
         | perbedaannya bukan gaya bahasa.
         |
         | Titipan biasa mengabarkan "uang Anda ada di kami, pakai kapan
         | saja". Yang minta dikembalikan sudah punya JANJI: pelanggannya
         | memilih uangnya balik, dan surat yang menyuruhnya "pesan lagi
         | untuk memakainya" membuat ia mengira permintaannya tidak sampai.
         | Lalu ia menagih lewat WhatsApp, dan admin yang menerimanya tidak
         | tahu apa-apa — persis keadaan yang hendak dihindari seluruh
         | rangkaian surat ini.
         */
        $mintaKembali = (bool) $saldo->minta_kembali;

        $rincian = [
            'Kode pesanan asal' => (string) $saldo->asal_kode,
            'Nominal titipan' => RincianBiaya::rupiah((int) $saldo->nominal),
            'Atas nomor' => (string) $saldo->whatsapp,
            'Dicatat pada' => $saldo->created_at?->translatedFormat('j F Y'),
        ];

        KirimPemberitahuan::kirim(
            $mintaKembali ? 'Kelebihan Bayar Akan Dikembalikan' : 'Titipan Pelanggan Dicatat',
            (string) $saldo->asal_kode,
            $rincian,
            $saldo->alasan,
            pelanggan: new SalinanPelanggan(
                email: $email,
                judul: $mintaKembali
                    ? 'Kelebihan Bayar Anda Akan Kami Kembalikan'
                    : 'Uang Anda Kami Simpan Sebagai Titipan',
                langkah: $mintaKembali
                    // Nomor rekeningnya SENGAJA diminta lewat balasan, tidak
                    // ditebak dari mana pun. Rekening pengirim transfer sering
                    // bukan rekening pemesan — dibayarkan kantor, orang tua,
                    // atau ketua rombongan — dan uang yang dikirim ke rekening
                    // yang salah adalah kekeliruan yang tidak bisa ditarik.
                    ? 'Uang ini kami pegang sampai berpindah ke rekening Anda. Mohon balas '
                        .'WhatsApp kami dengan nama bank, nomor rekening, dan nama pemiliknya '
                        .'— kami kirim setelah itu. Kalau Anda berubah pikiran dan ingin '
                        .'memakainya untuk perjalanan berikutnya, beri tahu kami juga; '
                        .'uangnya tetap utuh dan tidak ada tenggatnya.'
                    : 'Titipan ini tidak hangus dan tidak ada batas waktunya. Untuk '
                        .'memakainya, pesan dengan nomor WhatsApp yang sama seperti tertulis di '
                        .'atas lalu sebutkan bahwa Anda punya titipan — kami yang memotongkannya. '
                        .'Kalau Anda lebih suka uangnya dikirim balik ke rekening, balas WhatsApp '
                        .'kami kapan saja; tidak ada tenggatnya.',
                rincian: $rincian,
            ),
        );
    }

    /**
     * Titipannya DIPAKAI untuk sebuah pesanan.
     *
     * Bukan basa-basi: ini satu-satunya hal yang membuat pemotongan terlihat
     * oleh orang yang uangnya. Tanpa surat ini, yang ia lihat cuma tagihan
     * yang angkanya lebih kecil daripada yang ia ingat — dan pertanyaan
     * "kenapa segini?" yang masuk ke WhatsApp admin adalah pertanyaan yang
     * seharusnya tidak perlu ditanyakan.
     *
     * Sisanya DISEBUT, termasuk kalau nol. Yang tidak disebut akan ditanyakan.
     */
    public static function dipakai(
        PendaftaranOpenTrip|PenyewaanKendaraan $pesanan,
        int $terpakai,
        int $sisaTitipan,
        string $asal,
    ): void {
        if (blank($pesanan->email) || $terpakai <= 0) {
            return;
        }

        $rincian = [
            'Dipakai untuk pesanan' => (string) $pesanan->kode,
            'Titipan yang dipakai' => RincianBiaya::rupiah($terpakai),
            'Asal titipannya' => $asal !== '' ? $asal : '—',
            'Sisa titipan Anda' => RincianBiaya::rupiah($sisaTitipan),
        ];

        KirimPemberitahuan::kirim(
            'Titipan Dipakai Untuk Pembayaran',
            (string) $pesanan->kode,
            $rincian,
            null,
            pelanggan: new SalinanPelanggan(
                email: (string) $pesanan->email,
                judul: 'Titipan Anda Sudah Dipakai',
                langkah: $sisaTitipan > 0
                    ? 'Tidak ada uang yang perlu Anda transfer untuk bagian ini. Sisa titipan '
                        .'Anda masih tersimpan dan bisa dipakai lagi untuk pemesanan berikutnya '
                        .'dengan nomor WhatsApp yang sama.'
                    : 'Tidak ada uang yang perlu Anda transfer untuk bagian ini. Titipan Anda '
                        .'sekarang habis terpakai. Kalau tagihan pesanan ini belum tertutup, '
                        .'sisanya kami tagih seperti biasa.',
                rincian: $rincian,
            ),
        );
    }

    /**
     * Titipannya DIKEMBALIKAN jadi uang.
     *
     * Surat ini yang membuat pengembalian bisa DITAGIH kalau tidak sampai.
     * Tanpanya pelanggan tidak tahu kapan uangnya dikirim, ke rekening mana,
     * dan berapa — jadi ia tidak punya dasar untuk bilang "belum masuk", dan
     * satu-satunya yang memegang angkanya kantor.
     */
    public static function dikembalikan(SaldoPelanggan $saldo): void
    {
        $email = self::emailDari($saldo->asal_kode);
        $nominal = (int) $saldo->dikembalikan_nominal;

        if ($email === null || $nominal <= 0) {
            return;
        }

        $tunai = $saldo->dikembalikan_cara === 'tunai';

        $rincian = [
            'Kode pesanan asal' => (string) $saldo->asal_kode,
            'Nominal dikembalikan' => RincianBiaya::rupiah($nominal),
            'Caranya' => $tunai ? 'Tunai, diserahkan langsung' : 'Transfer bank',
            'Ke' => (string) $saldo->dikembalikan_ke,
            'Dicatat pada' => $saldo->dikembalikan_pada?->translatedFormat('j F Y'),
        ];

        KirimPemberitahuan::kirim(
            'Titipan Pelanggan Dikembalikan',
            (string) $saldo->asal_kode,
            $rincian,
            null,
            pelanggan: new SalinanPelanggan(
                email: $email,
                judul: 'Titipan Anda Sudah Kami Kembalikan',
                /*
                 | Dua langkah yang BERBEDA, bukan satu kalimat yang
                 | diperlunak. Pada transfer penerimanya harus MEMERIKSA
                 | mutasi dan mengadu kalau tidak masuk; pada tunai tidak ada
                 | mutasi yang akan pernah muncul, dan menyuruhnya memeriksa
                 | rekening adalah cara membuatnya menunggu selamanya.
                 */
                langkah: $tunai
                    ? 'Uangnya sudah diserahkan langsung, bukan ditransfer — jadi tidak akan '
                        .'ada mutasi masuk di rekening Anda. Kalau Anda merasa belum '
                        .'menerimanya, balas WhatsApp kami hari ini juga.'
                    : 'Silakan periksa mutasi rekening di atas. Transfer antarbank kadang baru '
                        .'terlihat beberapa jam kemudian. Kalau sampai besok belum masuk, balas '
                        .'WhatsApp kami dengan menyebut kode pesanan di atas.',
                rincian: $rincian,
            ),
        );
    }

    /**
     * Titipannya DILIMPAHKAN ke orang lain, atas izinnya.
     *
     * Suratnya pergi ke PEMBERI, bukan ke penerima, dan itu bukan
     * kelalaian — ia justru intinya.
     *
     * Penerima tidak dirugikan apa pun oleh pelimpahan: ia mendapat uang.
     * Yang bisa dirugikan pemberinya, kalau ternyata ia tidak pernah
     * mengizinkan, atau mengizinkan jumlah yang lain, atau mengizinkan untuk
     * orang yang lain. Surat ini yang memberinya kesempatan membantah SELAGI
     * uangnya masih bisa dipulangkan — pelimpahan bisa dibatalkan selama
     * baris penerimanya belum dipakai, dan setelah dipakai tidak bisa lagi.
     *
     * Alamatnya tetap diturunkan dari pesanan yang melahirkan uangnya
     * (lihat butir 1 di docblock kelas ini), jadi ia memang alamat pemberi:
     * baris penerima mewarisi `asal_kode` yang sama, tetapi yang dikirimi
     * surat di sini barisnya pemberi.
     */
    public static function dilimpahkan(SaldoPelanggan $pemberi, SaldoPelanggan $penerima): void
    {
        $email = self::emailDari($pemberi->asal_kode);
        $nominal = (int) $pemberi->dilimpahkan_nominal;

        if ($email === null || $nominal <= 0) {
            return;
        }

        $kepada = trim((string) ($pemberi->dilimpahkan_ke_nama ?? ''));
        $kepada = $kepada !== ''
            ? $kepada.' ('.$pemberi->dilimpahkan_ke.')'
            : (string) $pemberi->dilimpahkan_ke;

        $sisa = (int) SaldoPelanggan::query()
            ->milik($pemberi->whatsapp)
            ->tersedia()
            ->sum('nominal');

        $rincian = [
            'Kode pesanan asal' => (string) $pemberi->asal_kode,
            'Nominal dilimpahkan' => RincianBiaya::rupiah($nominal),
            'Dilimpahkan kepada' => $kepada,
            'Sisa titipan Anda' => RincianBiaya::rupiah($sisa),
            'Dicatat pada' => $pemberi->dilimpahkan_pada?->translatedFormat('j F Y'),
        ];

        KirimPemberitahuan::kirim(
            'Titipan Pelanggan Dilimpahkan',
            (string) $pemberi->asal_kode,
            $rincian,
            null,
            pelanggan: new SalinanPelanggan(
                email: $email,
                judul: 'Titipan Anda Dilimpahkan ke Orang Lain',
                /*
                 | Tenggatnya DISEBUT, dan disebut apa adanya.
                 |
                 | "Hubungi kami kalau keberatan" tanpa menyebut sampai kapan
                 | membuat orang menunda — dan yang menentukan di sini bukan
                 | hari, melainkan apakah penerimanya sudah memakai uangnya.
                 | Sesudah terpakai tidak ada yang bisa dipulangkan, dan
                 | peringatan yang baru dibaca setelah itu cuma membuat orang
                 | marah kepada peringatannya.
                 */
                langkah: 'Kalau Anda TIDAK pernah mengizinkan ini, balas WhatsApp kami '
                    .'sekarang juga dengan menyebut kode pesanan di atas. Selama penerimanya '
                    .'belum memakai uang ini, pelimpahannya masih bisa kami batalkan dan '
                    .'titipannya kembali atas nama Anda; setelah terpakai jadi pembayaran, '
                    .'tidak bisa lagi.',
                rincian: $rincian,
            ),
        );
    }
}
