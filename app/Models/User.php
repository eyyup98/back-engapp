<?php

namespace App\Models;

use App\Study\StudyMethod;
use App\Study\TasksPerWord;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'english_galaxy_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function wordProgress(): HasMany
    {
        return $this->hasMany(UserWordProgress::class);
    }

    public function personalWords(): HasMany
    {
        return $this->hasMany(Word::class, 'owner_id');
    }

    public function studySessions(): HasMany
    {
        return $this->hasMany(StudySession::class);
    }

    public function canSyncEnglishGalaxy(): bool
    {
        return $this->id === config('services.english_galaxy.sync_user_id');
    }

    public function resolvedStudySettings(): array
    {
        if ($this->study_settings !== null) {
            return $this->study_settings + ['tasks_per_word' => TasksPerWord::All->value, 'show_illustrations' => true];
        }

        $legacyMode = $this->studySessions()->whereIn('mode', ['ru', 'en', 'mixed'])
            ->latest()->orderByDesc('id')->value('mode');

        return [
            'methods' => StudyMethod::fromLegacyMode($legacyMode),
            'accent' => 'en-GB',
            'tasks_per_word' => TasksPerWord::All->value,
            'show_illustrations' => true,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'english_galaxy_token' => 'encrypted',
            'study_settings' => 'array',
        ];
    }
}
