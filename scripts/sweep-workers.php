<?php

require __DIR__ . '/../vendor/autoload.php';

$parserFile = __DIR__ . '/../app/Parser.php';
$original = file_get_contents($parserFile);

$results = [];

foreach ([3, 4, 5, 6, 7, 8] as $workers) {
    $modified = preg_replace(
        '/private const int WORKERS = \d+;/',
        "private const int WORKERS = {$workers};",
        $original,
    );
    file_put_contents($parserFile, $modified);

    $times = [];
    for ($run = 0; $run < 3; $run++) {
        $start = microtime(true);
        (new \App\Parser())->parse(
            __DIR__ . '/../data/data.csv',
            __DIR__ . '/../data/data-sweep.json',
        );
        $elapsed = microtime(true) - $start;
        $times[] = $elapsed;
    }

    $avg = array_sum(array_slice($times, 1)) / 2;
    $results[$workers] = $avg;
    printf("WORKERS=%d  runs=[%.3f, %.3f, %.3f]  avg(2,3)=%.3f\n", $workers, $times[0], $times[1], $times[2], $avg);
}

file_put_contents($parserFile, $original);

echo "\n--- Summary ---\n";
foreach ($results as $w => $avg) {
    printf("WORKERS=%d => %.3fs\n", $w, $avg);
}
