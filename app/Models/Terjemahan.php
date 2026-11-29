<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Terjemahan extends Model
{
    protected $table = 'tbl_terjemahan';

    protected $fillable = [
        'sumber_tipe',
        'sumber_id',
        'kolom',
        'bahasa',
        'teks',
        'sidik_jari',
        'sumber',
    ];

    public function sumberable(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'sumber_tipe', 'sumber_id');
    }

    /** Sidik jari teks sumber — satu-satunya cara terjemahan ini dinyatakan masih berlaku. */
    public static function sidikJari(string $teks): string
    {
        return sha1(trim($teks));
    }

    public function masihBerlaku(?string $teksSumber): bool
    {
        return $teksSumber !== null && $this->sidik_jari === self::sidikJari($teksSumber);
    }
}
