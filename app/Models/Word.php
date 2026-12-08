<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Word extends Model
{
    use SoftDeletes;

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

    protected $hidden = ['owner_id', 'owner_scope', 'catalog_scope', 'english_galaxy_id', 'deleted_at'];

    protected $appends = ['is_personal'];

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

    public function scopeShared(Builder $query): Builder
    {
        return $query->whereNull('words.owner_id');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $words) => $words->shared()->orWhere('words.owner_id', $user->id));
    }

    protected function isPersonal(): Attribute
    {
        return Attribute::get(fn () => $this->owner_id !== null);
    }
}
