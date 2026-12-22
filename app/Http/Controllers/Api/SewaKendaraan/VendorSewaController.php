<?php

namespace App\Http\Controllers\Api\SewaKendaraan;

use App\Http\Controllers\Api\ApiController;
use App\Models\SewaKendaraan\Car;
use App\Models\SewaKendaraan\HargaVendorSewa;
use App\Models\SewaKendaraan\PenyewaanKendaraan;
use App\Models\SewaKendaraan\VendorSewa;
use App\Support\RincianBiaya;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pemilik armada yang memasok unit sewa, berikut unit apa yang mereka punya.
 *
 * TERPISAH dari VendorController RAB, permintaan pemilik proyek 22 Des 2026.
 * Rekam jejak sewa dan belanja sewa yang dulu menempel di sana ikut pindah ke
 * sini — dibiarkan di dua tempat, dua layar akan menghitung hal yang sama
 * dengan dua kueri yang pelan-pelan berbeda.
 *
 * Yang membedakannya dari daftar vendor RAB bukan tampilannya melainkan
 * pertanyaannya: di sini yang dicari selalu "siapa yang punya unit ini",
 * bukan "siapa yang menjual jasa macam ini".
 */
class VendorSewaController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $daftar = VendorSewa::query()
            ->cari($request->string('cari')->toString())
            ->when($request->boolean('hanya_aktif'), fn ($q) => $q->aktif())
            ->when($request->boolean('tanpa_kontak'), fn ($q) => $q->whereNull('kontak'))
            /*
             | Dua saringan yang angkanya SUDAH dihitung di meta.ringkas:
             | `tanpa_unit` dan yang nonaktif. Angka yang tampil tetapi tidak
             | bisa dibuka adalah jebakan — yang membaca "3 vendor tanpa unit"
             | akan menekannya, dan kalau tekanan itu tidak menyaring apa pun
             | daftarnya terbaca seolah angka ringkasnya salah.
             |
             | `status` dipakai, bukan `hanya_aktif` yang kedua: hanya_aktif
             | hanya bisa mengatakan "sembunyikan yang mati", sedangkan yang
             | dicari admin justru sebaliknya — mana saja yang sudah dimatikan,
             | supaya bisa dihidupkan lagi saat vendornya kembali bekerja sama.
             */
            ->when($request->string('status')->toString() === 'aktif', fn ($q) => $q->where('aktif', true))
            ->when($request->string('status')->toString() === 'nonaktif', fn ($q) => $q->where('aktif', false))
            ->when($request->boolean('tanpa_unit'), fn ($q) => $q->doesntHave('harga'))
            ->untukProvinsi($request->string('provinsi')->toString() ?: null)
            /*
             | Berapa unit yang terdaftar padanya. Vendor tanpa satu pun unit
             | adalah pekerjaan yang belum selesai — ia tidak akan pernah
             | muncul di pilihan vendor pesanan mana pun, dan tanpa angka ini
             | tidak ada yang memberitahu kenapa.
             */
            ->withCount('harga')
            /*
             | Rekam jejak sewa, SELALU dihitung — berbeda dari dulu saat ia
             | hidup di daftar vendor RAB di balik saringan `rekam_sewa`.
             |
             | Di sana ia memang beban yang tidak dibutuhkan: layar RAB tidak
             | pernah menanyakannya. Di sini justru sebaliknya — "sudah 7
             | kali, margin 24%" adalah satu-satunya keterangan yang
             | membedakan dua vendor yang sama-sama bisa memasok Avanza dengan
             | harga yang sama.
             |
             | Yang BATAL tidak dihitung: vendor tidak bisa dinilai dari
             | pesanan yang tidak pernah jadi. Margin hanya dari yang modalnya
             | sudah dicatat — pesanan tanpa modal akan terbaca sebagai untung
             | sebesar seluruh harga sewa.
             */
            ->withCount(['penyewaan as sewa_pesanan' => fn ($s) => $s->where('status', '!=', 'batal')])
            ->withMax(['penyewaan as sewa_terakhir' => fn ($s) => $s->where('status', '!=', 'batal')], 'tanggal_mulai')
            ->withSum(['penyewaan as sewa_omzet' => fn ($s) => $s->where('status', '!=', 'batal')->whereNotNull('modal')], 'estimasi_biaya')
            ->withSum(['penyewaan as sewa_modal' => fn ($s) => $s->where('status', '!=', 'batal')->whereNotNull('modal')], 'modal')
            ->orderBy('nama')
            ->paginate($this->perHalaman($request));

        return $this->halamanDipeta(
            $daftar,
            fn () => $daftar->getCollection()->map(fn (VendorSewa $v) => $this->baris($v))->all(),
            /*
             | Dua angka yang SELALU dihitung dari seluruh tabel, bukan dari
             | halaman yang sedang dibuka. Angka ringkas yang berubah saat
             | halaman berpindah tidak meringkas apa pun.
             */
            [
                'ringkas' => [
                    'semua' => VendorSewa::count(),
                    'aktif' => VendorSewa::aktif()->count(),
                    'tanpa_kontak' => VendorSewa::whereNull('kontak')->count(),
                    'tanpa_unit' => VendorSewa::doesntHave('harga')->count(),
                    /*
                     | Provinsi yang BENAR-BENAR ada isinya, supaya saringan
                     | wilayah di lemon berupa pilihan dan bukan kotak ketik.
                     | Nama provinsi yang harus diketik persis akan salah eja
                     | sekali lalu memulangkan daftar kosong, dan kosong di
                     | situ terbaca sebagai "tidak ada vendor di sana".
                     */
                    'provinsi' => VendorSewa::whereNotNull('provinsi')
                        ->distinct()->orderBy('provinsi')->pluck('provinsi'),
                ],
            ],
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->periksa($request);

        /*
         | Nama yang sama tidak dibuat dua kali. Vendor ganda membelah
         | kontaknya: separuh unit menunjuk baris pertama, separuhnya baris
         | kedua, dan memperbarui nomor di salah satunya meninggalkan nomor
         | lama hidup di yang lain.
         */
        $ada = VendorSewa::whereRaw('LOWER(TRIM(nama)) = ?', [mb_strtolower($data['nama'])])->first();

        if ($ada) {
            return response()->json([
                'data' => $this->baris($ada->loadCount('harga')),
                'pesan' => "{$ada->nama} sudah ada di daftar vendor sewa.",
            ]);
        }

        $v = VendorSewa::create($data);

        $this->catat($request, 'tambah vendor sewa', ['nama' => $v->nama]);

        return response()->json([
            'data' => $this->baris($v->loadCount('harga')),
            'pesan' => 'Vendor ditambahkan.',
        ], 201);
    }

    public function update(VendorSewa $vendor, Request $request): JsonResponse
    {
        $vendor->update($this->periksa($request));

        $this->catat($request, 'ubah vendor sewa', ['nama' => $vendor->nama]);

        return response()->json([
            'data' => $this->baris($vendor->fresh()->loadCount('harga')),
            'pesan' => 'Vendor diperbarui.',
        ]);
    }

    public function destroy(VendorSewa $vendor, Request $request): JsonResponse
    {
        /*
         | Pesanan yang sudah memakainya adalah yang menahan, BUKAN daftar
         | harganya.
         |
         | Daftar harga hilang bersama vendornya dan itu memang benar — ia
         | cuma catatan belanja. Pesanan tidak: vendor_id di sana memakai
         | nullOnDelete, jadi menghapus vendor membuat pesanan lama kehilangan
         | keterangan dari siapa unitnya datang, dan itu tidak bisa
         | dibatalkan. Yang hampir selalu dimaksud admin adalah "jangan
         | tawarkan lagi", dan itu namanya mematikan.
         */
        $dipakai = $vendor->penyewaan()->count();

        if ($dipakai > 0 && ! $request->boolean('paksa')) {
            return response()->json([
                'pesan' => "{$vendor->nama} sudah dipakai {$dipakai} pesanan sewa. Matikan saja supaya tidak ditawarkan lagi, atau hapus paksa bila memang salah ketik.",
                'dipakai' => $dipakai,
            ], 422);
        }

        $unit = $vendor->harga()->count();

        $this->catat($request, 'hapus vendor sewa', [
            'nama' => $vendor->nama,
            'dipakai' => $dipakai,
            'unit' => $unit,
        ]);

        $vendor->delete();

        return response()->json([
            'pesan' => $unit > 0
                ? "Vendor dihapus beserta {$unit} harga unitnya. Pesanan yang memakainya tetap ada, hanya kehilangan keterangan vendornya."
                : 'Vendor dihapus.',
        ]);
    }

    /**
     * Isi satu vendor: unit apa yang ia punya, dan sudah dipakai apa saja.
     */
    public function rincian(VendorSewa $vendor, Request $request): JsonResponse
    {
        $harga = $vendor->harga()->with('unit')->get()
            ->sortBy(fn (HargaVendorSewa $h) => $h->unit?->name ?? '')
            ->map(fn (HargaVendorSewa $h) => $this->barisHarga($h))
            ->values();

        /*
         | Belanja lewat sewa, dan yang dijumlahkan HANYA pesanan yang
         | modalnya sudah dicatat. Pesanan yang modalnya kosong tidak dihitung
         | nol melainkan disebut jumlahnya tersendiri: "Rp 0 dari 12 pesanan"
         | dan "Rp 0 dari 0 pesanan" adalah dua keadaan yang sangat berbeda,
         | dan angka inilah yang dipakai menawar harga tahun depan.
         */
        $sewaSemua = $vendor->penyewaan()
            ->where('status', '!=', 'batal')
            ->orderByDesc('id')
            ->get();

        $bermodal = $sewaSemua->whereNotNull('modal');
        $belanja = (int) $bermodal->sum('modal');

        return response()->json(['data' => [
            'vendor' => $this->baris($vendor->loadCount('harga')),
            'harga' => $harga,
            'sewa' => $sewaSemua->take(10)->map(fn (PenyewaanKendaraan $s) => [
                'id' => $s->id,
                'kode' => $s->kode,
                'nama' => $s->nama,
                'kendaraan' => $s->nama_kendaraan,
                'tanggal_mulai' => $s->tanggal_mulai?->toDateString(),
                'durasi_label' => $s->durasi_label,
                'status' => $s->status,
                'status_label' => config("orcha.status_penyewaan.{$s->status}") ?? $s->status,
                'modal' => $s->modal,
                'modal_teks' => $s->modal === null ? null : RincianBiaya::rupiah((int) $s->modal),
            ])->values(),
            'sewa_jumlah' => $sewaSemua->count(),
            'sewa_tanpa_modal' => $sewaSemua->count() - $bermodal->count(),
            'belanja' => $belanja,
            'belanja_teks' => RincianBiaya::rupiah($belanja),
        ]]);
    }

    /**
     * Mencatat harga satu unit menurut vendor ini — menambah ATAU memperbarui.
     *
     * Satu jalan untuk keduanya, sebentuk dengan catatPenawaran(): dua jalan
     * berarti layar harus tahu lebih dulu apakah barisnya sudah ada, dan
     * tebakan itu salah tepat saat dua admin menyimpan bersamaan.
     */
    public function simpanHarga(VendorSewa $vendor, Request $request): JsonResponse
    {
        $data = $request->validate([
            'car_id' => ['required', 'integer', 'exists:cars,id'],
            /*
             | Semua harga boleh kosong, dan kosong berarti vendornya TIDAK
             | MELAYANI satuan itu. Dibedakan dari nol: nol membuat untungnya
             | terbaca sebesar seluruh harga jual, dan angka itu tampil
             | seperti hasil hitungan sehingga dipercaya.
             |
             | Batas atasnya ada supaya satu nol kelebihan tidak lolos. Harga
             | sewa harian tertinggi di katalog hari ini Rp 3,8 juta; seratus
             | juta sudah jauh di luar apa pun yang masuk akal, dan yang
             | ditahan di sini bukan penipuan melainkan salah ketik.
             */
            'harga_per_hari' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'harga_12_jam' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'harga_per_jam' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'harga_sopir' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'harga_luar_kota' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'catatan' => ['nullable', 'string', 'max:300'],
            'berlaku_sejak' => ['nullable', 'date'],
            'aktif' => ['nullable', 'boolean'],
        ]);

        $angka = ['harga_per_hari', 'harga_12_jam', 'harga_per_jam', 'harga_sopir', 'harga_luar_kota'];

        /*
         | Baris tanpa satu pun harga ditolak, dan ini tidak bisa ditegakkan
         | di skema: "minimal satu dari lima" bukan batasan kolom. Yang
         | ditahan bukan kecerobohan melainkan baris yang tampil di pilihan
         | vendor tanpa menjawab apa pun — admin melihat namanya, menekan
         | pilih, dan mendapat modal kosong.
         |
         | harga_sopir TIDAK ikut dihitung: sopir saja tanpa harga unit bukan
         | penawaran unit.
         */
        $adaAngka = collect($angka)
            ->reject(fn ($k) => $k === 'harga_sopir')
            ->contains(fn ($k) => ($data[$k] ?? null) !== null);

        if (! $adaAngka) {
            return response()->json([
                'pesan' => 'Isi minimal satu harga unit — per hari, 12 jam, per jam, atau luar kota. Harga sopir saja belum cukup untuk dipakai menghitung modal.',
            ], 422);
        }

        $baris = HargaVendorSewa::firstOrNew([
            'vendor_sewa_id' => $vendor->id,
            'car_id' => (int) $data['car_id'],
        ]);

        $baru = ! $baris->exists;

        $baris->fill([
            ...collect($angka)->mapWithKeys(fn ($k) => [$k => $data[$k] ?? null])->all(),
            'catatan' => $data['catatan'] ?? null,
            'berlaku_sejak' => $data['berlaku_sejak'] ?? null,
            'aktif' => array_key_exists('aktif', $data) ? (bool) $data['aktif'] : true,
        ])->save();

        $unit = Car::find($data['car_id']);

        $this->catat($request, $baru ? 'tambah harga vendor sewa' : 'ubah harga vendor sewa', [
            'vendor' => $vendor->nama,
            'unit' => $unit?->name ?? ('#'.$data['car_id']),
        ]);

        return response()->json([
            'data' => $this->barisHarga($baris->fresh()->load('unit')),
            'pesan' => $baru ? 'Harga unit dicatat.' : 'Harga unit diperbarui.',
        ], $baru ? 201 : 200);
    }

    public function hapusHarga(VendorSewa $vendor, HargaVendorSewa $harga, Request $request): JsonResponse
    {
        /*
         | Diperiksa, tidak dipercaya dari alamatnya. Tanpa ini sebuah id
         | harga milik vendor LAIN bisa dihapus lewat nomor vendor mana pun —
         | wewenang yang ditentukan oleh tebakan nomor.
         */
        abort_unless($harga->vendor_sewa_id === $vendor->id, 404);

        $unit = $harga->unit?->name ?? ('#'.$harga->car_id);
        $harga->delete();

        $this->catat($request, 'hapus harga vendor sewa', [
            'vendor' => $vendor->nama,
            'unit' => $unit,
        ]);

        return response()->json(['pesan' => 'Harga unit dihapus.']);
    }

    /**
     * Vendor mana saja yang punya unit tertentu — arah sebaliknya.
     *
     * Dipakai layar Armada: dibuka dari unitnya, bukan dari vendornya. Arah
     * ini tidak bisa dijawab rincian() tanpa membuka tiap vendor satu per
     * satu, dan itulah pertanyaan yang justru paling sering diajukan.
     */
    public function perUnit(Car $kendaraan): JsonResponse
    {
        $harga = HargaVendorSewa::where('car_id', $kendaraan->id)
            ->with(['vendor', 'unit'])
            ->get()
            ->sortBy(fn (HargaVendorSewa $h) => [
                // Yang dimatikan paling bawah: ia tidak bisa dipilih, dan
                // baris yang tidak bisa dipilih di tengah daftar membuat
                // urutan harganya terbaca salah.
                $h->aktif ? 0 : 1,
                $h->harga_per_hari === null ? 1 : 0,
                $h->harga_per_hari ?? 0,
            ])
            ->map(fn (HargaVendorSewa $h) => $this->barisHarga($h))
            ->values();

        return response()->json(['data' => [
            'unit' => [
                'id' => $kendaraan->id,
                'nama' => $kendaraan->name,
                'sebutan' => $kendaraan->sebutan_lengkap,
                // Harga jual KITA, untuk dibandingkan sebaris dengan harga
                // vendornya. Tanpa pembanding ini angka vendor cuma angka.
                'harga_per_hari' => $kendaraan->price_per_day,
                'harga_12_jam' => $kendaraan->harga_12_jam,
                'harga_per_jam' => $kendaraan->harga_per_jam,
                'harga_sopir' => $kendaraan->harga_sopir,
                'harga_luar_kota' => $kendaraan->harga_luar_kota,
            ],
            'vendor' => $harga,
        ]]);
    }

    /** @return array<string, mixed> */
    private function periksa(Request $request): array
    {
        $data = $request->validate([
            'nama' => ['required', 'string', 'min:2', 'max:120'],
            // Nomor TIDAK dipaksa berformat angka: "0812xxx (Pak Budi)"
            // justru bentuk yang paling berguna saat menelepon.
            'kontak' => ['nullable', 'string', 'max:120'],
            // Kosong berarti MELAYANI DI MANA SAJA, bukan belum diisi.
            'provinsi' => ['nullable', 'string', 'max:80'],
            'catatan' => ['nullable', 'string', 'max:300'],
            'aktif' => ['nullable', 'boolean'],
        ]);

        $data['aktif'] = array_key_exists('aktif', $data) ? (bool) $data['aktif'] : true;

        // Dirapikan di sini, bukan hanya di hook model: pencarian kembaran di
        // store() membandingkan nama ini dengan yang SUDAH tersimpan, dan yang
        // tersimpan selalu sudah rapi. Tanpa ini "po sumber   jaya" lolos
        // sebagai vendor baru di sebelah "PO Sumber Jaya".
        $data['nama'] = trim(preg_replace('/\s+/', ' ', $data['nama']));

        return $data;
    }

    /** @return array<string, mixed> */
    private function baris(VendorSewa $v): array
    {
        $omzet = (int) ($v->sewa_omzet ?? 0);
        $modal = (int) ($v->sewa_modal ?? 0);

        return [
            'id' => $v->id,
            'nama' => $v->nama,
            'kontak' => $v->kontak,
            'provinsi' => $v->provinsi,
            'catatan' => $v->catatan,
            'aktif' => $v->aktif,
            // Berapa unit yang terdaftar padanya — angka yang menjawab
            // "kenapa vendor ini tidak pernah muncul di pilihan".
            'jumlah_unit' => (int) ($v->harga_count ?? 0),
            'sewa_pesanan' => (int) ($v->sewa_pesanan ?? 0),
            'sewa_terakhir' => $v->sewa_terakhir,
            /*
             | null, BUKAN nol, saat belum ada satu pun pesanan yang modalnya
             | dicatat. Margin 0% berarti "dijual seharga modalnya" — jawaban
             | yang sangat berbeda dari "belum bisa dihitung", dan yang
             | pertama membuat vendor yang belum pernah dicatat modalnya
             | terbaca sebagai vendor terburuk.
             */
            'sewa_margin_persen' => $omzet > 0 ? round(($omzet - $modal) / $omzet * 100, 1) : null,
            'diubah_pada' => $v->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function barisHarga(HargaVendorSewa $h): array
    {
        return [
            'id' => $h->id,
            'vendor_sewa_id' => $h->vendor_sewa_id,
            'vendor' => $h->vendor?->nama,
            'car_id' => $h->car_id,
            'unit' => $h->unit?->name,
            'unit_sebutan' => $h->unit?->sebutan_lengkap,
            // null = tidak melayani satuan itu. Nol berarti gratis.
            'harga_per_hari' => $h->harga_per_hari,
            'harga_12_jam' => $h->harga_12_jam,
            'harga_per_jam' => $h->harga_per_jam,
            'harga_sopir' => $h->harga_sopir,
            'harga_luar_kota' => $h->harga_luar_kota,
            /*
             | Selisih terhadap harga jual harian KITA, dihitung di sini
             | sekali. Dihitung di layar, dua layar akan menghitungnya dengan
             | dua rumus — dan selisih margin adalah angka yang dipakai
             | menawar.
             */
            'margin_harian' => $this->marginHarian($h),
            'catatan' => $h->catatan,
            'berlaku_sejak' => $h->berlaku_sejak?->toDateString(),
            'aktif' => $h->aktif,
        ];
    }

    /** Margin harian dalam persen; null bila salah satu angkanya belum ada. */
    private function marginHarian(HargaVendorSewa $h): ?float
    {
        $jual = (int) ($h->unit?->price_per_day ?? 0);
        $modal = $h->harga_per_hari;

        if ($modal === null || $jual < 1) {
            return null;
        }

        return round(($jual - $modal) / $jual * 100, 1);
    }
}
