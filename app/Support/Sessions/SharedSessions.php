<?php

namespace App\Support\Sessions;

use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;

/**
 * The sessions of the application. With the driver `database` (the one that Knowii is made for), a request writes only what it changed
 * (WritesOnlyItsChanges). Every other driver is the one of the framework: there, a request writes the whole session.
 */
class SharedSessions extends SessionManager
{
    /**
     * The name of the cookie of a session with a sign-in: the one of a visitor (SESSION_COOKIE) with this end, so that both have the same
     * prefix. The answer to a visitor never writes it
     */
    public static function accountCookie(): string
    {
        return config()->string('session.cookie').'_account';
    }

    protected function createDatabaseDriver(): Store
    {
        $handler = new SharedSessionHandler(
            $this->getDatabaseConnection(),
            $this->config->string('session.table'),
            $this->config->integer('session.lifetime'),
            $this->container,
        );
        $name = $this->config->string('session.cookie');
        $serialization = $this->config->string('session.serialization', 'php');

        return $this->config->boolean('session.encrypt')
            ? new SharedEncryptedStore($name, $handler, $this->container->make('encrypter'), null, $serialization)
            : new SharedStore($name, $handler, null, $serialization);
    }
}
