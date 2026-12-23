<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** The caller sent reject_blackouts and the requested time overlaps a blackout. */
class BlackoutConflictException extends Exception
{
    public function __construct()
    {
        parent::__construct('Requested time overlaps a blackout for this resource.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => 'blackout_conflict'], 409);
    }
}
