<?php

namespace App\Services\Penerjemah;

use App\Services\Penerjemah;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 | DeepL. Dipilih karena mendukung Indonesia→Inggris, punya paket gratis
 | 500.000 huruf per bulan — jauh di atas kebutuhan katalog seukuran ini —
 | dan menghormati penanda "jangan terjemahkan".
 |
 | Nama tempat TIDAK boleh diterjemahkan. "Malioboro" yang berubah jadi
 | sesuatu yang lain membuat halaman Inggris menyebut tempat yang tidak ada
 | di peta, dan pengunjung yang mencarinya tidak akan menemukan apa pun.
 | Karena itu tiap nama pada config('orcha.terjemahan.jangan_terjemahkan')
 | dibungkus <x> sebelum dikirim, penanda yang memang disediakan DeepL untuk
 | melindungi sepotong teks.
 */
class PenerjemahDeepL implements Penerjemah
{
    public function aktif(): bool
    {
        return filled(config('orcha.terjemahan.deepl_kunci'));
    }

    public function terjemahkan(array $teks, string $dari = 'id', string $ke = 'en'): array
    {
        if (! $this->aktif() || $teks === []) {
            return [];
        }

        $kunci = array_keys($teks);
        $isi = array_map(fn (string $t) => $this->lindungiNama($t), array_values($teks));

        try {
            $jawaban = Http::asForm()
                ->timeout(20)
                ->withHeaders(['Authorization' => 'DeepL-Auth-Key '.config('orcha.terjemahan.deepl_kunci')])
                ->post(config('orcha.terjemahan.deepl_alamat'), [
                    'text' => $isi,
                    'source_lang' => strtoupper($dari),
                    'target_lang' => strtoupper($ke) === 'EN' ? 'EN-GB' : strtoupper($ke),
                    'tag_handling' => 'xml',
                    'ignore_tags' => 'x',
                ]);
        } catch (\Throwable $e) {
            Log::error('Terjemahan DeepL gagal: '.$e->getMessage());

            return [];
        }

        if (! $jawaban->successful()) {
            Log::error('Terjemahan DeepL ditolak', ['kode' => $jawaban->status()]);

            return [];
        }

        $hasil = [];

        foreach ($jawaban->json('translations', []) as $urutan => $satu) {
            $nilai = $this->bukaNama((string) ($satu['text'] ?? ''));

            if (isset($kunci[$urutan]) && trim($nilai) !== '') {
                $hasil[$kunci[$urutan]] = $nilai;
            }
        }

        return $hasil;
    }

    private function lindungiNama(string $teks): string
    {
        foreach (config('orcha.terjemahan.jangan_terjemahkan', []) as $nama) {
            $teks = preg_replace('/\b'.preg_quote($nama, '/').'\b/u', '<x>'.$nama.'</x>', $teks);
        }

        return $teks;
    }

    private function bukaNama(string $teks): string
    {
        return str_replace(['<x>', '</x>'], '', $teks);
    }
}
