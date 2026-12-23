<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WordTranslation extends Model
{
    public $timestamps = false;

    protected $fillable = ['russian', 'position'];

    public function word(): BelongsTo
    {
        return $this->belongsTo(Word::class);
    }
}
