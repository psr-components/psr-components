[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Docs](README.md) / `BoostGuidelines.php`

# `tools/src/Docs/BoostGuidelines.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/tools/src/Docs/BoostGuidelines.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Tools\Docs;
      6
      7         use FilesystemIterator;
      8         use Psr\Cache\CacheItemPoolInterface;
      9         use Psr\Clock\ClockInterface;
     10         use Psr\Container\ContainerInterface;
     11         use Psr\EventDispatcher\EventDispatcherInterface;
     12         use Psr\Http\Client\ClientInterface;
     13         use Psr\Http\Message\RequestFactoryInterface;
     14         use Psr\Http\Message\RequestInterface;
     15         use Psr\Http\Message\ResponseFactoryInterface;
     16         use Psr\Http\Message\ResponseInterface;
     17         use Psr\Http\Message\ServerRequestFactoryInterface;
     18         use Psr\Http\Message\ServerRequestInterface;
     19         use Psr\Http\Message\StreamFactoryInterface;
     20         use Psr\Http\Message\StreamInterface;
     21         use Psr\Http\Message\UploadedFileFactoryInterface;
     22         use Psr\Http\Message\UriFactoryInterface;
     23         use Psr\Http\Message\UriInterface;
     24         use Psr\Http\Server\MiddlewareInterface;
     25         use Psr\Http\Server\RequestHandlerInterface;
     26         use Psr\Link\LinkInterface;
     27         use Psr\Link\LinkProviderInterface;
     28         use Psr\Log\LoggerInterface;
     29         use Psr\SimpleCache\CacheInterface;
     30         use RecursiveDirectoryIterator;
     31         use RecursiveIteratorIterator;
     32         use SplFileInfo;
     33
     34         final readonly class BoostGuidelines
     35         {
     36             public const string PATH = 'resources/boost/guidelines/core.blade.php';
     37
     38             private const array SECTIONS = ['Quickstart', 'Usage', 'Testing'];
     39
     40             private const array INTERFACES = [
     41                 'psr/cache-implementation' => [CacheItemPoolInterface::class],
     42                 'psr/clock-implementation' => [ClockInterface::class],
     43                 'psr/container-implementation' => [ContainerInterface::class],
     44                 'psr/event-dispatcher-implementation' => [EventDispatcherInterface::class],
     45                 'psr/http-client-implementation' => [ClientInterface::class],
     46                 'psr/http-factory-implementation' => [RequestFactoryInterface::class, ResponseFactoryInterface::class, ServerRequestFactoryInterface::class, StreamFactoryInterface::class, UploadedFileFactoryInterface::class, UriFactoryInterface::class],
     47                 'psr/http-message-implementation' => [RequestInterface::class, ResponseInterface::class, ServerRequestInterface::class, StreamInterface::class, UriInterface::class],
     48                 'psr/http-server-handler-implementation' => [RequestHandlerInterface::class],
     49                 'psr/http-server-middleware-implementation' => [MiddlewareInterface::class],
     50                 'psr/link-implementation' => [LinkInterface::class, LinkProviderInterface::class],
     51                 'psr/log-implementation' => [LoggerInterface::class],
     52                 'psr/simple-cache-implementation' => [CacheInterface::class],
     53             ];
     54
+    55     5x      public function __construct(public string $root) {}
     56
     57             /**
     58              * @return array<string, string>
     59              */
+    60     5x      public function files(): array
     61             {
+    62     5x          $files = [];
+    63     5x          $sources = glob($this->root . '/packages/*/src', GLOB_ONLYDIR);
     64
+    65     5x          foreach (false === $sources ? [] : $sources as $source) {
+    66     4x              $package = basename(dirname($source));
     67
+    68     4x              if (is_file("{$this->root}/packages/{$package}/README.md")) {
+    69     4x                  $files["packages/{$package}/" . self::PATH] = $this->guideline($package);
     70                     }
     71                 }
     72
+    73     5x          ksort($files);
     74
+    75     5x          return $files;
     76             }
     77
+    78     4x      private function guideline(string $package): string
     79             {
+    80     4x          $readme = (string) file_get_contents("{$this->root}/packages/{$package}/README.md");
+    81     4x          $blocks = ["## psr-components/{$package}", self::pitch($readme), self::snippets(LlmsTxt::demote("packages/{$package}/", self::sections($readme), 1))];
+    82     4x          $practices = $this->practices($package);
     83
+    84     4x          if ([] !== $practices) {
+    85     3x              $blocks[] = "### Best practices\n\n" . implode("\n", $practices);
     86                 }
     87
+    88     4x          return "@verbatim\n" . implode("\n\n", $blocks) . "\n@endverbatim\n";
     89             }
     90
+    91     4x      private static function pitch(string $readme): string
     92             {
+    93     4x          $paragraph = [];
     94
+    95     4x          foreach (array_slice(explode("\n", $readme), 1) as $line) {
+    96     4x              if ('' === trim($line) && [] !== $paragraph) {
+    97     4x                  break;
     98                     }
     99
+   100     4x              $paragraph[] = trim($line);
    101                 }
    102
+   103     4x          $sentences = preg_split('/(?<=[.!?])\s+/', trim(implode(' ', $paragraph)));
+   104     4x          $kept = array_filter(false === $sentences ? [] : $sentences, static fn(string $sentence): bool => 1 !== preg_match('/\]\([^)]*benchmarks/', $sentence));
    105
+   106     4x          return (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', implode(' ', $kept));
    107             }
    108
+   109     4x      private static function sections(string $readme): string
    110             {
+   111     4x          $outside = Markdown::lines($readme);
+   112     4x          $section = null;
+   113     4x          $kept = [];
    114
+   115     4x          foreach (explode("\n", $readme) as $index => $line) {
+   116     4x              if (isset($outside[$index + 1]) && 1 === preg_match('/^## (.+)$/', $line, $heading)) {
+   117     4x                  $section = in_array($heading[1], self::SECTIONS, true) ? $heading[1] : null;
+   118     4x              } elseif (isset($outside[$index + 1]) && '---' === $line) {
+   119     4x                  $section = null;
    120                     }
    121
+   122     4x              if (null !== $section) {
+   123     4x                  $kept[] = $line;
    124                     }
    125                 }
    126
+   127     4x          return rtrim(implode("\n", $kept));
    128             }
    129
+   130     4x      private static function snippets(string $markdown): string
    131             {
+   132     4x          $lines = [];
+   133     4x          $heading = '';
+   134     4x          $code = null;
    135
+   136     4x          foreach (explode("\n", $markdown) as $line) {
+   137     4x              if (null !== $code) {
+   138     4x                  if ('```' !== $line) {
+   139     4x                      $code[] = $line;
    140
+   141     4x                      continue;
    142                         }
    143
+   144     4x                  if ('<?php' === ($code[0] ?? null)) {
+   145     3x                      $code = array_slice($code, '' === ($code[1] ?? null) ? 2 : 1);
    146                         }
    147
+   148     4x                  $name = 'Testing' === $heading && 1 === preg_match('/\bnew (Fake\w+)/', implode("\n", $code), $fake) ? "Testing with {$fake[1]}" : $heading;
+   149     4x                  array_push($lines, "<code-snippet name=\"{$name}\" lang=\"php\">", ...$code);
+   150     4x                  $lines[] = '</code-snippet>';
+   151     4x                  $code = null;
    152
+   153     4x                  continue;
    154                     }
    155
+   156     4x              if ('```php' === $line) {
+   157     4x                  $code = [];
    158
+   159     4x                  continue;
    160                     }
    161
+   162     4x              if (1 === preg_match('/^#{3,6} (.+)$/', $line, $matches)) {
+   163     4x                  $heading = $matches[1];
    164                     }
    165
+   166     4x              $lines[] = $line;
    167                 }
    168
+   169     4x          return implode("\n", $lines);
    170             }
    171
    172             /**
    173              * @return list<string>
    174              */
+   175     4x      private function practices(string $package): array
    176             {
+   177     4x          $directory = "{$this->root}/packages/{$package}";
+   178     4x          $manifest = (array) json_decode((string) file_get_contents("{$directory}/composer.json"), true);
+   179     4x          $provide = is_array($manifest['provide'] ?? null) ? $manifest['provide'] : [];
+   180     4x          $autoload = is_array($manifest['autoload'] ?? null) ? $manifest['autoload'] : [];
+   181     4x          $namespace = (string) array_key_first(is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : []);
+   182     4x          $interfaces = array_map(static fn(string $interface): string => "`{$interface}`", array_merge(...array_values(array_intersect_key(self::INTERFACES, $provide))));
+   183     4x          $practices = [];
    184
+   185     4x          if ([] !== $interfaces && 1 === preg_match('/^PSR-\d+/', is_string($manifest['description'] ?? null) ? $manifest['description'] : '', $psr)) {
+   186     3x              $last = array_pop($interfaces);
+   187     3x              $practices[] = '- Type your code against ' . ([] === $interfaces ? '' : implode(', ', $interfaces) . ' and ') . "{$last} rather than psr-components classes, so any {$psr[0]} implementation can replace this one.";
    188                 }
    189
+   190     4x          $fakes = glob("{$directory}/src/Testing/Fake*.php");
    191
+   192     4x          foreach (false === $fakes ? [] : $fakes as $fake) {
+   193     3x              $practices[] = "- In tests, use `{$namespace}Testing\\" . basename($fake, '.php') . '` instead of a mock, and check what your code did with its `assert*()` methods.';
    194                 }
    195
+   196     4x          if (self::discards("{$directory}/src")) {
+   197     3x              $practices[] = '- Methods marked `#[\\NoDiscard]` return a new instance and leave the original unchanged, so always use their return value.';
    198                 }
    199
+   200     4x          if (is_dir("{$directory}/src/Exceptions")) {
+   201     3x              $practices[] = "- Catch the specific exceptions in `{$namespace}Exceptions`; each message says what went wrong and what to do next.";
    202                 }
    203
+   204     4x          return $practices;
    205             }
    206
+   207     4x      private static function discards(string $source): bool
    208             {
    209                 /** @var iterable<SplFileInfo> $files */
+   210     4x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    211
+   212     4x          foreach ($files as $file) {
+   213     4x              if (str_contains((string) file_get_contents($file->getPathname()), '#[NoDiscard]')) {
+   214     3x                  return true;
    215                     }
    216                 }
    217
+   218     2x          return false;
    219             }
    220         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
