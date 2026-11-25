<?php

namespace App\Database\Admin;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** The pre-check found something that stops the action; nothing was run. */
class DatabaseActionBlocked extends RuntimeException
{
    /** @param  list<string>  $blockers */
    public function __construct(public readonly array $blockers)
    {
        parent::__construct($blockers[0] ?? 'This action is blocked');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'blockers' => $this->blockers], 422);
    }
}
