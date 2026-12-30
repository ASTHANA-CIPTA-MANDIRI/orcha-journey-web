<?php

namespace App\Support;

use App\Models\OpenTrip\KonfirmasiPembayaran;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\Pelanggan\SaldoPelanggan;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use Illuminate\Support\Facades\DB;

/**
 * Memakai titipan saldo pelanggan untuk membayar sebuah pendaftaran.
 *
 * Tabel saldonya sudah berdiri sejak 25 November 2026 dan SATU-SATUNYA yang
 * pernah menulis ke sana adalah perpindahan paket yang kelebihan bayar. Tidak
 * ada satu pun kode yang membacanya kembali. Akibatnya nyata: uang pelanggan
 * tercatat rapi di basis data lalu tidak bisa dipakai siapa pun — yang terjadi
 * di meja kerja adalah admin mengingat-ingat sendiri, atau pelanggan menyetor
 * ulang penuh untuk trip berikutnya sementara titipannya menggantung.
 *
 * Yang dikerjakan kelas ini cuma satu: memindahkan titipan jadi pembayaran.
 *
 * TIGA HAL YANG MENENTUKAN, semuanya soal uang:
 *
 *   1. Satu baris titipan tidak pernah dipakai separuh. Itu doktrin tabelnya
 *      sendiri (lihat migrasinya), bukan pilihan di sini: barisnya ditutup
 *      utuh dan SISANYA DIBUAT SEBAGAI BARIS BARU. Mengubah nominal baris
 *      lama menghapus jejak berapa yang semula dititipkan — dan justru angka
 *      itu yang dipersoalkan pelanggan setengah tahun kemudian.
 *
 *   2. Yang tertua dipakai lebih dulu. Titipan yang mengendap paling lama
 *      adalah yang paling mungkin ditanyakan, dan memakainya lebih dulu
 *      membuat sisanya selalu yang paling baru — dapat dijelaskan tanpa
 *      membuka riwayat.
 *
 *   3. TIDAK PERNAH melebihi sisa tagihan. Titipan yang masuk melampaui
 *      tagihan melahirkan kelebihan bayar baru, yaitu persis keadaan yang
 *      membuat tabel ini ada. Lingkaran itu ditutup di sini.
 *
 * Barisnya ditulis sebagai KonfirmasiPembayaran berkanal 'saldo' supaya
 * seluruh hitungan uang yang sudah ada — TagihanPesanan, status pesanan,
 * laporan — langsung memperhitungkannya tanpa rumus kedua. Kanalnya 'saldo',
 * bukan 'transfer': tidak ada uang yang berpindah rekening hari itu, dan
 * mencatatnya sebagai transfer berarti mutasi rekening dicari untuk sesuatu
 * yang memang tidak akan pernah ada di sana.
 */
class PakaiSaldo
{
    /**
     * @param  int|null  $diminta  null = sebanyak yang bisa dipakai
     * @return array{
     *     terpakai: int,
     *     terpakai_teks: string,
     *     baris: array<int, array{id: int, nominal: int, asal_kode: string}>,
     *     sisa_saldo: int,
     *     sisa_saldo_teks: string,
     *     pembayaran_id: int,
     *     tagihan: array<string, mixed>,
     * }
     *
     * @throws \RuntimeException untuk keadaan yang bisa dijelaskan ke admin
     */
    public static function untuk(
        PendaftaranOpenTrip|PenyewaanKendaraan $pendaftaran,
        ?int $diminta = null,
        ?string $oleh = null,
    ): array {
        $posisi = TagihanPesanan::untuk($pendaftaran, hanyaDiterima: true);

        if ($posisi === []) {
            throw new \RuntimeException('Tagihan pesanan ini belum bisa dihitung, jadi titipannya belum bisa dipakai.');
        }

        if ($pendaftaran->status === 'batal') {
            throw new \RuntimeException('Pesanan ini dibatalkan — titipan tidak dipakai untuk pesanan yang batal.');
        }

        if ($posisi['lunas']) {
            throw new \RuntimeException('Pesanan ini sudah lunas — tidak ada yang perlu dibayar dari titipan.');
        }

        $tersedia = (int) SaldoPelanggan::query()
            ->milik($pendaftaran->whatsapp)
            ->tersedia()
            ->sum('nominal');

        if ($tersedia <= 0) {
            throw new \RuntimeException('Tidak ada titipan saldo atas nomor WhatsApp pemesan ini.');
        }

        /*
         | Tanpa nominal: dipakai sebanyak yang MUAT — titipan yang ada, tetapi
         | tidak melebihi sisa tagihan. Itu yang diminta admin sembilan dari
         | sepuluh kali ("pakai saja titipannya"), dan memaksanya mengetik
         | angka yang bisa dihitung sendiri cuma menambah peluang salah ketik
         | pada angka uang.
         */
        $pakai = $diminta ?? min($tersedia, (int) $posisi['sisa']);

        if ($pakai < 1000) {
            throw new \RuntimeException('Sebutkan dulu berapa titipan yang mau dipakai, minimal Rp 1.000.');
        }

        if ($pakai > $tersedia) {
            throw new \RuntimeException(
                'Titipan yang tersedia cuma '.RincianBiaya::rupiah($tersedia).'.'
            );
        }

        if ($pakai > (int) $posisi['sisa']) {
            throw new \RuntimeException(
                'Sisa tagihannya cuma '.$posisi['sisa_teks'].' — titipan yang dipakai jangan lebih dari itu, '
                .'kelebihannya akan menggantung lagi sebagai titipan baru.'
            );
        }

        return DB::transaction(function () use ($pendaftaran, $pakai, $oleh) {
            /*
             | Dikunci, dan itu bukan kehati-hatian berlebih.
             |
             | Dua admin yang membuka pesanan yang sama lalu menekan "pakai
             | titipan" dalam detik yang sama akan sama-sama membaca titipan
             | yang sama sebagai tersedia, dan keduanya berhasil — titipan
             | Rp 2.000.000 terpakai dua kali, satu juta di antaranya uang yang
             | tidak pernah ada. Galat seperti itu tidak melempar apa pun; ia
             | cuma membuat laporan tidak bisa dijelaskan.
             */
            $baris = SaldoPelanggan::query()
                ->milik($pendaftaran->whatsapp)
                ->tersedia()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Dibaca ULANG di dalam kunci: yang dipakai memutuskan di atas
            // adalah angka sebelum kunci dipegang.
            if ((int) $baris->sum('nominal') < $pakai) {
                throw new \RuntimeException(
                    'Titipannya sudah terpakai sebagian oleh orang lain barusan. Buka ulang halamannya.'
                );
            }

            $kurang = $pakai;
            $dipakai = [];

            foreach ($baris as $titipan) {
                if ($kurang <= 0) {
                    break;
                }

                $ambil = min($kurang, (int) $titipan->nominal);
                $sisaBaris = (int) $titipan->nominal - $ambil;

                $titipan->update([
                    'terpakai_pada' => now(),
                    'terpakai_kode' => $pendaftaran->kode,
                ]);

                // Sisanya berdiri sebagai titipan baru, dengan asal yang sama:
                // yang menelusurinya nanti tetap berangkat dari kode pesanan
                // yang melahirkan uangnya, bukan dari pesanan yang memakainya.
                if ($sisaBaris > 0) {
                    SaldoPelanggan::create([
                        'whatsapp' => $titipan->whatsapp,
                        'nama' => $titipan->nama,
                        'nominal' => $sisaBaris,
                        'asal_kode' => $titipan->asal_kode,
                        'alasan' => mb_substr(
                            'Sisa titipan setelah '.RincianBiaya::rupiah($ambil).' dipakai di '.$pendaftaran->kode,
                            0,
                            191,
                        ),
                        'dicatat_oleh' => $oleh,
                    ]);
                }

                $dipakai[] = [
                    'id' => (int) $titipan->id,
                    'nominal' => $ambil,
                    'asal_kode' => (string) $titipan->asal_kode,
                ];

                $kurang -= $ambil;
            }

            $asal = collect($dipakai)->pluck('asal_kode')->unique()->implode(', ');

            $pembayaran = KonfirmasiPembayaran::create([
                'kode' => $pendaftaran->kode,
                'jenis' => 'saldo',
                'kanal' => 'saldo',
                'nominal' => $pakai,
                // Tanggalnya hari ini, karena hari inilah titipannya berpindah
                // jadi pembayaran. Tanggal uang masuk rekening ada di pesanan
                // asalnya, dan menyalinnya ke sini membuat laporan bulan ini
                // memuat baris bertanggal bulan lain.
                'tanggal_transfer' => now()->toDateString(),
                'bank_pengirim' => 'Titipan saldo',
                'atas_nama_pengirim' => $pendaftaran->nama,
                'catatan' => 'Dipakai dari titipan pesanan '.$asal.'.',
                'status' => 'diterima',
                'catatan_admin' => 'Titipan saldo dipakai oleh '.($oleh ?: 'admin')
                    .' — tidak ada uang yang berpindah rekening hari ini.',
            ]);

            $pendaftaran->refresh();

            $sisaSaldo = (int) SaldoPelanggan::query()
                ->milik($pendaftaran->whatsapp)
                ->tersedia()
                ->sum('nominal');

            /*
             | Pemiliknya DIKABARI, dan kabarnya dikirim DI DALAM transaksi
             | ini dengan sadar.
             |
             | Pertimbangannya: KirimPemberitahuan tidak pernah melempar —
             | kegagalan surat dicatatnya di log — jadi ia tidak bisa
             | menggagalkan transaksi yang sudah benar. Yang sebaliknya BISA
             | terjadi kalau dipindah ke luar: pemanggil yang lupa
             | memanggilnya, dan pemotongan uang yang tidak pernah terlihat
             | oleh orang yang uangnya. Satu-satunya hal yang ia lihat lalu
             | cuma tagihan yang angkanya lebih kecil daripada yang ia ingat.
             */
            KabarTitipan::dipakai($pendaftaran, $pakai, $sisaSaldo, $asal);

            return [
                'terpakai' => $pakai,
                'terpakai_teks' => RincianBiaya::rupiah($pakai),
                'baris' => $dipakai,
                'sisa_saldo' => $sisaSaldo,
                'sisa_saldo_teks' => RincianBiaya::rupiah($sisaSaldo),
                'pembayaran_id' => (int) $pembayaran->id,
                'tagihan' => TagihanPesanan::untuk($pendaftaran, hanyaDiterima: true),
            ];
        });
    }

    /**
     * Titipan yang bisa dipakai pemesan sebuah pendaftaran.
     *
     * Dipakai layar detail untuk MENAWARKAN tombolnya. Dikirim walau nol —
     * yang membaca perlu bisa membedakan "tidak punya titipan" dari "layarnya
     * belum tahu", dan null memaksanya menerka.
     *
     * @return array{nominal: int, nominal_teks: string, jumlah: int, bisa_dipakai: int, bisa_dipakai_teks: string}
     */
    public static function ringkas(PendaftaranOpenTrip|PenyewaanKendaraan $pendaftaran): array
    {
        $baris = SaldoPelanggan::query()
            ->milik($pendaftaran->whatsapp)
            ->tersedia()
            ->get(['id', 'nominal']);

        $nominal = (int) $baris->sum('nominal');
        $posisi = TagihanPesanan::untuk($pendaftaran, hanyaDiterima: true);

        // Yang bisa dipakai HARI INI, bukan yang dimiliki: titipan Rp 5 juta
        // pada pesanan yang sisanya Rp 800 ribu cuma bisa dipakai Rp 800 ribu,
        // dan tombol yang menawarkan angka pertama akan ditolak server.
        $bisa = $posisi === [] || $posisi['lunas'] || $pendaftaran->status === 'batal'
            ? 0
            : min($nominal, (int) $posisi['sisa']);

        return [
            'nominal' => $nominal,
            'nominal_teks' => RincianBiaya::rupiah($nominal),
            'jumlah' => $baris->count(),
            'bisa_dipakai' => $bisa,
            'bisa_dipakai_teks' => RincianBiaya::rupiah($bisa),
        ];
    }

    /**
     * Titipan milik sekumpulan nomor sekaligus — untuk DAFTAR, bukan detail.
     *
     * Kenapa bukan ringkas() yang dipanggil per baris: ringkas() menghitung
     * TagihanPesanan, dan tagihan satu pesanan menyentuh basis data sendiri.
     * Dua puluh baris berarti dua puluh kali, di layar yang paling sering
     * dibuka sepanjang hari.
     *
     * Dan angka yang dibutuhkan daftar memang BUKAN angka yang sama.
     * "Bisa dipakai hari ini" cuma ada artinya di satu pesanan tertentu;
     * yang perlu dilihat dari daftar adalah "orang ini punya titipan" —
     * pertanyaan yang jawabannya tidak bergantung pada pesanan mana pun.
     * Tombolnya tetap di halaman detail, dan di situ ringkas() yang dipakai.
     *
     * Satu kueri untuk seluruh halaman, dikelompokkan per nomor yang SUDAH
     * dinormalkan — nomor yang sama bisa ditulis "0812-3456-7890" di satu
     * pesanan dan "+6281234567890" di pesanan berikutnya.
     *
     * @param  iterable<int, string|null>  $nomor
     * @return array<string, array{nominal: int, nominal_teks: string, jumlah: int, minta_kembali: bool}>
     */
    public static function perNomor(iterable $nomor): array
    {
        $kunci = collect($nomor)
            ->map(fn ($satu) => NomorTelepon::angka((string) $satu))
            ->filter(fn ($satu) => $satu !== '')
            ->unique()
            ->values();

        if ($kunci->isEmpty()) {
            return [];
        }

        /*
         | SATU kueri, dan di dalamnya DUA pertanyaan sekaligus: berapa yang
         | masih bisa dipakai, dan berapa yang pernah masuk.
         |
         | Jalan yang lebih jelas — satu kueri `tersedia()` untuk sisanya,
         | satu kueri lagi tanpa pagar itu untuk riwayatnya — bekerja, tapi
         | menggandakan kueri di layar yang paling sering dibuka sepanjang
         | hari. `tersedia()` tidak lain dari beberapa kolom yang null, jadi
         | pagarnya bisa pindah ke dalam CASE WHEN tanpa kehilangan apa pun.
         |
         | DAN DI SITULAH HARGANYA, yang sudah ditagih sekali: ini SALINAN
         | KEDUA dari aturan "titipan yang masih bisa dipakai". Begitu tabelnya
         | mendapat akhir baru, scope-nya diperbarui dan baris ini tidak —
         | lalu layar yang paling sering dibuka melaporkan uang yang sudah
         | tidak ada. Persis itu yang terjadi pada pelimpahan 30 Des 2026:
         | titipan Joko yang sudah berdiri sebagai titipan Biwi tetap
         | dihitung sebagai milik Joko di sini, jadi lencana di daftar
         | pesanan menjanjikan uang yang sudah berpindah.
         |
         | Karena itu daftar kolomnya DITURUNKAN dari satu tempat —
         | SaldoPelanggan::KOLOM_AKHIR — bukan diketik ulang. Menambah akhir
         | kelima nanti cukup menambahnya di sana.
         |
         | CASE WHEN, bukan fungsi kondisional milik salah satu mesin: bentuk
         | ini dimengerti MySQL (pengembangan) maupun SQLite (uji).
         |
         | Alias berawalan `jml_` BUKAN selera penamaan: model punya accessor
         | `terpakai` dan `dikembalikan` yang mengembalikan BOOLEAN, dan alias
         | senama akan dibaca lewat accessor itu — `(int) false` adalah 0.
         */
        $tersedia = SaldoPelanggan::sqlTersedia();

        return SaldoPelanggan::query()
            ->whereIn('whatsapp', $kunci->all())
            ->selectRaw('whatsapp,'
                ." SUM(CASE WHEN $tersedia THEN nominal ELSE 0 END) as jml_sisa,"
                ." SUM(CASE WHEN $tersedia THEN 1 ELSE 0 END) as jml_baris,"
                // MAX, bukan SUM: satu baris yang dijanjikan kembali sudah
                // cukup untuk membuat seluruh titipan orang ini tidak boleh
                // ditawarkan sebagai "pakai saja" tanpa bertanya dulu.
                ." MAX(CASE WHEN $tersedia AND minta_kembali = 1 THEN 1 ELSE 0 END) as jml_janji,"
                .' SUM(nominal) as jml_pernah,'
                .' SUM(CASE WHEN terpakai_pada IS NOT NULL THEN nominal ELSE 0 END) as jml_terpakai,'
                .' SUM(CASE WHEN dikembalikan_pada IS NOT NULL THEN nominal ELSE 0 END) as jml_dikembalikan,'
                // Dilimpahkan BUKAN terpakai dan BUKAN dikembalikan: uangnya
                // tidak jadi pembayaran pesanan siapa pun dan tidak keluar
                // rekening — ia berdiri sebagai titipan orang lain. Tanpa
                // kolom ini "pernah masuk" tidak sama dengan jumlah ketiga
                // akhirnya, dan selisihnya terbaca sebagai uang yang hilang.
                .' SUM(CASE WHEN dilimpahkan_pada IS NOT NULL THEN nominal ELSE 0 END) as jml_dilimpahkan')
            ->groupBy('whatsapp')
            ->get()
            ->mapWithKeys(fn ($baris) => [
                (string) $baris->whatsapp => [
                    /*
                     | Nomor dalam bentuk yang SUDAH dinormalkan, dikirim apa
                     | adanya ke layar.
                     |
                     | Pesanan menyimpan nomor seperti yang diketik orangnya —
                     | `0812-3456-789` benar-benar ada di basis data —
                     | sedangkan titipan menormalkannya. Selama ini bedanya
                     | tidak kelihatan karena pencocokannya terjadi di sini.
                     | Begitu LAYAR ikut mengelompokkan pesanan per pemesan
                     | (lencana "satu titipan untuk N pesanannya"), ia butuh
                     | kunci yang sama — dan menormalkan ulang di layar berarti
                     | dua tempat yang mengeja satu aturan dan bisa menyimpang.
                     */
                    'kunci' => (string) $baris->whatsapp,
                    'nominal' => (int) $baris->jml_sisa,
                    'nominal_teks' => RincianBiaya::rupiah((int) $baris->jml_sisa),
                    'jumlah' => (int) $baris->jml_baris,
                    'minta_kembali' => (bool) $baris->jml_janji,

                    /*
                     | Riwayatnya, dikirim SELALU — termasuk saat sama dengan
                     | sisanya. Layar yang menerima kunci kosong tidak bisa
                     | membedakan "belum pernah ada yang keluar" dari "belum
                     | sempat dihitung", dan ia akan menerka ke arah nol:
                     | tebakan yang persis ingin dihindari.
                     */
                    'pernah' => (int) $baris->jml_pernah,
                    'pernah_teks' => RincianBiaya::rupiah((int) $baris->jml_pernah),
                    'terpakai' => (int) $baris->jml_terpakai,
                    'terpakai_teks' => RincianBiaya::rupiah((int) $baris->jml_terpakai),
                    'dikembalikan' => (int) $baris->jml_dikembalikan,
                    'dikembalikan_teks' => RincianBiaya::rupiah((int) $baris->jml_dikembalikan),
                    'dilimpahkan' => (int) $baris->jml_dilimpahkan,
                    'dilimpahkan_teks' => RincianBiaya::rupiah((int) $baris->jml_dilimpahkan),
                ],
            ])
            ->all();
    }

    /**
     * Menempelkan titipan ke baris-baris daftar yang sudah jadi larik.
     *
     * Ditempelkan SELALU, termasuk saat nol. Baris tanpa kunci `titipan`
     * tidak bisa dibedakan oleh layar dari baris yang belum sempat dihitung,
     * dan layar yang menerka akan menerka ke arah "tidak ada" — yaitu
     * jawaban yang persis ingin dihindari seluruh fitur ini.
     *
     * @param  array<int, array<string, mixed>>  $baris
     * @return array<int, array<string, mixed>>
     */
    public static function tempel(array $baris): array
    {
        $peta = self::perNomor(array_column($baris, 'whatsapp'));

        return array_map(function (array $satu) use ($peta) {
            $kunci = NomorTelepon::angka((string) ($satu['whatsapp'] ?? ''));

            $satu['titipan'] = $peta[$kunci] ?? [
                'kunci' => $kunci,
                'nominal' => 0, 'nominal_teks' => RincianBiaya::rupiah(0),
                'jumlah' => 0, 'minta_kembali' => false,
                // Bentuknya SAMA PERSIS dengan yang berisi, termasuk kunci
                // riwayatnya. Bentuk nol yang kuncinya lebih sedikit memaksa
                // tiap pembacanya memagari dua kali, dan yang lupa memagari
                // baru ketahuan pada baris yang kebetulan nol.
                'pernah' => 0, 'pernah_teks' => RincianBiaya::rupiah(0),
                'terpakai' => 0, 'terpakai_teks' => RincianBiaya::rupiah(0),
                'dikembalikan' => 0, 'dikembalikan_teks' => RincianBiaya::rupiah(0),
            ];

            return $satu;
        }, $baris);
    }
}
