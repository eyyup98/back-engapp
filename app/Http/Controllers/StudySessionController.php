<?php

namespace App\Http\Controllers;

use App\Study\PrepareStudySession;
use App\Study\SaveStudySession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudySessionController extends Controller
{
    public function store(Request $request, PrepareStudySession $prepare): JsonResponse
    {
        $input = $request->validate([
            'mode' => ['sometimes', 'required', Rule::in(['ru', 'en', 'mixed'])],
            'word_limit' => ['nullable', 'integer:strict', 'min:1'],
            'reviews' => ['sometimes', 'array:min_gap,max_gap,horizon', 'required_array_keys:min_gap,max_gap,horizon'],
            'reviews.min_gap' => ['integer', 'min:1'],
            'reviews.max_gap' => ['integer', 'gte:reviews.min_gap'],
            'reviews.horizon' => ['integer', 'min:1'],
        ]);
        $settings = array_map(intval(...), $input['reviews'] ?? config('study.reviews'));
        ['session' => $session, 'accent' => $accent] = $prepare->create($request->user(), $input['mode'] ?? null, $settings, $input['word_limit'] ?? null);

        return response()->json([
            'id' => $session->id,
            'mode' => $session->mode,
            'accent' => $accent,
            'prepared_at' => $session->created_at,
            'cards' => $session->cards,
        ], 201);
    }

    public function complete(Request $request, SaveStudySession $save, string $session): JsonResponse
    {
        $input = $request->validate([
            'reason' => ['required', Rule::in(['completed', 'early'])],
            'presentations' => ['present', 'array', 'list'],
            'presentations.*' => ['required', 'array:card_id,shown_at,revealed_at,answer,confirmed_at,corrected_tiles,action'],
            'presentations.*.card_id' => ['required', 'integer', 'min:1', 'distinct'],
            'presentations.*.shown_at' => ['required', 'date'],
            'presentations.*.revealed_at' => ['nullable', 'date'],
            'presentations.*.answer' => ['nullable', 'array:option_id,tile_ids,at', 'required_array_keys:at'],
            'presentations.*.answer.option_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'presentations.*.answer.tile_ids' => ['sometimes', 'required', 'array', 'list', 'max:255'],
            'presentations.*.answer.tile_ids.*' => ['required', 'integer', 'min:1'],
            'presentations.*.answer.at' => ['sometimes', 'required', 'date'],
            'presentations.*.confirmed_at' => ['nullable', 'date'],
            'presentations.*.corrected_tiles' => ['sometimes', 'required', 'array', 'list', 'max:255'],
            'presentations.*.corrected_tiles.*' => ['required', 'integer', 'min:1'],
            'presentations.*.action' => ['nullable', 'array:type,at', 'required_array_keys:type,at'],
            'presentations.*.action.type' => ['sometimes', 'required', Rule::in(['learned', 'relearn'])],
            'presentations.*.action.at' => ['sometimes', 'required', 'date'],
        ]);

        return response()->json($save->complete($request->user(), $session, $input['reason'], $input['presentations']));
    }
}
