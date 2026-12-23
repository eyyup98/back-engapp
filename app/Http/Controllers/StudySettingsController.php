<?php

namespace App\Http\Controllers;

use App\Study\StudyMethod;
use App\Study\TasksPerWord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class StudySettingsController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $settings = $request->validate([
            'methods' => ['present', 'array', 'list', 'max:4'],
            'methods.*' => ['required', Rule::enum(StudyMethod::class), 'distinct:strict'],
            'tasks_per_word' => ['sometimes', 'required', Rule::enum(TasksPerWord::class)],
            'show_illustrations' => ['sometimes', 'required', 'boolean:strict'],
            'accent' => ['required', Rule::in(['en-GB', 'en-US'])],
        ]);
        $user = $request->user();
        $settings['tasks_per_word'] ??= $user->study_settings['tasks_per_word'] ?? TasksPerWord::All->value;
        $settings['show_illustrations'] ??= $user->study_settings['show_illustrations'] ?? true;
        $user->forceFill(['study_settings' => $settings])->save();

        return response()->json(['study_settings' => $settings]);
    }
}
