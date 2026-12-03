<?php declare(strict_types=1);

// Usage: php bench/run.php [--iterations=N] [--limit=FILES] [--only=lex,parse,traverse,print,fprint,fprint-mod] [--autoload=FILE] [--gc]
// GC is off during timed runs by default: with all ASTs alive, cycle collection would dominate and add noise.

use PhpParser\Lexer;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;


ini_set('memory_limit', '-1');
ini_set('xdebug.mode', 'off');

$opts = $benchOpts ?? getopt('', ['iterations::', 'limit::', 'only::', 'corpus::', 'autoload::', 'gc']);
require $opts['autoload'] ?? __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/MutatingVisitor.php';
$iterations = (int) ($opts['iterations'] ?? 5);
$limit = (int) ($opts['limit'] ?? 2000);
$only = isset($opts['only']) ? explode(',', $opts['only']) : ['lex', 'parse', 'traverse', 'print', 'fprint', 'fprint-mod'];
$corpusDir = $opts['corpus'] ?? __DIR__ . '/corpus/symfony/src';

if (!is_dir($corpusDir)) {
    fwrite(STDERR, "Corpus missing, run bench/fetch-corpus.sh first\n");
    exit(1);
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($corpusDir, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() === 'php') {
        $files[] = $file->getPathname();
    }
}
sort($files);

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$codes = [];
foreach ($files as $file) {
    $code = file_get_contents($file);
    try {
        $parser->parse($code);
    } catch (PhpParser\Error $e) {
        continue; // skip intentionally invalid fixtures
    }
    $codes[] = $code;
    if (count($codes) >= $limit) {
        break;
    }
}

$bytes = array_sum(array_map('strlen', $codes));
printf("PHP %s, %d files, %.1f MB, %d iterations\n\n", PHP_VERSION, count($codes), $bytes / 1e6, $iterations);

$lexer = new Lexer\Emulative();
$asts = array_intersect($only, ['traverse', 'print']) ? array_map([$parser, 'parse'], $codes) : [];
$printer = new Standard();

$cases = [
    'lex' => function () use ($codes, $lexer) {
        foreach ($codes as $code) {
            $lexer->tokenize($code);
        }
    },
    'parse' => function () use ($codes, $parser) {
        foreach ($codes as $code) {
            $parser->parse($code);
        }
    },
    'traverse' => function () use ($asts) {
        $traverser = new NodeTraverser(new NameResolver());
        foreach ($asts as $ast) {
            $traverser->traverse($ast);
        }
    },
    'print' => function () use ($asts, $printer) {
        foreach ($asts as $ast) {
            $printer->prettyPrintFile($ast);
        }
    },
    'fprint' => function () use ($codes, $parser, $printer) {
        $traverser = new NodeTraverser(new CloningVisitor());
        foreach ($codes as $code) {
            $oldStmts = $parser->parse($code);
            $oldTokens = $parser->getTokens();
            $newStmts = $traverser->traverse($oldStmts);
            $printer->printFormatPreserving($newStmts, $oldStmts, $oldTokens);
        }
    },
    'fprint-mod' => function () use ($codes, $parser, $printer) {
        $traverser = new NodeTraverser(new CloningVisitor(), new PhpParserBench\MutatingVisitor());
        foreach ($codes as $code) {
            $oldStmts = $parser->parse($code);
            $oldTokens = $parser->getTokens();
            $newStmts = $traverser->traverse($oldStmts);
            $printer->printFormatPreserving($newStmts, $oldStmts, $oldTokens);
        }
    },
];

foreach ($only as $name) {
    $fn = $cases[$name];
    $fn(); // warmup
    $times = [];
    $gcTime = 0.0;
    $peakMemory = 0;
    for ($i = 0; $i < $iterations; $i++) {
        gc_collect_cycles();
        if (!isset($opts['gc'])) {
            gc_disable();
        }
        $gcBefore = gc_status()['collector_time'] ?? 0.0;
        // Peak memory a run needs on top of what is already allocated (needs PHP 8.2+)
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $memoryBefore = memory_get_usage();
        $start = hrtime(true);
        $fn();
        $times[] = (hrtime(true) - $start) / 1e6;
        $peakMemory = max($peakMemory, memory_get_peak_usage() - $memoryBefore);
        $gcTime += (gc_status()['collector_time'] ?? 0.0) - $gcBefore;
        gc_enable();
    }
    sort($times);
    printf("%-10s median %8.1f ms   min %8.1f ms   gc %4.1f%%   peak memory %7.1f MB\n",
        $name, $times[intdiv(count($times), 2)], $times[0], 100 * $gcTime * 1000 / array_sum($times), $peakMemory / 1e6);
}
