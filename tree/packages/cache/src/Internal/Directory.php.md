[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `Directory.php`

# `packages/cache/src/Internal/Directory.php`

**100.0%** of lines covered: 39 of 39.

[View on GitHub](https://github.com/psr-components/psr-components/blob/d2f0bda566c09fb0f125d1bb2d480a216a6ca0da/packages/cache/src/Internal/Directory.php) at `d2f0bda`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Cache\Internal;
      6
      7         use PsrComponents\Cache\Exceptions\DirectoryNotWritable;
      8         use PsrComponents\Cache\Exceptions\PosixUnavailable;
      9         use PsrComponents\Cache\Exceptions\UnsafeDirectory;
     10         use PsrComponents\Cache\Exceptions\UnsupportedPlatform;
     11
     12         /**
     13          * @internal
     14          */
     15         final class Directory
     16         {
     17             /**
     18              * @throws DirectoryNotWritable
     19              * @throws PosixUnavailable
     20              * @throws UnsafeDirectory
     21              * @throws UnsupportedPlatform
     22              */
+    23   467x      public static function prepare(?string $directory, bool $trustGroup, string $os = PHP_OS_FAMILY, ?int $uid = null, bool $posix = true): string
     24             {
+    25   467x          if ($os === 'Windows') {
+    26     1x              throw new UnsupportedPlatform($os);
     27                 }
     28
+    29   466x          $posix = $posix && extension_loaded('posix');
     30
+    31   466x          if ($trustGroup && !$posix) {
+    32     1x              throw new PosixUnavailable();
     33                 }
     34
+    35   465x          $uid ??= self::uid($posix);
+    36   465x          $path = $directory ?? sys_get_temp_dir() . '/psr-components-cache-' . $uid;
     37
+    38   465x          if (!self::create($path)) {
+    39     1x              throw new DirectoryNotWritable($path);
     40                 }
     41
+    42   464x          $real = $directory === null ? $path : realpath($path);
+    43   464x          $stat = is_string($real) ? ($directory === null ? lstat($real) : stat($real)) : false;
     44
+    45   464x          if ($stat !== false && ($stat['mode'] & 0o170000) === 0o120000) {
+    46     1x              throw new UnsafeDirectory($path, 'is a symbolic link');
     47                 }
     48
+    49   463x          if (!is_string($real) || $stat === false || ($stat['mode'] & 0o170000) !== 0o040000) {
+    50     1x              throw new UnsafeDirectory($path, 'is not a directory');
     51                 }
     52
+    53   462x          if (($stat['mode'] & 0o002) !== 0) {
+    54     2x              throw new UnsafeDirectory($real, 'can be written by every user');
     55                 }
     56
+    57   460x          $ours = $trustGroup && $directory !== null && in_array($stat['gid'], [posix_getegid(), ...self::groups()], true);
     58
+    59   460x          if ($stat['uid'] !== $uid && !$ours) {
+    60     2x              throw new UnsafeDirectory($real, 'belongs to another user');
     61                 }
     62
+    63   458x          if (($stat['mode'] & 0o020) !== 0 && !$ours) {
+    64     1x              throw new UnsafeDirectory($real, 'can be written by its group');
     65                 }
     66
+    67   458x          if (!is_writable($real)) {
+    68     1x              throw new DirectoryNotWritable($real);
     69                 }
     70
+    71   457x          return $real;
     72             }
     73
+    74   462x      public static function uid(bool $posix = true): int
     75             {
+    76   462x          if ($posix && function_exists('posix_geteuid')) {
+    77   461x              return posix_geteuid();
     78                 }
     79
+    80     1x          $file = tempnam(sys_get_temp_dir(), 'psrc');
+    81     1x          $owner = is_string($file) ? fileowner($file) : false;
+    82     1x          if (is_string($file)) {
+    83     1x              unlink($file);
     84                 }
     85
+    86     1x          return is_int($owner) ? $owner : -1;
     87             }
     88
     89             /**
     90              * @return list<int>
     91              */
+    92     3x      private static function groups(): array
     93             {
+    94     3x          $groups = posix_getgroups();
     95
+    96     3x          return is_array($groups) ? $groups : [];
     97             }
     98
+    99   465x      private static function create(string $path): bool
    100             {
+   101   465x          if (file_exists($path) || is_link($path)) {
+   102   460x              return true;
    103                 }
    104
+   105     5x          set_error_handler(static fn(): bool => true);
    106
    107                 try {
+   108     5x              return mkdir($path, 0o700, true) && chmod($path, 0o700) || is_dir($path);
    109                 } finally {
+   110     5x              restore_error_handler();
    111                 }
    112             }
    113         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
