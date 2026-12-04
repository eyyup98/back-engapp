<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class StudySession extends Model
{
    use HasUuids;

    protected $fillable = ['mode', 'cards'];

    protected function casts(): array
    {
        return [
            'cards' => 'array',
            'history' => 'array',
            'summary' => 'array',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
