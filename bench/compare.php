<?php declare(strict_types=1);

// Compares time and peak memory of a git ref (default master) against the working tree.
// Runs are interleaved and the best time per case is kept, to even out CPU frequency drift.
// Prints a markdown table, ready for a PR description.
//
// Usage: php bench/compare.php [--base=master] [--rounds=3] [--only=parse,traverse] [--iterations=3] [--limit=2000]

$opts = getopt('', ['base::', 'rounds::', 'only::', 'iterations::', 'limit::']);
$base = $opts['base'] ?? 'master';
$rounds = (int) ($opts['rounds'] ?? 3);
$root = dirname(__DIR__);

$runArgs = ['--iterations=' . ($opts['iterations'] ?? 3), '--limit=' . ($opts['limit'] ?? 2000)];
if (isset($opts['only'])) {
    $runArgs[] = '--only=' . $opts['only'];
}

// Checkout of the base ref, with its own autoloader pointing to its own lib/
$baseDir = sys_get_temp_dir() . '/php-parser-compare-base';
$sh = fn (string $cmd) => exec($cmd . ' 2>&1', $out, $code) !== false && $code === 0
    ? true : throw new RuntimeException("Failed: $cmd\n" . implode("\n", $out));
if (!is_dir($baseDir)) {
    $sh('git -C ' . escapeshellarg($root) . ' worktree add -q --detach ' . escapeshellarg($baseDir) . ' ' . escapeshellarg($base));
} else {
    $sh('git -C ' . escapeshellarg($baseDir) . ' checkout -q --detach ' . escapeshellarg($base));
}
$sh('rm -rf ' . escapeshellarg($baseDir . '/vendor') . ' && cp -r ' . escapeshellarg($root . '/vendor') . ' ' . escapeshellarg($baseDir . '/vendor'));
$sh('composer dump-autoload -q -d ' . escapeshellarg($baseDir));
$baseCommit = trim(shell_exec('git -C ' . escapeshellarg($baseDir) . ' rev-parse --short HEAD'));
$headCommit = trim(shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --short HEAD'));

$pin = trim((string) shell_exec('command -v taskset')) !== '' ? 'taskset -c 2 ' : '';
$run = function (string $autoload) use ($root, $runArgs, $pin): array {
    $cmd = $pin . escapeshellarg($root . '/bench/bench.sh') . ' plain --autoload=' . escapeshellarg($autoload)
        . ' ' . implode(' ', array_map('escapeshellarg', $runArgs));
    $results = [];
    foreach (explode("\n", (string) shell_exec($cmd)) as $line) {
        if (preg_match('/^(\S+)\s+median\s+\S+ ms\s+min\s+(\S+) ms.*peak memory\s+(\S+) MB/', $line, $m)) {
            $results[$m[1]] = ['time' => (float) $m[2], 'memory' => (float) $m[3]];
        }
    }
    if ($results === []) {
        throw new RuntimeException("No results from: $cmd");
    }
    return $results;
};

$best = ['before' => [], 'after' => []];
for ($i = 1; $i <= $rounds; $i++) {
    fwrite(STDERR, "Round $i/$rounds\n");
    foreach (['before' => $baseDir . '/vendor/autoload.php', 'after' => $root . '/vendor/autoload.php'] as $side => $autoload) {
        foreach ($run($autoload) as $case => $result) {
            $previous = $best[$side][$case] ?? null;
            $best[$side][$case] = [
                'time' => $previous === null ? $result['time'] : min($previous['time'], $result['time']),
                'memory' => $previous === null ? $result['memory'] : min($previous['memory'], $result['memory']),
            ];
        }
    }
}

$diff = fn (float $before, float $after) => $before == 0.0 ? 'n/a' : sprintf('%+.1f%%', 100 * ($after - $before) / $before);

printf("Plain PHP %s, `%s` (%s) vs. this branch (%s), best of %d interleaved rounds:\n\n", PHP_VERSION, $base, $baseCommit, $headCommit, $rounds);
echo "| Case | Time before | Time after | Time | Peak memory before | Peak memory after | Memory |\n";
echo "|---|--:|--:|--:|--:|--:|--:|\n";
foreach ($best['before'] as $case => $before) {
    $after = $best['after'][$case];
    printf("| `%s` | %.0f ms | %.0f ms | **%s** | %.1f MB | %.1f MB | %s |\n",
        $case, $before['time'], $after['time'], $diff($before['time'], $after['time']),
        $before['memory'], $after['memory'], $diff($before['memory'], $after['memory']));
}
