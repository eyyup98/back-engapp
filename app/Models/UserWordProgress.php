<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserWordProgress extends Model
{
    protected $table = 'user_word_progress';

    protected $fillable = ['word_id'];

    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'last_shown_at' => 'immutable_datetime',
            'learned_at' => 'immutable_datetime',
            'status_changed_at' => 'immutable_datetime',
            'next_review_at' => 'immutable_datetime',
        ];
    }

    public function word(): BelongsTo
    {
        return $this->belongsTo(Word::class);
    }
}
