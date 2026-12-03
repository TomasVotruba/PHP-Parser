<?php declare(strict_types=1);

// Sampling profile of one benchmark case, needs the excimer extension:
// php -d extension=/path/to/excimer.so bench/profile.php parse [top]

$case = $argv[1] ?? 'parse';
$top = (int) ($argv[2] ?? 30);
$benchOpts = ['iterations' => 1, 'only' => $case];

$profiler = new ExcimerProfiler();
$profiler->setPeriod(0.0005);
$profiler->setEventType(EXCIMER_CPU);
ob_start();
$profiler->start();
require __DIR__ . '/run.php';
$profiler->stop();
ob_end_clean();

$log = $profiler->getLog();
$total = count($log);
$rows = $log->aggregateByFunction();
printf("%d samples\n%7s %7s  %s\n", $total, 'self%', 'incl%', 'function');
$i = 0;
foreach ($rows as $name => $row) {
    printf("%6.2f%% %6.2f%%  %s\n", 100 * $row['self'] / $total, 100 * $row['inclusive'] / $total, $name);
    if (++$i >= $top) {
        break;
    }
}
