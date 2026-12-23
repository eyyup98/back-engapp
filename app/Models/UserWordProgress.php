<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserWordProgress extends Model
{
    protected $table = 'user_word_progress';

    protected $fillable = ['word_id', 'translation_id'];

    protected static function booted(): void
    {
        static::creating(function (UserWordProgress $progress): void {
            $progress->translation_id ??= WordTranslation::where('word_id', $progress->word_id)
                ->where('position', 0)->sole()->id;
        });
    }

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

    public function translation(): BelongsTo
    {
        return $this->belongsTo(WordTranslation::class, 'translation_id');
    }

    public function scopeForVisibleWords(Builder $query, User $user, bool $includeDeleted = false): Builder
    {
        return $query->whereHas('word', fn (Builder $words) => $words->withTrashed($includeDeleted)->visibleTo($user));
    }

    public function scopeLeastShownFirst(Builder $query): Builder
    {
        return $query->orderBy('shown_count')->orderBy('last_shown_at')->orderBy('word_id')->orderBy('translation_id');
    }

    public function isAfterStatusChange(CarbonImmutable $time): bool
    {
        $lastChange = $this->status_changed_at ?? $this->learned_at;

        // Status timestamps are stored to the second. The saved status wins ties.
        return $lastChange === null || $time->startOfSecond()->greaterThan($lastChange);
    }

    public function setLearnedStatus(bool $learned, CarbonImmutable $time): bool
    {
        $this->status_changed_at = $time;
        if ($learned === ($this->learned_at !== null)) {
            return false;
        }

        $this->learned_at = $learned ? $time : null;
        $this->next_review_at = $learned ? $time->addDays(config('study.review_intervals.0')) : null;
        $this->review_step = 0;

        return true;
    }
}
