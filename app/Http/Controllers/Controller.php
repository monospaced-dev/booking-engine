<?php

namespace App\Http\Controllers;

use App\Rules\ExplicitDatetimeOffset;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /** Longest window any list or batch read may cover. */
    protected const MAX_WINDOW_SECONDS = 366 * 86400;

    /**
     * Required half-open [from, to) window with explicit offsets, at most 366
     * elapsed days, so every list read is bounded.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function requiredWindow(Request $request, array $extraRules = []): array
    {
        $validated = $request->validate([
            'from' => ['required', 'date', new ExplicitDatetimeOffset],
            'to' => ['required', 'date', new ExplicitDatetimeOffset, 'after:from'],
        ] + $extraRules);

        $from = Carbon::parse($validated['from'])->utc();
        $to = Carbon::parse($validated['to'])->utc();
        if ($from->diffInSeconds($to, false) > self::MAX_WINDOW_SECONDS) {
            throw ValidationException::withMessages(['to' => 'The window may not be longer than 366 days.']);
        }

        return [$from, $to];
    }

    /** The optional Idempotency-Key header: null when absent, 422 when malformed. */
    protected function idempotencyKey(Request $request): ?string
    {
        if (! $request->headers->has('Idempotency-Key')) {
            return null;
        }
        $key = $request->header('Idempotency-Key');
        Validator::make(['Idempotency-Key' => $key], [
            'Idempotency-Key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,128}$/D'],
        ])->validate();

        return $key;
    }

    /**
     * Parse one strong quoted lock_version from If-Match. Returns false for any
     * weak, wildcard, list or malformed tag, which can never match.
     */
    protected function ifMatchVersion(Request $request): string|false
    {
        $tag = $request->header('If-Match');
        if (! is_string($tag) || ! preg_match('/^"([1-9][0-9]{0,9})"$/D', $tag, $matches) || (int) $matches[1] > 2147483647) {
            return false;
        }

        return $matches[1];
    }

    protected function idempotencyMismatch(string $what): JsonResponse
    {
        return response()->json([
            'message' => "Idempotency key has already been used with a different {$what} payload.",
            'code' => 'idempotency_mismatch',
        ], 422);
    }
}
