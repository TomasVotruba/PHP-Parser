# CLAUDE.md

Fork of [nikic/PHP-Parser](https://github.com/nikic/PHP-Parser) with one goal: make it faster.

## Hard rules

- No public API or BC changes. Public/protected method signatures, class names, node structure, attributes and output stay as they are. Adding `private` members is fine.
- Output must stay byte-identical: ASTs (incl. attributes and comments), pretty print, format-preserving print and name resolution. `bench/verify.php` proves it.
- Push only to `origin` (`TomasVotruba/php-parser-faster`). Pushing to `upstream` is disabled.
- `lib/PhpParser/Parser/Php7.php` and `Php8.php` are generated. Change `grammar/php.y` or `grammar/phpyLang.php`, then run `php grammar/rebuildParsers.php` and commit both.
- Keep comments short. One commit per optimization, prefixed `perf:`.

## Workflow for an optimization

```bash
bench/fetch-corpus.sh                                # once, pinned Symfony 7.2 corpus (~9.4k files)
php bench/verify.php --write --autoload=/path/to/pristine-upstream/vendor/autoload.php   # once, baseline from upstream

# 1. find a hotspot (needs the excimer extension)
php -d extension=/path/to/excimer.so -d zend.assertions=-1 bench/profile.php parse

# 2. change code, then check correctness
vendor/bin/phpunit
php bench/verify.php                                 # must print "OK: N files identical to baseline"

# 3. measure against the last commit, perf instruction counts are the reliable signal
bench/ab.sh HEAD 2 --only=parse --iterations=3

# 4. PHPStan and coding standard, as in CI
make phpstan && make php-cs-fixer

# 5. time + memory table for the PR description
php bench/compare.php --base=master --only=parse
```

One optimization per branch and PR against `master`, never commit optimizations to `master` directly. The PR description includes the `bench/compare.php` table.

Bench cases: `lex`, `parse`, `traverse` (NameResolver), `print` (pretty print), `fprint` (format-preserving print of an unchanged clone), `fprint-mod` (format-preserving print after sparse edits by `bench/MutatingVisitor.php`).

## Measuring notes

- Always bench with `bench/bench.sh` (`php -n`, no Xdebug, `zend.assertions=-1`). Xdebug alone doubles the times.
- Wall time on this machine is noisy (±4%, worse when warm); compare `perf stat` instructions via `bench/ab.sh`.
- Only plain PHP matters (no opcache, no JIT), the way CLI tools usually run.
- GC is paused during timed runs: with 2000 ASTs alive the cycle collector would take ~50% of traverse/print time. Pass `--gc` to include it.

## Tried and rejected

- Pausing GC inside `parse()`/`traverse()`: the deferred collection scans the same graph, no gain.
- Local `$tokenPos` copy in `doParse()`: syncing around reduce callbacks costs more than it saves.
- Inlining `getAttributes()` into generated reduce callbacks: would bypass overrides of the protected method.
