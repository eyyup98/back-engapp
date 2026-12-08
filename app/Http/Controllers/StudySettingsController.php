<?php

namespace App\Http\Controllers;

use App\Study\StudyMethod;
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
            'accent' => ['required', Rule::in(['en-GB', 'en-US'])],
        ]);
        $request->user()->forceFill(['study_settings' => $settings])->save();

        return response()->json(['study_settings' => $settings]);
    }
}
