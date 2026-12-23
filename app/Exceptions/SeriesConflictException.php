<?php

namespace App\Exceptions;

use App\Actions\FindGroupConflicts;
use Exception;
use Illuminate\Http\JsonResponse;

/**
 * A series could not be created: in all_or_nothing mode some occurrence
 * overlaps live bookings (or blackouts the caller asked to reject), or in partial mode no occurrence fits. Nothing was
 * written.
 */
class SeriesConflictException extends Exception
{
    /** @param list<array{occurrence: int, conflicts: list<array{member: int, resource_id: int, reason?: string}>}> $occurrences */
    public function __construct(public readonly array $occurrences)
    {
        parent::__construct($this->onlyBlackouts()
            ? 'Requested times overlap blackouts for one or more occurrences.'
            : 'Requested times overlap existing bookings for one or more occurrences.');
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->onlyBlackouts() ? 'blackout_conflict' : 'booking_conflict',
            'occurrences' => $this->occurrences,
        ], 409);
    }

    private function onlyBlackouts(): bool
    {
        return FindGroupConflicts::onlyBlackouts(array_merge(...array_column($this->occurrences, 'conflicts')));
    }
}
