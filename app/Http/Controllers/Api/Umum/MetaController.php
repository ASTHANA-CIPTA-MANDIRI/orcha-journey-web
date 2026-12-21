<?php

namespace App\Http\Controllers\Api\Umum;

use App\Http\Controllers\Api\ApiController;
use App\Models\Blog\KategoriArtikel;
use App\Models\Etalase\DaerahTambahan;
use App\Models\Etalase\KatalogDestinasi;
use App\Models\Etalase\ProvinsiTambahan;
use App\Models\Etalase\WilayahTambahan;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Rab\Rab;
use App\Support\Pemeriksaan;
use App\Support\Rab\HitungRab;
use App\Support\SewaKendaraan\KatalogKendaraan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Keterangan sistem: sapaan pembuka, susunan menu, dan daftar pilihan.
 *
 * Tujuannya supaya Phoenix tidak menyalin-tempel daftar status atau kategori.
 * Sekali diubah di config/orcha.php, dashboard Phoenix ikut berubah.
 */
class MetaController extends ApiController
{
    /**
     * Uji sambungan sekaligus penanda bahwa kunci API-nya benar. Dipakai tombol
     * "Ganti ke Orcha" untuk memastikan sisi sana hidup sebelum berpindah.
     */
    public function ping(Request $request): JsonResponse
    {
        return response()->json([
            'data' => [
                'aplikasi' => 'Orcha Journey',
                'versi_api' => 'v1',
                'waktu' => now()->toIso8601String(),
                'admin_pemanggil' => $request->attributes->get('admin_pemanggil'),
            ],
        ]);
    }

    /**
     * Susunan menu sisi Orcha. `jalur` sengaja relatif — Phoenix yang memberi
     * awalan, misalnya /admin/orcha/pendaftaran.
     */
    public function menu(): JsonResponse
    {
        return response()->json([
            'data' => [
                ['jalur' => 'dashboard', 'label' => 'Dashboard Orcha', 'ikon' => 'home'],
                ['jalur' => 'pendaftaran', 'label' => 'Pendaftaran Open Trip', 'ikon' => 'clipboard-document-list'],
                ['jalur' => 'penyewaan', 'label' => 'Sewa Masuk', 'ikon' => 'truck'],
                ['jalur' => 'pembayaran', 'label' => 'Bukti Pembayaran', 'ikon' => 'banknotes'],
                ['jalur' => 'pembatalan', 'label' => 'Pembatalan', 'ikon' => 'x-circle'],
                ['jalur' => 'pesan', 'label' => 'Pesan Kontak', 'ikon' => 'inbox'],
                ['jalur' => 'paket-wisata', 'label' => 'Paket Wisata', 'ikon' => 'map'],
                ['jalur' => 'keuntungan', 'label' => 'Keuntungan Paket', 'ikon' => 'chart-bar'],
                ['jalur' => 'kendaraan', 'label' => 'Armada', 'ikon' => 'truck'],
                ['jalur' => 'destinasi', 'label' => 'Destinasi Populer', 'ikon' => 'map-pin'],
                ['jalur' => 'testimoni', 'label' => 'Testimoni', 'ikon' => 'chat-bubble-left-right'],
                ['jalur' => 'partner', 'label' => 'Partner', 'ikon' => 'building-office-2'],
            ],
        ]);
    }

    /**
     * Daftar pilihan untuk isian dropdown di Phoenix.
     */
    public function rujukan(): JsonResponse
    {
        /*
         | RAB per paket, diambil SEKALI untuk seluruh daftar.
         |
         | Dipakai layar "Daftarkan Rombongan" di lemon untuk menjawab satu
         | pertanyaan sebelum rombongan dimasukkan: paket ini punya RAB atau
         | tidak, dan RAB-nya sudah disetujui atau belum. Tanpa jawabannya,
         | rombongan bisa masuk ke paket yang angkanya belum pernah disepakati
         | siapa pun — dan laporan keuntungannya lahir dari angka ketikan.
         |
         | keyBy menyimpan yang TERAKHIR, dan urutannya naik, jadi yang
         | tersimpan adalah RAB terbaru milik paket itu. Satu paket memang
         | bisa ditunjuk lebih dari satu RAB — salinan penawaran yang dibuat
         | ulang meninggalkan yang lama apa adanya.
         */
        /*
         | Baris diambil UTUH, tanpa daftar kolom — dan itu bukan kelalaian.
         |
         | HitungRab membaca harga_nego, margin_jenis, margin_nilai,
         | pembulatan, dan harga_dasar. Memilih kolom di sini pernah
         | memulangkan harga yang SALAH tanpa satu pun galat: kolom yang
         | tidak ikut terambil terbaca null, dan RAB nego Rp 395.000 tampil
         | Rp 406.250 dengan untung Rp 0. Jebakan yang sama sudah menggigit
         | di rabCocok() dan di siapPendaftaran().
         |
         | Relasinya ikut karena ringkas() menjumlah baris biayanya.
         */
        $rabPaket = Rab::query()
            ->whereNotNull('travel_package_id')
            ->with('biaya.master', 'itinerary', 'pemasukan')
            ->orderBy('id')
            ->get()
            ->keyBy('travel_package_id');

        return response()->json([
            'data' => [
                'status_pendaftaran' => config('orcha.status_pendaftaran'),
                'status_penyewaan' => config('orcha.status_penyewaan'),
                'status_pembatalan' => config('orcha.status_pembatalan'),
                'status_pembayaran' => config('orcha.status_pembayaran'),
                'jenis_pembayaran' => config('orcha.jenis_pembayaran'),
                /*
                 | Dipakai layar "Bantu Bayar" di lemon: admin memilih channel
                 | lalu Orcha membuatkan halaman DOKU yang terkunci ke channel
                 | itu. Dikirim dari sini — bukan ditulis ulang di lemon —
                 | supaya daftarnya satu, dan supaya lemon tahu kapan harus
                 | MENYEMBUNYIKAN tombolnya: saat DOKU memang belum dinyalakan
                 | di server ini, menawarkan tombol yang pasti gagal lebih
                 | buruk daripada tidak menawarkannya sama sekali.
                 */
                'doku' => [
                    'aktif' => (bool) config('doku.aktif'),
                    'metode' => config('doku.pilihan_metode'),
                ],
                'kategori_paket' => config('orcha.kategori_paket'),
                // Dipakai pemilih kategori di layar Blog pada lemon, supaya
                // daftarnya tidak disalin-tempel ke sana.
                'kategori_artikel' => KategoriArtikel::daftar(),
                'jenis_kendaraan' => config('orcha.jenis_kendaraan'),
                // Merek & model untuk dropdown formulir armada, digabung dengan
                // yang sudah dipakai armada sendiri supaya unit lama tidak
                // kehilangan mereknya saat disunting.
                'katalog_kendaraan' => KatalogKendaraan::pilihan(),
                // Entri tambahan admin, beserta id-nya: hanya inilah yang boleh
                // dihapus dari daftar pilihan di lemon.
                'katalog_kustom' => KatalogKendaraan::kustom(),
                // Rincian per model: mengisi kapasitas, jenis, dan cc secara
                // otomatis saat model dipilih, serta daftar pilihan tipenya.
                'kapasitas_kendaraan' => KatalogKendaraan::kapasitas(),
                'jenis_per_model' => KatalogKendaraan::jenis(),
                'cc_per_model' => KatalogKendaraan::mesin(),
                'varian_per_model' => KatalogKendaraan::varian(),
                'lepas_kunci_per_model' => KatalogKendaraan::lepasKunci(),
                // Pos biaya perjalanan: urutan dan labelnya menentukan isian di
                // formulir armada lemon. Tanpa kunci ini daftarnya kosong dan
                // isiannya tidak ter-render sama sekali.
                'pos_operasional' => config('orcha.pos_operasional'),
                'satuan_sewa' => config('orcha.satuan_sewa'),
                'keperluan_kontak' => config('orcha.keperluan_kontak'),
                'alasan_pembatalan' => config('orcha.alasan_pembatalan'),
                'alasan_pembatalan_sewa' => config('orcha.alasan_pembatalan_sewa'),
                'wilayah' => WilayahTambahan::gabungan(),
                'wilayah_kustom' => WilayahTambahan::kustom(),
                // Provinsi beserta wilayahnya: admin cukup memilih provinsi,
                // dan wilayah penyaring di halaman publik terisi sendiri.
                // Dikirim dari sini supaya daftarnya satu — bukan disalin ke
                // lemon lalu berbeda diam-diam saat provinsi baru dimekarkan.
                'provinsi_wilayah' => ProvinsiTambahan::gabungan(),
                // Hanya entri tambahan yang boleh dihapus dari daftar pilihan;
                // yang bawaan ikut versi kode.
                'provinsi_kustom' => ProvinsiTambahan::kustom(),
                // Nama destinasi yang sering diminta beserta provinsinya: sekali
                // dipilih, nama dan provinsi terisi — dan wilayah ikut, karena
                // provinsi yang menentukannya.
                // Daerah menyusut mengikuti provinsi, sama seperti provinsi
                // menyusut mengikuti wilayah.
                'katalog_daerah' => DaerahTambahan::gabungan(),
                'katalog_daerah_kustom' => DaerahTambahan::kustom(),
                'katalog_destinasi' => KatalogDestinasi::gabungan(),
                'katalog_destinasi_kustom' => KatalogDestinasi::kustom(),
                'pembayaran' => config('orcha.pembayaran'),
                'fasilitas_umum' => config('orcha.fasilitas_umum'),
                'status_paket' => config('orcha.status_paket'),
                // Daftar paket untuk pemilih saringan di lemon. Dikirim lewat
                // rujukan — yang sudah disimpan sebentar di sisi sana — bukan
                // lewat panggilan sendiri tiap kali halaman digambar.
                'paket_wisata' => TravelPackage::query()
                    /*
                     | Yang sudah BERAKHIR tidak ikut.
                     |
                     | Pemilih "Keberangkatan" di lemon tumbuh jadi daftar
                     | belasan baris yang separuhnya trip tahun lalu — dan
                     | paket yang sudah lewat tidak bisa lagi jadi tujuan
                     | perpindahan maupun wadah pendaftaran baru, jadi
                     | menawarkannya cuma memperpanjang daftar yang harus
                     | dibaca setiap kali.
                     |
                     | Aturannya BUKAN diketik ulang di sini: scopeStatusTayang()
                     | yang sama dipakai saringan daftar paket admin, dan dua
                     | tempat yang memutuskan "berakhir" dengan caranya sendiri
                     | pasti berbeda jawabannya suatu hari.
                     |
                     | Yang TIDAK ikut dibuang: paket draf, arsip, dan
                     | terjadwal — ketiganya bukan "berakhir", dan yang draf
                     | justru sedang disiapkan.
                     |
                     | SYARAT KEDUA, dan tanpanya perubahan ini menghapus
                     | paket yang masih berjualan: scopeStatusTayang('berakhir')
                     | memutuskan HANYA dari kolom tanggal_berangkat milik
                     | paket — kolom peninggalan yang pada paket berombongan
                     | banyak menunjuk tanggal TERAWAL, termasuk yang sudah
                     | lewat. scopeTayang() tidak begitu: ia melihat
                     | keberangkatannya. Jadi sebuah paket bisa berstatus
                     | "berakhir" sekaligus masih tayang di katalog — persis
                     | keadaan paket 7 di produksi yang dicatat di scopeTayang().
                     | Selama kedua aturan itu belum disatukan, syarat kedua di
                     | sini yang menahannya: yang masih punya rombongan
                     | bertanggal hari ini atau sesudahnya TIDAK dibuang.
                     |
                     | Rombongan yang DITUTUP ikut menahan — sengaja. Ditutup
                     | berarti penjualannya dihentikan, bukan harinya lewat,
                     | dan pendaftarnya masih ada.
                     |
                     | Akibat yang disadari: pendaftaran milik paket yang
                     | sudah berakhir tidak bisa lagi disaring lewat pemilih
                     | ini. Mereka tetap terlihat di tab "Semua" dan tetap
                     | bisa dicari lewat nama atau kodenya.
                     */
                    ->whereNot(fn ($q) => $q->statusTayang('berakhir')
                        ->whereDoesntHave('keberangkatan', fn ($k) => $k
                            ->whereDate('tanggal_berangkat', '>=', today())))
                    ->with(['keberangkatan' => fn ($k) => $k->orderBy('tanggal_berangkat')])
                    ->orderBy('name')
                    /*
                     | titik_jemput IKUT TERAMBIL, bukan cuma ikut dipetakan.
                     |
                     | get([...]) yang tidak menyebut kolomnya membuat
                     | $paket->titik_jemput terbaca null — accessor-nya tetap
                     | jalan, tetap memulangkan larik, dan lariknya kosong.
                     | Tidak ada galat di mana pun; yang terjadi cuma daftar
                     | titik jemput yang selalu kosong di lemon.
                     |
                     | Hal yang sama berlaku untuk price & harga_modal, dengan
                     | akibat yang lebih mahal: harga yang terbaca null membuat
                     | borang pendaftaran rombongan di lemon menampilkan "harga
                     | paket belum disetel" pada paket yang sebenarnya berharga,
                     | dan admin lalu mengetik angkanya sendiri dari ingatan.
                     */
                    ->get(['id', 'name', 'category', 'tanggal_berangkat', 'titik_jemput', 'price', 'harga_modal'])
                    ->map(fn ($paket) => [
                        'id' => $paket->id,
                        'nama' => $paket->name,
                        'kategori' => $paket->category,
                        'tanggal_berangkat' => $paket->tanggal_berangkat?->toDateString(),

                        /*
                         | Titik jemput paket ini, SEBAGAI DAFTAR.
                         |
                         | Tersimpan satu baris teks ("Jogja, Klaten, Solo")
                         | karena itu yang enak diketik admin, tetapi yang
                         | dibutuhkan borang adalah daftarnya — supaya yang
                         | mendaftarkan rombongan memilih, bukan mengetik ulang
                         | nama titik yang sudah ada. Salah ketik satu huruf di
                         | sana membuat satu peserta tidak pernah masuk kelompok
                         | jemput mana pun, dan yang menemukannya sopir pagi itu.
                         |
                         | Kosong untuk private trip & study tour: titiknya
                         | memang dirundingkan per rombongan.
                         */
                        'titik_jemput' => $paket->titik_jemput_list,

                        /*
                         | Harga publik paket ini — yang dibaca pelanggan di
                         | website.
                         |
                         | Dikirim supaya borang "daftarkan rombongan" di lemon
                         | bisa MENYEBUTKAN angka yang akan ditagih sebelum
                         | disimpan. Tanpa itu, tiga kotak uang yang kosong
                         | adalah undangan mengetik — dan open trip yang dijual
                         | Rp 785.000 di website masuk dengan Rp 750.000 karena
                         | admin mengingat harga tahun lalu. Selisihnya
                         | ditanggung perusahaan, tiap orang, tanpa satu pun
                         | galat yang menyebutnya.
                         |
                         | NOL berarti paketnya memang belum berharga: private
                         | trip & study tour dihitung per rombongan lewat RAB,
                         | dan kolom price-nya NOT NULL jadi diisi 0. Angkanya
                         | dikirim apa adanya; yang menafsirkan nol sebagai
                         | "belum disetel" adalah lemon, di satu tempat.
                         */
                        'harga' => (int) $paket->price,
                        'harga_modal' => $paket->harga_modal !== null ? (int) $paket->harga_modal : null,

                        /*
                         | RAB di belakang paket ini, bila ada.
                         |
                         | null berarti paketnya diketik langsung di borang
                         | paket, tanpa rencana anggaran — bukan kesalahan,
                         | tetapi keadaan yang harus bisa dikatakan layar
                         | dengan terang: rombongan yang masuk ke paket
                         | seperti itu tidak akan punya angka modal yang bisa
                         | ditelusuri ke mana pun.
                         */
                        'rab' => ($r = $rabPaket[$paket->id] ?? null) ? [
                            'id' => $r->id,
                            'kode' => $r->kode,
                            'judul' => $r->judul,
                            'status' => $r->status,
                            'status_label' => $r->status_label,
                            'disetujui' => in_array($r->status, ['disetujui', 'selesai'], true),
                            /*
                             | Jenisnya ikut karena ia menentukan apakah
                             | rombongan yang masuk ke paket ini masih perlu
                             | RAB-nya sendiri.
                             |
                             | Open trip: TIDAK. RAB ini menghitung seluruh
                             | keberangkatan, dan tiap pendaftar cuma mengisi
                             | kursi di dalamnya — Keuangan Trip menjumlahkan
                             | mereka lewat travel_package_id, bukan lewat
                             | tautan satu-lawan-satu.
                             |
                             | Private trip & study tour: YA. Di sana satu RAB
                             | memang satu rombongan.
                             */
                            'jenis' => $r->jenis,
                            'jenis_label' => $r->jenis === 'open' ? 'Open Trip' : 'Private Trip',
                            'per_keberangkatan' => $r->jenis === 'open',

                            /*
                             | TIGA ANGKA UANG RAB-nya, dan ini yang membuat
                             | blok ini lebih dari sekadar penanda asal-usul.
                             |
                             | Urutan kerja yang disepakati pemilik: RAB dan
                             | itinerary disusun DULU, paketnya menyusul
                             | sebagai wadah. Maka angka yang sah untuk
                             | rombongan yang masuk ke paket ini sudah ada
                             | sejak awal di RAB-nya — dan selama lemon tidak
                             | bisa membacanya, layar Daftarkan Rombongan
                             | cuma bisa menyodorkan kotak kosong. Yang
                             | diketik di kotak kosong adalah angka dari
                             | INGATAN, dan laporan keuntungan lalu memakai
                             | angka yang tidak pernah disetujui siapa pun.
                             |
                             | Nama kuncinya sama persis dengan yang dipakai
                             | /rab/siap-pendaftaran, dan sumbernya pun sama
                             | (untuk_pendaftaran) supaya kedua jalur tidak
                             | mungkin bercerita berbeda.
                             |
                             | harga_modal di sini modal yang BERTAMBAH tiap
                             | kepala, bukan modal per kepala yang dipajang
                             | layar RAB — yang kedua sudah menanggung bagian
                             | biaya tetap, dan menjumlahkannya lagi dengan
                             | biaya_tetap berarti menghitung carter bus dua
                             | kali.
                             */
                            'angka' => ($a = HitungRab::ringkas($r)['untuk_pendaftaran']) ? [
                                'harga_jual' => (int) $a['harga_jual'],
                                'harga_modal' => (int) $a['harga_modal'],
                                'biaya_tetap' => (int) $a['biaya_tetap'],
                            ] : null,
                        ] : null,

                        /*
                         | Rombongannya ikut, bukan cuma paketnya.
                         |
                         | Saringan di lemon bernama "keberangkatan" tetapi
                         | isinya paket; pada paket yang dijual untuk tiga
                         | tanggal, ketiga rombongan tersaring menjadi satu dan
                         | admin tidak bisa memisahkan siapa ikut yang mana —
                         | padahal manifes tour leader dibentuk dari daftar
                         | yang sedang tampil.
                         |
                         | Yang sudah DITUTUP tetap dikirim: pendaftarnya masih
                         | ada, dan daftar yang tidak bisa menyaring mereka
                         | sama saja dengan tidak ada.
                         |
                         | Yang sudah LEWAT tanggalnya lain perkara, dan itu
                         | perbedaan yang disengaja: "ditutup" berarti
                         | penjualannya dihentikan untuk rombongan yang MASIH
                         | akan berangkat — ia tetap dikirim. "Lewat" berarti
                         | harinya sudah terjadi; ia tidak bisa lagi jadi
                         | tujuan perpindahan maupun tanggal pendaftaran baru,
                         | dan di pemilih ia cuma memperpanjang daftar.
                         */
                        'keberangkatan' => $paket->keberangkatan
                            ->filter(fn ($k) => $k->tanggal_berangkat === null
                                || $k->tanggal_berangkat->gte(today()))
                            ->values()
                            ->map(fn ($k) => [
                                'id' => $k->id,
                                'rentang_tanggal' => $k->rentang_tanggal,
                                'tanggal_berangkat' => $k->tanggal_berangkat?->toDateString(),
                                'aktif' => (bool) $k->aktif,
                                'penuh' => $k->penuh,
                                'sisa_kursi' => $k->sisa_kursi,

                                /*
                             | Harga TANGGAL INI, yang menang atas harga paket.
                             |
                             | Akhir pekan dan musim ramai dijual lebih mahal
                             | lewat kolom harga di keberangkatan, dan itulah
                             | yang benar-benar dibekukan ke pendaftaran. Lemon
                             | yang cuma tahu harga paket akan menyebut angka
                             | yang berbeda dari yang ditagih — persis jenis
                             | kesalahan yang paling sulit ditemukan, karena
                             | kedua angkanya sama-sama "harga paket itu".
                             |
                             | Dihitung dari $paket yang sudah ada di tangan,
                             | bukan lewat $k->paket: aksesor harga_dipakai
                             | menembak satu kueri per tanggal, dan paket yang
                             | menjual dua belas tanggal membayar dua belas
                             | kueri untuk angka yang sudah dimiliki.
                             */
                                'harga' => (int) ($k->price ?? $paket->price),
                                'harga_modal' => ($k->harga_modal ?? $paket->harga_modal) !== null
                                    ? (int) ($k->harga_modal ?? $paket->harga_modal)
                                    : null,
                            ])->values()->all(),
                    ])
                    ->all(),
                'status_tayang' => config('orcha.status_tayang'),
                /*
                 | Dipakai formulir armada dan lembar serah terima di lemon:
                 | daftar bagian yang diperiksa dan pilihan kondisinya harus
                 | sama persis di kedua sisi, kalau tidak perbandingannya tidak
                 | berarti.
                 |
                 | Dikirim dalam dua bentuk yang berbeda gunanya:
                 |
                 |   pemeriksaan_kendaraan — SELURUH bagian yang pernah ada,
                 |     termasuk yang sudah dinonaktifkan. Untuk MEMBACA nama
                 |     bagian di lembar serah terima lama.
                 |   pemeriksaan_per_jenis — yang DIISI, dipilah per jenis unit.
                 |     Formulir memakai ini.
                 */
                'pemeriksaan_kendaraan' => Pemeriksaan::label(),
                'pemeriksaan_per_jenis' => Pemeriksaan::perJenis(),
                'kondisi_pemeriksaan' => config('orcha.kondisi_pemeriksaan'),
                'biaya_kerusakan' => Pemeriksaan::tarif(),
                'denda_sewa' => config('orcha.denda_sewa'),
            ],
        ]);
    }
}
