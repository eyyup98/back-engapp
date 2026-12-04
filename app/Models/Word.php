<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Word extends Model
{
    public const LEVELS = ['A0', 'A1', 'A2', 'B1', 'B2', 'C1', 'C2'];

    protected $fillable = [
        'english',
        'russian',
        'ipa',
        'level',
        'frequency_rank',
        'part_of_speech',
        'topic',
        'alternate_answers',
        'audio',
    ];

    protected function casts(): array
    {
        return [
            'alternate_answers' => 'array',
            'audio' => 'array',
        ];
    }

    public function progress(): HasMany
    {
        return $this->hasMany(UserWordProgress::class);
    }
}
