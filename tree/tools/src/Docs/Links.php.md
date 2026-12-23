[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Docs](README.md) / `Links.php`

# `tools/src/Docs/Links.php`

**100.0%** of lines covered: 58 of 58.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/tools/src/Docs/Links.php) at `bc864b6`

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
+    11    12x      public function __construct(public string $root) {}
     12
     13             /**
     14              * @return list<string>
     15              */
+    16    10x      public function files(): array
     17             {
+    18    10x          $files = [];
     19
+    20    10x          foreach (['README.md', 'AGENTS.md', 'CONTRIBUTING.md', 'CHANGELOG.md', 'VERSIONING.md', 'SECURITY.md', 'UPGRADE.md'] as $path) {
+    21    10x              if (is_file($this->root . '/' . $path)) {
+    22     7x                  $files[] = $path;
     23                     }
     24                 }
     25
+    26    10x          foreach (['docs/*.md', 'extensions/*/README.md', 'packages/*/README.md', 'packages/*/docs/*.md'] as $pattern) {
+    27    10x              $paths = glob($this->root . '/' . $pattern);
     28
+    29    10x              foreach (false === $paths ? [] : $paths as $path) {
+    30     7x                  $files[] = substr($path, strlen($this->root) + 1);
     31                     }
     32                 }
     33
+    34    10x          sort($files);
     35
+    36    10x          return $files;
     37             }
     38
     39             /**
     40              * @return list<Link>
     41              */
+    42    11x      public function in(string $file): array
     43             {
+    44    11x          $links = [];
     45
+    46    11x          foreach (Markdown::lines((string) file_get_contents($this->root . '/' . $file)) as $number => $line) {
+    47    11x              $line = (string) preg_replace('/(`+).*?\1/', '', $line);
+    48    11x              $targets = [];
     49
+    50    11x              if (1 === preg_match('/^ {0,3}\[[^\]]+\]:/', $line)) {
+    51     4x                  if (1 === preg_match('/^ {0,3}\[(?!\^)[^\]]+\]:\s*(<[^>]*>|\S+)/', $line, $definition)) {
+    52     3x                      $targets[] = $definition[1];
     53                         }
     54                     } else {
+    55    11x                  preg_match_all('/\]\(\s*(<[^>]*>|(?:[^\s()]|\([^\s()]*\))+)(?:\s+(?:"[^"]*"|\'[^\']*\'))?\s*\)/', $line, $matches);
+    56    11x                  $targets = $matches[1];
     57                     }
     58
+    59    11x              foreach ($targets as $target) {
+    60     9x                  $target = trim($target, '<>');
     61
+    62     9x                  if (!str_starts_with($target, 'mailto:')) {
+    63     9x                      $links[] = new Link($file, $number, $target);
     64                         }
     65                     }
     66                 }
     67
+    68    11x          return $links;
     69             }
     70
     71             /**
     72              * @return list<string>
     73              */
+    74     9x      public function check(): array
     75             {
+    76     9x          $problems = [];
     77
+    78     9x          foreach ($this->files() as $file) {
+    79     9x              foreach ($this->in($file) as $link) {
+    80     7x                  $problem = $this->problem($link);
     81
+    82     7x                  if (null !== $problem) {
+    83     6x                      $problems[] = "{$link->file}:{$link->line}: {$problem}";
     84                         }
     85                     }
     86                 }
     87
+    88     9x          return $problems;
     89             }
     90
+    91     7x      private function problem(Link $link): ?string
     92             {
+    93     7x          if (1 === preg_match('/^[a-z][a-z0-9+.-]*:/i', $link->target)) {
+    94     3x              return null;
     95                 }
     96
+    97     7x          $parts = explode('#', $link->target, 2);
+    98     7x          $fragment = $parts[1] ?? '';
+    99     7x          $resolved = '' === $parts[0] ? $link->file : self::resolve(dirname($link->file), rawurldecode($parts[0]));
    100
+   101     7x          if (null === $resolved) {
+   102     2x              return "\"{$link->target}\" does not exist.";
    103                 }
    104
+   105     6x          if (1 === preg_match('#^(?:extensions|packages)/[^/]+/#', $link->file, $package) && !str_starts_with($resolved . '/', $package[0])) {
+   106     4x              $suggestion = self::REPOSITORY . $resolved . ('' === $fragment ? '' : "#{$fragment}");
    107
+   108     4x              return "\"{$link->target}\" leaves the package, so it breaks in the split repository. Use {$suggestion} instead.";
    109                 }
    110
+   111     5x          if (!file_exists($this->root . '/' . $resolved)) {
+   112     3x              return "\"{$link->target}\" does not exist.";
    113                 }
    114
+   115     3x          if ('' !== $fragment && str_ends_with($resolved, '.md') && !in_array($fragment, Anchors::of((string) file_get_contents($this->root . '/' . $resolved)), true)) {
+   116     1x              return "\"{$link->target}\" has no heading with that anchor.";
    117                 }
    118
+   119     3x          return null;
    120             }
    121
+   122     7x      private static function resolve(string $directory, string $path): ?string
    123             {
+   124     7x          $segments = [];
    125
+   126     7x          foreach (explode('/', ('.' === $directory ? '' : $directory . '/') . $path) as $segment) {
+   127     7x              if ('' === $segment || '.' === $segment) {
+   128     1x                  continue;
    129                     }
    130
+   131     7x              if ('..' === $segment) {
+   132     7x                  if ([] === $segments) {
+   133     2x                      return null;
    134                         }
    135
+   136     6x                  array_pop($segments);
    137
+   138     6x                  continue;
    139                     }
    140
+   141     7x              $segments[] = $segment;
    142                 }
    143
+   144     6x          return implode('/', $segments);
    145             }
    146         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
