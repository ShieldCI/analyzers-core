# ShieldCI Analyzers Core

Shared foundation for building static analysis tools. Includes abstract analyzer classes, result formatters, file parsers, and utilities.

[![Tests](https://github.com/shieldci/analyzers-core/actions/workflows/tests.yml/badge.svg)](https://github.com/shieldci/analyzers-core/actions/workflows/tests.yml)
[![codecov](https://codecov.io/gh/shieldci/analyzers-core/branch/master/graph/badge.svg)](https://codecov.io/gh/shieldci/analyzers-core)
[![PHP Version](https://img.shields.io/badge/PHP-8.1%2B-blue)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-MIT-green)](LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-Level%209-brightgreen)](https://phpstan.org/)

## Features

- **Framework Agnostic**: Works with any PHP 8.1+ project
- **Type Safe**: Full type hints and strict typing
- **Extensible**: Easy to create custom analyzers
- **Well Tested**: Comprehensive test suite (100% coverage)
- **Modern PHP**: Uses PHP 8.1+ features
- **Laravel Compatible**: Works with Laravel 9.x, 10.x, 11.x, 12.x and 13.x

## Requirements

- PHP 8.1 or higher
- nikic/php-parser 5.6.x or any later 5.x (`^5.6`) — 5.6 is the first release able to parse
  PHP 8.5, the newest version this package is tested against
- Composer

## Installation

```bash
composer require shieldci/analyzers-core
```

## Architecture

### Core Components

1. **Interfaces**
   - `AnalyzerInterface` - Contract for all analyzers
   - `ResultInterface` - Contract for analysis results
   - `ReporterInterface` - Contract for result formatters
   - `ParserInterface` - Contract for code parsers
   - `RecordingParserInterface` - A parser that also keeps a readable log of what it could not parse
   - `RecordsPathGapsInterface` - An analyzer that records the paths its file walk could not read or find

2. **Abstract Base Classes**
   - `AbstractAnalyzer` - Base class with timing, error handling, and helper methods
   - `AbstractFileAnalyzer` - Base class for file-based analyzers with file filtering

3. **Value Objects**
   - `Location` - Represents a code location (file, line, column)
   - `Issue` - Represents a specific issue found
   - `CodeSnippet` - Represents a code snippet with context lines
   - `AnalyzerMetadata` - Metadata about an analyzer
   - `ParseFailure` - A file that was handed to the parser but never produced an AST
   - `ParserCompatibility` - Whether the default parser understands the running PHP

4. **Results**
   - `AnalysisResult` - Result of running a single analyzer
   - `ResultCollection` - Collection of analysis results

5. **Utilities**
   - `AstParser` - AST parsing using nikic/php-parser
   - `FileParser` - File content parsing utilities
   - `CodeHelper` - Code analysis helpers
   - `ConfigFileHelper` - Laravel configuration file path and line lookups (no AST)
   - `ConfigFileParser` - Reads config files via AST, over a parser you keep
   - `PathHelper` - Joining and relativising against a base path, with cross-platform separator normalization
   - `MessageHelper` - Error message sanitization (redacts credentials, tokens, IPs)
   - `InlineSuppressionParser` - Parses `@shieldci-ignore` inline suppression comments
   - `PackageDetector` - Detects installed Laravel packages from composer.lock
   - `FilamentPanelDetector` - Detects a registered Filament panel provider, over a parser you keep
   - `PlatformDetector` - Detects the hosting platform a run is executing on
   - `TraceHelper` - Summarises exception traces as argument-free frames with relativised paths

6. **Formatters**
   - `JsonFormatter` - Format results as JSON
   - `ConsoleFormatter` - Format results for console output

## Usage

### Creating a Custom Analyzer

```php
<?php

use ShieldCI\AnalyzersCore\Abstracts\AbstractFileAnalyzer;
use ShieldCI\AnalyzersCore\Contracts\ResultInterface;
use ShieldCI\AnalyzersCore\ValueObjects\AnalyzerMetadata;
use ShieldCI\AnalyzersCore\Enums\{Category, Severity};

class MySecurityAnalyzer extends AbstractFileAnalyzer
{
    protected function metadata(): AnalyzerMetadata
    {
        return new AnalyzerMetadata(
            id: 'my-security-analyzer',
            name: 'My Security Analyzer',
            description: 'Checks for security vulnerabilities',
            category: Category::Security,
            severity: Severity::High,
        );
    }

    protected function runAnalysis(): ResultInterface
    {
        $issues = [];

        foreach ($this->getPhpFiles() as $file) {
            $content = $this->readFile($file);

            // Find line number where eval() appears
            $lines = explode("\n", $content);
            foreach ($lines as $lineNum => $line) {
                if (str_contains($line, 'eval(')) {
                    $issues[] = $this->createIssueWithSnippet(
                        message: 'Dangerous eval() function found',
                        filePath: $file,
                        lineNumber: $lineNum + 1,
                        severity: Severity::Critical,
                        recommendation: 'Remove eval() and use safer alternatives',
                        metadata: ['code' => 'dangerous-eval']
                    );
                }
            }
        }

        if (empty($issues)) {
            return $this->passed('No security issues found');
        }

        return $this->failed(
            'Security issues detected',
            $issues,
            ['files_scanned' => count($this->getPhpFiles())]
        );
    }
}
```

### Running an Analyzer

```php
<?php

$analyzer = new MySecurityAnalyzer();
$analyzer->setBasePath('/path/to/project');
$analyzer->setPaths(['src', 'app']);

$result = $analyzer->analyze();

echo "Status: " . $result->getStatus()->value . PHP_EOL;
echo "Message: " . $result->getMessage() . PHP_EOL;
echo "Issues: " . count($result->getIssues()) . PHP_EOL;
```

### Reporting Paths a Walk Could Not Cover

A file analyzer that cannot read a directory, or is given a path that does not exist, scans less than it was asked to and can still pass. Every `AbstractFileAnalyzer` implements `RecordsPathGapsInterface`, so a runner can ask after `analyze()`:

```php
<?php

use ShieldCI\AnalyzersCore\Contracts\RecordsPathGapsInterface;

$result = $analyzer->analyze();

if ($analyzer instanceof RecordsPathGapsInterface) {
    foreach ($analyzer->unreadablePaths() as $path) {
        echo "Could not read: {$path}" . PHP_EOL;
    }

    foreach ($analyzer->missingPaths() as $path) {
        // '' stands for the base path itself, when no paths are configured.
        echo 'Not found: ' . ($path === '' ? '(base path)' : $path) . PHP_EOL;
    }
}
```

Both records describe the latest walk. They reset when an outermost `analyze()` starts (an `analyze()` nested inside a running one does not reset them), so a run skipped without walking, failing before its walk, or never walking leaves them empty, while a run that walks and then fails or is skipped keeps what the walk found. A walk abandoned part-way records only what it reached, and an analyzer that replaces `getFilesToAnalyze()` records nothing, so an empty pair does not prove a walk happened.

### Using Result Collection

```php
<?php

use ShieldCI\AnalyzersCore\Results\ResultCollection;

$collection = new ResultCollection();
$collection->add($analyzer1->analyze());
$collection->add($analyzer2->analyze());
$collection->add($analyzer3->analyze());

echo "Score: " . $collection->score() . "%" . PHP_EOL;
echo "Total Issues: " . $collection->totalIssues() . PHP_EOL;
echo "Execution Time: " . $collection->totalExecutionTime() . "s" . PHP_EOL;
```

`score()` is the share of analyzers that returned a verdict and passed:
`passed / (total - skipped)`. A **skipped** analyzer leaves the denominator entirely -
it is a deliberate waiver that produced no verdict, so it neither raises nor lowers the
score. An **errored** one stays in the denominator: an analyzer that could not run must
not read as a pass. A collection that is empty, or whose analyzers were all skipped,
scores 100. The formatters below report the same number from the same method.

### Formatting Results

```php
<?php

use ShieldCI\AnalyzersCore\Formatters\{ConsoleFormatter, JsonFormatter};

$results = [$result1, $result2, $result3];

// Console output
$consoleFormatter = new ConsoleFormatter(useColors: true, verbose: true);
echo $consoleFormatter->format($results);

// JSON output
$jsonFormatter = new JsonFormatter(prettyPrint: true);
$json = $jsonFormatter->format($results);
file_put_contents('report.json', $json);
```

### Using the AST Parser

```php
<?php

use ShieldCI\AnalyzersCore\Support\AstParser;
use PhpParser\Node\Expr\MethodCall;

$parser = new AstParser();
$ast = $parser->parseFile('/path/to/file.php');

// Find all method calls
$methodCalls = $parser->findMethodCalls($ast, 'query');

// Find static calls
$staticCalls = $parser->findStaticCalls($ast, 'DB', 'raw');

// Find nodes of specific type
$classes = $parser->findNodes($ast, \PhpParser\Node\Stmt\Class_::class);

// Resolve fully-qualified class names with NameResolver.
// By default this returns a resolved copy: its class names are replaced with
// Name\FullyQualified nodes, so read the FQCN with toString() on the returned tree.
// $ast itself (and the tree parseFile() cached) is left exactly as written.
$resolvedAst = $parser->resolveNames($ast);

// With replaceNodes => false, the names are kept as written and the nodes of $ast
// itself are annotated in place: a 'resolvedName' attribute on each resolved Name node
// and a namespacedName property on each declaration. The return value is those same nodes.
//
// In both modes an unqualified function or constant name inside a namespace that no
// `use function` / `use const` imports (strlen(), FOO) stays a plain Name with no 'resolvedName' -- PHP falls back to the global one at
// run time -- and carries its namespaced reading in a 'namespacedName' attribute instead.
// self, parent and static also stay plain Names; with replaceNodes => false their
// 'resolvedName' is the special name itself.
$parser->resolveNames($ast, ['replaceNodes' => false]);
$fqcn = $someNameNode->getAttribute('resolvedName')?->toString(); // e.g. 'Illuminate\Database\Eloquent\Model'
```

#### Finding out what could not be parsed

`parseFile()` and `parseCode()` return an empty array when a file cannot be parsed, which
is indistinguishable from a file that parsed cleanly and contained nothing of interest. The
parser records each such file so a run can report them rather than passing them silently:

```php
<?php

use ShieldCI\AnalyzersCore\Enums\ParseFailureCause;
use ShieldCI\AnalyzersCore\Support\AstParser;

$parser = new AstParser();

$parser->resetFailures();          // once per run
$parser->parseFile('/app/Broken.php');

foreach ($parser->failures() as $failure) {
    $failure->path;     // '/app/Broken.php', or null if parseCode() got no origin
    $failure->line;     // 6, or null when the parser reported no usable line
    $failure->message;  // the parser's own message, or why the bytes were unreadable

    if ($failure->cause === ParseFailureCause::UnsupportedSyntax) {
        // Valid PHP here, but the pinned parser is older than the runtime.
    }
}
```

The cause distinguishes who has to fix it:

| Cause | Meaning | Fixed by |
| --- | --- | --- |
| `SyntaxError` | No PHP runtime would accept this file either | the author, repairing the code |
| `UnsupportedSyntax` | The running PHP accepts it; the pinned parser cannot read it | upgrading the toolchain |
| `Unreadable` | The file never reached a parser; its bytes could not be read | fixing the path or permissions |

Each file is recorded once, however many times it is parsed. `resetFailures()` is
deliberately separate from `clearCache()`: the AST cache is drained frequently to bound
memory, so a log tied to it would only ever hold the most recent caller's failures. The two
can be reset in any order: a failed parse is never cached, so after `resetFailures()` the next
parse of a file that still does not parse records it again.

A caller that recovered usable syntax from a file it could not parse can say so:

```php
if ($parser->hasFailure($file) && $this->recoveredAnotherWay($file)) {
    $parser->recordRecovery($file); // true if there was a failure to annotate
}
```

Ask `hasFailure()` rather than testing the AST. An empty file parses successfully to no
statements and records nothing, so branching on `$ast === []` runs the fallback over every
empty file in a project. Spell the path as `parseFile()` was given it, or as `parseCode()`
was given its origin — records are keyed on that string and neither side normalises, so a
second spelling reports `false` rather than matching.

The failure itself stands. The log is keyed per file and shared by every caller, so the
record under a path may belong to a different caller that really did skip the file; and an
error-recovering parser returns the statements it could rebuild and drops the broken region,
so the file is not fully analysed even for the caller that recovered it. Removing the record
would trade a false skip for a false pass. `recoveries()` returns the annotated paths, always
a subset of `failures()`, so a reporter can say "would not parse, partially recovered".

When the recovery you want is php-parser's own, ask the shared parser for it rather than
building a second one, so the failure lands in the same log:

```php
$ast = $parser->parseFileRecovering($file);   // or parseCodeRecovering($code, $origin)
```

A file that parses takes the ordinary `parseFile()` path, cache included. Only when the parse
fails are the bytes that failed parsed again with error recovery, at the newest PHP the installed
nikic/php-parser supports when that is newer than your PHP, so newer syntax around the fault is
kept rather than torn apart; the failure is recorded
exactly as `parseFile()` would record it, and `recordRecovery()` is called for you when any
PHP was rebuilt. A missing semicolon typically recovers the whole class; an unclosed method
body or parameter list recovers nothing. Nor does a recovery that rebuilt only inline HTML
(a byte-order mark counts) or file headers such as `declare`, `namespace` and `use` with
nothing after them. Both return `[]`. A recovered AST is never cached.

A recovered AST may be partial — the broken region is dropped and `Expr\Error` nodes can
remain — and nothing tells you so per call. `hasFailure()` and `recoveries()` describe the
run, not this call: the log keeps the first sighting, so a file fixed mid-run reports a
failure next to a complete AST.

When parsing generated code, pass the real source path as the origin and a translator for
the line. The translator runs only if the parse fails, since the failing line is not known
until then:

```php
$parser->parseCode($compiled, '/resources/views/page.blade.php', fn (int $line) => $lineMap[$line] ?? $line);
```

#### Reaching failures from the config and package helpers

Three helpers in this package read an AST, and all three answer with an absence: no such key,
no such nested key, no registered panel provider. A file that would not parse produces the same
absence, so a caller that cannot tell them apart reports a broken config as a config that simply
does not set the thing.

Each lives on a class you construct with a parser, and afterwards that parser is the record:

```php
$parser = new AstParser();

$config = (new ConfigFileParser($parser))->parseArray($configPath);

if ($parser->hasFailure($configPath)) {
    // The config could not be parsed -- not "defines no keys".
}
```

| Instead of | Use |
| --- | --- |
| `ConfigFileHelper::parseConfigArray($path)` | `(new ConfigFileParser($parser))->parseArray($path)` |
| `ConfigFileHelper::findNestedArrayKeyLine($path, $parent, $child)` | `(new ConfigFileParser($parser))->findNestedArrayKeyLine($path, $parent, $child)` |
| `PackageDetector::isFilamentConfigured($basePath)` | `(new FilamentPanelDetector($parser))->isConfigured($basePath)` |

The three statics still exist and keep the same signatures, so released callers keep compiling.
One of them changes its answer: `PackageDetector::isFilamentConfigured()` delegates to
`FilamentPanelDetector`, so an application whose panel provider does not parse now comes back
`true` where it came back `false` — the bug this release fixes, and the reason the static cannot
tell you that is what happened. All three are `@deprecated` and will go in 3.0.0: each builds
its own parser and drops it, which is the behaviour this section exists to replace.

Both classes take a `RecordingParserInterface`, not an `AstParser`, so you can pass the parser
your application already holds — including one resolved from a container.

Four things worth knowing:

- **`isConfigured()` recovers a provider that will not parse.** A file the parser could not read
  has its class name taken straight out of the source, so a broken provider does not silently
  become "no Filament here". The failure record stands and the path is added to `recoveries()`,
  so `true` with a non-empty `recoveries()` means "configured, and one of those files is broken".
- **It reports failures only partially, by design.** A file is parsed only once it contains both
  `extends` and `PanelProvider`. A provider broken badly enough to lose either string is rejected
  before the parser sees it, and leaves no record. A parser that throws rather than records
  leaves none either — nothing reaches its failure log, so there is nothing for `recordRecovery()`
  to attach to. `AstParser` records, so this only affects an implementation of your own.
- **The recovery reads code, not comments.** Comments and string literals are stripped before the
  class name is matched, so a commented-out provider or one quoted in a generator template is not
  mistaken for a live declaration.
- **A parser you keep, keeps what it read.** `AstParser` caches the AST of each file that parsed, so a
  parser threaded through a whole run holds every AST that run touched. That is the point — it is what
  makes the log readable — but it is also memory. `clearCache()` drops the ASTs, and
  `resetFailures()` drops the failure and recovery logs. They are separate on purpose: the cache
  is usually drained per analyzer to bound memory, while the log is run-scoped and belongs to
  whatever orchestrates the run. Neither has to precede the other: a failed parse is not cached,
  so resetting the log never hides a file that still does not parse.


#### Is the parser older than the PHP you are running?

`AstParser` reads each file as the PHP it is running on first, so valid code means what that PHP
says it means: a parser targeting a newer version would, for one, take `(void)` for a cast on
PHP 8.4, where it is a constant in parentheses. Only a file that fails there is read at the
newest PHP the installed nikic/php-parser supports, so syntax newer than your PHP (a pipe operator
on 8.4) still parses -- in one parse, since a file your PHP itself rejects goes to the newest
version first. But php-parser can only read a PHP it has a grammar for. When a project
runs on a *newer* PHP than the installed nikic/php-parser supports, nothing throws — every file using current syntax quietly becomes a
`ParseFailure` with cause `UnsupportedSyntax` instead of an AST, and a whole project can be
reported clean because nothing in it was read. `UnsupportedSyntax` only says so once a file has
tripped it, one entry per file, for what is really a single toolchain problem.

Ask directly instead:

```php
use ShieldCI\AnalyzersCore\Support\AstParser;

$compatibility = AstParser::compatibility();

if (! $compatibility->isSupported()) {
    // "php-parser understands 8.5, but this is running on 8.6"
    printf(
        'php-parser understands %s, but this is running on %s',
        $compatibility->parserVersion(),
        $compatibility->runtimeVersion()
    );
}

$compatibility->toArray();
// ['supported' => false, 'parser_version' => '8.5', 'runtime_version' => '8.6']
```

Check it once per run and report it beside the failure list — the fix is a toolchain upgrade
(`composer update nikic/php-parser`), not a code change, so it belongs next to the run rather
than blamed on a file.

This is data with no message, like `ParseFailureCause`: what to say about it is the consuming
package's decision. It is `static` and describes the parser this package builds **by default** —
a parser you injected yourself is a deliberate choice, so it is never reported as a mismatch.

### Using Code Helpers

```php
<?php

use ShieldCI\AnalyzersCore\Support\CodeHelper;

$code = file_get_contents('/path/to/file.php');

// Calculate complexity
$complexity = CodeHelper::calculateComplexity($code);

// Find dangerous functions
$dangerous = CodeHelper::findDangerousFunctions($code);

// Check if looks like SQL
$isSql = CodeHelper::looksLikeSql($string);

// Validate naming conventions
$isValid = CodeHelper::isValidClassName('MyClass');
```

### Using Code Snippets

The `CodeSnippet` value object provides rich code context for issues with several advanced features:

```php
<?php

use ShieldCI\AnalyzersCore\ValueObjects\CodeSnippet;

// Create a code snippet from a file
$snippet = CodeSnippet::fromFile(
    filePath: '/path/to/file.php',
    targetLine: 42,
    contextLines: 8  // Lines before/after to show (default: 8)
);

if ($snippet !== null) {
    // Get the lines with line numbers as keys
    $lines = $snippet->getLines();

    // Get the target line number
    $targetLine = $snippet->getTargetLine();

    // Get file path
    $filePath = $snippet->getFilePath();

    // Convert to array for serialization
    $array = $snippet->toArray();
}
```

**Advanced Features:**

1. **Smart Context Expansion**
   - Automatically detects method/class signatures above the target line
   - Expands context to include signature if within 15 lines
   - Provides crucial context for understanding where issues occur
   - Detects: classes, interfaces, traits, enums, public/protected/private methods

2. **Configurable Context**
   - Default: 8 lines before and after target line
   - Customizable via `contextLines` parameter
   - Automatically handles file boundaries

3. **Line Truncation**
   - Truncates long lines to 250 characters to prevent terminal wrapping
   - Preserves readability in console output

4. **Null Safety**
   - Returns `null` if file doesn't exist or can't be read
   - Graceful error handling for runtime exceptions

**Example with Issue:**

```php
<?php

use ShieldCI\AnalyzersCore\ValueObjects\{Issue, Location, CodeSnippet};
use ShieldCI\AnalyzersCore\Enums\Severity;

$issue = new Issue(
    message: 'Hardcoded credentials detected',
    location: new Location('/path/to/file.php', 42),
    severity: Severity::Critical,
    recommendation: 'Move credentials to environment variables',
    metadata: ['type' => 'password', 'code' => 'hardcoded-credentials'],
    codeSnippet: CodeSnippet::fromFile('/path/to/file.php', 42)
);

// The code snippet is displayed in verbose console output with:
// - Line numbers alongside each line
// - "→" prefix on the target line, "  " prefix on context lines
// - Indentation preserved (trailing whitespace stripped, leading kept)
```

**Smart Context Expansion Example:**

```php
// Given this code:
// Line 35: public function processPayment($amount)
// Line 36: {
// Line 37:     // validation
// Line 38:     // ...
// Line 42:     $hardcodedKey = 'secret123';  // ← Issue here
// Line 43: }

// Even though line 35 is normally outside the 8-line context window,
// CodeSnippet automatically includes it because it's the method signature
$snippet = CodeSnippet::fromFile('/path/to/file.php', 42);

// Result includes lines 35-50 (method signature + context)
// instead of just lines 34-50
```

### Using Config File Helper

The `ConfigFileHelper` utility provides powerful methods for working with Laravel configuration files, particularly useful for analyzers that need to report issues in config files with precise line numbers.

```php
<?php

use ShieldCI\AnalyzersCore\Support\ConfigFileHelper;

// Get the path to a config file
$configPath = ConfigFileHelper::getConfigPath(
    basePath: '/path/to/project',
    file: 'database',  // with or without .php extension
    fallback: fn($file) => config_path($file)  // Optional Laravel helper fallback
);
// Result: /path/to/project/config/database.php

// Find the line number where a specific key is defined
$lineNumber = ConfigFileHelper::findKeyLine(
    configFile: '/path/to/project/config/database.php',
    key: 'default'
);
// Returns the line number (1-indexed) where 'default' => is defined

// Find a key within a parent array
$lineNumber = ConfigFileHelper::findKeyLine(
    configFile: '/path/to/project/config/database.php',
    key: 'driver',
    parentKey: 'connections'  // Search within 'connections' array
);
// Returns the line number where 'driver' => is defined within 'connections'

// Find a nested key within a specific array item
$lineNumber = ConfigFileHelper::findNestedKeyLine(
    configFile: '/path/to/project/config/cache.php',
    parentKey: 'stores',
    nestedKey: 'driver',
    nestedValue: 'redis'  // Search within 'redis' store configuration
);
// Returns the line number where 'driver' => is defined
// within the 'redis' item in the 'stores' array
```

**Advanced Features:**

1. **Comment-Aware Searching**
   - Automatically strips single-line comments (`//`, `#`)
   - Avoids false positives from commented-out config

2. **Precise Pattern Matching**
   - Uses regex to match exact array key patterns: `'key' =>` or `"key" =>`
   - Handles various spacing: `'key'=>` or `'key' =>`
   - Avoids matching keys in string values or comments

3. **Nested Array Navigation**
   - Can search within parent arrays using `parentKey` parameter
   - Detects when entering/exiting parent array boundaries
   - Handles nested array structures like connections, stores, etc.

4. **Bracket-Based Scoping**
   - Follows brackets to determine array nesting, so any indentation works
   - Stops searching where the target scope's brackets close
   - `findNestedKeyLine()` reads only the copies of the parent key inside the fewest brackets, so a `'stores'` deeper in another section never answers for the real one
   - Falls back to indentation level only in a file that does not parse

5. **Fallback Support**
   - Returns line 1 if key not found (safe default)
   - Supports optional Laravel `config_path()` fallback for non-Laravel environments

**Use Cases:**

- **Database Analyzers**: Find connection settings, driver configurations
- **Cache Analyzers**: Locate cache store configurations, driver settings
- **Session Analyzers**: Find session driver, lifetime, security settings
- **Queue Analyzers**: Locate queue connection, driver configurations
- **Mail Analyzers**: Find mail driver, encryption settings

### Parsing Config Arrays

`ConfigFileParser::parseArray()` parses a PHP config file that returns an array and extracts the top-level key–value pairs via AST — no regex, no fragile text matching.

An empty result means both "defines no string keys" and "would not parse". Hold on to the parser
you construct it with and the two stop looking alike — see
[Reaching failures from the config and package helpers](#reaching-failures-from-the-config-and-package-helpers).

```php
<?php

use ShieldCI\AnalyzersCore\Support\AstParser;
use ShieldCI\AnalyzersCore\Support\ConfigFileParser;

$parser = new AstParser();
$entries = (new ConfigFileParser($parser))->parseArray('/path/to/config/session.php');

if ($entries === [] && $parser->hasFailure('/path/to/config/session.php')) {
    // Unreadable, not empty. Do not report "no keys set".
}

// Each entry has: value, line, isLiteral, isEnvCall, envDefault, envHasDefault, envDefaultIsLiteral
foreach ($entries as $key => $entry) {
    echo "{$key} on line {$entry['line']}: ";

    if ($entry['isEnvCall']) {
        // Value comes from env() at runtime
        echo "env() call";
        if ($entry['envHasDefault'] && $entry['envDefaultIsLiteral']) {
            var_dump($entry['envDefault']); // The default argument value, casts applied
        }
    } elseif ($entry['isLiteral']) {
        var_dump($entry['value']); // string, int, float, bool, or null
    } else {
        echo "not known from the file"; // value is null, but that is not a literal null
    }
}
```

**Example — checking session cookie security:**

```php
$session = (new ConfigFileParser($parser))->parseArray($configPath);

// Resolve the effective value (literal or env() default)
$secure = $session['secure']['isEnvCall']
    ? $session['secure']['envDefault']
    : $session['secure']['value'];

if ($secure !== true) {
    $issues[] = $this->createIssueWithSnippet(
        message: 'Session cookies are not marked secure',
        filePath: $configPath,
        lineNumber: $session['secure']['line'],
        severity: Severity::High,
        recommendation: 'Set SESSION_SECURE_COOKIE=true in production',
    );
}
```

**Supported value types:**

| PHP Source | `value` | `isLiteral` |
|---|---|---|
| `'string'` | `'string'` | true |
| `42` / `3.14` / `-1` | `42` / `3.14` / `-1` | true |
| `true` / `false` / `null` | `true` / `false` / `null` | true |
| `'a' . 'b'` | `'ab'` | true |
| `(int) '60'` (also `(bool)`, `(float)`, `(string)`) | `60` | true |
| `PHP_INT_MAX`, `Cookie::SAMESITE_STRICT` (constants) | `null` | false |
| `__DIR__.'/x'`, `"{$var}"`, a call, `['nested']` | `null` | false |
| `env('KEY')` | `null` (isEnvCall = true, envHasDefault = false) | false |
| `env('KEY', 'default')`, `env('KEY', default: 'default')` | `null` (envDefault = `'default'`, envDefaultIsLiteral = true) | false |
| `(bool) env('KEY', 'yes')` | `null` (envDefault = `true`, the cast applied) | false |
| `env('KEY', SOME_CONST)` | `null` (envDefault = `null`, envDefaultIsLiteral = false) | false |

`value` is `null` both for a literal `null` and for anything the file alone does not decide; only `isLiteral` tells them apart. The same goes for `envDefault` and `envDefaultIsLiteral`.

### Stripping PHP Comments

`FileParser::stripAllComments()` removes all PHP comment styles from source code using the tokenizer — correctly handling comments inside strings, URLs, docblocks, and multiline blocks.

```php
<?php

use ShieldCI\AnalyzersCore\Support\FileParser;

$code = file_get_contents('/path/to/file.php');

// Strips //, #, /* */, and /** */ comments
// Preserves line numbering (removed lines replaced with blank lines)
// Safe for URLs in strings: "https://example.com" is NOT stripped
$stripped = FileParser::stripAllComments($code);
```

Unlike `FileParser::stripComments()` (which works on single lines via regex and breaks on URLs), `stripAllComments()` uses `token_get_all()` and handles arbitrary PHP source correctly.

### Sanitizing Error Messages

`MessageHelper::sanitizeErrorMessage()` redacts sensitive values from error messages before they appear in analyzer recommendations — preventing credentials and tokens from leaking into reports.

```php
<?php

use ShieldCI\AnalyzersCore\Support\MessageHelper;

// Redacts: passwords, API keys, bearer tokens, AWS keys, internal IPs (10.x, 172.x, 192.168.x)
$safe = MessageHelper::sanitizeErrorMessage(
    'Connection failed: password=s3cr3t host=10.0.0.5'
);
// → 'Connection failed: password=*** host=***.*.*.*'

// Use in analyzer recommendations:
$issues[] = $this->createIssue(
    message: 'Redis connection failed',
    location: null,
    severity: Severity::High,
    recommendation: MessageHelper::sanitizeErrorMessage($e->getMessage()),
);
```

**Redacted patterns:**

| Pattern | Replacement |
|---|---|
| `password=…`, `passwd=…`, `pwd=…`, `pass=…` | `password=***` |
| `api_key=…`, `auth_token=…` | `api_key=***` |
| `secret=…`, `client_secret=…`, `private_key=…` | `secret=***` |
| `token=…` | `token=***` |
| `Bearer <token>` | `bearer ***` (the keyword is lowercased) |
| `AKIA…` (AWS access key) | `AKIA***` |
| `scheme://user:pass@host` | `scheme://***:***@host` |
| `10.x.x.x`, `172.16–31.x.x`, `192.168.x.x` | `***.*.*.*` |

This is a denylist over free-form text, so treat it as defence in depth rather than a guarantee:
it matches on a *key* (`password=`), so a bare positional value in a message is not recognised.
The private-IP rule is deliberately broad and will rewrite any matching dotted quad — a message
reading `MySQL 10.5.8.1 is not supported` comes back as `MySQL ***.*.*.* is not supported`.

Where the data is structured rather than free-form, prefer dropping the sensitive fields outright.
`TraceHelper::frames()` below is the worked example.

### Error Result Metadata

When an analyzer throws, `AbstractAnalyzer::analyze()` catches it and returns a `Status::Error`
result instead of letting the exception escape. Two metadata keys describe what happened:

```php
$result = $analyzer->analyze();

$result->getStatus();   // Status::Error
$result->getMessage();  // 'Analysis failed: <redacted exception message>'

$result->getMetadata();
// [
//     'exception' => 'RuntimeException',
//     'trace' => [
//         ['file' => 'app/Db.php', 'line' => 42, 'function' => 'connect', 'class' => 'App\\Db'],
//         ['file' => 'app/MyAnalyzer.php', 'line' => 18, 'function' => 'runAnalysis', 'class' => 'App\\MyAnalyzer'],
//     ],
// ]
```

`trace` is built by `TraceHelper::frames()`, which keeps exactly those four keys per frame:

- **No `args`.** PHP's `getTraceAsString()` renders every frame's arguments, truncating strings at
  15 characters — so a credential shorter than that appeared in full. This value is written to the
  JSON report and uploaded to the platform, so nothing caller-supplied may ride along.
- **No `object`.** A raw frame also carries the live receiver. `getTraceAsString()` never rendered
  it, which makes it easy to forget, but `json_encode()` would serialise its public properties.
- **Base-relative paths**, matching how `Issue` locations are reported. A frame outside the base
  path keeps its original absolute spelling.
- **At most `TraceHelper::MAX_FRAMES` (20) frames**, so the payload is bounded.

The message is passed through `MessageHelper::sanitizeErrorMessage()` with a 500-character cap.

`TraceHelper` is usable directly wherever you catch something you intend to report:

```php
<?php

use ShieldCI\AnalyzersCore\Support\TraceHelper;

try {
    $this->connect($dsn, $user, $password);
} catch (Throwable $e) {
    $frames = TraceHelper::frames($e, base_path());

    // Or keep fewer frames still:
    $shallow = TraceHelper::frames($e, base_path(), 5);
}
```

### Parsing Inline Suppressions

`InlineSuppressionParser` parses `// @shieldci-ignore` comments to determine whether a given line should suppress a specific analyzer rule.

```php
<?php

use ShieldCI\AnalyzersCore\Support\InlineSuppressionParser;

$parser = new InlineSuppressionParser();
$lines  = file('/path/to/file.php', FILE_IGNORE_NEW_LINES);

// Returns true if the line (or an adjacent suppression comment) suppresses $analyzerId
$suppressed = $parser->isLineSuppressed($lines, $lineNumber, 'sql-injection');

if (! $suppressed) {
    $issues[] = $this->createIssueWithSnippet(/* … */);
}
```

**Supported suppression styles:**

```php
// Same-line:
$query = $db->raw($input); // @shieldci-ignore sql-injection

// Previous-line:
// @shieldci-ignore sql-injection
$query = $db->raw($input);

// Suppress multiple rules:
// @shieldci-ignore sql-injection, xss
echo $userInput;

// Suppress all rules on a line:
// @shieldci-ignore
echo $trustedContent;

/**
 * @shieldci-ignore sql-injection
 */
$query = $db->raw($input);
```

## Enums

ShieldCI Analyzers Core provides four enums with rich helper methods for better developer experience.
The fourth, `ParseFailureCause`, is covered above under [Finding out what could not be parsed](#finding-out-what-could-not-be-parsed).

### Status

Represents the result status of an analyzer execution.

**Cases:**
- `Status::Passed` - Analysis completed successfully with no issues
- `Status::Failed` - Analysis found critical issues that need fixing
- `Status::Warning` - Analysis found warnings that should be reviewed
- `Status::Skipped` - Analysis was skipped (not applicable)
- `Status::Error` - Analysis encountered an error during execution

### Category

Represents the category/type of an analyzer.

**Cases:**
- `Category::Security` - Security vulnerabilities and risks (🔒)
- `Category::Performance` - Performance issues and optimizations (⚡)
- `Category::CodeQuality` - Code quality and maintainability (📊)
- `Category::BestPractices` - Best practices and conventions (✨)
- `Category::Reliability` - Reliability and stability issues (🛡️)

### Severity

Represents the severity level of an issue.

**Cases:**
- `Severity::Critical` - Critical security or stability issue requiring immediate attention
- `Severity::High` - High priority issue that should be addressed soon
- `Severity::Medium` - Medium priority issue that should be considered
- `Severity::Low` - Low priority issue or minor improvement
- `Severity::Info` - Informational message or suggestion

## Testing

```bash
# Run tests
composer test

# Run tests with coverage
composer test-coverage

# Run static analysis
composer analyse

# Format code
composer format
```

## Directory Structure

```
src/
├── Contracts/          # Interfaces
├── Abstracts/          # Abstract base classes
├── Enums/             # Enum types
├── ValueObjects/      # Immutable value objects
├── Results/           # Result classes
├── Support/           # Utility classes
└── Formatters/        # Result formatters

tests/
├── Unit/              # Unit tests
```

## Used By

- [shieldci/laravel](https://github.com/shieldci/laravel) - Free Laravel analyzer package
- [shieldci/laravel-pro](https://github.com/shieldci/laravel-pro) - Pro Laravel analyzer package

## Contributing

Contributions are welcome! Please feel free to submit a Pull Request.

## License

MIT License. See LICENSE file for details.

## Credits

Built by the ShieldCI team.
