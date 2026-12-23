[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Ngtcp2](README.md) / `Vendor.php`

# `tools/src/Ngtcp2/Vendor.php`

**100.0%** of lines covered: 79 of 79.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/tools/src/Ngtcp2/Vendor.php) at `bc864b6`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-23 | added | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Tools\Ngtcp2;
      6
      7         use FilesystemIterator;
      8         use Generator;
      9         use InvalidArgumentException;
     10         use RecursiveDirectoryIterator;
     11         use RecursiveIteratorIterator;
     12         use RuntimeException;
     13         use SplFileInfo;
     14
     15         final readonly class Vendor
     16         {
     17             private const array REQUIRED = ['lib/includes/ngtcp2', 'crypto/includes', 'crypto/shared.c', 'crypto/shared.h', 'crypto/ossl/ossl.c', 'COPYING'];
     18
     19             private const string VERSION_HEADER = 'lib/includes/ngtcp2/version.h';
     20
+    21    14x      public static function install(string $source, string $target, string $version, string $sha256): void
     22             {
+    23    14x          if (preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $parts) !== 1) {
+    24     1x              throw new InvalidArgumentException(\sprintf('The version "%s" is not major.minor.patch. Pass a release such as 1.27.0.', $version));
     25                 }
     26
+    27    14x          if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
+    28     1x              throw new InvalidArgumentException('The SHA-256 must be 64 lowercase hexadecimal characters. Pass the hash of the release tarball.');
     29                 }
     30
+    31    13x          foreach (self::REQUIRED as $path) {
+    32    13x              if (!file_exists($source . '/' . $path)) {
+    33     5x                  throw new RuntimeException(\sprintf('The release tree %s has no %s. Pass the extracted ngtcp2 release directory.', $source, $path));
     34                     }
     35
+    36    12x              self::contain($source, $path);
     37                 }
     38
+    39     7x          $template = $source . '/' . self::VERSION_HEADER . '.in';
+    40     7x          $hasHeader = is_file($source . '/' . self::VERSION_HEADER);
     41
+    42     7x          if (!$hasHeader && !is_file($template)) {
+    43     1x              throw new RuntimeException(\sprintf('The release tree %s has no %s or %s.in. Pass the extracted ngtcp2 release directory.', $source, self::VERSION_HEADER, self::VERSION_HEADER));
     44                 }
     45
+    46     6x          if (!$hasHeader) {
+    47     5x              self::contain($source, self::VERSION_HEADER . '.in');
     48                 }
     49
+    50     5x          $files = [];
     51
+    52     5x          foreach (self::files($source) as $path) {
+    53     5x              if (self::wanted($path)) {
+    54     5x                  self::contain($source, $path);
+    55     5x                  $files[$path] = true;
     56                     }
     57                 }
     58
+    59     4x          $staging = $target . '.new';
+    60     4x          $previous = $target . '.old';
+    61     4x          self::remove($staging);
+    62     4x          self::remove($previous);
     63
+    64     4x          foreach (array_keys($files) as $path) {
+    65     4x              self::write($staging . '/' . $path, (string) file_get_contents($source . '/' . $path));
     66                 }
     67
+    68     4x          if (!isset($files[self::VERSION_HEADER])) {
+    69     3x              self::write($staging . '/' . self::VERSION_HEADER, strtr((string) file_get_contents($template), [
+    70     3x                  '@PACKAGE_VERSION@' => $version,
+    71     3x                  '@PACKAGE_VERSION_NUM@' => \sprintf('0x%02x%02x%02x', $parts[1], $parts[2], $parts[3]),
+    72     3x              ]));
     73                 }
     74
+    75     4x          $sources = [];
     76
+    77     4x          foreach (self::files($staging) as $path) {
+    78     4x              if (str_ends_with($path, '.c')) {
+    79     4x                  $sources[] = 'vendor/ngtcp2/' . $path;
     80                     }
     81                 }
     82
+    83     4x          sort($sources);
+    84     4x          self::write($staging . '/VERSION', $version . "\nsha256:" . $sha256 . "\n");
+    85     4x          self::write($staging . '/SOURCES', implode("\n", $sources) . "\n");
     86
+    87     4x          if (is_dir($target)) {
+    88     1x              rename($target, $previous);
     89                 }
+    90     4x          rename($staging, $target);
+    91     4x          self::remove($previous);
     92             }
     93
     94             /** @return array{version: string, sha256: string}|null */
+    95     5x      public static function recorded(string $target): ?array
     96             {
+    97     5x          $lines = is_file($target . '/VERSION') ? explode("\n", (string) file_get_contents($target . '/VERSION')) : [];
     98
+    99     5x          if (preg_match('/^\d+\.\d+\.\d+$/', $lines[0] ?? '') !== 1 || preg_match('/^sha256:([0-9a-f]{64})$/', $lines[1] ?? '', $hash) !== 1) {
+   100     5x              return null;
    101                 }
    102
+   103     1x          return ['version' => $lines[0], 'sha256' => $hash[1]];
    104             }
    105
    106             /** @param array{version: string, sha256: string}|null $recorded */
+   107     3x      public static function mismatch(string $version, string $sha256, ?string $expected, ?array $recorded): ?string
    108             {
+   109     3x          if ($expected !== null && $expected !== $sha256) {
+   110     1x              return \sprintf('The ngtcp2 %s archive hashes to sha256:%s but sha256:%s was expected. Nothing was vendored. Find out where the expected hash came from before trying again.', $version, $sha256, $expected);
    111                 }
    112
+   113     2x          if ($recorded !== null && $recorded['version'] === $version && $recorded['sha256'] !== $sha256) {
+   114     1x              return \sprintf('The ngtcp2 %s archive now hashes to sha256:%s but sha256:%s is recorded in VERSION. A release asset was replaced. Nothing was vendored; investigate before updating.', $version, $sha256, $recorded['sha256']);
    115                 }
    116
+   117     1x          return null;
    118             }
    119
+   120    12x      private static function contain(string $source, string $path): void
    121             {
+   122    12x          $current = $source;
+   123    12x          $relative = '';
+   124    12x          $link = null;
    125
+   126    12x          foreach (explode('/', $path) as $part) {
+   127    12x              $current .= '/' . $part;
+   128    12x              $relative .= ($relative === '' ? '' : '/') . $part;
+   129    12x              $link ??= is_link($current) ? $relative : null;
    130                 }
    131
+   132    12x          $root = realpath($source);
+   133    12x          $real = realpath($source . '/' . $path);
    134
+   135    12x          if ($link !== null || $root === false || $real === false || !str_starts_with($real, $root . '/')) {
+   136     3x              throw new RuntimeException(\sprintf('The release tree %s reads %s through a symbolic link or outside itself. Nothing is read through links; pass a release tree without them.', $source, $link ?? $path));
    137                 }
    138             }
    139
+   140     5x      private static function wanted(string $path): bool
    141             {
    142                 return match (true) {
+   143     5x              str_starts_with($path, 'lib/') => preg_match('/\.[ch]$/', $path) === 1,
+   144     5x              str_starts_with($path, 'crypto/includes/') => str_ends_with($path, '.h'),
+   145     5x              default => \in_array($path, ['COPYING', 'crypto/shared.c', 'crypto/shared.h', 'crypto/ossl/ossl.c'], true),
    146                 };
    147             }
    148
    149             /** @return list<string> */
+   150     5x      private static function files(string $root): array
    151             {
+   152     5x          $files = [];
+   153     5x          foreach (self::walk($root, RecursiveIteratorIterator::LEAVES_ONLY) as $item) {
+   154     5x              $files[] = substr($item->getPathname(), \strlen($root) + 1);
    155                 }
    156
+   157     5x          return $files;
    158             }
    159
    160             /**
    161              * @param 0|1|2 $mode
    162              *
    163              * @return Generator<int, SplFileInfo>
    164              */
+   165     5x      private static function walk(string $root, int $mode): Generator
    166             {
+   167     5x          foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), $mode) as $item) {
+   168     5x              if ($item instanceof SplFileInfo) {
+   169     5x                  yield $item;
    170                     }
    171                 }
    172             }
    173
+   174     4x      private static function write(string $path, string $content): void
    175             {
+   176     4x          if (!is_dir(\dirname($path))) {
+   177     4x              mkdir(\dirname($path), 0o755, true);
    178                 }
+   179     4x          file_put_contents($path, $content);
    180             }
    181
+   182     4x      private static function remove(string $directory): void
    183             {
+   184     4x          if (!is_dir($directory)) {
+   185     4x              return;
    186                 }
    187
+   188     2x          foreach (self::walk($directory, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
+   189     2x              $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    190                 }
    191
+   192     2x          rmdir($directory);
    193             }
    194         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
