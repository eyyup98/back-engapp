<?php

namespace App\Http\Controllers;

use App\EnglishGalaxy\Recordings;
use App\Models\Word;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class PersonalWordAudioController extends Controller
{
    public function __invoke(Request $request, int $wordId, string $batch, string $variant): BinaryFileResponse
    {
        $word = Word::withTrashed()->visibleTo($request->user())->findOrFail($wordId);
        abort_unless(($word->audio[$variant]['url'] ?? null) === route('personal-word-audio', [$wordId, $batch, $variant], absolute: false), 404);

        $path = Storage::disk('local')->path(Recordings::path($wordId, $batch, $variant));
        abort_unless(is_file($path) && is_readable($path), 404);

        return response()->file($path, [
            'Content-Type' => 'audio/mpeg',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
