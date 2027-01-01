<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | Tindak lanjut FYJ berhenti jadi SATU kotak yang ditimpa tiap telepon.
 |
 | Putaran sebelumnya memberi peserta `dihubungi_pada`, `dihubungi_oleh`, dan
 | `catatan` — satu nilai masing-masing. Cukup untuk menjawab "sudah ditelepon
 | atau belum", dan itu memang perbaikan besar atas "tidak ada apa-apa".
 | Tetapi menelepon prospek pameran tidak selesai dalam satu panggilan:
 |
 |  - Panggilan kedua MENIMPA catatan panggilan pertama. Yang mengetik "tidak
 |    diangkat, coba sore" lalu menelepon lagi sore harinya dan mengetik
 |    "diangkat, minta ditelepon minggu depan" sudah menghapus bukti bahwa
 |    panggilan pertama pernah ada. Tidak ada satu pun cara menjawab
 |    "sudah ditelepon berapa kali".
 |  - `dihubungi_pada` ikut tertimpa jadi yang TERAKHIR, jadi "kapan pertama
 |    kali dihubungi" hilang juga.
 |
 | Dan "sudah dihubungi" saja tidak memberi tahu apa pun tentang HASILNYA.
 | Orang yang sudah bilang tidak berminat terbaca persis sama dengan orang
 | yang tertarik dan minta ditelepon lagi — jadi yang pertama ditelepon lagi,
 | dan yang kedua tidak pernah muncul lagi di mana pun karena tanggal "tolong
 | hubungi saya bulan depan" tidak punya tempat untuk ditulis.
 |
 | Kolom lama TIDAK dihapus dan tetap diisi. Ia cermin dari baris terbaru,
 | dan itu disengaja: daftar peserta, `scopeBelumDihubungi`, dan saringan
 | "belum dihubungi" di lemon semuanya membacanya, dan menggantinya dengan
 | subkueri ke tabel riwayat berarti mengubah layar yang putaran ini tidak
 | ukur.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tbl_fyj_tindak_lanjut', function (Blueprint $t) {
            $t->id();

            /*
             | Dihapus bersama pesertanya.
             |
             | Riwayat telepon tanpa orang yang ditelepon tidak bisa dibaca
             | siapa pun, dan peserta memang benar-benar dihapus di sini —
             | `orcha:bersihkan-fyj` sudah mengosongkan IP yang kedaluwarsa,
             | dan penghapusan barisnya adalah langkah berikutnya yang wajar.
             */
            $t->foreignId('peserta_id')
                ->constrained('tbl_peserta_fyj')
                ->cascadeOnDelete();

            /*
             | Hasil teleponnya, dari daftar tertutup.
             |
             | Tertutup, bukan teks bebas: yang dipakai menyaring daftar
             | ("jangan telepon lagi yang sudah menolak") harus bisa
             | dibandingkan, dan teks bebas yang ditulis lima orang
             | menghasilkan lima ejaan untuk satu keadaan. Daftarnya ada di
             | App\Support\FindYourJourney\HasilTelepon.
             */
            $t->string('hasil', 32);

            // Catatan panggilan INI, bukan catatan pesertanya. Boleh kosong:
            // "tidak diangkat" sudah bercerita lengkap tanpa satu kata pun.
            $t->text('catatan')->nullable();

            /*
             | Tanggal janji menelepon lagi.
             |
             | Inilah satu-satunya hal yang membuat "minta dihubungi lagi"
             | berarti sesuatu. Tanpa kolom ini, prospek paling hangat —
             | yang secara terang meminta ditelepon — justru yang paling
             | mudah hilang, karena tidak ada apa pun yang memunculkannya
             | kembali pada harinya.
             */
            $t->date('hubungi_lagi_pada')->nullable();

            // Namanya dari kepala X-Orcha-Admin, seperti dihubungi_oleh.
            // Yang dikirim badan permintaan bisa dikarang pemanggilnya.
            $t->string('oleh', 120)->nullable();

            $t->timestamps();

            // Riwayat satu peserta dibaca terbaru-dulu, selalu.
            $t->index(['peserta_id', 'id'], 'fyj_tl_peserta_idx');
        });

        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            // Cermin baris terbaru — lihat catatan di kepala berkas ini.
            $t->string('hasil', 32)->nullable()->after('catatan');
            $t->date('hubungi_lagi_pada')->nullable()->after('hasil');
        });

        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->index('hasil', 'fyj_hasil_idx');

            // "Siapa yang harus ditelepon HARI INI" adalah kueri yang akan
            // dijalankan tiap pagi. Tanpa indeks ia memindai seluruh tabel
            // peserta pameran — yang justru paling besar tepat saat fitur
            // ini paling dibutuhkan.
            $t->index('hubungi_lagi_pada', 'fyj_hubungi_lagi_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tbl_peserta_fyj', function (Blueprint $t) {
            $t->dropIndex('fyj_hasil_idx');
            $t->dropIndex('fyj_hubungi_lagi_idx');
            $t->dropColumn(['hasil', 'hubungi_lagi_pada']);
        });

        Schema::dropIfExists('tbl_fyj_tindak_lanjut');
    }
};
