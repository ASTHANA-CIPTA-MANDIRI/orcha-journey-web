<?php

namespace App\Http\Controllers\Api\FindYourJourney;

use App\Http\Controllers\Api\ApiController;
use App\Models\FindYourJourney\Peserta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Peserta kuis "Find Your Journey".
 *
 * `simpan()` adalah SATU-SATUNYA jalur yang terbuka untuk umum di API ini —
 * halamannya statis, tanpa sesi dan tanpa token CSRF, jadi tidak bisa lewat
 * jalur berkunci seperti jalur admin lainnya. Karena itu ia dijaga sendiri:
 * dibatasi laju per IP di berkas rute, divalidasi ketat di sini, dan yang
 * disimpan HANYA kolom yang dikenal.
 */
class PesertaController extends ApiController
{
    /** Terbuka untuk umum — dipanggil halaman statis Find Your Journey. */
    public function simpan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'voucher' => ['required', 'string', 'max:24', 'regex:/^ORCHA-[A-Z0-9]{3,16}$/'],
            'nama' => ['required', 'string', 'max:120'],
            'wa' => ['required', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'instansi' => ['nullable', 'string', 'max:150'],
            'jabatan' => ['nullable', 'string', 'max:120'],
            'minat' => ['nullable', 'array', 'max:12'],
            'minat.*' => ['string', 'max:60'],
            'rencana' => ['nullable', 'string', 'max:40'],
            'gathering' => ['nullable', 'string', 'max:40'],
            'tipe' => ['nullable', 'string', 'max:40'],
            'jawaban' => ['nullable', 'string', 'max:20'],

            /*
             | Destinasi akhir dan tempat pilihannya. Panjangnya mengikuti
             | kolomnya (80/120) supaya kiriman yang kepanjangan ditolak di
             | sini dengan pesan yang jelas, bukan terpotong diam-diam oleh
             | basis data — nama tempat yang terpotong lebih menyesatkan
             | daripada kolom kosong saat staf menelepon.
             */
            'wilayah' => ['nullable', 'string', 'max:80'],
            'tempat' => ['nullable', 'string', 'max:120'],
            'diisi_pada' => ['nullable', 'date'],
        ]);

        /*
         | updateOrCreate, bukan create.
         |
         | Halaman menyimpan kiriman yang gagal ke antrean di peramban dan
         | mencobanya lagi nanti. Tanpa ini, satu peserta yang jaringannya
         | sempat putus akan masuk dua kali — dan jumlah peserta di laporan
         | menggelembung tanpa ada yang menyadarinya.
         |
         | Kode voucher dibuat di peramban dan sudah dipakai sebagai
         | identitas peserta di layar hasil, jadi ia kunci alaminya.
         */
        $peserta = Peserta::updateOrCreate(
            ['voucher' => $data['voucher']],
            $data + ['ip' => $request->ip()]
        );

        return response()->json([
            'ok' => true,
            'voucher' => $peserta->voucher,
        ], $peserta->wasRecentlyCreated ? 201 : 200);
    }

    /** Daftar peserta untuk dashboard admin di lemon (jalur berkunci). */
    public function index(Request $request): JsonResponse
    {
        $daftar = Peserta::query()
            ->when($request->string('cari')->toString(), fn ($q, $cari) => $q->where(
                fn ($sub) => $sub->where('nama', 'like', "%{$cari}%")
                    ->orWhere('wa', 'like', "%{$cari}%")
                    ->orWhere('email', 'like', "%{$cari}%")
                    ->orWhere('instansi', 'like', "%{$cari}%")
                    ->orWhere('voucher', 'like', "%{$cari}%")
            ))
            ->when($request->string('gathering')->toString(), fn ($q, $g) => $q->where('gathering', $g))
            ->when($request->string('tipe')->toString(), fn ($q, $t) => $q->where('tipe', $t))
            ->latest('id')
            ->paginate($this->perHalaman($request));

        /*
         | Memakai halamanDipeta(), BUKAN $daftar->toArray().
         |
         | Bentuk meta paginasi ditulis sekali di ApiController dan dibaca
         | penomoran halaman di lemon apa adanya. Bentuk bawaan Laravel
         | memakai nama lain (current_page, last_page), jadi tombol halamannya
         | diam-diam berhenti bekerja — tanpa galat apa pun, dan admin hanya
         | melihat halaman pertama selamanya.
         |
         | Dua angka tambahan di bawah adalah yang paling dicari staf sesudah
         | pameran, dan keduanya TIDAK ikut tersaring: yang dipakai menilai
         | hasil pameran keseluruhannya, bukan halaman yang sedang dilihat.
         */
        return $this->halamanDipeta(
            $daftar,
            fn () => $daftar->getCollection()->map(fn (Peserta $p) => [
                'id' => $p->id,
                'voucher' => $p->voucher,
                'nama' => $p->nama,
                'wa' => $p->wa,
                'email' => $p->email,
                'instansi' => $p->instansi,
                'jabatan' => $p->jabatan,
                'minat' => $p->minat ?? [],
                'minat_teks' => $p->minat_teks,
                'rencana' => $p->rencana,
                'gathering' => $p->gathering,
                'tipe' => $p->tipe,
                'jawaban' => $p->jawaban,
                'wilayah' => $p->wilayah,
                'tempat' => $p->tempat,
                'diisi_pada' => optional($p->diisi_pada)->toIso8601String(),
                'dibuat_pada' => $p->created_at?->toIso8601String(),
            ])->all(),
            [
                'total_peserta' => Peserta::count(),
                'prospek_gathering' => Peserta::where('gathering', 'Ya, sedang direncanakan')->count(),
                'trip_dekat' => Peserta::where('rencana', '< 3 bulan')->count(),
            ],
        );
    }
}
