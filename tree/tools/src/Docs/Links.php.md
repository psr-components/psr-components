[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Docs](README.md) / `Links.php`

# `tools/src/Docs/Links.php`

**100.0%** of lines covered: 58 of 58.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/tools/src/Docs/Links.php) at `dafbbc2`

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
      7         final readonly class Links
      8         {
      9             private const string REPOSITORY = 'https://github.com/psr-components/psr-components/blob/main/';
     10
+    11    11x      public function __construct(public string $root) {}
     12
     13             /**
     14              * @return list<string>
     15              */
+    16     9x      public function files(): array
     17             {
+    18     9x          $files = [];
     19
+    20     9x          foreach (['README.md', 'AGENTS.md', 'CONTRIBUTING.md', 'CHANGELOG.md', 'VERSIONING.md', 'SECURITY.md', 'UPGRADE.md'] as $path) {
+    21     9x              if (is_file($this->root . '/' . $path)) {
+    22     6x                  $files[] = $path;
     23                     }
     24                 }
     25
+    26     9x          foreach (['docs/*.md', 'packages/*/README.md', 'packages/*/docs/*.md'] as $pattern) {
+    27     9x              $paths = glob($this->root . '/' . $pattern);
     28
+    29     9x              foreach (false === $paths ? [] : $paths as $path) {
+    30     6x                  $files[] = substr($path, strlen($this->root) + 1);
     31                     }
     32                 }
     33
+    34     9x          sort($files);
     35
+    36     9x          return $files;
     37             }
     38
     39             /**
     40              * @return list<Link>
     41              */
+    42    10x      public function in(string $file): array
     43             {
+    44    10x          $links = [];
     45
+    46    10x          foreach (Markdown::lines((string) file_get_contents($this->root . '/' . $file)) as $number => $line) {
+    47    10x              $line = (string) preg_replace('/(`+).*?\1/', '', $line);
+    48    10x              $targets = [];
     49
+    50    10x              if (1 === preg_match('/^ {0,3}\[[^\]]+\]:/', $line)) {
+    51     4x                  if (1 === preg_match('/^ {0,3}\[(?!\^)[^\]]+\]:\s*(<[^>]*>|\S+)/', $line, $definition)) {
+    52     3x                      $targets[] = $definition[1];
     53                         }
     54                     } else {
+    55    10x                  preg_match_all('/\]\(\s*(<[^>]*>|(?:[^\s()]|\([^\s()]*\))+)(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)/', $line, $matches);
+    56    10x                  $targets = $matches[1];
     57                     }
     58
+    59    10x              foreach ($targets as $target) {
+    60     8x                  $target = trim($target, '<>');
     61
+    62     8x                  if (!str_starts_with($target, 'mailto:')) {
+    63     8x                      $links[] = new Link($file, $number, $target);
     64                         }
     65                     }
     66                 }
     67
+    68    10x          return $links;
     69             }
     70
     71             /**
     72              * @return list<string>
     73              */
+    74     8x      public function check(): array
     75             {
+    76     8x          $problems = [];
     77
+    78     8x          foreach ($this->files() as $file) {
+    79     8x              foreach ($this->in($file) as $link) {
+    80     6x                  $problem = $this->problem($link);
     81
+    82     6x                  if (null !== $problem) {
+    83     5x                      $problems[] = "{$link->file}:{$link->line}: {$problem}";
     84                         }
     85                     }
     86                 }
     87
+    88     8x          return $problems;
     89             }
     90
+    91     6x      private function problem(Link $link): ?string
     92             {
+    93     6x          if (1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $link->target)) {
+    94     3x              return null;
     95                 }
     96
+    97     6x          $parts = explode('#', $link->target, 2);
+    98     6x          $fragment = $parts[1] ?? '';
+    99     6x          $resolved = '' === $parts[0] ? $link->file : self::resolve(dirname($link->file), rawurldecode($parts[0]));
    100
+   101     6x          if (null === $resolved) {
+   102     2x              return "\"{$link->target}\" does not exist.";
    103                 }
    104
+   105     5x          if (1 === preg_match('#^packages/[^/]+/#', $link->file, $package) && !str_starts_with($resolved . '/', $package[0])) {
+   106     3x              $suggestion = self::REPOSITORY . $resolved . ('' === $fragment ? '' : "#{$fragment}");
    107
+   108     3x              return "\"{$link->target}\" leaves the package, so it breaks in the split repository. Use {$suggestion} instead.";
    109                 }
    110
+   111     4x          if (!file_exists($this->root . '/' . $resolved)) {
+   112     2x              return "\"{$link->target}\" does not exist.";
    113                 }
    114
+   115     3x          if ('' !== $fragment && str_ends_with($resolved, '.md') && !in_array($fragment, Anchors::of((string) file_get_contents($this->root . '/' . $resolved)), true)) {
+   116     1x              return "\"{$link->target}\" has no heading with that anchor.";
    117                 }
    118
+   119     3x          return null;
    120             }
    121
+   122     6x      private static function resolve(string $directory, string $path): ?string
    123             {
+   124     6x          $segments = [];
    125
+   126     6x          foreach (explode('/', ('.' === $directory ? '' : $directory . '/') . $path) as $segment) {
+   127     6x              if ('' === $segment || '.' === $segment) {
+   128     1x                  continue;
    129                     }
    130
+   131     6x              if ('..' === $segment) {
+   132     5x                  if ([] === $segments) {
+   133     2x                      return null;
    134                         }
    135
+   136     4x                  array_pop($segments);
    137
+   138     4x                  continue;
    139                     }
    140
+   141     6x              $segments[] = $segment;
    142                 }
    143
+   144     5x          return implode('/', $segments);
    145             }
    146         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
