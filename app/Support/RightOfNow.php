<?php

namespace App\Support;

use App\Models\Community;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * The right of a person on a whole community, asked on the community of now.
 *
 * An act of the owner, or of the owner and the admins, asks the policy two times. First before it reads its input: a person without the
 * right gets one answer, whatever they send. Then here, as the first statement of the transaction that writes. The act and a change of the
 * owner come one after the other, so the answer of the policy is true until the commit.
 *
 * `tests/Unit/RightOfNowTest.php` finds an act that does not ask again. An action that has the lock of a plan (`PlanGate::lockToChange`)
 * asks the policy about the community of that gate.
 */
final class RightOfNow
{
    /**
     * The community of now, locked until the end of the transaction. An action that changes the community changes this one
     *
     * @param  bool  $isAlone  The act also needs that nobody adds a row to the community meanwhile: `for update`
     *
     * @throws AuthorizationException
     * @throws ModelNotFoundException<Community>
     */
    public static function lock(User $user, string $ability, Community $community, bool $isAlone = false): Community
    {
        $now = Community::query()->whereKey($community->id)->lock($isAlone ? 'for update' : 'for no key update')->firstOrFail();
        Gate::forUser($user)->authorize($ability, $now);

        return $now;
    }
}
