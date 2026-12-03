<?php declare(strict_types=1);

// Proves an optimization changes no output: hashes AST JSON (with attributes and comments),
// pretty print, format-preserving print and NameResolver result for every corpus file.
// Usage: php bench/verify.php [--write] [--corpus=DIR] [--jobs=N] [--autoload=FILE]
//   --write     stores hashes to bench/results/verify-baseline.txt, otherwise compares against it
//   --autoload  use another checkout, e.g. pristine upstream, to write the baseline

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

$opts = getopt('', ['write', 'corpus::', 'jobs::', 'shard::', 'autoload::']);
$autoload = $opts['autoload'] ?? __DIR__ . '/../vendor/autoload.php';
require $autoload;
ini_set('memory_limit', '-1');

// Sparse, deterministic edits, similar to what refactoring tools do
final class MutatingVisitor extends NodeVisitorAbstract {
    public function leaveNode(Node $node) {
        if ($node instanceof Node\Stmt\ClassMethod) {
            $node->name = new Node\Identifier($node->name->toString() . 'Renamed');
            if ($node->stmts !== null && count($node->stmts) > 1) {
                array_shift($node->stmts);
            }
        } elseif ($node instanceof Node\Scalar\String_ && strlen($node->value) % 3 === 0) {
            return new Node\Scalar\String_($node->value . '!');
        } elseif ($node instanceof Node\Expr\MethodCall && $node->name instanceof Node\Identifier
            && strlen($node->name->name) % 4 === 0) {
            $node->args[] = new Node\Arg(new Node\Expr\Variable('extra'));
        } elseif ($node instanceof Node\Stmt\Return_ && $node->expr instanceof Node\Expr\Variable) {
            return new Node\Stmt\Return_(new Node\Expr\BinaryOp\Coalesce($node->expr, new Node\Expr\ConstFetch(new Node\Name('null'))));
        }
        return null;
    }
}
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
            $mutated = (new NodeTraverser(new CloningVisitor(), new MutatingVisitor()))->traverse($stmts);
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

$baseline = file_get_contents($baselineFile);
if ($baseline === $result) {
    printf("OK: %d files identical to baseline\n", count($lines));
    exit(0);
}
$diff = array_diff(explode("\n", $result), explode("\n", $baseline));
printf("MISMATCH in %d files, e.g.:\n%s\n", count($diff), implode("\n", array_slice($diff, 0, 10)));
exit(1);
