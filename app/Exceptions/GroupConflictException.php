<?php

namespace App\Exceptions;

use App\Actions\FindGroupConflicts;
use Exception;
use Illuminate\Http\JsonResponse;

/** One or more group members overlap live bookings, or blackouts the caller asked to reject; nothing was written. */
class GroupConflictException extends Exception
{
    /** @param list<array{member: int, resource_id: int, reason?: string}> $conflicts */
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct(FindGroupConflicts::onlyBlackouts($conflicts)
            ? 'Requested time overlaps a blackout for one or more members.'
            : 'Requested time overlaps an existing booking for one or more members.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'error' => $this->getMessage(),
            'message' => $this->getMessage(),
            'code' => FindGroupConflicts::onlyBlackouts($this->conflicts) ? 'blackout_conflict' : 'booking_conflict',
            'conflicts' => $this->conflicts,
        ], 409);
    }
}
