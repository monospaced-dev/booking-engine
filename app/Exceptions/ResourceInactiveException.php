<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Http\JsonResponse;

/** A write that would add busy time to a deactivated resource. */
class ResourceInactiveException extends Exception
{
    public function __construct()
    {
        parent::__construct('Resource is deactivated.');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => 'resource_inactive'], 409);
    }
}
