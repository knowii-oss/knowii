<?php

namespace App\Support\Sessions;

use Illuminate\Session\Store;

class SharedStore extends Store implements SharedSession
{
    use WritesOnlyItsChanges;
}
