<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A person who is in the stored film of a replay (#1941, ADR 0104): from the order that made this film, and not from who said yes. Only the
 * people who run the event read it (EventReplayResource). FinishFilms writes it with the film.
 *
 * @property-read int $id
 * @property int $replay_id
 * @property ?int $user_id Null: the account was deleted
 * @property ?string $gone A deleted account has the same one in both films of an event (DeleteUser)
 *
 * @method static Builder<static>|ReplayPerson newModelQuery()
 * @method static Builder<static>|ReplayPerson newQuery()
 * @method static Builder<static>|ReplayPerson query()
 *
 * @mixin \Eloquent
 */
class ReplayPerson extends Model
{
    public $timestamps = false;

    protected $table = 'replay_people';

    /**
     * @var list<string>
     */
    protected $fillable = [
        // WARNING: When new fields are added, this list should be updated!
        'replay_id',
        'user_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'id',
        'replay_id',
        'user_id',
        'gone',
    ];
}
