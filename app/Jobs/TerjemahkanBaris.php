<?php

namespace App\Jobs;

use App\Models\Terjemahan;
use App\Services\Penerjemah;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/*
 | Menerjemahkan satu baris katalog, di antrean.
 |
 | DI ANTREAN, bukan saat menyimpan. Admin yang menekan "Simpan" di lemon
 | tidak boleh menunggu panggilan ke penyedia terjemahan selesai: jaringan
 | lambat atau penyedia yang sedang mati akan terasa sebagai "lemon-nya
 | lemot", atau lebih buruk, sebagai penyimpanan yang gagal — padahal
 | datanya sudah tersimpan dengan selamat.
 |
 | Gagal menerjemahkan BUKAN gagal menyimpan. Barisnya tetap ada, halaman
 | Inggris memulangkan teks Indonesianya, dan percobaan berikutnya terjadi
 | sendiri saat baris itu disimpan lagi.
 */
class TerjemahkanBaris implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public string $kelas,
        public int|string $id,
        public string $bahasa = 'en',
    ) {}

    /** Antrekan untuk satu model, bila fiturnya memang dinyalakan. */
    public static function untuk(Model $model, string $bahasa = 'en'): void
    {
        if (! config('orcha.terjemahan.aktif')) {
            return;
        }

        self::dispatch($model::class, $model->getKey(), $bahasa);
    }

    public function handle(Penerjemah $penerjemah): void
    {
        if (! $penerjemah->aktif()) {
            return;
        }

        $model = $this->kelas::find($this->id);

        if (! $model) {
            return;
        }

        $kolom = $model->kolomTerjemahanTerisi();

        if ($kolom === []) {
            return;
        }

        /*
         | Yang sudah diperbaiki tangan TIDAK ikut dikirim ulang. Terjemahan
         | manual selalu lebih benar daripada tebakan mesin, dan menimpanya
         | diam-diam berarti perbaikan yang sama harus dikerjakan berulang
         | kali tanpa ada yang mengerti kenapa ia hilang terus.
         */
        $manual = $model->terjemahan()
            ->where('bahasa', $this->bahasa)
            ->where('sumber', 'manual')
            ->pluck('kolom')
            ->all();

        $kolom = array_diff_key($kolom, array_flip($manual));

        if ($kolom === []) {
            return;
        }

        /*
         | Kolom berisi daftar diratakan jadi "fasilitas.0", "fasilitas.1",
         | dan seterusnya. Dikirim butir per butir, bukan satu teks panjang
         | yang dipisah baris: mesin penerjemah bebas menggabungkan atau
         | memecah baris, dan daftar yang pulang dengan jumlah butir berbeda
         | akan memasangkan keterangan ke butir yang salah.
         */
        $datar = [];

        foreach ($kolom as $nama => $nilai) {
            if (is_array($nilai)) {
                foreach ($model::daunTeks($nilai) as $jalur => $teks) {
                    $datar["{$nama}|{$jalur}"] = $teks;
                }

                continue;
            }

            $datar[$nama] = $nilai;
        }

        $mentah = $penerjemah->terjemahkan($datar, 'id', $this->bahasa);

        // Dirangkai kembali; daftar yang TIDAK utuh dibuang seluruhnya.
        $hasil = [];

        foreach ($kolom as $nama => $nilai) {
            if (! is_array($nilai)) {
                if (isset($mentah[$nama])) {
                    $hasil[$nama] = $mentah[$nama];
                }

                continue;
            }

            $daun = [];

            foreach ($model::daunTeks($nilai) as $jalur => $_) {
                if (! isset($mentah["{$nama}|{$jalur}"])) {
                    $daun = null;
                    break;
                }

                $daun[$jalur] = $mentah["{$nama}|{$jalur}"];
            }

            if ($daun !== null) {
                $hasil[$nama] = json_encode($daun, JSON_UNESCAPED_UNICODE);
            }
        }

        foreach ($hasil as $nama => $teks) {
            $model->terjemahan()->updateOrCreate(
                ['kolom' => $nama, 'bahasa' => $this->bahasa],
                [
                    'teks' => $teks,
                    'sidik_jari' => Terjemahan::sidikJari($model::rataTeks($kolom[$nama])),
                    'sumber' => 'otomatis',
                ],
            );
        }

        $gagal = array_diff(array_keys($kolom), array_keys($hasil));

        if ($gagal !== []) {
            Log::warning('Sebagian kolom gagal diterjemahkan', [
                'model' => $this->kelas,
                'id' => $this->id,
                'kolom' => array_values($gagal),
            ]);
        }
    }
}
