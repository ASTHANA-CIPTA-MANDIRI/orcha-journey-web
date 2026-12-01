<?php

namespace App\Console\Commands;

use App\Models\Blog\Artikel;
use App\Models\Etalase\DestinationPopuler;
use App\Models\Etalase\Testimoni;
use App\Models\PaketWisata\TravelPackage;
use App\Models\Terjemahan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/*
 | Mengisi terjemahan isi katalog dari berkas, bukan dari mesin.
 |
 | Dipakai untuk isi yang sudah ada sekarang, dan untuk memperbaiki hasil
 | mesin yang keliru. Yang ditulis perintah ini ditandai 'manual', jadi
 | penerjemah otomatis tidak akan pernah menimpanya.
 |
 | KUNCINYA teks Indonesianya, BUKAN nomor baris. Nomor baris di komputer
 | dan di server berbeda — berkas yang dikunci pada nomor baris akan
 | memasang terjemahan Danau Toba ke destinasi yang sama sekali lain di
 | server, dan tidak ada galat yang menandainya. Dengan teks sebagai kunci,
 | berkas yang sama aman dijalankan di mana pun, berapa kali pun.
 */
class IsiTerjemahan extends Command
{
    protected $signature = 'orcha:isi-terjemahan
                            {--bahasa=en : Kode bahasa tujuan}
                            {--uji-coba : Tampilkan yang akan diubah, tanpa menulis apa pun}';

    protected $description = 'Isi terjemahan isi katalog dari database/terjemahan/{bahasa}.json';

    /** Model yang isinya diterjemahkan. */
    private const MODEL = [
        DestinationPopuler::class,
        TravelPackage::class,
        Testimoni::class,
        Artikel::class,
    ];

    public function handle(): int
    {
        $bahasa = (string) $this->option('bahasa');
        $berkas = database_path("terjemahan/{$bahasa}.json");

        if (! File::exists($berkas)) {
            $this->error("Berkas tidak ada: {$berkas}");

            return self::FAILURE;
        }

        $kamus = json_decode(File::get($berkas), true);

        if (! is_array($kamus)) {
            $this->error("Isi {$berkas} bukan JSON yang sah.");

            return self::FAILURE;
        }

        $uji = (bool) $this->option('uji-coba');
        $ditulis = 0;
        $terlewat = [];

        foreach (self::MODEL as $kelas) {
            foreach ($kelas::all() as $baris) {
                foreach ($baris->kolomTerjemahanTerisi() as $kolom => $nilai) {
                    $hasil = $this->terjemahkan($nilai, $kamus, $terlewat);

                    if ($hasil === null) {
                        continue;
                    }

                    if (! $uji) {
                        $baris->terjemahan()->updateOrCreate(
                            ['kolom' => $kolom, 'bahasa' => $bahasa],
                            [
                                'teks' => $hasil,
                                'sidik_jari' => Terjemahan::sidikJari($kelas::rataTeks($nilai)),
                                'sumber' => 'manual',
                            ],
                        );
                    }

                    $ditulis++;
                }
            }
        }

        $this->info(($uji ? 'AKAN ditulis: ' : 'Ditulis: ').$ditulis.' terjemahan.');

        if ($terlewat !== []) {
            $this->newLine();
            $this->warn('Belum ada terjemahannya ('.count($terlewat).'):');

            foreach (array_slice(array_unique($terlewat), 0, 40) as $teks) {
                $this->line('  • '.mb_substr($teks, 0, 110));
            }
        }

        return self::SUCCESS;
    }

    /**
     * Terjemahan satu nilai, atau null bila tidak ada di kamus.
     *
     * Daftar hanya diterjemahkan bila SELURUH butirnya ada di kamus.
     * Daftar setengah Inggris setengah Indonesia terbaca seperti halaman
     * yang rusak, dan lebih buruk daripada daftar yang seluruhnya Indonesia.
     */
    private function terjemahkan(mixed $nilai, array $kamus, array &$terlewat): ?string
    {
        if (is_array($nilai)) {
            $daun = [];

            foreach (DestinationPopuler::daunTeks($nilai) as $jalur => $teks) {
                if (! isset($kamus[$teks])) {
                    $terlewat[] = $teks;

                    return null;
                }

                $daun[$jalur] = $kamus[$teks];
            }

            return json_encode($daun, JSON_UNESCAPED_UNICODE);
        }

        if (! isset($kamus[$nilai])) {
            $terlewat[] = $nilai;

            return null;
        }

        return $kamus[$nilai];
    }
}
