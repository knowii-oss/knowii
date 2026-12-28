<?php

namespace App\Support;

use App\Exceptions\BusinessException;

/**
 * How many files this process can have open at the same time. A normal Linux lets a process start with 1024 and take more by itself,
 * up to a second limit that only the operator changes.
 */
class OpenFiles
{
    /** What the application has open beside the files of the work: its connections, its logs and the code itself */
    private const int BESIDE = 256;

    public const string TOO_FEW = 'This work opens %1$d files at the same time, and this server allows %2$d. Raise this limit first, for example with "ulimit -n %1$d" as root in the same terminal.';

    /**
     * Before a work that holds so many files open: takes the room for them, or says what to do. Nothing is started then
     *
     * @throws BusinessException
     */
    final public function assertRoom(int $files): void
    {
        $needed = $files + self::BESIDE;
        [$now, $most] = $this->limits();
        if ($needed <= $now) {
            return;
        }
        if ($needed > $most) {
            throw new BusinessException(sprintf(self::TOO_FEW, $needed, $most));
        }
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $needed, $most === PHP_INT_MAX ? POSIX_RLIMIT_INFINITY : $most);
    }

    /**
     * What this process can open now, and what it can take by itself. A system that does not say it has no limit here
     *
     * @return array{int, int}
     */
    public function limits(): array
    {
        $limits = function_exists('posix_getrlimit') ? posix_getrlimit() : false;
        $read = static fn (string $name): int => is_array($limits) && is_numeric($limits[$name] ?? null) ? (int) $limits[$name] : PHP_INT_MAX;

        return [$read('soft openfiles'), $read('hard openfiles')];
    }
}
