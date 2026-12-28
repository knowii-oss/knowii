<?php

namespace App\Enums;

/**
 * Why the media server refused a call of the application (#1930)
 */
enum KnowiiMediaServerRefusal: string
{
    case Key = 'key';
    case Secret = 'secret';
    case Clock = 'clock';
    case Other = 'other';

    /**
     * What an operator does about it. It names the settings, never a value
     */
    public function advice(): string
    {
        return match ($this) {
            self::Key => 'it does not know the key. ROOMS_API_KEY must be the same in the .env of the application and in the .env of the media project',
            self::Secret => 'the secret is another one. ROOMS_API_SECRET must be the same in the .env of the application and in the .env of the media project',
            self::Clock => 'the clocks of the application and of the media server differ by more than a minute. Set the time of both servers (timedatectl)',
            self::Other => 'it gave no reason that the application knows. Is ROOMS_API_URL the address of the media server?',
        };
    }
}
