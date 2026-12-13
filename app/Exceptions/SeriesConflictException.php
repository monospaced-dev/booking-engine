<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A series could not be created: in all_or_nothing mode some occurrence
 * overlaps live bookings, or in partial mode no occurrence fits. Nothing was
 * written.
 */
class SeriesConflictException extends Exception
{
    /** @param list<array{occurrence: int, conflicts: list<array{member: int, resource_id: int}>}> $occurrences */
    public function __construct(public readonly array $occurrences)
    {
        parent::__construct('Requested times overlap existing bookings for one or more occurrences.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => 'booking_conflict',
            'occurrences' => $this->occurrences,
        ], 409);
    }
}
