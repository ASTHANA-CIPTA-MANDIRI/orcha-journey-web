<?php

namespace App\Support\FindYourJourney;

/**
 * Pertanyaan kuis dan tipe pelancong, DIBACA dari halaman kuisnya sendiri.
 *
 * Kenapa dibaca, bukan disalin ke sini?
 *
 * Yang disimpan per peserta hanya lima huruf — "EFKTE" — satu huruf per
 * pertanyaan. Tanpa teks pertanyaannya, lima huruf itu tidak bisa dibaca
 * siapa pun di layar admin, dan satu-satunya tempat teks itu ada adalah
 * public/find-your-journey/index.html.
 *
 * Menyalinnya ke PHP berarti dua salinan yang harus diubah bersama-sama,
 * dan yang satu TIDAK akan ikut berubah: halaman kuisnya berkas statis yang
 * disunting sendiri, jauh dari kode ini. Begitu satu pertanyaan diganti, layar
 * admin tetap menampilkan pertanyaan lama di sebelah jawaban baru — salah
 * tanpa satu pun galat. Dibaca langsung, tidak ada yang bisa meleset.
 *
 * Kalau pembacaannya gagal, hasilnya larik kosong dan pemanggilnya menampilkan
 * hurufnya apa adanya. Itu disengaja: huruf mentah kurang berguna, tapi tidak
 * pernah menyesatkan.
 */
class KuisFindYourJourney
{
    /**
     * Daftar pertanyaan beserta pilihan jawabannya.
     *
     * @return array<int, array{pertanyaan: string, pilihan: array<string, string>}>
     */
    public function pertanyaan(): array
    {
        $isi = $this->halaman();

        if ($isi === null) {
            return [];
        }

        preg_match_all('/\{t:"((?:[^"\\\\]|\\\\.)*)",o:\[(.*?)\]\}/', $isi, $cocok, PREG_SET_ORDER);

        $hasil = [];

        foreach ($cocok as $baris) {
            preg_match_all('/\["((?:[^"\\\\]|\\\\.)*)","([A-Z])"\]/', $baris[2], $pilihan, PREG_SET_ORDER);

            // Pertanyaan tanpa pilihan yang terbaca dilewati, bukan disimpan
            // kosong: pertanyaan kosong di layar admin terbaca sebagai data
            // peserta yang hilang.
            if ($pilihan === []) {
                continue;
            }

            $hasil[] = [
                'pertanyaan' => $this->teks($baris[1]),
                'pilihan' => collect($pilihan)
                    ->mapWithKeys(fn ($p) => [$p[2] => $this->teks($p[1])])
                    ->all(),
            ];
        }

        return $hasil;
    }

    /**
     * Nama tipe pelancong per huruf: E => "Si Penjelajah", dan seterusnya.
     *
     * Dipakai menerjemahkan huruf jawaban jadi kecenderungan yang bisa dibaca,
     * juga untuk jawaban pada pertanyaan yang sudah tidak ada lagi di kuis.
     *
     * @return array<string, string>
     */
    public function tipe(): array
    {
        $isi = $this->halaman();

        if ($isi === null) {
            return [];
        }

        preg_match_all('/^\s*([A-Z]):\{name:"([^"]*)",title:"([^"]*)"/m', $isi, $cocok, PREG_SET_ORDER);

        return collect($cocok)->mapWithKeys(fn ($p) => [$p[1] => $p[3]])->all();
    }

    /**
     * Lima huruf jawaban dirangkai jadi baris yang bisa dibaca admin.
     *
     * Jumlah hurufnya TIDAK harus sama dengan jumlah pertanyaan. Peserta lama
     * menjawab kuis yang pertanyaannya lebih sedikit, dan jawaban yang tidak
     * punya pasangan pertanyaan tetap ditampilkan — dibuang, ia hilang tanpa
     * jejak dan tidak ada yang tahu peserta itu pernah menjawabnya.
     *
     * @return array<int, array{nomor: int, pertanyaan: ?string, jawaban: ?string, tipe: string, tipe_nama: ?string}>
     */
    public function rinci(?string $jawaban): array
    {
        $huruf = preg_split('//u', strtoupper(trim((string) $jawaban)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($huruf === []) {
            return [];
        }

        $pertanyaan = $this->pertanyaan();
        $tipe = $this->tipe();

        return collect($huruf)->values()->map(fn ($h, $i) => [
            'nomor' => $i + 1,
            'pertanyaan' => $pertanyaan[$i]['pertanyaan'] ?? null,
            'jawaban' => $pertanyaan[$i]['pilihan'][$h] ?? null,
            'tipe' => $h,
            'tipe_nama' => $tipe[$h] ?? null,
        ])->all();
    }

    private function halaman(): ?string
    {
        $jalur = public_path('find-your-journey/index.html');

        if (! is_file($jalur)) {
            return null;
        }

        $isi = @file_get_contents($jalur);

        return $isi === false ? null : $isi;
    }

    /** Lolos-urai escape JavaScript yang mungkin ada di teksnya. */
    private function teks(string $mentah): string
    {
        return stripcslashes($mentah);
    }
}
