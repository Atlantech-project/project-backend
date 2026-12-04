<?php

/*
 * P3-G2 Q2 (DEC-02): BerthingRequestTransitions is the only code that changes `berthing_requests.status`. The model guard
 * catches Eloquent saves; this test catches the paths around it in app/: opening the guard elsewhere, and writes that skip
 * Eloquent events (the query builder). It reads the source, so it cannot see a status written through raw SQL text.
 */

/**
 * @return array<string, string> Path relative to app/ => source.
 */
function appSources(): array
{
    $root = realpath(__DIR__.'/../../../../app');
    $sources = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            $sources[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
        }
    }

    return $sources;
}

it('opens the status guard only in BerthingRequestTransitions', function () {
    $callers = array_keys(array_filter(appSources(), fn (string $source): bool => str_contains($source, 'changingStatus(')));
    sort($callers);

    expect($callers)->toBe([
        'Modules/Berthing/Models/BerthingRequest.php',
        'Modules/Berthing/Services/BerthingRequestTransitions.php',
    ]);
});

it('never writes berthing_requests through the query builder, which skips the guard', function () {
    $offenders = [];

    foreach (appSources() as $path => $source) {
        if (preg_match("/DB::table\\(\\s*'berthing_requests'\\s*\\)/", $source) === 1
            || preg_match('/BerthingRequest::query\\(\\)[^;]*->(update|upsert|insert|increment|decrement)\\(/s', $source) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});
