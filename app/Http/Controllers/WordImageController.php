<?php

namespace App\Http\Controllers;

use App\EnglishGalaxy\Illustrations;
use App\Models\Word;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class WordImageController extends Controller
{
    public function __invoke(Request $request, int $wordId, string $hash): BinaryFileResponse
    {
        $word = Word::withTrashed()->visibleTo($request->user())->findOrFail($wordId);
        abort_unless($word->image_url === route('word-image', [$wordId, $hash], absolute: false), 404);

        $path = Storage::disk('local')->path(Illustrations::path($hash));
        $mime = Illustrations::mimeType($path);
        abort_if($mime === null, 404);

        return response()->file($path, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
