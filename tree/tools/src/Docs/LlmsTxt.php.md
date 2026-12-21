[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Docs](README.md) / `LlmsTxt.php`

# `tools/src/Docs/LlmsTxt.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/tools/src/Docs/LlmsTxt.php) at `dafbbc2`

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
      7         final readonly class LlmsTxt
      8         {
      9             private const string RAW = 'https://raw.githubusercontent.com/psr-components/psr-components/main/';
     10
     11             private const string BLOB = 'https://github.com/psr-components/psr-components/blob/main/';
     12
+    13    10x      public function __construct(public string $root) {}
     14
+    15     6x      public function index(): string
     16             {
+    17     6x          $paragraphs = $this->paragraphs();
+    18     6x          $packages = [];
     19
+    20     6x          foreach ($this->packages() as $package) {
+    21     6x              $packages[] = self::entry("psr-components/{$package}", "packages/{$package}/README.md", $this->description($package));
     22
+    23     6x              foreach ($this->docs($package) as $path) {
+    24     2x                  $markdown = (string) file_get_contents("{$this->root}/{$path}");
+    25     2x                  $packages[] = self::entry(
+    26     2x                      "psr-components/{$package}: " . (Markdown::headings($markdown, 1)[0] ?? basename($path, '.md')),
+    27     2x                      $path,
+    28     2x                      (string) preg_replace('/\s*\n\s*/', ' ', self::intro($markdown)[0] ?? ''),
+    29     2x                  );
     30                     }
     31                 }
     32
+    33     6x          return $this->header() . "\n" . ($paragraphs[1] ?? '') . "\n\n## Packages\n\n" . implode("\n", $packages) . "\n\n## Optional\n\n"
+    34     6x              . '- [Benchmarks](' . self::RAW . "docs/benchmarks.md): How each package's speed compares with the most widely used implementations of its PSR, and which comparisons CI gates.\n"
+    35     6x              . '- [Contributing](' . self::RAW . "CONTRIBUTING.md): How to set up the monorepo, the rules every package follows, and how releases work.\n"
+    36     6x              . '- [Changelog](' . self::RAW . "CHANGELOG.md): Every release of every package, newest first.\n";
     37             }
     38
+    39     6x      public function full(): string
     40             {
+    41     6x          $sections = [];
     42
+    43     6x          foreach ($this->packages() as $package) {
+    44     6x              $sections[] = self::demote("packages/{$package}/", (string) file_get_contents("{$this->root}/packages/{$package}/README.md"), 1);
     45
+    46     6x              foreach ($this->docs($package) as $path) {
+    47     2x                  $sections[] = self::demote(dirname($path) . '/', (string) file_get_contents("{$this->root}/{$path}"), 2);
     48                     }
     49
+    50     6x              $reference = is_dir("{$this->root}/packages/{$package}/src") ? ApiReference::of("{$this->root}/packages/{$package}/src") : '';
     51
+    52     6x              if ('' !== $reference) {
+    53     4x                  $sections[] = "### API reference\n\nGenerated from `src/`: every public type outside `Internal` namespaces, with its public constants, enum cases, properties and method signatures.\n\n{$reference}";
     54                     }
     55                 }
     56
+    57     6x          return $this->header() . "\n" . implode("\n\n", $sections) . "\n";
     58             }
     59
+    60     6x      private static function entry(string $title, string $path, string $description): string
     61             {
+    62     6x          return "- [{$title}](" . self::RAW . "{$path})" . ('' === $description ? '' : ": {$description}");
     63             }
     64
     65             /**
     66              * @return list<string>
     67              */
+    68    10x      private function docs(string $package): array
     69             {
+    70    10x          $paths = glob("{$this->root}/packages/{$package}/docs/*.md");
+    71    10x          $paths = array_map(fn(string $path): string => substr($path, strlen($this->root) + 1), false === $paths ? [] : $paths);
+    72    10x          sort($paths);
     73
+    74    10x          return $paths;
     75             }
     76
+    77    10x      private function header(): string
     78             {
+    79    10x          $summary = (string) preg_replace('/\s*\n\s*/', ' ', $this->paragraphs()[0] ?? '');
     80
+    81    10x          return "# psr-components\n\n> " . str_replace('**', '', $summary) . "\n";
     82             }
     83
     84             /**
     85              * @return list<string>
     86              */
+    87    10x      private function paragraphs(): array
     88             {
+    89    10x          return self::intro((string) file_get_contents($this->root . '/README.md'));
     90             }
     91
     92             /**
     93              * @return list<string>
     94              */
+    95    10x      private static function intro(string $markdown): array
     96             {
+    97    10x          $intro = [];
     98
+    99    10x          foreach (Markdown::lines($markdown) as $line) {
+   100    10x              if (1 === preg_match('/^ {0,3}#{1,6}[ \t]/', $line)) {
+   101    10x                  if ([] !== $intro) {
+   102    10x                      break;
    103                         }
    104
+   105    10x                  $intro[] = '';
    106
+   107    10x                  continue;
    108                     }
    109
+   110    10x              if ([] !== $intro) {
+   111    10x                  $intro[] = $line;
    112                     }
    113                 }
    114
+   115    10x          $blocks = preg_split('/\n[ \t]*\n/', implode("\n", $intro));
    116
+   117    10x          return array_values(array_filter(
+   118    10x              array_map(trim(...), false === $blocks ? [] : $blocks),
+   119    10x              static fn(string $block): bool => '' !== trim((string) preg_replace('/\[!\[[^\]]*\]\([^)]*\)\]\([^)]*\)|!\[[^\]]*\]\([^)]*\)/', '', $block)),
+   120    10x          ));
    121             }
    122
    123             /**
    124              * @return list<string>
    125              */
+   126    10x      private function packages(): array
    127             {
+   128    10x          $readmes = glob($this->root . '/packages/*/README.md');
+   129    10x          $packages = array_map(static fn(string $path): string => basename(dirname($path)), false === $readmes ? [] : $readmes);
+   130    10x          sort($packages);
    131
+   132    10x          return $packages;
    133             }
    134
+   135     6x      private function description(string $package): string
    136             {
+   137     6x          $manifest = (array) json_decode((string) file_get_contents("{$this->root}/packages/{$package}/composer.json"), true);
    138
+   139     6x          return isset($manifest['description']) && is_string($manifest['description']) ? $manifest['description'] : '';
    140             }
    141
+   142    10x      public static function demote(string $base, string $markdown, int $levels): string
    143             {
+   144    10x          $lines = explode("\n", $markdown);
    145
+   146    10x          foreach (Markdown::lines($markdown) as $number => $line) {
+   147    10x              $line = (string) preg_replace_callback(
+   148    10x                  '/^( {0,3})(#{1,6})(?=[ \t]|$)/',
+   149    10x                  static fn(array $matches): string => $matches[1] . str_repeat('#', min(6, strlen($matches[2]) + $levels)),
+   150    10x                  $line,
+   151    10x              );
    152
+   153    10x              if (1 === preg_match('/^( {0,3}\[(?!\^)[^\]]+\]:\s*)(<[^>]*>|\S+)(.*)$/', $line, $definition)) {
+   154     1x                  $lines[$number - 1] = $definition[1] . self::absolute($base, $definition[2]) . $definition[3];
    155
+   156     1x                  continue;
    157                     }
    158
+   159    10x              $lines[$number - 1] = (string) preg_replace_callback(
+   160    10x                  '/(`+).*?\1|(\]\(\s*)(<[^>]*>|(?:[^\s()]|\([^\s()]*\))+)/',
+   161    10x                  static fn(array $matches): string => isset($matches[3]) ? $matches[2] . self::absolute($base, $matches[3]) : $matches[0],
+   162    10x                  $line,
+   163    10x              );
    164                 }
    165
+   166    10x          return rtrim(implode("\n", $lines));
    167             }
    168
+   169    10x      private static function absolute(string $base, string $target): string
    170             {
+   171    10x          $bare = trim($target, '<>');
    172
+   173    10x          if (str_starts_with($bare, '#') || 1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $bare)) {
+   174    10x              return $target;
    175                 }
    176
+   177    10x          $segments = [];
    178
+   179    10x          foreach (explode('/', $base . $bare) as $segment) {
+   180    10x              if ('..' === $segment) {
+   181     1x                  array_pop($segments);
+   182    10x              } elseif ('.' !== $segment) {
+   183    10x                  $segments[] = $segment;
    184                     }
    185                 }
    186
+   187    10x          return self::BLOB . implode('/', $segments);
    188             }
    189         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
