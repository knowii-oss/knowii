<?php

/*
 * A test that ends a process of its own takes a signal that writes no dump. The default of SIGABRT, SIGQUIT and the others below is to
 * write the whole memory of the process to the disk: some hundred megabytes for each process of the tests. SIGTERM, SIGKILL, SIGUSR1 and
 * SIGUSR2 end it without one.
 */

test('no test names a signal that writes a dump of the memory of its process', function () {
    $dumps = '/\bSIG(ABRT|QUIT|ILL|TRAP|BUS|FPE|SEGV|SYS)\b/';
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && $file->getPathname() !== __FILE__ && preg_match($dumps, (string) file_get_contents($file->getPathname())) === 1) {
            $found[] = $file->getFilename();
        }
    }

    // TestCase gives the signals their default answer back, and sends none
    expect($found)->toBe(['TestCase.php']);
});
