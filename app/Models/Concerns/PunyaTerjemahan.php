<?php

namespace App\Models\Concerns;

use App\Jobs\TerjemahkanBaris;
use App\Models\Terjemahan;
use App\Support\Bahasa;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/*
 | Dipakai model katalog yang isinya dibaca pengunjung: destinasi, paket,
 | kendaraan. Model yang memakainya WAJIB punya:
 |
 |     public array $kolomTerjemahan = ['nama', 'keterangan'];
 |
 | Kaitnya di event `saved` model, BUKAN di controller API. Alasannya: isi
 | katalog bisa berubah dari mana saja — API lemon, seeder, perintah artisan,
 | tinker, impor. Mengaitkannya di satu controller berarti jalur lain
 | meninggalkan terjemahan basi tanpa ada yang tahu.
 */
trait PunyaTerjemahan
{
    public static function bootPunyaTerjemahan(): void
    {
        static::saved(function ($model) {
            if ($model->kolomTerjemahanBerubah()) {
                TerjemahkanBaris::untuk($model);
            }
        });

        static::deleted(function ($model) {
            $model->terjemahan()->delete();
        });
    }

    public function terjemahan(): MorphMany
    {
        return $this->morphMany(Terjemahan::class, 'sumberable', 'sumber_tipe', 'sumber_id');
    }

    /**
     * Teks satu kolom dalam bahasa halaman yang sedang dibuka.
     *
     * Memulangkan teks Indonesianya bila:
     *   - halamannya memang Indonesia,
     *   - terjemahannya belum ada, atau
     *   - teks Indonesianya sudah berubah sejak terjemahan itu dibuat.
     *
     * Ketiganya keadaan normal, bukan galat. Yang tidak boleh terjadi adalah
     * memajang terjemahan yang isinya sudah tidak sama dengan sumbernya.
     */
    public function teks(string $kolom): mixed
    {
        $asli = $this->{$kolom};

        if (! Bahasa::inggris() || $asli === null || $asli === '' || $asli === []) {
            return $asli;
        }

        $baris = $this->terjemahan
            ->firstWhere(fn (Terjemahan $t) => $t->kolom === $kolom && $t->bahasa === Bahasa::kini());

        if (! $baris?->masihBerlaku(self::rataTeks($asli))) {
            return $asli;
        }

        /*
         | Kolom berisi DAFTAR disimpan sebagai JSON di kolom teks. Kalau
         | JSON-nya rusak — misalnya terjemahan lama dari format berbeda —
         | yang dipulangkan tetap aslinya, bukan senarai setengah jadi yang
         | merontokkan markah di halaman.
         */
        if (is_array($asli)) {
            $daun = json_decode($baris->teks, true);

            if (! is_array($daun)) {
                return $asli;
            }

            /*
             | UTUH atau tidak sama sekali.
             |
             | Satu daun yang tidak punya terjemahan membuat daftarnya
             | separuh Inggris separuh Indonesia — dan daftar seperti itu
             | terbaca seperti halaman yang rusak, lebih buruk daripada
             | daftar yang seluruhnya Bahasa Indonesia.
             */
            foreach (array_keys(self::daunTeks($asli)) as $jalur) {
                if (! isset($daun[$jalur])) {
                    return $asli;
                }
            }

            /*
             | Yang disimpan DAUNNYA saja, bukan seluruh bentuknya. Dengan
             | begitu bentuk aslinya selalu yang dipakai: jumlah hari, urutan
             | agenda, dan jamnya tidak mungkin bergeser gara-gara
             | terjemahan, seburuk apa pun isinya.
             */
            return self::pasangDaun($asli, $daun);
        }

        return $baris->teks;
    }

    /**
     * Bentuk datar sebuah nilai, untuk dihitung sidik jarinya.
     *
     * Daftar dan teks biasa harus menghasilkan sidik jari dengan cara yang
     * sama persis di sini dan di tempat terjemahannya disimpan — kalau tidak,
     * tiap terjemahan langsung dianggap kedaluwarsa begitu dibuat, dan
     * halaman Inggris tidak pernah berubah tanpa satu pun galat.
     */
    public static function rataTeks(mixed $nilai): string
    {
        return is_array($nilai) ? json_encode(array_values($nilai), JSON_UNESCAPED_UNICODE) : (string) $nilai;
    }

    /**
     * Daun teks di dalam sebuah nilai bersarang, sebagai jalur => teks.
     *
     * Dipakai itinerary, yang bentuknya daftar hari berisi daftar agenda:
     * [{hari, agenda: [{jam, kegiatan}]}]. Yang diambil hanya daun yang
     * memang kalimat.
     *
     * JAM DILEWATI dengan sengaja. "20.00" itu waktu, bukan kata, dan
     * mengirimnya ke penerjemah bukan cuma mubazir — mesin bebas
     * mengubahnya jadi "8:00 PM" atau membalik titiknya jadi koma, dan
     * jadwal yang berubah bentuk di satu bahasa membuat dua halaman
     * menyebut jam berangkat yang terlihat berbeda.
     */
    public static function daunTeks(mixed $nilai, string $awalan = ''): array
    {
        if (is_string($nilai)) {
            return preg_match('/\p{L}{3}/u', $nilai) ? [$awalan => $nilai] : [];
        }

        if (! is_array($nilai)) {
            return [];
        }

        $hasil = [];

        foreach ($nilai as $kunci => $isi) {
            $jalur = $awalan === '' ? (string) $kunci : $awalan.'.'.$kunci;
            $hasil += self::daunTeks($isi, $jalur);
        }

        return $hasil;
    }

    /** Pasang kembali daun yang sudah diterjemahkan ke bentuk aslinya. */
    public static function pasangDaun(mixed $nilai, array $baru, string $awalan = ''): mixed
    {
        if (is_string($nilai)) {
            return $baru[$awalan] ?? $nilai;
        }

        if (! is_array($nilai)) {
            return $nilai;
        }

        $hasil = [];

        foreach ($nilai as $kunci => $isi) {
            $jalur = $awalan === '' ? (string) $kunci : $awalan.'.'.$kunci;
            $hasil[$kunci] = self::pasangDaun($isi, $baru, $jalur);
        }

        return $hasil;
    }

    /** Kolom yang isinya layak diterjemahkan, sudah dibuang yang kosong. */
    public function kolomTerjemahanTerisi(): array
    {
        $hasil = [];

        foreach ($this->kolomTerjemahan ?? [] as $kolom) {
            $nilai = $this->{$kolom};

            if (is_string($nilai) && trim($nilai) !== '') {
                $hasil[$kolom] = $nilai;
            }

            // Daftar — termasuk yang bersarang seperti itinerary. Yang
            // diambil daun teksnya; jam dan angka dilewati di daunTeks().
            if (is_array($nilai) && self::daunTeks($nilai) !== []) {
                $hasil[$kolom] = $nilai;
            }
        }

        return $hasil;
    }

    public function kolomTerjemahanBerubah(): bool
    {
        foreach ($this->kolomTerjemahan ?? [] as $kolom) {
            if ($this->wasChanged($kolom) || $this->wasRecentlyCreated) {
                return true;
            }
        }

        return false;
    }
}
