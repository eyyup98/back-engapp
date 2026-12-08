<?php

namespace App\Http\Controllers;

use App\EnglishGalaxy\CatalogSync;
use App\EnglishGalaxy\ProfileSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EnglishGalaxySyncController extends Controller
{
    public function show(Request $request, ProfileSync $sync): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canSyncEnglishGalaxy(), 403);

        return response()->json($sync->status($user))->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, ProfileSync $sync): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canSyncEnglishGalaxy(), 403);

        $token = $request->json('token');
        abort_if($token !== null && (! is_string($token) || ! CatalogSync::validToken($token)), 422, 'Введите актуальный токен English Galaxy.');

        $result = $sync->start($user, $token);
        $status = match ($result['state']) {
            'running' => 202,
            'busy' => 409,
            default => 200,
        };

        return response()->json($result, $status)->header('Cache-Control', 'no-store');
    }
}
