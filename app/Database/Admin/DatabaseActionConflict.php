<?php

namespace App\Database\Admin;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A backup, restore or rename of the database is running, so the action can't start. */
class DatabaseActionConflict extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 409);
    }
}
