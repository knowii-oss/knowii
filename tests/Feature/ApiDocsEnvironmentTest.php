<?php

use App\Models\User;
use Dedoc\Scramble\ScrambleServiceProvider;
use Illuminate\Routing\Router;

test('the API documentation and its tools answer only in the local environment', function () {
    // The package registers the route of its tools at boot, only when they are on (APP_DEBUG by default): the test turns
    // them on and lets the package register the route, so that it does not depend on the .env file
    config(['scramble.dev_tools.enabled' => true]);
    (new ReflectionMethod(ScrambleServiceProvider::class, 'registerDevToolsAssetsRoute'))->invoke(new ScrambleServiceProvider(app()));
    app(Router::class)->getRoutes()->refreshNameLookups();

    $user = User::factory()->withUserProfile()->create();

    app()->detectEnvironment(fn () => 'local');
    $this->actingAs($user)->get('/docs/api')->assertOk();
    $this->actingAs($user)->get('/_scramble/dev-tools/devtools.js')->assertOk();

    configuredInstance();
    app()->detectEnvironment(fn () => 'production');
    $this->actingAs($user)->get('/docs/api')->assertForbidden();
    $this->actingAs($user)->get('/_scramble/dev-tools/devtools.js')->assertForbidden();
});
