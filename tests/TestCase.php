<?php

namespace Tests;

use App\Support\Removals\RemovalList;
use App\Support\SafeUrl;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Jetstream;
use Symfony\Component\HttpFoundation\Response;

abstract class TestCase extends BaseTestCase
{
    /**
     * The temporary folders of legal texts of this test: tearDown() deletes them
     *
     * @var list<string>
     */
    private array $legalFolders = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Tests never depend on the DNS: every host is a public address unless a test says otherwise (#1231)
        SafeUrl::resolveUsing(static fn (string $host): array => ['93.184.215.14']);

        // The clean-up of the old sessions runs at 2 of 100 requests: never in a test, which counts the rows of the sessions
        config(['session.lottery' => [0, 100]]);

        // No bot check unless a test turns it on: the local .env may hold the Cloudflare test keys (#737)
        config(['services.turnstile.site_key' => null, 'services.turnstile.secret_key' => null]);

        // The check of the leaked passwords asks an outside service: off unless a test turns it on, with a fake of the service
        config(['auth.password_refuse_leaked' => false]);

        // The legal texts of the tests are neutral fixtures (#1653): no test reads or writes storage/app/legal
        config(['legal.path' => base_path('tests/Fixtures/legal')]);

        // The list of removals outlives a database (#1941): each test has its own
        Storage::fake(RemovalList::DISK);

        // An instance without plans, whatever file is on the machine (#1910): a test that wants plans calls plansConfigured()
        config(['plans' => null]);
    }

    protected function tearDown(): void
    {
        foreach ($this->legalFolders as $folder) {
            File::deleteDirectory($folder);
        }
        $this->legalFolders = [];

        SafeUrl::resolveUsing(null);

        // The parts of the page of the account are registered at each start of the application, for the whole process: a test has each one once
        Jetstream::$inertiaManager = null;

        // The host names that the application answers for are set at each request: a test starts without any
        Request::setTrustedHosts([]);

        // A worker of the queue answers these signals itself, and leaves its answers in the process: a test that stops a process of its own
        // would find them there
        foreach ([SIGQUIT, SIGTERM, SIGINT, SIGUSR2, SIGCONT] as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }

        parent::tearDown();
    }

    /**
     * Each answer of the API that a test gets keeps the rule of EmptyObjects
     *
     * @param  Response  $response
     * @param  Request|null  $request
     * @return TestResponse<Response>
     */
    protected function createTestResponse($response, $request)
    {
        if ($response instanceof JsonResponse && $request?->is('api/*')) {
            $this->assertSame([], EmptyObjects::in((string) $response->getContent()), "Empty objects in the answer of {$request->method()} {$request->path()}");
        }

        return parent::createTestResponse($response, $request);
    }

    /**
     * Gives this test its own folder of legal texts, with only the given files (name => contents), and points the
     * configuration at it. Without a file the instance has no legal text. The folder is deleted after the test.
     *
     * @param  array<string, string>  $files
     */
    public function useLegalFolder(array $files = []): string
    {
        $folder = sys_get_temp_dir().'/knowii-legal-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($folder);
        foreach ($files as $name => $contents) {
            File::put($folder.'/'.$name, $contents);
        }
        $this->legalFolders[] = $folder;
        config(['legal.path' => $folder]);

        return $folder;
    }
}
