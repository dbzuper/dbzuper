<?php

namespace App\Enums;

enum DatabaseRenameStatus: string
{
    case Running = 'running';
    case Done = 'done';
    /** Failed and rolled back cleanly. */
    case Failed = 'failed';
    case UndoFailed = 'undo_failed';
}
