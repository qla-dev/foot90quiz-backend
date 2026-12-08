<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    public const PACKS = ['europe', 'premier', 'laliga', 'serie-a', 'bundesliga', 'ligue-1', 'champions', 'world'];

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['content' => 'array', 'has_clues' => 'boolean'];
    }
}
