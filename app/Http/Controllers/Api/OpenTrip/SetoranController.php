<?php

namespace App\Http\Controllers\Api\OpenTrip;

use App\Http\Controllers\Api\ApiController;
use App\Models\OpenTrip\PendaftaranOpenTrip;
use App\Models\OpenTrip\SetoranPeserta;
use App\Support\RincianBiaya;
use App\Support\SetoranRombongan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Siapa di rombongan yang sudah menyetor ke panitianya.
 *
 * Pertanyaan ini ditanyakan setiap hari pada rombongan study tour dan sebelum
 * ini tidak punya tempat di mana pun. Yang tersimpan hanya uang yang sampai ke
 * KAMI — satu baris "transfer Rp 20.000.000 dari panitia" — sementara yang
 * ditanyakan bendahara kelas adalah "Rani sudah bayar belum?". Jawabannya ada
 * di buku tulis, dan buku tulis itu hilang bersama orangnya.
 *
 * YANG MENENTUKAN: setoran di sini TIDAK mengurangi tagihan pesanan. Uangnya
 * masih di tangan panitia; yang mengurangi tagihan tetap KonfirmasiPembayaran,
 * yaitu saat uang itu benar-benar masuk rekening kami. Menjumlahkannya berarti
 * laporan mengakui uang yang belum pernah kami terima — dan omzet yang
 * mengakui uang orang lain adalah cacat yang paling sulit ditemukan
 * belakangan, karena angkanya kelihatan masuk akal.
 *
 * Justru SELISIHNYA yang berharga, dan ia dikirim di setiap balasan.
 */
class SetoranController extends ApiController
{
    public function index(PendaftaranOpenTrip $pendaftaran): JsonResponse
    {
        return response()->json([
            'data' => [
                'ringkasan' => SetoranRombongan::untuk($pendaftaran),
                'riwayat' => SetoranPeserta::milik($pendaftaran->kode)
                    ->orderByDesc('tanggal')
                    ->orderByDesc('id')
                    ->get()
                    ->map(fn ($satu) => $this->baris($satu))
                    ->all(),
            ],
        ]);
    }

    public function store(PendaftaranOpenTrip $pendaftaran, Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama_peserta' => ['required', 'string', 'max:120'],
            // Minimal seribu, sama dengan isian uang lain: setoran nol tidak
            // menyetor apa pun tetapi ikut menandai pesertanya "sudah setor",
            // dan itu jawaban yang salah untuk pertanyaan utama layar ini.
            'nominal' => ['required', 'integer', 'min:1000', 'max:10000000000'],
            'tanggal' => ['required', 'date', 'before_or_equal:today'],
            'cara' => ['nullable', 'in:tunai,transfer'],
            'catatan' => ['nullable', 'string', 'max:191'],
        ], [], [
            'nama_peserta' => 'nama peserta',
            'nominal' => 'nominal',
            'tanggal' => 'tanggal setor',
        ]);

        $setoran = SetoranPeserta::create($data + [
            'kode_pendaftaran' => $pendaftaran->kode,
            'dicatat_oleh' => $request->attributes->get('admin_pemanggil'),
        ]);

        $this->catat($request, 'catat setoran peserta', [
            'kode' => $pendaftaran->kode,
            'peserta' => $setoran->nama_peserta,
            'nominal' => $setoran->nominal,
        ]);

        return response()->json([
            'pesan' => 'Setoran '.RincianBiaya::rupiah((int) $setoran->nominal)
                .' dari '.$setoran->nama_peserta.' dicatat.',
            'data' => [
                'baris' => $this->baris($setoran),
                // Ringkasannya ikut dikirim supaya layar tidak perlu menembak
                // dua kali untuk satu tekanan tombol — dan supaya angka di
                // kartunya tidak pernah tertinggal satu langkah.
                'ringkasan' => SetoranRombongan::untuk($pendaftaran->fresh()),
            ],
        ], 201);
    }

    /**
     * Menghapus setoran yang salah catat.
     *
     * Boleh dihapus, dan itu berbeda dari pembayaran: baris ini bukan uang
     * yang masuk ke kas kami, melainkan catatan pembukuan panitia yang kami
     * bantu simpan. Salah ketik nominal setoran satu anak harus bisa
     * dibetulkan tanpa menyisakan baris penyeimbang yang tidak dimengerti
     * siapa pun. Tetap tercatat di jejak audit.
     */
    public function destroy(PendaftaranOpenTrip $pendaftaran, SetoranPeserta $setoran, Request $request): JsonResponse
    {
        // Setoran milik pesanan LAIN tidak boleh terhapus lewat alamat pesanan
        // ini: nomor di alamat bisa diganti siapa pun yang bisa memanggil API.
        abort_unless($setoran->kode_pendaftaran === $pendaftaran->kode, 404);

        $this->catat($request, 'hapus setoran peserta', [
            'kode' => $pendaftaran->kode,
            'peserta' => $setoran->nama_peserta,
            'nominal' => $setoran->nominal,
        ]);

        $setoran->delete();

        return response()->json([
            'pesan' => 'Setoran dihapus.',
            'data' => ['ringkasan' => SetoranRombongan::untuk($pendaftaran->fresh())],
        ]);
    }

    /** @return array<string, mixed> */
    private function baris(SetoranPeserta $satu): array
    {
        return [
            'id' => (int) $satu->id,
            'nama_peserta' => $satu->nama_peserta,
            'nominal' => (int) $satu->nominal,
            'nominal_teks' => RincianBiaya::rupiah((int) $satu->nominal),
            'tanggal' => $satu->tanggal?->toDateString(),
            'cara' => $satu->cara,
            'catatan' => $satu->catatan,
            'dicatat_oleh' => $satu->dicatat_oleh,
            'dibuat_pada' => $satu->created_at?->toIso8601String(),
        ];
    }
}
