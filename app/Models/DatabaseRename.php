<?php

namespace App\Models;

use App\Enums\DatabaseRenameStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A rename of one database on a server-level connection, recorded step by step so an interrupted one can be recovered.
 *
 * @property string $old_name declared in a loop Larastan can't follow
 * @property string $new_name
 */
class DatabaseRename extends Model
{
    /** A running rename untouched for this long is presumed dead. */
    public const INTERRUPTED_AFTER_MINUTES = 5;

    protected $fillable = [
        'saved_connection_id', 'user_id', 'old_name', 'new_name', 'status', 'step', 'definitions', 'error', 'dismissed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => DatabaseRenameStatus::class,
            'step' => 'integer',
            'definitions' => 'array',
            'dismissed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<SavedConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(SavedConnection::class, 'saved_connection_id');
    }

    /** The rename that locks this database (as old or new name), if any; an interrupted one blocks until dismissed. */
    public static function activeFor(SavedConnection $server, string $database): ?self
    {
        return static::query()
            ->where('saved_connection_id', $server->getKey())
            ->whereNull('dismissed_at')
            ->whereIn('status', [DatabaseRenameStatus::Running->value, DatabaseRenameStatus::UndoFailed->value])
            ->where(fn (Builder $q) => $q->where('old_name', $database)->orWhere('new_name', $database))
            ->first();
    }

    public function isInterrupted(): bool
    {
        return $this->status === DatabaseRenameStatus::Running
            && $this->updated_at !== null
            && $this->updated_at->lt(now()->subMinutes(self::INTERRUPTED_AFTER_MINUTES));
    }

    /**
     * Interrupted or undo-failed renames that were not dismissed.
     *
     * @param  Builder<DatabaseRename>  $query
     */
    public function scopeNeedsAttention(Builder $query): void
    {
        $query->whereNull('dismissed_at')->where(fn (Builder $q) => $q
            ->where('status', DatabaseRenameStatus::UndoFailed->value)
            ->orWhere(fn (Builder $r) => $r
                ->where('status', DatabaseRenameStatus::Running->value)
                ->where('updated_at', '<', now()->subMinutes(self::INTERRUPTED_AFTER_MINUTES))));
    }
}
