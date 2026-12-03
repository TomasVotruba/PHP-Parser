<?php declare(strict_types=1);

// Proves an optimization changes no output: hashes AST JSON (with attributes and comments),
// pretty print, format-preserving print and NameResolver result for every corpus file.
// Usage: php bench/verify.php [--write] [--corpus=DIR] [--jobs=N] [--autoload=FILE]
//   --write     stores hashes to bench/results/verify-baseline.txt, otherwise compares against it
//   --autoload  use another checkout, e.g. pristine upstream, to write the baseline

use PhpParser\ErrorHandler\Collecting;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

$opts = getopt('', ['write', 'corpus::', 'jobs::', 'shard::', 'autoload::']);
$autoload = $opts['autoload'] ?? __DIR__ . '/../vendor/autoload.php';
require $autoload;
ini_set('memory_limit', '-1');

require_once __DIR__ . '/MutatingVisitor.php';
$corpusDir = $opts['corpus'] ?? __DIR__ . '/corpus/symfony/src';
$baselineFile = __DIR__ . '/results/verify-baseline.txt';

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($corpusDir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() === 'php') {
        $files[] = $file->getPathname();
    }
}
sort($files);

if (isset($opts['shard'])) {
    [$shard, $jobs] = array_map('intval', explode('/', $opts['shard']));
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $printer = new Standard();
    foreach ($files as $i => $file) {
        if ($i % $jobs !== $shard) {
            continue;
        }
        $code = file_get_contents($file);
        $errors = new Collecting();
        $stmts = $parser->parse($code, $errors);
        $tokens = $parser->getTokens();
        $out = json_encode($stmts) . "\0" . json_encode(array_map(fn ($e) => $e->getMessage(), $errors->getErrors()));
        if ($stmts !== null && !$errors->hasErrors()) {
            $out .= "\0" . $printer->prettyPrintFile($stmts);
            $newStmts = (new NodeTraverser(new CloningVisitor()))->traverse($stmts);
            $out .= "\0" . $printer->printFormatPreserving($newStmts, $stmts, $tokens);
            $mutated = (new NodeTraverser(new CloningVisitor(), new \PhpParserBench\MutatingVisitor()))->traverse($stmts);
            $out .= "\0" . $printer->printFormatPreserving($mutated, $stmts, $tokens);
            $resolved = (new NodeTraverser(new NameResolver()))->traverse($stmts);
            $out .= "\0" . json_encode($resolved);
        }
        echo substr($file, strlen($corpusDir) + 1), ' ', md5($out), "\n";
    }
    exit(0);
}

$jobs = (int) ($opts['jobs'] ?? (int) shell_exec('nproc') ?: 4);
$procs = [];
for ($i = 0; $i < $jobs; $i++) {
    $cmd = [PHP_BINARY, '-d', 'xdebug.mode=off', __FILE__, '--corpus=' . $corpusDir, "--shard=$i/$jobs", '--autoload=' . $autoload];
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w']], $pipes[$i]);
}
$lines = [];
foreach ($procs as $i => $proc) {
    $lines = array_merge($lines, array_filter(explode("\n", stream_get_contents($pipes[$i][1]))));
    proc_close($proc);
}
sort($lines);
$result = implode("\n", $lines) . "\n";

if (isset($opts['write'])) {
    @mkdir(dirname($baselineFile));
    file_put_contents($baselineFile, $result);
    printf("Baseline written: %d files\n", count($lines));
    exit(0);
}

if (!is_file($baselineFile)) {
    fwrite(STDERR, "No baseline, write one from pristine upstream first: --write --autoload=...\n");
    exit(1);
}
$baseline = file_get_contents($baselineFile);
if ($baseline === $result) {
    printf("OK: %d files identical to baseline\n", count($lines));
    exit(0);
}
$diff = array_diff(explode("\n", $result), explode("\n", $baseline));
printf("MISMATCH in %d files, e.g.:\n%s\n", count($diff), implode("\n", array_slice($diff, 0, 10)));
exit(1);
