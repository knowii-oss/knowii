<?php

namespace App\Exceptions;

use App\Models\User;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * Somebody else shares a screen in the live room, one at a time (#1934). `metadata.shared_by` names them, for a person who is in the
 * same room: the answer to "Share your screen instead?" says whom it means. It goes to no log, as RoomRefusedException
 */
final class RoomScreenTakenException extends ConflictException implements ShouldntReport
{
    public static function by(string $cuid): self
    {
        $name = User::query()->where('cuid', $cuid)->first(['id', 'name'])->name ?? 'Somebody';

        return new self("{$name} is sharing the screen.", metadata: ['shared_by' => ['cuid' => $cuid, 'name' => $name]]);
    }
}
