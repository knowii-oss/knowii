<?php

namespace App\Support\Sessions;

use Illuminate\Session\EncryptedStore;

class SharedEncryptedStore extends EncryptedStore
{
    use WritesOnlyItsChanges;
}
