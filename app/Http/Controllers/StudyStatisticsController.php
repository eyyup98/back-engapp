<?php

namespace App\Http\Controllers;

use App\Models\Word;
use App\Study\StudyStatistics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class StudyStatisticsController extends Controller
{
    public function __invoke(Request $request, StudyStatistics $statistics): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'timezone' => ['nullable', 'timezone:ALL_WITH_BC'],
            'section' => ['nullable', Rule::in(['all', 'mine', ...Word::LEVELS])],
            'status' => ['nullable', Rule::in(['all', 'learning', 'learned'])],
            'sort' => ['nullable', Rule::in(['english', 'id', 'shown_count'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($statistics->forUser($request->user(), $filters))
            ->header('Cache-Control', 'private, no-store');
    }
}
