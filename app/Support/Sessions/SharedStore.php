<?php

namespace App\Support\Sessions;

use Illuminate\Session\Store;

class SharedStore extends Store
{
    use WritesOnlyItsChanges;
}
