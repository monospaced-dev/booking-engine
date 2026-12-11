<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** One or more group members overlap live bookings; nothing was written. */
class GroupConflictException extends Exception
{
    /** @param list<array{member: int, resource_id: int}> $conflicts */
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct('Requested time overlaps an existing booking for one or more members.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => $this->getMessage(),
            'message' => $this->getMessage(),
            'code' => 'booking_conflict',
            'conflicts' => $this->conflicts,
        ], 409);
    }
}
