<?php

namespace App\Http\Controllers\Threads;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\OpenQuestions\ThreadOpenQuestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OpenQuestionsController extends Controller
{
    public function answer(Request $request, Thread $thread, ThreadOpenQuestions $questions): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'answers' => ['required', 'array', 'min:1', 'max:3'],
            'answers.*' => ['required', 'string', 'max:2000'],
            'id' => ['nullable', 'string', 'max:40'],
        ]);

        try {
            $outcome = $questions->answer($thread, $this->user($request), array_values($validated['answers']), $validated['id'] ?? null);
        } catch (ThreadActionRefused $refusal) {
            return $request->expectsJson() ? response()->json(['message' => $refusal->getMessage()], 422) : back()->with('error', $refusal->getMessage());
        }

        if (! $outcome['isSent']) {
            return $request->expectsJson() ? response()->json(['message' => $outcome['message']], 409) : back()->with('error', $outcome['message']);
        }

        return $request->expectsJson() ? response()->json(['status' => 'sent', 'message' => $outcome['message']]) : back()->with('success', $outcome['message']);
    }

    public function dismiss(Request $request, Thread $thread, ThreadOpenQuestions $questions): RedirectResponse|JsonResponse
    {
        $questions->dismiss($thread, $this->user($request), $request->string('id')->toString() ?: null);

        return $request->expectsJson() ? response()->json(['status' => 'dismissed']) : back();
    }

    private function user(Request $request): User
    {
        return $request->user() ?? abort(401);
    }
}
