<?php

namespace App\Http\Controllers\Api\SewaKendaraan;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\SewaKendaraan\PenyewaanResource;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\PenawaranSewa;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Support\BarisPembayaran;
use App\Support\BerkasKwitansi;
use App\Support\GambarWebp;
use App\Support\KelebihanBayar;
use App\Support\KirimPemberitahuan;
use App\Support\NomorTelepon;
use App\Support\NotaSewa;
use App\Support\PakaiSaldo;
use App\Support\Pemeriksaan;
use App\Support\SalinanPelanggan;
use App\Support\SewaKendaraan\KeuntunganSewa;
use App\Support\SuratTagihan;
use App\Support\TagihanDokuHidup;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class PenyewaanController extends ApiController
{
    /**
     * Mencatat penyewaan yang disepakati di luar situs — lewat telepon,
     * WhatsApp, atau tamu yang datang langsung.
     *
     * Sebelum ini penyewaan HANYA bisa lahir dari borang publik, sehingga
     * admin yang menerima pesanan lewat telepon harus mengisikan borang itu
     * atas nama pelanggannya. Akibatnya pesanan tercatat dengan alamat IP
     * kantor, kena pembatas laju yang sama dengan pengunjung umum, dan
     * pelanggan menerima surel pemesanan yang tidak pernah ia minta.
     *
     * Yang TIDAK diulang dari borang publik, dan alasannya:
     *
     *   - Pembatas laju per IP. Di sini seluruh kantor memakai satu IP;
     *     lima pesanan telepon berturut-turut akan memblokir yang keenam.
     *     Penjaganya sudah kunci API, dan tiap tindakan tercatat di jejak.
     *   - Surel kwitansi otomatis. Pelanggan telepon belum tentu punya surel,
     *     dan admin biasanya ingin memeriksa dulu sebelum mengirim apa pun.
     *     Kwitansinya tetap bisa diunduh dari halaman detailnya.
     *   - Status selalu 'baru' di borang publik. Admin boleh langsung
     *     menandai 'dikonfirmasi' atau 'dp_masuk', karena kesepakatan dan
     *     uangnya memang sudah terjadi sebelum barisnya dibuat.
     *
     * Yang SAMA PERSIS, dan sengaja dipanggil dari model yang sama alih-alih
     * disalin: tenggat pengembalian (hitungSelesai), estimasi biaya, modal,
     * dan kedua perinciannya. Menyalinnya ke sini berarti dua rumus harga
     * sejajar yang suatu saat berbeda jawabannya — dan yang pertama ketahuan
     * biasanya keuntungan yang tidak pernah cocok.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'car_id' => ['required', 'integer', 'exists:cars,id'],
            'nama' => ['required', 'string', 'min:3', 'max:120'],
            'whatsapp' => ['required', 'string', 'max:25', fn ($a, $nilai, $gagal) => NomorTelepon::sah($nilai)
                ? null
                : $gagal('Nomor WhatsApp belum benar. Contoh: 0812-3456-7890.')],
            'email' => ['nullable', 'email', 'max:150'],
            'transmisi' => ['required', 'in:Manual,Matic'],
            'satuan' => ['required', 'in:'.implode(',', array_keys(config('orcha.satuan_sewa')))],
            'durasi' => ['required', 'integer', 'min:1', 'max:'.$this->maksDurasi($request->input('satuan'))],
            'tanggal_mulai' => ['required', 'date'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'dengan_sopir' => ['required', 'boolean'],
            'luar_kota' => ['required', 'boolean'],
            'lokasi_antar' => ['required', 'string', 'min:4', 'max:191'],
            'lokasi_kembali' => ['nullable', 'string', 'min:4', 'max:191'],
            /*
             | Wajib pada sewa BERSOPIR, sama seperti borang publik.
             |
             | Sewa bersopir tanpa tujuan adalah perintah jalan tanpa alamat:
             | lembar serah terima dan sopirnya sama-sama tidak tahu ke mana.
             | Lepas kunci tetap nullable — penyewa membawa unitnya ke mana
             | pun ia perlu, dan menanyakannya cuma menambah isian tanpa guna.
             */
            'tujuan' => [
                Rule::requiredIf(fn () => (bool) $request->boolean('dengan_sopir')),
                'nullable', 'string', 'min:3', 'max:191',
            ],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'status' => ['nullable', 'in:'.implode(',', array_keys(config('orcha.status_penyewaan')))],
        ], [
            'tujuan.required' => 'Tujuan perjalanan wajib diisi untuk sewa bersopir.',
        ]);

        $mobil = Car::findOrFail($data['car_id']);

        /*
         | Pemeriksaan yang tidak bisa diungkapkan sebagai aturan validasi
         | biasa, karena jawabannya bergantung pada unit yang dipilih.
         |
         | Dijalankan di SINI, bukan dipercayakan ke tampilan lemon:
         | menyembunyikan pilihan di layar tidak menghalangi permintaan yang
         | dirakit tangan, dan aturan harga unit adalah keputusan yang
         | diambil di halaman armada — bukan di borang pemesanan.
         */
        if ($mobil->tarif($data['satuan']) === null) {
            return response()->json([
                'message' => 'Unit ini tidak disewakan dengan satuan '.$data['satuan'].'.',
            ], 422);
        }

        if (! in_array($data['transmisi'], $mobil->transmisi_tersedia_list, true)) {
            return response()->json([
                'message' => 'Transmisi '.$data['transmisi'].' tidak tersedia untuk unit ini.',
            ], 422);
        }

        if (! $data['dengan_sopir'] && ! $mobil->lepas_kunci) {
            return response()->json([
                'message' => $mobil->type_label.' hanya disewakan bersama sopir kami.',
            ], 422);
        }

        $denganSopir = (bool) $data['dengan_sopir'];
        $luarKota = (bool) $data['luar_kota'];
        $durasi = (int) $data['durasi'];

        // Dihitung sekali lalu DISIMPAN, tidak dihitung ulang saat dibaca:
        // mengubah aturan durasi kelak akan diam-diam menggeser tenggat
        // pesanan yang sudah berjalan, dan denda keterlambatan ikut bergeser.
        $selesai = PenyewaanKendaraan::hitungSelesai(
            $data['tanggal_mulai'], $data['jam_mulai'], $data['satuan'], $durasi
        );

        $sewa = PenyewaanKendaraan::create([
            'car_id' => $mobil->id,
            'nama_kendaraan' => $mobil->name,
            'nama' => $data['nama'],
            // Dirapikan DI SINI, satu tempat untuk semua pemanggil.
            //
            // Borang publik merapikannya sendiri sebelum menyimpan, lemon
            // tidak — jadi satu tabel berisi "0812-3456-7890" dan
            // "08123457890" untuk hal yang sama, dan pencarian nomor tidak
            // pernah menemukan separuhnya. Menambal tiap pemanggil berarti
            // menunggu pemanggil berikutnya lupa.
            'whatsapp' => NomorTelepon::rapi($data['whatsapp']),
            'email' => $data['email'] ?? null,
            'transmisi' => $data['transmisi'],
            'satuan' => $data['satuan'],
            'durasi' => $durasi,
            'tanggal_mulai' => $data['tanggal_mulai'],
            'jam_mulai' => $data['jam_mulai'],
            'tanggal_selesai' => $selesai->toDateString(),
            'jam_selesai' => $selesai->format('H:i'),
            'dengan_sopir' => $denganSopir,
            'luar_kota' => $luarKota,
            'lokasi_antar' => $data['lokasi_antar'],
            // Diisi dari titik penjemputan bila kosong, sama seperti borang
            // publik: pada sewa bersopir unitnya tidak diserahkan ke siapa
            // pun, jadi tidak ada yang mengembalikan apa-apa — tetapi
            // catatannya tetap harus utuh.
            'lokasi_kembali' => $data['lokasi_kembali'] ?? $data['lokasi_antar'],
            'tujuan' => $denganSopir ? ($data['tujuan'] ?? null) : null,
            'estimasi_biaya' => $mobil->estimasiBiaya($data['satuan'], $durasi, $denganSopir, $luarKota),
            'rincian_estimasi' => $mobil->rincianEstimasi($data['satuan'], $durasi, $denganSopir, $luarKota) ?: null,
            // Vendor dan modal disalin saat ini juga: harga vendor berubah,
            // dan pesanan yang sudah jalan tidak boleh ikut berubah untungnya.
            'vendor_id' => $mobil->milik_sendiri ? null : $mobil->vendor_id,
            'modal' => $mobil->modalEstimasi($data['satuan'], $durasi, $denganSopir, $luarKota),
            'rincian_modal' => $mobil->rincianModal($data['satuan'], $durasi, $denganSopir, $luarKota) ?: null,
            'catatan' => $data['catatan'] ?? null,
            'status' => $data['status'] ?? 'baru',
        ]);

        $this->catat($request, 'Penyewaan dicatat dari lemon', [
            'kode' => $sewa->kode,
            'unit' => $mobil->name,
            'mulai' => $sewa->tanggal_mulai?->toDateString(),
            'ke' => $sewa->status,
        ]);

        /*
         | Bentrok unit: DIBERITAHUKAN, tidak pernah diblokir.
         |
         | PenyewaanKendaraan::bentrok() sudah ada sejak lama dan lengkap,
         | tetapi sampai sekarang satu-satunya pemakainya atribut
         | perlu_dicarikan — store() tidak pernah memanggilnya. Akibatnya dua
         | pesanan untuk unit dan jam yang sama bisa masuk tanpa satu pun
         | tanda, dan yang mengetahuinya orang kedua, di pagi keberangkatan.
         |
         | Tidak diblokir, dan itu bukan kelonggaran: armada di katalog bukan
         | unit milik sendiri melainkan CONTOH. Dua pesanan pada unit yang
         | sama memang terjadi dan memang sah — yang kedua tinggal dicarikan
         | dari vendor lain. Menolaknya berarti menolak pesanan yang
         | sebenarnya bisa dilayani. Yang dibutuhkan admin bukan penghalang,
         | melainkan tahu pada saat mencatat, bukan pada hari H.
         */
        $bentrok = PenyewaanKendaraan::bentrok(
            $mobil->id, $sewa->jadwal_mulai, $sewa->jadwal_selesai, $sewa->id
        );

        $segar = $sewa->fresh();

        /*
         | Titipan penyewanya IKUT DIBALAS, dan itu baru sejak 30 Des 2026.
         |
         | PenyewaanResource tidak memuatnya — ia ditambahkan show(), jadi
         | sampai sekarang hanya halaman rincian dan Bantu Bayar yang tahu.
         | Akibatnya layar "Catat Sewa", satu-satunya layar yang menagih TEPAT
         | sesudah pesanannya tersimpan, tidak pernah menyebut bahwa penyewanya
         | punya uang menganggur di kas kami — dan admin membacakan uang muka
         | penuh di telepon yang sedang berlangsung.
         |
         | Dibalas di sini alih-alih diminta lagi lewat GET: pertanyaannya
         | lahir dari perbuatan yang baru saja selesai, dan satu perjalanan
         | jaringan tambahan di layar yang dipakai sambil menelepon adalah satu
         | jeda yang terlihat.
         */
        $balasan = ['data' => (new PenyewaanResource($segar))->resolve() + [
            'saldo_pemesan' => PakaiSaldo::ringkas($segar),
        ]];

        if ($bentrok->isNotEmpty()) {
            $balasan['peringatan'] = [
                'jenis' => 'bentrok_unit',
                'pesan' => $mobil->name.' sudah dipesan '.$bentrok->count()
                    .' pesanan lain pada jam yang bertabrakan. Unit untuk pesanan ini'
                    .' perlu dicarikan ke vendor lain.',
                'pesanan' => $this->ringkasBentrok($bentrok),
            ];

            $this->catat($request, 'Penyewaan dicatat saat unitnya sudah terpesan', [
                'kode' => $sewa->kode,
                'unit' => $mobil->name,
                'bentrok_dengan' => $bentrok->pluck('kode')->all(),
            ]);
        }

        return response()->json($balasan, 201);
    }

    /**
     * Lama sewa terbesar yang masuk akal untuk satu satuan.
     *
     * Angkanya sudah lama berdiri di config('orcha.satuan_sewa') — jam 23,
     * paket 12 jam 2, hari 30 — dan sampai hari ini TIDAK ADA satu pun yang
     * membacanya: validator di sini, di update(), dan di borang publik
     * sama-sama memakai max:30 untuk semua satuan.
     *
     * Akibatnya terukur pada armada sungguhan: rentang 23 Des 08:00 sampai
     * 24 Des 08:00 berharga Rp 350.000 bila dicatat "Per hari × 1", dan
     * Rp 1.320.000 bila dicatat "Per jam × 24" — rentang yang sama persis,
     * 3,8 kali lipat. Penyewa menelepon menyebut "24 jam" dan admin
     * mengetikkannya apa adanya; itu urutan yang wajar, bukan kelalaian.
     *
     * 23 bukan angka sembarang: di atas itu satuannya memang hari.
     */
    private function maksDurasi(mixed $satuan): int
    {
        $maks = config('orcha.satuan_sewa.'.(is_string($satuan) ? $satuan : '').'.maks');

        // Satuan yang tidak dikenal dibiarkan lewat dengan batas lama; aturan
        // in: di sebelahnya yang menolaknya, dengan pesan yang benar.
        return is_numeric($maks) ? (int) $maks : 30;
    }

    /**
     * Apakah unit ini sudah terpesan pada rentang itu — SEBELUM pesanannya
     * dibuat.
     *
     * Dipakai borang "sewa baru" di lemon supaya peringatannya muncul saat
     * admin masih memilih, bukan sesudah pesanannya terlanjur tercatat.
     * Peringatan yang datang sesudah tersimpan tetap berguna, tapi yang
     * datang sebelum itu bisa mengubah keputusan — misalnya memilih unit lain
     * yang memang bebas.
     *
     * Tidak membuat apa pun dan tidak mengubah apa pun.
     */
    public function cekBentrok(Request $request): JsonResponse
    {
        $data = $request->validate([
            'car_id' => ['required', 'integer', 'exists:cars,id'],
            'satuan' => ['required', 'in:'.implode(',', array_keys(config('orcha.satuan_sewa')))],
            'durasi' => ['required', 'integer', 'min:1', 'max:'.$this->maksDurasi($request->input('satuan'))],
            'tanggal_mulai' => ['required', 'date'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            // Dipakai saat memeriksa untuk pesanan yang SUDAH ada: tanpa ini
            // pesanan itu bentrok dengan dirinya sendiri.
            'kecuali' => ['nullable', 'integer'],

            /*
             | Dua pilihan yang mengubah HARGA, bukan jadwal.
             |
             | Opsional, dan itu disengaja: pemanggil lama yang cuma menanyakan
             | bentrok tetap berjalan apa adanya. Tanpa keduanya perkiraan
             | biayanya tetap dihitung, cuma tanpa sopir dan dalam kota —
             | persis bawaan Car::rincianEstimasi().
             */
            'dengan_sopir' => ['nullable', 'boolean'],
            'luar_kota' => ['nullable', 'boolean'],
        ]);

        $selesai = PenyewaanKendaraan::hitungSelesai(
            $data['tanggal_mulai'], $data['jam_mulai'], $data['satuan'], (int) $data['durasi']
        );

        $mulai = Carbon::parse($data['tanggal_mulai'].' '.$data['jam_mulai']);

        $bentrok = PenyewaanKendaraan::bentrok(
            (int) $data['car_id'], $mulai, $selesai, $data['kecuali'] ?? null
        );

        /*
         | Perkiraan biayanya ikut di sini, BUKAN di endpoint sendiri.
         |
         | Pemicunya sama persis — unit, satuan, durasi, tanggal, jam — jadi
         | endpoint terpisah berarti dua putaran jaringan untuk satu perubahan
         | isian, dan dua putaran yang bisa sampai dengan urutan terbalik:
         | peringatan bentrok milik pilihan baru berdampingan dengan angka
         | milik pilihan lama. Yang dilihat admin harus satu keadaan.
         |
         | Dan harganya tetap dihitung DI SINI, satu tempat dengan yang
         | menyimpannya nanti. Menghitungnya di lemon berarti dua rumus sejajar
         | untuk satu angka uang — di repo ini hal itu sudah pernah baru
         | ketahuan berbeda berbulan-bulan kemudian.
         */
        $mobil = Car::find($data['car_id']);
        $denganSopir = (bool) ($data['dengan_sopir'] ?? false);
        $luarKota = (bool) ($data['luar_kota'] ?? false);

        $rincian = $mobil
            ? $mobil->rincianEstimasi($data['satuan'], (int) $data['durasi'], $denganSopir, $luarKota)
            : [];

        return response()->json([
            'data' => [
                'bentrok' => $bentrok->isNotEmpty(),
                'jumlah' => $bentrok->count(),
                'sampai' => $selesai->format('Y-m-d H:i'),
                'pesanan' => $this->ringkasBentrok($bentrok),

                // null berarti TIDAK BISA DIPERKIRAKAN (satuan yang tidak
                // dijual unit ini), bukan nol rupiah.
                'estimasi' => $rincian === [] ? null : (int) array_sum(array_column($rincian, 'jumlah')),
                'rincian' => $rincian,
            ],
        ]);
    }

    /**
     * Ringkasan pesanan yang bertabrakan — secukupnya untuk dikenali admin.
     *
     * Nomor WhatsApp penyewa lain TIDAK ikut. Yang bertanya "kenapa unitnya
     * bentrok" perlu tahu pesanan mana, bukan nomor telepon orang lain; dan
     * layar ini bisa dibuka siapa pun yang boleh mencatat sewa.
     *
     * @param  Collection<int, PenyewaanKendaraan>  $bentrok
     * @return array<int, array<string, mixed>>
     */
    private function ringkasBentrok($bentrok): array
    {
        return $bentrok->map(fn (PenyewaanKendaraan $lain) => [
            'id' => $lain->id,
            'kode' => $lain->kode,
            'nama' => $lain->nama,
            'status' => $lain->status,
            'status_label' => $lain->status_label,
            'mulai' => $lain->jadwal_mulai?->format('Y-m-d H:i'),
            'selesai' => $lain->jadwal_selesai?->format('Y-m-d H:i'),
        ])->values()->all();
    }

    /**
     * Urutan daftar yang boleh diminta: kunci => [kolom, arah].
     *
     * Kuncinya SAMA PERSIS dengan OrchaPenyewaanList::URUT di lemon. Kunci
     * yang tidak dikenal diabaikan tanpa galat — daftarnya tetap terbit
     * dengan urutan bawaan — jadi salah ketik di salah satu sisi menghasilkan
     * daftar yang urutannya tidak berubah sama sekali, tanpa satu pun tanda
     * bahwa pilihannya tidak sampai. Kalau menambah satu di sini, tambahkan
     * juga di sana.
     *
     * Denda TIDAK ada di daftar ini: totalnya dihitung PHP dari tiga kolom
     * denda beserta aturan keterlambatannya, dan menulis ulang hitungan itu
     * sebagai SQL hanya supaya bisa diurut berarti dua hitungan untuk satu
     * angka uang — yang cepat atau lambat berbeda jawabannya.
     */
    private const URUT = [
        'terbaru' => ['id', 'desc'],
        'terlama' => ['id', 'asc'],
        'pakai_dekat' => ['tanggal_mulai', 'asc'],
        'pakai_jauh' => ['tanggal_mulai', 'desc'],
        'nama' => ['nama', 'asc'],
        'nama_z' => ['nama', 'desc'],
        'tagihan_besar' => ['estimasi_biaya', 'desc'],
        'tagihan_kecil' => ['estimasi_biaya', 'asc'],
    ];

    public function index(Request $request): JsonResponse
    {
        $daftar = PenyewaanKendaraan::query()
            /*
             | Penawaran ikut dimuat di daftar juga.
             |
             | Bukan untuk ditampilkan per baris, melainkan karena
             | PenyewaanResource menyentuh $this->penawaran tanpa syarat — dan
             | tanpa eager load itu artinya satu kueri per baris daftar, diam
             | diam, pada halaman yang memuat sepuluh pesanan.
             */
            ->with('penawaran.vendor')
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('nama', 'like', "%{$cari}%")
                    ->orWhere('kode', 'like', "%{$cari}%")
                    ->orWhere('whatsapp', 'like', "%{$cari}%")
                    ->orWhere('nama_kendaraan', 'like', "%{$cari}%")
            ))
            ->when($request->string('status')->toString(), fn ($q, $status) => $q->where('status', $status))

            /*
             | Saringan "belum kembali": unit yang sudah lewat tenggat dan
             | belum dicatat pulang.
             |
             | Disaring lewat DAFTAR ID, bukan where() biasa — `terlambat`
             | adalah aksesor yang menghitung dari tenggat, bukan kolom, jadi
             | tidak ada yang bisa dibandingkan di SQL. Daftar idnya dirakit
             | dari himpunan yang sudah dibatasi status, jadi jumlahnya kecil;
             | penomoran halamannya tetap dikerjakan basis data.
             */
            ->when($request->boolean('telat'), fn ($q) => $q->whereIn('id', $this->idTerlambat()))

            /*
             | Saringan "belum ada vendor": pesanan yang unitnya belum
             | dicarikan ke siapa pun.
             |
             | Inilah satu-satunya langkah di alur sewa yang sepenuhnya di
             | luar kendali kita — vendor bisa menjawab tidak ada unit — dan
             | sampai sekarang ia tidak terekam di mana pun. Yang sudah
             | selesai dan yang batal tidak ikut: unitnya tidak perlu
             | dicarikan lagi.
             |
             | Unit milik sendiri juga tidak ikut, karena memang tidak punya
             | vendor. Tanpa pengecualian itu daftar ini akan terus menagih
             | admin mengisi vendor untuk unit yang tidak akan pernah punya.
             */
            ->when($request->boolean('tanpa_vendor'), fn ($q) => $q
                ->whereNull('vendor_id')
                ->whereNotIn('status', ['selesai', 'batal'])
                ->whereHas('kendaraan', fn ($k) => $k->where('milik_sendiri', false)))

            /*
             | Saringan rentang pemakaian: sewa yang BERSINGGUNGAN dengan
             | rentang yang diminta, bukan yang MULAI di dalamnya.
             |
             | Bedanya menentukan, dan ke arah yang merugikan: sewa lima hari
             | yang berangkat tanggal 28 masih berjalan sepanjang minggu
             | berikutnya. Disaring menurut tanggal mulai saja, ia hilang dari
             | daftar "minggu ini" — padahal unitnya memang sedang di luar
             | minggu ini, dan itu justru pertanyaan yang sedang ditanyakan.
             |
             | Kedua batas berdiri sendiri-sendiri: admin yang cuma mengisi
             | "dari" berarti "sejak tanggal itu, sampai kapan pun".
             |
             | tanggal_selesai NULL dibaca sebagai BELUM BERAKHIR, bukan
             | sebagai tidak bersinggungan — sewa yang tanggal kembalinya
             | belum diisi adalah justru yang unitnya masih di luar.
             */
            ->when($request->date('dari'), fn ($q, $dari) => $q
                ->where(fn ($sub) => $sub
                    ->whereNull('tanggal_selesai')
                    ->orWhereDate('tanggal_selesai', '>=', $dari)))
            ->when($request->date('sampai'), fn ($q, $sampai) => $q
                ->whereDate('tanggal_mulai', '<=', $sampai))

            /*
             | Urutan yang dipilih admin. Kunci yang tidak dikenal jatuh ke
             | bawaannya di bawah, tanpa galat.
             |
             | NULL didorong ke belakang: pesanan lama tanpa tanggal mulai
             | yang menumpuk di puncak "paling dekat dipakai" membuat
             | daftarnya terbaca seperti salah urut.
             */
            ->when(
                array_key_exists($request->string('urut')->toString(), self::URUT),
                function ($q) use ($request) {
                    [$kolom, $arah] = self::URUT[$request->string('urut')->toString()];

                    return $q->orderByRaw("{$kolom} IS NULL")->orderBy($kolom, $arah);
                },
            )

            // Menyusul urutan pilihan, jadi ia pemutus seri — bukan penentu
            // utama. Tanpa urutan pilihan, inilah yang berlaku.
            ->latest('id')
            ->paginate($this->perHalaman($request));

        return $this->halamanDipeta(
            $daftar,
            // Titipan pemesan ikut ke daftar, sama seperti pendaftaran trip.
            // Satu kueri untuk seluruh halaman; lihat PakaiSaldo::perNomor().
            // Kelebihan bayar yang belum tercatat ikut juga, sama seperti
            // pendaftaran trip: dua daftar, satu perlakuan.
            fn () => KelebihanBayar::tempel(
                PakaiSaldo::tempel(
                    PenyewaanResource::collection($daftar->getCollection())->resolve(),
                ),
                $daftar->getCollection(),
            ),
            array_filter([
                'jumlah_tab' => $this->jumlahTab($request),
                'rentang' => $this->ringkasanRentang($request),
            ], fn ($nilai) => $nilai !== null),
        );
    }

    /**
     * Ringkasan satu rentang pemakaian: berapa pesanan, berapa uangnya.
     *
     * Hanya ikut saat daftar DISARING per rentang tanggal. Di luar itu
     * angkanya tidak menjawab apa pun — menjumlahkan seluruh sewa yang pernah
     * ada, dari tahun lalu sampai pesanan besok, menghasilkan satu angka besar
     * yang tidak bisa dipakai memutuskan apa pun. Patokannya sama dengan
     * ringkasanRombongan di Pendaftaran Trip, yang juga hanya terbit saat
     * daftarnya dipersempit ke satu rombongan.
     *
     * Yang dijawabnya cuma rentangnya, BUKAN daftar yang sedang tampil:
     * saringan cari dan tab sengaja tidak ikut. Pita yang angkanya berubah
     * tiap kali admin mengetik di kotak cari berhenti jadi ringkasan rentang
     * dan berubah jadi ringkasan layar — dua hal berbeda, dan yang kedua sudah
     * dijawab oleh jumlah di kepala daftar.
     *
     * Yang BATAL tidak ikut dihitung, sama seperti di Pendaftaran: pesanan
     * yang dibatalkan bukan uang, dan memasukkannya membuat minggu yang
     * banyak batalnya terbaca seperti minggu yang ramai.
     *
     * Tiga angkanya sengaja TIDAK mengulang apa pun yang sudah ada di kartu
     * tab di atas ("Belum kembali", "Belum ada vendor"). Cip jumlah & telat
     * pernah dibuang dari kepala layar ini justru karena alasan itu: dua
     * tempat untuk satu angka adalah dua angka yang suatu saat berbeda — dan
     * angka tab dihitung dari seluruh data, sedangkan yang di sini dari satu
     * rentang.
     *
     * Semuanya dihitung di basis data, bukan dengan memuat barisnya: ketiga
     * kolom denda nyata dan tidak pernah null (bawaannya 0), jadi aksesor
     * total_denda tidak perlu dipanggil satu per satu. Rentang selebar setahun
     * karena itu tetap satu kueri.
     *
     * @return array<string, mixed>|null
     */
    private function ringkasanRentang(Request $request): ?array
    {
        $dari = $request->date('dari');
        $sampai = $request->date('sampai');

        if (! $dari && ! $sampai) {
            return null;
        }

        $angka = PenyewaanKendaraan::query()
            ->where('status', '!=', 'batal')
            // Aturan singgungan yang SAMA PERSIS dengan daftarnya di atas.
            // Dua aturan sejajar yang cepat atau lambat berbeda jawabannya
            // menghasilkan pita yang menghitung baris yang tidak terlihat.
            ->when($dari, fn ($q, $d) => $q
                ->where(fn ($sub) => $sub
                    ->whereNull('tanggal_selesai')
                    ->orWhereDate('tanggal_selesai', '>=', $d)))
            ->when($sampai, fn ($q, $s) => $q->whereDate('tanggal_mulai', '<=', $s))
            ->selectRaw('COUNT(*) as pemesanan')
            ->selectRaw('COALESCE(SUM(estimasi_biaya), 0) as sewa')
            ->selectRaw('COALESCE(SUM(denda_keterlambatan + denda_kerusakan + denda_lain), 0) as denda')
            ->selectRaw('SUM(CASE WHEN modal IS NULL THEN 1 ELSE 0 END) as modal_kosong')
            ->first();

        $sewa = (int) $angka->sewa;
        $denda = (int) $angka->denda;

        return [
            'dari' => $dari?->toDateString(),
            'sampai' => $sampai?->toDateString(),
            'pemesanan' => (int) $angka->pemesanan,
            'sewa' => $sewa,
            'denda' => $denda,
            // Tagihan = sewa + denda, aturan yang sama dengan aksesor
            // total_tagihan pada modelnya. Dikirim jadi agar lemon tidak
            // menjumlahkannya sendiri dan jadi tempat kedua aturan itu hidup.
            'tagihan' => $sewa + $denda,
            // Berapa pesanan yang modalnya belum dicatat. Sebuah HITUNGAN,
            // bukan uang, dan itu disengaja: menjumlahkan untung dari sebagian
            // pesanan saja sementara tagihannya dari semuanya menghasilkan dua
            // angka yang tidak bisa dibandingkan satu sama lain.
            'modal_kosong' => (int) $angka->modal_kosong,
        ];
    }

    /**
     * Id sewa yang unitnya sudah lewat tenggat dan belum dicatat kembali.
     *
     * Yang SUDAH kembali tidak ikut, sekalipun kembalinya telat: pekerjaan
     * menagihnya sudah selesai, dan unitnya sudah bisa disewakan lagi.
     *
     * @return array<int, int>
     */
    private function idTerlambat(): array
    {
        return PenyewaanKendaraan::whereNull('dikembalikan_pada')
            ->whereNotIn('status', ['selesai', 'batal'])
            ->get()
            ->filter(fn (PenyewaanKendaraan $sewa) => $sewa->terlambat)
            ->pluck('id')
            ->all();
    }

    /**
     * Berapa sewa di tiap tab — dihitung dari SELURUH data, bukan dari halaman
     * yang sedang tampil.
     *
     * Angka di atas tab itulah yang membuatnya berguna. Tanpa angkanya, tiap
     * tab adalah tombol yang harus ditekan dulu untuk tahu apakah ada
     * pekerjaan di baliknya — dan tombol semacam itu berhenti ditekan setelah
     * dua kali kosong, termasuk pada hari ia berisi.
     *
     * Pencarian IKUT diperhitungkan, tetapi saringan status dan "belum
     * kembali" TIDAK: angka di tab harus menjawab "kalau saya pindah ke sana,
     * ada berapa", bukan memantulkan pilihan yang sedang aktif.
     *
     * @return array<string, int>
     */
    private function jumlahTab(Request $request): array
    {
        $dasar = fn () => PenyewaanKendaraan::query()
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('nama', 'like', "%{$cari}%")
                    ->orWhere('kode', 'like', "%{$cari}%")
                    ->orWhere('whatsapp', 'like', "%{$cari}%")
                    ->orWhere('nama_kendaraan', 'like', "%{$cari}%")
            ));

        $perStatus = $dasar()->selectRaw('status, COUNT(*) as jumlah')
            ->groupBy('status')->pluck('jumlah', 'status');

        /*
         | Kuncinya diambil dari config, bukan ditulis tangan. Status yang
         | ditambahkan di config lalu terlupa di sini menghasilkan tab tanpa
         | angka — dan tab yang angkanya selalu nol terbaca sebagai "tidak ada
         | pekerjaan di sana", persis kebalikan dari yang sebenarnya.
         */
        $hasil = ['semua' => (int) $perStatus->sum()];

        foreach (array_keys(config('orcha.status_penyewaan', [])) as $status) {
            $hasil[$status] = (int) ($perStatus[$status] ?? 0);
        }

        $hasil['telat'] = count($this->idTerlambat());

        // Sebagai TAB, bukan sekadar saringan tersembunyi: angkanya menjawab
        // "ada berapa unit yang belum dicarikan" tanpa perlu ditekan dulu.
        $hasil['tanpa_vendor'] = (int) $dasar()
            ->whereNull('vendor_id')
            ->whereNotIn('status', ['selesai', 'batal'])
            ->whereHas('kendaraan', fn ($k) => $k->where('milik_sendiri', false))
            ->count();

        return $hasil;
    }

    /**
     * Sewa yang menuntut tindakan admin.
     *
     * Tiga hal, dan sengaja dipisah karena beda urusannya:
     *
     *   baru  — pemesanan yang belum disentuh siapa pun. Pelanggan sudah
     *           mengirim formulir dan sedang menunggu dijawab; selama ini ia
     *           hanya ketahuan kalau admin kebetulan membuka daftarnya.
     *
     *   telat — unit yang sudah lewat tenggat DAN BELUM dicatat kembali. Yang
     *           sudah kembali tidak ikut, sekalipun kembalinya telat: pekerjaan
     *           menagihnya sudah selesai. Ini yang paling mahal dibiarkan —
     *           dendanya terus berjalan tanpa pernah ditetapkan, dan unitnya
     *           tidak bisa disewakan lagi karena di sistem masih dianggap ada
     *           di luar.
     *
     *   denda — unit SUDAH kembali, sistem punya usulan dendanya, tetapi tidak
     *           satu rupiah pun ditetapkan. Ini yang tersisa dari perkara di
     *           atas: unitnya sudah aman, tetapi uangnya belum ditagihkan dan
     *           nota yang dikirim ke penyewa masih menyebut Rp 0.
     *
     * Jalur tersendiri dan semurah mungkin: dipanggil bilah samping lemon di
     * setiap halaman admin.
     */
    public function perhatian(): JsonResponse
    {
        $baru = PenyewaanKendaraan::where('status', 'baru')->count();

        /*
         | Tenggat dan usulan denda sama-sama dihitung lewat aksesor, bukan
         | kolom, jadi penyaringannya diselesaikan di PHP. Yang ditarik hanya
         | sewa yang belum tuntas — dibatasi status, jadi jumlahnya kecil.
         */
        $belumKembali = PenyewaanKendaraan::whereNull('dikembalikan_pada')
            ->whereNotIn('status', ['selesai', 'batal'])
            ->get();

        $sudahKembali = PenyewaanKendaraan::whereNotNull('dikembalikan_pada')
            ->where('status', '!=', 'batal')
            ->get();

        return response()->json(['data' => [
            'baru' => (int) $baru,
            'telat' => $belumKembali->filter(fn (PenyewaanKendaraan $sewa) => $sewa->terlambat)->count(),
            'denda' => $sudahKembali->filter(
                fn (PenyewaanKendaraan $sewa) => $sewa->total_denda === 0
                    && ($sewa->denda_keterlambatan_usulan + $sewa->denda_kerusakan_usulan) > 0
            )->count(),
        ]]);
    }

    /**
     * Rekap pembatalan: berapa banyak, karena apa, dan dari vendor mana.
     *
     * Inilah alasan kolom alasan_pembatalan ada. Satu pembatalan selalu
     * terasa wajar sendirian — yang tidak kelihatan adalah polanya: vendor
     * yang tiga kali dalam sebulan membatalkan karena "unitnya ternyata
     * tidak ada" sedang menjual armada yang tidak ia punya, dan sampai
     * angkanya dijumlahkan, tiap kejadiannya dimaafkan satu per satu.
     *
     * Rentang BAWAANNYA 90 hari, bukan seumur hidup: pola yang dicari
     * pola yang sedang berjalan, dan vendor yang bermasalah dua tahun lalu
     * lalu berbenah tidak boleh tampak sama buruknya dengan yang sekarang.
     */
    public function rekapPembatalan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dari' => 'nullable|date',
            'sampai' => 'nullable|date|after_or_equal:dari',
        ]);

        $dari = isset($data['dari'])
            ? Carbon::parse($data['dari'])->startOfDay()
            : now()->subDays(90)->startOfDay();

        $sampai = isset($data['sampai'])
            ? Carbon::parse($data['sampai'])->endOfDay()
            : now()->endOfDay();

        $label = (array) config('orcha.alasan_pembatalan_sewa');

        $batal = PenyewaanKendaraan::with('vendor')
            ->where('status', 'batal')
            ->whereNotNull('dibatalkan_pada')
            ->whereBetween('dibatalkan_pada', [$dari, $sampai])
            ->get();

        /*
         | Pembanding, bukan cuma jumlah mentah. "Tujuh pembatalan" tidak
         | bisa dinilai tanpa tahu dari berapa pesanan — tujuh dari sepuluh
         | dan tujuh dari tiga ratus adalah dua keadaan yang berbeda, dan
         | yang dibaca admin dari angka telanjang selalu yang menakutkan.
         */
        $semua = PenyewaanKendaraan::whereBetween('created_at', [$dari, $sampai])->count();

        $perAlasan = $batal->groupBy('alasan_pembatalan')
            ->map(fn ($baris, $kunci) => [
                'alasan' => (string) $kunci,
                'label' => $label[$kunci] ?? 'Lainnya',
                'jumlah' => $baris->count(),
            ])
            ->sortByDesc('jumlah')
            ->values()
            ->all();

        /*
         | Per vendor hanya yang sebabnya memang DI PIHAK VENDOR. Penyewa
         | yang berubah rencana bukan salah vendornya, dan menghitungnya ke
         | sana membuat vendor tersibuk tampak paling buruk — ia cuma
         | kebagian pesanan terbanyak.
         */
        $sebabVendor = ['unit_tidak_ada', 'vendor_batal', 'unit_rusak'];

        $perVendor = $batal
            ->filter(fn (PenyewaanKendaraan $sewa) => $sewa->vendor_id
                && in_array($sewa->alasan_pembatalan, $sebabVendor, true))
            ->groupBy('vendor_id')
            ->map(fn ($baris) => [
                'vendor_id' => (int) $baris->first()->vendor_id,
                'nama' => $baris->first()->vendor?->nama ?? 'Vendor terhapus',
                'jumlah' => $baris->count(),
            ])
            ->sortByDesc('jumlah')
            ->values()
            ->all();

        return response()->json(['data' => [
            'dari' => $dari->toDateString(),
            'sampai' => $sampai->toDateString(),
            'jumlah_batal' => $batal->count(),
            'jumlah_pesanan' => $semua,
            'per_alasan' => $perAlasan,
            'per_vendor' => $perVendor,
        ]]);
    }

    public function show(PenyewaanKendaraan $penyewaan): JsonResponse
    {
        // Nama vendor tiap penawaran ikut dimuat di sini, bukan satu kueri per
        // baris saat resource-nya dirangkai.
        $penyewaan->load('penawaran.vendor');

        $data = (new PenyewaanResource($penyewaan))->resolve();

        /*
         | Tautan tempat penyewa mengirim bukti transfer.
         |
         | Dibuatkan di sini, bukan di lemon: yang tahu alamat situs publiknya
         | adalah aplikasi ini. Admin yang menyusun sendiri alamatnya lewat
         | tempel-menempel pernah mengirimkan alamat localhost ke pelanggan.
         |
         | Alamatnya sengaja dibiarkan terbaca — bukan dipendekkan. Yang diminta
         | di sini bukan mengunduh melainkan mengunggah bukti transfer, dan orang
         | yang diminta menyerahkan bukti pembayaran pantas melihat ke mana ia
         | dibawa sebelum mengetuk.
         */
        $data['konfirmasi_pembayaran_tautan'] = route('konfirmasi-pembayaran', [
            'kode' => $penyewaan->kode,
        ]);

        /*
         | Titipan saldo milik penyewa ini — dikirim walau nol.
         |
         | Sepadan dengan pendaftaran trip, yang sudah lebih dulu begitu.
         | Dikirim walau nol karena yang membaca perlu bisa membedakan "tidak
         | punya titipan" dari "layarnya belum tahu"; null memaksanya menerka,
         | dan tebakan yang salah di sini berarti uang pelanggan yang ada di
         | kas kami tidak pernah ditawarkan kepadanya.
         |
         | Yang menentukan bukan "ada titipan atau tidak", melainkan BERAPA
         | YANG BISA DIPAKAI hari ini: titipan Rp 5 juta pada sewa yang
         | sisanya Rp 800 ribu cuma bisa dipakai Rp 800 ribu, dan tombol yang
         | menawarkan angka pertama akan ditolak server.
         */
        $data['saldo_pemesan'] = PakaiSaldo::ringkas($penyewaan);

        /*
         | Kelebihan bayar, dikirim walau nol — dan di sewa ini BARU.
         |
         | Detail pendaftaran sudah lama memperlihatkan pitanya; detail sewa
         | tidak pernah. Uang yang masuk lebih banyak daripada tagihan sewa
         | tidak terlihat di layar mana pun: "Sisa yang harus dibayar" dijepit
         | di nol, jadi sewa yang kelebihan dua juta terbaca persis sama
         | dengan yang dibayar pas.
         */
        $data['kelebihan_bayar'] = KelebihanBayar::untuk($penyewaan);

        /*
         | Tiap bukti pembayaran satu per satu — bukan rekap per jenis.
         |
         | Diminta pemilik proyek 26 Des 2026: "saat pembayaran di bantu admin
         | maka pembayaran transfer maupun doku tetap masuk ke tabs bukti
         | pembayaran supaya ter rekap semua nya seperti pendaftaran trip".
         |
         | Datanya memang SUDAH ada sejak lama: transfer yang dicatat admin
         | lewat /penyewaan/{id}/pembayaran dan pembayaran DOKU yang masuk
         | lewat notifikasi sama-sama melahirkan baris KonfirmasiPembayaran,
         | dan daftar /pembayaran sudah memuat keduanya. Yang tidak ada
         | jalannya ke LAYAR PESANANNYA: resource penyewaan hanya mengirim
         | 'pembayaran_diterima', yang menjumlahkan per jenis.
         |
         | Bedanya menentukan saat uang dipersoalkan. "DP Rp 150.000" tidak
         | menjawab transfer yang mana, tanggal berapa, dari bank apa, dan
         | buktinya mana — dan itu justru pertanyaan yang muncul saat
         | penyewa bilang sudah membayar dua kali. Jawabannya hanya ada di
         | halaman /pembayaran, yang harus dicari sendiri dan disaring
         | sendiri.
         |
         | Dirakit BarisPembayaran: bentuknya sama persis dengan pendaftaran,
         | jadi kartunya di lemon satu partial untuk keduanya.
         |
         | Di show(), TIDAK di daftar — alasan yang sama dengan tagihan DOKU
         | di bawah: satu kueri tambahan per baris adalah dua puluh kueri
         | untuk keterangan yang tidak tampil di daftar.
         */
        $data['pembayaran'] = BarisPembayaran::untuk($penyewaan->kode);

        /*
         | Tagihan DOKU yang MASIH HIDUP, bentuknya sama persis dengan jawaban
         | POST /penyewaan/{id}/bayar-doku.
         |
         | Sampai 22 Des 2026 kunci ini hanya ada di pendaftaran trip, dan
         | sewa membayarnya mahal: tautan yang sudah jadi TIDAK TERLIHAT di
         | mana pun sesudah layarnya ditinggalkan. Yang terjadi pada hari itu
         | terekam di basis data — satu pesanan, dua baris dalam 48 detik,
         | karena panggilan pertama mati di tengah dan admin menekan lagi
         | tanpa pernah melihat bahwa yang kedua BERHASIL.
         |
         | Pemakaian ulang di MulaiPembayaranDoku memang mencegah dua VA hidup
         | sekaligus, jadi tidak ada uang yang terancam. Yang hilang
         | kepercayaannya: admin membaca "gagal" untuk pekerjaan yang sudah
         | selesai, dan menagih pelanggan lewat tautan yang ia kira belum ada.
         |
         | Dikirim di show(), TIDAK di daftar — alasan yang sama dengan
         | pendaftaran: satu kueri tambahan per baris tidak boleh dibayar
         | daftar dua puluh baris untuk tautan yang tidak tampil di sana.
         |
         | Null berarti tidak ada yang bisa dibayar SEKARANG, bukan berarti
         | belum pernah ada tagihan. Yang sudah dibayar, dibatalkan, atau mati
         | jamnya memang tidak boleh disodorkan sebagai tautan siap kirim.
         */
        $hidup = TagihanDokuHidup::untuk($penyewaan);
        $data['tagihan_doku'] = $hidup ? TagihanDokuHidup::ringkas($hidup) : null;

        /*
         | Margin rata-rata SELURUH sewa bermodal — dipakai halaman detail
         | sebagai pembanding.
         |
         | "Untung Rp 200.000 · 28,6%" tidak bisa dinilai sendirian: admin
         | tidak tahu 28,6% itu bagus atau pas-pasan tanpa tahu biasanya
         | berapa. Dikirim di meta, bukan di tiap baris daftar — menghitungnya
         | per baris berarti menyapu seluruh tabel sekali per baris.
         |
         | null bila belum ada satu pun pesanan bermodal, dan halaman yang
         | memakainya harus diam — bukan menampilkan 0%.
         */
        return response()->json([
            'data' => $data,
            'meta' => ['margin_rata_rata' => KeuntunganSewa::marginRataRata()],
        ]);
    }

    /**
     * Mengubah pesanan sewa yang sudah tercatat.
     *
     * Sampai sekarang pesanan sewa TIDAK bisa diubah sama sekali: yang ada
     * hanya status, vendor, serah terima, dan pembayaran. Salah ketik
     * tanggal, penyewa minta mundur sehari, nomor WhatsApp keliru — satu-
     * satunya jalan keluar membatalkan lalu mencatat ulang. Kodenya
     * berganti, jejaknya putus, dan pesanan yang sebenarnya jalan tercatat
     * sebagai "batal" — ikut mengotori rekap pembatalan yang dipakai
     * menilai vendor.
     *
     * Tiga keputusan yang menentukan di sini, semuanya soal uang:
     *
     * 1. Vendor dan modal TIDAK PERNAH disentuh. Angka modal adalah harga
     *    yang benar-benar disepakati dengan vendor untuk pesanan ini, sering
     *    berbeda dari daftar harga. Menghitungnya ulang dari katalog akan
     *    menghapus kesepakatan itu diam-diam. Kalau durasinya berubah,
     *    modalnya memang jadi usang — maka itu DIBERITAHUKAN, bukan
     *    diperbaiki sendiri.
     *
     * 2. Harga sewa dihitung ulang HANYA kalau yang diubah memang
     *    menentukannya (satuan, durasi, sopir, luar kota). Membetulkan nomor
     *    WhatsApp tidak boleh menggeser harga yang sudah disepakati — dan
     *    daftar harga bisa saja sudah naik sejak pesanan ini dibuat.
     *
     * 3. Ganti UNIT sengaja tidak termasuk. Unit lain berarti tarif lain,
     *    vendor lain, dan modal lain sekaligus — itu pesanan baru, bukan
     *    perubahan. Yang sudah ada untuk itu: pencarian vendor, yang memang
     *    bertugas mencarikan unit pengganti.
     */
    /**
     * Mengubah keadaan BEBERAPA pesanan sewa sekaligus.
     *
     * Di musim ramai dua puluh pesanan ditutup satu per satu, dan tiap
     * pesanan berarti membuka halamannya, memilih keadaannya, menunggu
     * balasannya. Kembaran persis dari statusMassal() milik pendaftaran
     * trip, beserta kedua pengecualiannya — dan satu lagi yang khas sewa.
     *
     * TIGA keadaan yang sengaja tidak bisa diberikan massal:
     *
     * - 'batal', dengan alasan yang sama seperti di trip DITAMBAH satu:
     *   sejak pembatalan sewa wajib menyebut alasannya, membatalkan dua
     *   puluh pesanan sekaligus berarti dua puluh alasan yang sama — dan
     *   rekap "Kenapa Sewa Batal" yang dipakai menilai vendor jadi
     *   menghitung satu kejadian sebagai dua puluh.
     *
     * - Pesanan yang SUDAH batal tidak ikut diubah: menghidupkannya lewat
     *   tindakan massal berarti pesanan yang sebabnya sudah tercatat
     *   kembali jalan tanpa ada yang memeriksa unitnya masih ada.
     */
    public function statusMassal(Request $request): JsonResponse
    {
        $dibolehkan = collect(array_keys(config('orcha.status_penyewaan', [])))
            ->reject(fn ($satu) => $satu === 'batal')
            ->values();

        $data = $request->validate([
            'id' => 'required|array|min:1|max:200',
            'id.*' => 'integer',
            'status' => 'required|in:'.$dibolehkan->implode(','),
        ], [
            'status.in' => 'Pembatalan tidak bisa diberikan ke banyak pesanan sekaligus. '
                .'Tiap pembatalan wajib menyebut sebabnya, dan sebab yang disalin dua puluh kali '
                .'membuat rekap pembatalan menghitung satu kejadian sebagai dua puluh.',
        ], ['id' => 'daftar pesanan']);

        $baris = PenyewaanKendaraan::whereIn('id', $data['id'])->get();

        $bisa = $baris->reject(fn ($satu) => $satu->status === 'batal');

        foreach ($bisa as $satu) {
            $satu->update(['status' => $data['status']]);
        }

        $this->catat($request, 'ubah keadaan beberapa pesanan sewa', [
            'ke' => $data['status'],
            'jumlah' => $bisa->count(),
            'kode' => $bisa->pluck('kode')->implode(', '),
        ]);

        $dilewati = $baris->count() - $bisa->count();

        return response()->json([
            'pesan' => $bisa->count().' pesanan diperbarui.'
                .($dilewati > 0 ? ' '.$dilewati.' yang sudah batal dilewati.' : ''),
        ]);
    }

    public function update(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'min:3', 'max:120'],
            'whatsapp' => ['required', 'string', 'max:25', fn ($a, $nilai, $gagal) => NomorTelepon::sah($nilai)
                ? null
                : $gagal('Nomor WhatsApp belum benar. Contoh: 0812-3456-7890.')],
            'email' => ['nullable', 'email', 'max:150'],
            'transmisi' => ['required', 'in:Manual,Matic'],
            'satuan' => ['required', 'in:'.implode(',', array_keys(config('orcha.satuan_sewa')))],
            'durasi' => ['required', 'integer', 'min:1', 'max:'.$this->maksDurasi($request->input('satuan'))],
            'tanggal_mulai' => ['required', 'date'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'dengan_sopir' => ['required', 'boolean'],
            'luar_kota' => ['required', 'boolean'],
            'lokasi_antar' => ['required', 'string', 'min:4', 'max:191'],
            'lokasi_kembali' => ['nullable', 'string', 'min:4', 'max:191'],
            'tujuan' => ['nullable', 'string', 'min:3', 'max:191'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'catatan_internal' => ['nullable', 'string', 'max:1000'],
        ]);

        /*
         | Pesanan yang sudah DIBATALKAN tidak bisa diubah.
         |
         | Bukan kerapian: catatan pesanan batal adalah buktinya. Admin,
         | penyewa, dan layar "Kenapa Sewa Batal" sama-sama membaca baris itu
         | untuk menjawab "apa yang dibatalkan, dan kenapa" — dan jawabannya
         | berubah diam-diam kalau jadwal, unit, atau harganya masih bisa
         | ditulis ulang sesudahnya. Alasan pembatalannya tetap tersimpan,
         | sementara hal yang dibatalkan berganti.
         |
         | Diperiksa DI SINI, bukan cuma dengan menyembunyikan tombolnya di
         | panel admin. Muatan PATCH bisa dikirim tanpa pernah melewati satu
         | tombol pun, dan panel bukan satu-satunya yang memanggil API ini.
         |
         | Pembatalan tetap satu arah, dan itu disengaja: tidak ada "buka
         | kembali". Penyewa yang berubah pikiran dicatat sebagai pesanan
         | BARU — kalau tidak, satu baris akan mewakili dua kesepakatan yang
         | berbeda, dan laporan pembatalan kehilangan satu kejadian.
         */
        if ($penyewaan->status === 'batal') {
            return response()->json([
                'message' => 'Pesanan ini sudah dibatalkan, jadi isinya tidak bisa diubah lagi. '
                    .'Kalau penyewanya jadi menyewa, catat sebagai pesanan baru.',
            ], 422);
        }

        $mobil = $penyewaan->kendaraan;

        /*
         | Unit yang sudah lenyap dari katalog.
         |
         | car_id boleh menunjuk unit yang sudah dihapus — pesanan lama tidak
         | ikut terhapus bersamanya, dan memang tidak boleh. Tanpa penjagaan
         | ini seluruh pemeriksaan di bawah melempar pada null, dan admin
         | mendapat 500 saat mencoba membetulkan satu huruf nama.
         */
        if (! $mobil) {
            return response()->json([
                'message' => 'Unit pesanan ini sudah tidak ada di katalog, jadi harganya tidak bisa dihitung ulang.',
            ], 422);
        }

        // Pemeriksaan yang sama persis dengan store(): aturan unit tidak
        // boleh longgar hanya karena pesanannya sudah terlanjur ada.
        if ($mobil->tarif($data['satuan']) === null) {
            return response()->json([
                'message' => 'Unit ini tidak disewakan dengan satuan '.$data['satuan'].'.',
            ], 422);
        }

        if (! in_array($data['transmisi'], $mobil->transmisi_tersedia_list, true)) {
            return response()->json([
                'message' => 'Transmisi '.$data['transmisi'].' tidak tersedia untuk unit ini.',
            ], 422);
        }

        if (! $data['dengan_sopir'] && ! $mobil->lepas_kunci) {
            return response()->json([
                'message' => $mobil->type_label.' hanya disewakan bersama sopir kami.',
            ], 422);
        }

        $denganSopir = (bool) $data['dengan_sopir'];
        $luarKota = (bool) $data['luar_kota'];
        $durasi = (int) $data['durasi'];

        $selesai = PenyewaanKendaraan::hitungSelesai(
            $data['tanggal_mulai'], $data['jam_mulai'], $data['satuan'], $durasi
        );

        /*
         | Apakah yang berubah MENENTUKAN harga?
         |
         | Dibandingkan sebelum apa pun disimpan. Sesudah update() nilai
         | lamanya sudah hilang, dan perbandingan apa pun sesudah itu selalu
         | menjawab "tidak berubah".
         */
        $hargaBergeser = $penyewaan->satuan !== $data['satuan']
            || (int) $penyewaan->durasi !== $durasi
            || (bool) $penyewaan->dengan_sopir !== $denganSopir
            || (bool) $penyewaan->luar_kota !== $luarKota;

        $sebelum = $penyewaan->ringkasPerubahan();

        $ubah = [
            'nama' => $data['nama'],
            // Dirapikan DI SINI, satu tempat untuk semua pemanggil.
            //
            // Borang publik merapikannya sendiri sebelum menyimpan, lemon
            // tidak — jadi satu tabel berisi "0812-3456-7890" dan
            // "08123457890" untuk hal yang sama, dan pencarian nomor tidak
            // pernah menemukan separuhnya. Menambal tiap pemanggil berarti
            // menunggu pemanggil berikutnya lupa.
            'whatsapp' => NomorTelepon::rapi($data['whatsapp']),
            'email' => $data['email'] ?? null,
            'transmisi' => $data['transmisi'],
            'satuan' => $data['satuan'],
            'durasi' => $durasi,
            'tanggal_mulai' => $data['tanggal_mulai'],
            'jam_mulai' => $data['jam_mulai'],
            'tanggal_selesai' => $selesai->toDateString(),
            'jam_selesai' => $selesai->format('H:i'),
            'dengan_sopir' => $denganSopir,
            'luar_kota' => $luarKota,
            'lokasi_antar' => $data['lokasi_antar'],
            // ?? dan ?: keduanya perlu: medan nullable yang TIDAK DIKIRIM
            // sama sekali tidak ada di $data, dan yang dikirim kosong ada
            // tapi bernilai ''. Keduanya berarti "pakai titik jemputnya".
            'lokasi_kembali' => ($data['lokasi_kembali'] ?? null) ?: $data['lokasi_antar'],
            'tujuan' => $denganSopir ? ($data['tujuan'] ?? null) : null,
            'catatan' => $data['catatan'] ?? null,
        ];

        if (array_key_exists('catatan_internal', $data)) {
            $ubah['catatan_internal'] = $data['catatan_internal'] ?: null;
        }

        if ($hargaBergeser) {
            $ubah['estimasi_biaya'] = $mobil->estimasiBiaya($data['satuan'], $durasi, $denganSopir, $luarKota);
            $ubah['rincian_estimasi'] = $mobil->rincianEstimasi($data['satuan'], $durasi, $denganSopir, $luarKota) ?: null;
        }

        $penyewaan->update($ubah);
        $penyewaan->refresh();

        $this->catat($request, 'Pesanan sewa diubah', [
            'kode' => $penyewaan->kode,
            // Hanya bagian 'ringkas'-nya: catat() melempar "Array to string
            // conversion" pada larik, dan seluruh permintaannya jadi 500
            // padahal datanya sudah tersimpan benar.
            'dari' => $sebelum['ringkas'],
            'ke' => $penyewaan->ringkasPerubahan()['ringkas'],
        ]);

        $balasan = ['data' => new PenyewaanResource($penyewaan)];
        $peringatan = [];

        /*
         | Modal yang jadi usang.
         |
         | Durasi naik dari dua hari jadi lima, modalnya tetap harga dua
         | hari — dan untung di layar Keuntungan Sewa jadi lebih besar
         | daripada yang sebenarnya. Tidak dihitung ulang (lihat catatan di
         | atas), jadi satu-satunya yang menahan angka salah itu adalah
         | kalimat ini.
         */
        if ($hargaBergeser && $penyewaan->modal !== null) {
            $peringatan[] = [
                'jenis' => 'modal_usang',
                'pesan' => 'Harga sewanya ikut dihitung ulang, tetapi modal ke vendor TIDAK —'
                    .' itu angka yang Anda sepakati sendiri. Periksa lagi modalnya ke vendor,'
                    .' kalau tidak untung di laporan jadi lebih besar daripada yang sebenarnya.',
            ];
        }

        /*
         | Bentrok sesudah jadwalnya digeser. Diberitahukan, tidak pernah
         | diblokir — alasannya sama persis dengan store().
         */
        $bentrok = PenyewaanKendaraan::bentrok(
            $mobil->id, $penyewaan->jadwal_mulai, $penyewaan->jadwal_selesai, $penyewaan->id
        );

        if ($bentrok->isNotEmpty()) {
            $peringatan[] = [
                'jenis' => 'bentrok_unit',
                'pesan' => $mobil->name.' sudah dipesan '.$bentrok->count()
                    .' pesanan lain pada jam yang bertabrakan sesudah jadwalnya digeser.',
                'pesanan' => $this->ringkasBentrok($bentrok),
            ];
        }

        /*
         | Jadwal yang digeser SESUDAH unitnya diserahkan.
         |
         | Denda keterlambatan dihitung dari tanggal selesai, dan unit yang
         | sudah di tangan penyewa berarti angka itu sedang dipakai. Menggeser
         | tenggatnya tanpa menyebutkan apa pun membuat denda yang sudah
         | tercatat berhenti cocok dengan jadwalnya.
         */
        if ($penyewaan->diserahkan_pada && $penyewaan->tanggal_selesai?->toDateString() !== $sebelum['selesai']) {
            $peringatan[] = [
                'jenis' => 'tenggat_bergeser',
                'pesan' => 'Unit ini sudah diserahkan, dan tenggat kembalinya baru saja bergeser.'
                    .' Denda keterlambatan dihitung dari tenggat itu — periksa lagi kalau sudah ada yang tercatat.',
            ];
        }

        if ($peringatan !== []) {
            $balasan['peringatan'] = $peringatan;
        }

        return response()->json($balasan);
    }

    public function ubahStatus(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        /*
         | Alasan WAJIB saat membatalkan, dan hanya saat itu.
         |
         | Status 'batal' dulu bisa dipasang tanpa satu kata pun, dan tiga
         | bulan kemudian tidak ada yang bisa menjawab kenapa. Pertanyaannya
         | nyata: vendor yang sering membuat pesanan batal karena unitnya
         | ternyata tidak ada harus bisa dibedakan dari penyewa yang memang
         | berubah rencana — dan itu cuma terlihat kalau alasannya tercatat.
         |
         | Mewajibkannya pada status LAIN akan salah dengan cara yang lebih
         | buruk: admin yang cuma memajukan pesanan ke "berjalan" dipaksa
         | mengarang alasan, dan kolom yang diisi karangan berhenti berguna.
         */
        $membatalkan = $request->input('status') === 'batal';

        $data = $request->validate([
            'status' => 'required|in:'.implode(',', array_keys(config('orcha.status_penyewaan'))),
            'alasan_pembatalan' => [
                $membatalkan ? 'required' : 'nullable',
                'in:'.implode(',', array_keys((array) config('orcha.alasan_pembatalan_sewa'))),
            ],
            'catatan_pembatalan' => 'nullable|string|max:500',
        ], [
            'alasan_pembatalan.required' => 'Sebutkan kenapa pesanan ini dibatalkan.',
        ]);

        $sebelum = $penyewaan->status;

        $ubah = ['status' => $data['status']];

        if ($membatalkan) {
            $ubah['alasan_pembatalan'] = $data['alasan_pembatalan'];
            $ubah['catatan_pembatalan'] = $data['catatan_pembatalan'] ?? null;
            // Dipasang sekali: pesanan yang dibatalkan lalu dibatalkan lagi
            // tetap batal pada tanggal yang pertama.
            $ubah['dibatalkan_pada'] = $penyewaan->dibatalkan_pada ?? now();
        } elseif ($sebelum === 'batal') {
            /*
             | Dibatalkan lalu dihidupkan kembali: jejak pembatalannya DIBUANG.
             | Alasan yang tertinggal pada pesanan yang kembali berjalan
             | terbaca sebagai pesanan yang batal — dan di daftar, pesanan itu
             | akan ikut terhitung sebagai pembatalan vendor yang sama.
             */
            $ubah['alasan_pembatalan'] = null;
            $ubah['catatan_pembatalan'] = null;
            $ubah['dibatalkan_pada'] = null;
        }

        $penyewaan->update($ubah);

        $this->catat($request, 'ubah status penyewaan', [
            'kode' => $penyewaan->kode,
            'dari' => $sebelum,
            'ke' => $data['status'],
            'alasan' => $ubah['alasan_pembatalan'] ?? null,
        ]);

        return response()->json([
            'data' => (new PenyewaanResource($penyewaan->fresh()))->resolve(),
            'pesan' => 'Status pemesanan sewa diperbarui.',
        ]);
    }

    /**
     * Catat vendor pemasok unit dan modal yang dibayarkan kepadanya.
     *
     * Dipisah dari ubahStatus() karena dua pertanyaan yang berbeda: pesanan
     * bisa sudah DP masuk sementara unitnya belum dicarikan, dan menggabungkan
     * keduanya memaksa admin memajukan status hanya untuk mencatat vendor.
     *
     * Modalnya boleh dikosongkan kembali (dikirim null): angka yang salah
     * ketik harus bisa dihapus, bukan cuma ditimpa angka lain — dan nol bukan
     * cara menghapus, karena nol berarti "gratis".
     */
    /**
     * Catat satu vendor yang ditanya untuk pesanan ini, atau perbarui jawabannya.
     *
     * Satu baris per (pesanan, vendor) — menanya ulang vendor yang sama karena
     * harganya berubah MEMPERBARUI barisnya, tidak menambah baris. Yang dicari
     * di layar adalah "siapa sudah ditanya dan jawabannya apa"; daftar yang
     * memuat vendor yang sama tiga kali tidak menjawabnya lagi.
     *
     * TIDAK menyentuh vendor_id maupun modal pesanan. Penawaran adalah proses
     * mencari; vendor terpasang adalah hasilnya, dan menyimpulkan hasil dari
     * penawaran yang jawabannya "bisa" akan salah justru pada keadaan yang
     * paling sering: dua vendor sama-sama bisa, dan yang dipilih tetap
     * keputusan admin.
     */
    public function catatPenawaran(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => 'required|integer|exists:tbl_vendor_sewa,id',
            'jawaban' => 'nullable|string|in:'.implode(',', array_keys(PenawaranSewa::JAWABAN)),
            /*
             | Boleh kosong, dan kosong berarti "belum menyebut harga" — bukan
             | nol. Vendor yang menjawab "bisa" tanpa menyebut harga adalah
             | keadaan sehari-hari; nol di situ terbaca sebagai unit gratis
             | begitu angkanya dipakai jadi modal.
             */
            'harga' => 'nullable|numeric|min:0|max:1000000000',
            'catatan' => 'nullable|string|max:500',
        ]);

        $jawaban = $data['jawaban'] ?? 'menunggu';
        $harga = ($data['harga'] ?? null) !== null && $data['harga'] !== ''
            ? (int) $data['harga']
            : null;

        $penawaran = PenawaranSewa::firstOrNew([
            'penyewaan_id' => $penyewaan->id,
            'vendor_id' => (int) $data['vendor_id'],
        ]);

        $baru = ! $penawaran->exists;
        $jawabanLama = $penawaran->jawaban;

        $penawaran->fill([
            'jawaban' => $jawaban,
            'harga' => $harga,
            'catatan' => $data['catatan'] ?? null,
        ]);

        if ($baru) {
            $penawaran->ditanya_pada = now();
        }

        /*
         | dijawab_pada hanya bergerak saat jawabannya BERUBAH dari menunggu.
         | Memperbaiki salah ketik pada catatan tidak boleh terbaca sebagai
         | "vendornya baru saja menjawab" — itu yang membuat admin berhenti
         | menunggu balasan yang sebenarnya belum datang.
         */
        if ($jawaban !== 'menunggu' && ($baru || $jawabanLama === 'menunggu')) {
            $penawaran->dijawab_pada = now();
        }

        if ($jawaban === 'menunggu') {
            $penawaran->dijawab_pada = null;
        }

        $penawaran->save();

        $this->catat($request, $baru ? 'tanya vendor untuk sewa' : 'perbarui jawaban vendor sewa', [
            'kode' => $penyewaan->kode,
            'dari' => $baru ? 'belum ditanya' : 'jawaban '.$jawabanLama,
            'ke' => 'vendor #'.$penawaran->vendor_id.', jawaban '.$jawaban
                .($harga === null ? ', harga belum disebut' : ', harga '.number_format($harga, 0, ',', '.')),
        ]);

        return response()->json([
            'data' => (new PenyewaanResource($penyewaan->fresh()))->resolve(),
            'pesan' => $baru ? 'Vendor dicatat sebagai sudah ditanya.' : 'Jawaban vendor diperbarui.',
        ]);
    }

    /**
     * Hapus satu catatan penawaran.
     *
     * Dipakai untuk salah catat — vendor yang sebenarnya belum ditelepon.
     * Jawaban "tidak bisa" TIDAK dihapus setelah selesai: justru itu yang
     * menahan admin berikutnya menelepon ulang vendor yang kemarin menolak.
     */
    public function hapusPenawaran(PenyewaanKendaraan $penyewaan, PenawaranSewa $penawaran, Request $request): JsonResponse
    {
        /*
         | Diperiksa, tidak dipercaya dari alamatnya. Tanpa ini sebuah id
         | penawaran milik pesanan LAIN bisa dihapus lewat nomor pesanan mana
         | pun — wewenang yang ditentukan oleh tebakan nomor.
         */
        abort_unless($penawaran->penyewaan_id === $penyewaan->id, 404);

        $vendorId = $penawaran->vendor_id;
        $penawaran->delete();

        $this->catat($request, 'hapus catatan penawaran sewa', [
            'kode' => $penyewaan->kode,
            'dari' => 'vendor #'.$vendorId.' tercatat ditanya',
            'ke' => 'dihapus',
        ]);

        return response()->json([
            'data' => (new PenyewaanResource($penyewaan->fresh()))->resolve(),
            'pesan' => 'Catatan penawaran dihapus.',
        ]);
    }

    public function vendor(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        $data = $request->validate([
            'vendor_id' => 'nullable|integer|exists:tbl_vendor_sewa,id',
            'modal' => 'nullable|numeric|min:0|max:1000000000',
            'catatan_modal' => 'nullable|string|max:500',
        ]);

        /*
         | Dirangkai jadi kalimat pendek, bukan larik bersarang: catat() hanya
         | menerima skalar pada 'dari' dan 'ke' — larik di situ melempar
         | "Array to string conversion" dan seluruh permintaannya jadi 500,
         | padahal datanya sendiri sudah tersimpan benar.
         */
        $ringkas = fn (?int $vendorId, ?int $modal) => trim(
            'vendor '.($vendorId ? '#'.$vendorId : 'kosong')
            .', modal '.($modal === null ? 'belum dicatat' : number_format($modal, 0, ',', '.'))
        );

        $sebelum = $ringkas($penyewaan->vendor_id, $penyewaan->modal);

        $modal = array_key_exists('modal', $data) && $data['modal'] !== null && $data['modal'] !== ''
            ? (int) $data['modal']
            : null;

        /*
         | Perincian modal ditulis ulang sebagai SATU baris buatan tangan,
         | bukan dihitung ulang dari katalog. Angka yang diketik admin di sini
         | adalah harga yang benar-benar disepakati dengan vendor untuk
         | pesanan ini — sering berbeda dari daftar harga, dan daftar harga
         | yang menimpanya akan menghapus kesepakatan itu diam-diam.
         */
        $rincian = $modal === null ? null : [[
            'label' => 'Modal disepakati',
            'keterangan' => $data['catatan_modal'] ?? 'Dicatat admin',
            'jumlah' => $modal,
        ]];

        $penyewaan->update([
            'vendor_id' => $data['vendor_id'] ?? null,
            'modal' => $modal,
            'rincian_modal' => $rincian,
        ]);

        $this->catat($request, 'catat vendor & modal sewa', [
            'kode' => $penyewaan->kode,
            'dari' => $sebelum,
            'ke' => $ringkas($penyewaan->vendor_id, $penyewaan->modal),
        ]);

        return response()->json([
            'data' => (new PenyewaanResource($penyewaan->fresh()))->resolve(),
            'pesan' => 'Vendor dan modal sewa disimpan.',
        ]);
    }

    /**
     * Kwitansi sewa kendaraan.
     *
     * Isinya mengikuti keadaan pesanannya: sebelum unit kembali yang tampil
     * estimasi biaya sewa, sesudahnya yang tampil total termasuk denda. Denda
     * dirinci per jenis supaya penyewa bisa melihat asal angkanya — nota yang
     * hanya menyebut satu total selalu berakhir jadi perdebatan.
     */
    public function kwitansi(PenyewaanKendaraan $penyewaan, Request $request)
    {
        $sudahKembali = (bool) $penyewaan->dikembalikan_pada;

        $rincian = array_filter([
            'Kendaraan' => $penyewaan->nama_kendaraan.' ('.$penyewaan->transmisi.')',
            'Sopir' => $penyewaan->dengan_sopir ? 'Dengan sopir' : 'Lepas kunci',
            'Mulai' => $penyewaan->jadwal_mulai?->translatedFormat('j F Y, H:i'),
            'Ditunggu kembali' => $penyewaan->jadwal_selesai?->translatedFormat('j F Y, H:i'),
            'Kembali pada' => $penyewaan->dikembalikan_pada?->translatedFormat('j F Y, H:i'),
            'Durasi' => $penyewaan->durasi_label,
            'Lokasi pengantaran' => $penyewaan->lokasi_antar,
            'Lokasi pengembalian' => $penyewaan->lokasi_kembali,
            'Penyewa' => $penyewaan->nama,
            'WhatsApp' => $penyewaan->whatsapp,
        ]);

        $nota = NotaSewa::untuk($penyewaan);

        /*
         | Angka besar di kepala nota adalah yang HARUS DIBAYAR penyewa, bukan
         | total tagihannya.
         |
         | Selama yang dipajang totalnya, penyewa yang sudah menyetor uang muka
         | membaca angka penuh dan mengira diminta membayar DP untuk kedua
         | kalinya. Totalnya tetap ada — dirinci lengkap di bawah, lalu
         | dikurangi pembayarannya baris demi baris.
         */
        $adaBayar = ! empty($nota['pembayaran']);

        $isi = BerkasKwitansi::buat(
            /*
             | "Kwitansi Sewa Kendaraan", bukan "Rincian Pemesanan Sewa
             | Kendaraan" — diminta pemilik proyek 25 Des 2026.
             |
             | Judul lamanya menjelaskan ISI berkasnya, bukan GUNANYA, dan
             | penyewa yang menerimanya tidak tahu harus mengarsipkannya di
             | mana. Tombol yang mengunduhnya di lemon juga sudah berbunyi
             | "Kwitansi" sejak lama: dua nama untuk satu berkas membuat
             | admin mengira ada berkas lain yang belum ia temukan.
             |
             | Capnya TETAP "Belum Dibayar" selama belum ada uang masuk, dan
             | itu yang menahan judul ini dari berbohong. Sejak 25 Des 2026
             | ada Surat Tagihan Sewa tersendiri untuk MENAGIH, jadi berkas
             | ini tidak lagi dipakai untuk pekerjaan yang bukan miliknya.
             */
            $sudahKembali ? 'Nota Akhir Sewa Kendaraan' : 'Kwitansi Sewa Kendaraan',
            $penyewaan->kode,
            $rincian,
            $penyewaan->catatan_denda ?: $penyewaan->catatan,
            $adaBayar ? $nota['sisa'] : 'Rp '.number_format($penyewaan->total_tagihan, 0, ',', '.'),
            match (true) {
                $adaBayar && ($nota['lunas'] ?? false) => 'Sudah lunas',
                $adaBayar => 'Sisa yang harus dibayar',
                $sudahKembali => 'Total termasuk denda',
                default => 'Estimasi biaya sewa',
            },
            $sudahKembali ? 'Nota Akhir' : 'Belum Dibayar',
            // Biaya dan denda dijumlahkan di notanya sendiri. Sebelumnya denda
            // hanya jadi baris keterangan di antara data lain dan tidak pernah
            // ditambahkan, jadi penyewa harus menjumlahkan sendiri dari berkas
            // yang seharusnya menjawab itu.
            nota: $nota,
        );

        abort_if($isi === null, 503, 'Kwitansi gagal dibuat.');

        $this->catat($request, 'unduh kwitansi sewa', ['kode' => $penyewaan->kode]);

        return response($isi, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'
                .BerkasKwitansi::namaBerkas($sudahKembali ? 'nota-sewa' : 'rincian-sewa', $penyewaan->kode).'"',
        ]);
    }

    /**
     * Surat tagihan sewa — pasangan kwitansi, bukan penggantinya.
     *
     * Kwitansi sewa menjawab "berapa biayanya dan berapa yang sudah masuk".
     * Yang ini menjawab "berapa yang harus saya transfer sekarang", dan
     * angkanya DIPILIH admin: penyewa yang menelepon menyepakati uang muka
     * dua juta dulu, bukan "seluruh sisanya".
     *
     * Sampai 25 Des 2026 jalur ini tidak ada, jadi admin yang perlu menagih
     * sewa mengirimkan kwitansinya — berkas yang kepalanya berbunyi
     * "Estimasi biaya sewa" dan capnya "Belum Dibayar", tetapi judulnya
     * tetap terbaca sebagai bukti pembayaran oleh yang menerimanya.
     *
     * Dirakit kelas yang SAMA dengan surat tagihan pendaftaran. Dua perakit
     * untuk satu aturan tagihan berarti yang kedua tertinggal setiap kali
     * aturannya bergeser — dan yang tertinggal di sini adalah angka uang.
     */
    public function tagihan(PenyewaanKendaraan $penyewaan, Request $request)
    {
        $data = $request->validate([
            'jenis' => ['nullable', 'string', 'in:dp,pelunasan,angsuran,sebagian'],
            'nominal' => ['nullable', 'integer', 'min:1000', 'required_if:jenis,sebagian'],
        ], [], [
            'jenis' => 'jenis tagihan',
            'nominal' => 'nominal yang ditagih',
        ]);

        try {
            $surat = SuratTagihan::rakit(
                $penyewaan,
                $data['jenis'] ?? null,
                isset($data['nominal']) ? (int) $data['nominal'] : null,
            );
        } catch (\RuntimeException $galat) {
            // 422, bukan 500: semua yang dilempar SuratTagihan adalah keadaan
            // yang kalimatnya sudah siap dibacakan ke admin — sudah lunas,
            // dibatalkan, nominalnya melebihi sisa.
            abort(422, $galat->getMessage());
        }

        $isi = BerkasKwitansi::buat(
            'Surat Tagihan Sewa Kendaraan',
            $penyewaan->kode,
            $surat['rincian'],
            $penyewaan->catatan,
            $surat['nominal_teks'],
            $surat['jumlah_label'],
            'Tagihan',
            keadaan: $surat['keadaan'],
            caraBayar: true,
        );

        abort_if($isi === null, 503, 'Surat tagihan gagal dibuat.');

        $this->catat($request, 'unduh surat tagihan sewa', [
            'kode' => $penyewaan->kode,
            'jenis' => $surat['jenis'],
            'nominal' => $surat['nominal'],
        ]);

        return response($isi, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'
                .BerkasKwitansi::namaBerkas('surat-tagihan-sewa', $penyewaan->kode).'"',
        ]);
    }

    /**
     * Mengunggah foto berkas jaminan penyewa (KTP, SIM, dan sejenisnya).
     *
     * Jalur tersendiri karena bentuknya berkas, bukan JSON — dan karena ini
     * data pribadi, pengunggahannya dicatat seperti pembukaan riwayat
     * kesehatan.
     */
    public function berkasJaminan(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        // Medannya bernama "gambar", sama seperti unggahan foto paket dan
        // armada. Sempat bernama "berkas" di sini saja, dan akibatnya setiap
        // unggahan ditolak dengan "Kolom berkas wajib diisi" padahal berkasnya
        // memang terkirim — hanya namanya yang tidak dicari.
        $request->validate(['gambar' => 'required|image|max:8192']);

        $penyewaan->update([
            'berkas_jaminan' => GambarWebp::simpan($request->file('gambar'), 'jaminan'),
        ]);

        $this->catat($request, 'unggah berkas jaminan penyewa', ['kode' => $penyewaan->kode]);

        return response()->json([
            'data' => (new PenyewaanResource($penyewaan->fresh()))->resolve(),
            'pesan' => 'Berkas jaminan tersimpan.',
        ]);
    }

    /**
     * Mengirim nota akhir ke penyewa sebagai bukti penagihan.
     *
     * Berkasnya sama persis dengan yang bisa diunduh admin, jadi tidak ada dua
     * versi angka yang beredar. Kegagalan mengirim tidak membatalkan catatan
     * serah terimanya — itu sudah tersimpan sebelum ini dipanggil.
     */
    private static function kirimNotaAkhir(PenyewaanKendaraan $penyewaan): void
    {
        if (blank($penyewaan->email)) {
            return;
        }

        $rincian = array_filter([
            'Kendaraan' => $penyewaan->nama_kendaraan.' ('.$penyewaan->transmisi.')',
            'Kembali pada' => $penyewaan->dikembalikan_pada?->translatedFormat('j F Y, H:i'),
            'Ditunggu kembali' => $penyewaan->jadwal_selesai?->translatedFormat('j F Y, H:i'),
            'Lokasi pengembalian' => $penyewaan->lokasi_kembali,
            'Total tagihan' => 'Rp '.number_format($penyewaan->total_tagihan, 0, ',', '.'),
        ]);

        $berkas = BerkasKwitansi::buat(
            'Nota Akhir Sewa Kendaraan',
            $penyewaan->kode,
            $rincian,
            $penyewaan->catatan_denda,
            'Rp '.number_format($penyewaan->total_tagihan, 0, ',', '.'),
            'Total termasuk denda',
            'Nota Akhir',
            nota: NotaSewa::untuk($penyewaan),
        );

        $adaDenda = $penyewaan->total_denda > 0;

        KirimPemberitahuan::kirim(
            'Unit Kembali & Nota Akhir',
            $penyewaan->kode,
            $rincian,
            $penyewaan->catatan_denda,
            [],
            $berkas ? [BerkasKwitansi::namaBerkas('nota-sewa', $penyewaan->kode) => $berkas] : [],
            pelanggan: new SalinanPelanggan(
                email: $penyewaan->email,
                judul: $adaDenda ? 'Nota Akhir Sewa — Ada Denda' : 'Terima Kasih, Unit Sudah Kembali',
                langkah: $adaDenda
                    ? 'Unit sudah kembali dan diperiksa. Ada denda yang perlu diselesaikan, '
                        ."rinciannya ada di lampiran surat ini — bagian mana, alasannya, dan berapa.\n\n"
                        .'Bila menurut Anda ada yang tidak sesuai, hubungi kami lewat WhatsApp sebelum '
                        .'membayar; hasil pemeriksaan saat unit diserahkan kami simpan dan bisa dibandingkan.'
                    : 'Unit sudah kembali dan diperiksa, tidak ada denda. Terima kasih sudah menjaga '
                        .'kendaraannya. Nota akhirnya terlampir untuk arsip Anda.',
            ),
        );
    }

    /**
     * Serah terima unit: saat diserahkan, dan saat kembali.
     *
     * Satu jalur untuk dua kejadian, karena bentuk datanya sama — kilometer,
     * bahan bakar, dan hasil pemeriksaan per bagian. Yang membedakan hanya
     * kapan diisinya.
     *
     * Denda TIDAK dihitung sendiri lalu langsung ditagihkan. Sistem hanya
     * mengusulkan angkanya; yang menetapkan tetap admin, karena alasan telat
     * kadang memang di luar kuasa penyewa. Yang penting angkanya bisa
     * dijelaskan asal-usulnya, bukan muncul begitu saja.
     */
    public function serahTerima(PenyewaanKendaraan $penyewaan, Request $request): JsonResponse
    {
        /*
         | Bagian yang berlaku untuk jenis unit yang disewa.
         |
         | Yang SUDAH tersimpan di lembar ini ikut diizinkan walaupun bagiannya
         | belakangan dinonaktifkan atau dicabut dari jenis ini. Tanpa itu,
         | membuka lembar lama lalu menekan simpan akan menghapus diam-diam
         | hasil pemeriksaan yang sudah dicatat — dan itulah satu-satunya bukti
         | ketika penyewa membantah adanya kerusakan.
         */
        $bagian = array_unique(array_merge(
            Pemeriksaan::kunci($penyewaan->kendaraan?->type),
            array_keys($penyewaan->kondisi_awal ?? []),
            array_keys($penyewaan->kondisi_akhir ?? []),
        ));
        $kondisi = implode(',', array_keys(config('orcha.kondisi_pemeriksaan')));

        $data = $request->validate([
            'diserahkan_pada' => 'nullable|date',
            'dikembalikan_pada' => 'nullable|date',
            'kilometer_awal' => 'nullable|integer|min:0|max:9999999',
            'kilometer_akhir' => 'nullable|integer|min:0|max:9999999',
            'bahan_bakar_awal' => 'nullable|string|max:20',
            'bahan_bakar_akhir' => 'nullable|string|max:20',
            'jaminan' => 'nullable|string|max:191',
            'kondisi_awal' => 'nullable|array',
            'kondisi_awal.*' => 'in:'.$kondisi,
            'kondisi_akhir' => 'nullable|array',
            'kondisi_akhir.*' => 'in:'.$kondisi,
            'denda_keterlambatan' => 'nullable|integer|min:0',
            'denda_kerusakan' => 'nullable|integer|min:0',
            'denda_lain' => 'nullable|integer|min:0',
            'catatan_denda' => 'nullable|string|max:1000',
            // Rincian yang DITETAPKAN admin, bukan usulan sistem. Disimpan
            // supaya alasan tiap rupiah tetap bisa ditunjukkan setelah kondisi
            // unit diperbarui — lihat catatan di bawah soal kondisi awal.
            'rincian_denda' => 'nullable|array|max:30',
            'rincian_denda.*.bagian' => 'required|string|max:100',
            'rincian_denda.*.dari' => 'nullable|string|max:50',
            'rincian_denda.*.jadi' => 'nullable|string|max:50',
            'rincian_denda.*.biaya' => 'required|integer|min:0',
        ]);

        // Bagian yang tidak dikenal ditolak diam-diam, supaya perbandingan
        // kondisi awal dan akhir selalu memakai daftar yang sama.
        foreach (['kondisi_awal', 'kondisi_akhir'] as $kunci) {
            if (isset($data[$kunci])) {
                $data[$kunci] = array_intersect_key($data[$kunci], array_flip($bagian));
            }
        }

        // Kondisi saat unit DISERAHKAN dibekukan begitu tercatat.
        //
        // Lembar serah terima mengisi kolom itu dari kondisi terkini unit bila
        // masih kosong. Wajar untuk pengisian pertama — tapi bila lembarnya
        // dibuka lagi setelah pemeriksaan, "kondisi terkini" sudah termasuk
        // kerusakan yang baru saja dicatat, dan menyimpannya kembali membuat
        // awal dan akhir jadi sama persis. Selisihnya hilang, usulan dendanya
        // ikut hilang, dan tidak ada lagi bukti bahwa unit tadinya mulus.
        //
        // Yang sudah terjadi tidak boleh ditulis ulang oleh keadaan sesudahnya.
        if (filled($penyewaan->kondisi_awal)) {
            unset($data['kondisi_awal']);
        }

        $penyewaan->update(array_filter($data, fn ($nilai) => $nilai !== null));

        // Unit membawa keadaannya sendiri ke sewa berikutnya. Tanpa ini, admin
        // mengetik ulang daftar lecet lama setiap kali unit disewakan — dan
        // yang lupa diketik akan tertagih ke penyewa berikutnya.
        if (filled($data['kondisi_akhir'] ?? null) && $penyewaan->kendaraan) {
            $penyewaan->kendaraan->update([
                'kondisi_terkini' => $data['kondisi_akhir'],
                'kondisi_diperiksa_pada' => now(),
            ]);
        }

        // Unit yang sudah kembali berarti sewanya selesai. Status yang harus
        // diingat sendiri adalah status yang paling sering tertinggal.
        if (filled($data['dikembalikan_pada'] ?? null) && ! in_array($penyewaan->status, ['selesai', 'batal'], true)) {
            $penyewaan->update(['status' => 'selesai']);
        }

        // Nota akhir dikirim ke penyewa begitu unitnya kembali. Denda yang
        // hanya disebut lisan di loket gampang jadi perdebatan seminggu
        // kemudian; yang dikirim ini menyebut bagian mana, kenapa, dan berapa.
        if (filled($data['dikembalikan_pada'] ?? null)) {
            self::kirimNotaAkhir($penyewaan->fresh());
        }

        $this->catat($request, 'catat serah terima kendaraan', [
            'kode' => $penyewaan->kode,
            'dikembalikan' => $penyewaan->dikembalikan_pada?->toDateTimeString(),
            'total_denda' => $penyewaan->fresh()->total_denda,
        ]);

        return response()->json([
            'data' => (new PenyewaanResource($penyewaan->fresh()))->resolve(),
            'pesan' => 'Catatan serah terima kendaraan tersimpan.',
        ]);
    }
}
