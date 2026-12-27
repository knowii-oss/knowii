<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Features;
use App\Traits\ApiResponses;
use Illuminate\Http\JsonResponse;

class FeatureApiController extends Controller
{
    use ApiResponses;

    /**
     * The features of this instance (#1908, ADR 0087): the same list as the pages have. Everybody can read it, also a visitor.
     * A feature that is not in the list has no routes here: each one answers 404.
     */
    final public function index(): JsonResponse
    {
        return self::success('Features retrieved successfully', null, ['features' => Features::names()]);
    }
}
