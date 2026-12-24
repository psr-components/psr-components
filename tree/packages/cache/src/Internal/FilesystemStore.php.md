[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [cache](../../README.md) / [src](../README.md) / [Internal](README.md) / `FilesystemStore.php`

# `packages/cache/src/Internal/FilesystemStore.php`

**100.0%** of lines covered: 141 of 141.

[View on GitHub](https://github.com/psr-components/psr-components/blob/d2f0bda566c09fb0f125d1bb2d480a216a6ca0da/packages/cache/src/Internal/FilesystemStore.php) at `d2f0bda`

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
      7         use FilesystemIterator;
      8         use Override;
      9         use RecursiveDirectoryIterator;
     10         use RecursiveIteratorIterator;
     11         use SplFileInfo;
     12         use UnexpectedValueException;
     13
     14         /**
     15          * @internal
     16          * @psalm-import-type Entry from Store
     17          */
     18         final class FilesystemStore implements Store
     19         {
     20             private readonly string $root;
     21
     22             /** @var array<string, resource> */
     23             private array $locks = [];
     24
     25             private readonly int $directoryMode;
     26
     27             private readonly int $fileMode;
     28
     29             private readonly ?int $group;
     30
+    31   456x      public function __construct(private readonly string $directory, private readonly string $namespace, bool $shared = false)
     32             {
+    33   456x          $this->root = $directory . '/' . hash('xxh128', $namespace);
+    34   456x          $this->directoryMode = $shared ? 0o2770 : 0o700;
+    35   456x          $this->fileMode = $shared ? 0o660 : 0o600;
+    36   456x          $group = $shared ? filegroup($directory) : false;
+    37   456x          $this->group = is_int($group) ? $group : null;
     38             }
     39
     40             #[Override]
+    41     5x      public function scope(): string
     42             {
+    43     5x          return 'fs:' . $this->directory . ':' . $this->namespace;
     44             }
     45
     46             #[Override]
+    47   175x      public function one(string $key): array|int|null
     48             {
+    49   175x          set_error_handler(static fn(): bool => true);
     50
     51                 try {
+    52   175x              return $this->read($key);
     53                 } finally {
+    54   175x              restore_error_handler();
     55                 }
     56             }
     57
     58             #[Override]
+    59    47x      public function fetch(array $keys): array
     60             {
+    61    47x          $found = [];
+    62    47x          set_error_handler(static fn(): bool => true);
     63
     64                 try {
+    65    47x              foreach ($keys as $key) {
+    66    47x                  $value = $this->read($key);
     67
+    68    47x                  if ($value !== null) {
+    69    21x                      $found[$key] = $value;
     70                         }
     71                     }
     72                 } finally {
+    73    47x              restore_error_handler();
     74                 }
     75
+    76    47x          return $found;
     77             }
     78
     79             #[Override]
+    80   150x      public function store(array $entries, float $now): bool
     81             {
+    82   150x          $stored = true;
+    83   150x          set_error_handler(static fn(): bool => true);
     84
     85                 try {
+    86   150x              foreach ($entries as $key => $entry) {
+    87   150x                  $stored = $this->write($this->path((string) $key), FileFormat::encode($entry, (string) $key), false) && $stored;
     88                     }
     89                 } finally {
+    90   150x              restore_error_handler();
     91                 }
     92
+    93   150x          return $stored;
     94             }
     95
     96             #[Override]
+    97    30x      public function delete(array $keys): bool
     98             {
+    99    30x          $deleted = true;
+   100    30x          set_error_handler(static fn(): bool => true);
    101
    102                 try {
+   103    30x              foreach ($keys as $key) {
+   104    30x                  $path = $this->path($key);
+   105    30x                  $deleted = (unlink($path) || !is_file($path)) && $deleted;
    106                     }
    107                 } finally {
+   108    30x              restore_error_handler();
    109                 }
    110
+   111    30x          return $deleted;
    112             }
    113
    114             #[Override]
+   115    27x      public function add(string $key, int $value): bool
    116             {
+   117    27x          set_error_handler(static fn(): bool => true);
    118
    119                 try {
+   120    27x              return $this->write($this->path($key), FileFormat::counter($value), true);
    121                 } finally {
+   122    27x              restore_error_handler();
    123                 }
    124             }
    125
    126             #[Override]
+   127    20x      public function increment(string $key): ?int
    128             {
+   129    20x          set_error_handler(static fn(): bool => true);
    130
    131                 try {
+   132    20x              $handle = fopen($this->path($key), 'r+');
    133
+   134    20x              if ($handle === false) {
+   135     3x                  return null;
    136                     }
    137
+   138    18x              flock($handle, LOCK_EX);
+   139    18x              $value = FileFormat::decode((string) stream_get_contents($handle));
+   140    18x              $next = is_int($value) ? $value + 1 : null;
+   141    18x              $written = $next !== null && rewind($handle) && fwrite($handle, FileFormat::counter($next)) === 13 && fflush($handle);
+   142    18x              fclose($handle);
    143
+   144    18x              return $written ? $next : null;
    145                 } finally {
+   146    20x              restore_error_handler();
    147                 }
    148             }
    149
    150             #[Override]
+   151     9x      public function lock(string $key): bool
    152             {
+   153     9x          $path = $this->path($key) . '.lock';
+   154     9x          set_error_handler(static fn(): bool => true);
    155
    156                 try {
+   157     9x              if (!file_exists($path) && !is_link($path)) {
+   158     8x                  $this->write($path, '', true);
    159                     }
    160
+   161     9x              $handle = is_link($path) ? false : fopen($path, 'r');
    162
+   163     9x              if ($handle === false) {
+   164     2x                  return true;
    165                     }
    166
+   167     7x              if (flock($handle, LOCK_EX | LOCK_NB)) {
+   168     7x                  $this->locks[$key] = $handle;
    169
+   170     7x                  return true;
    171                     }
    172
+   173     1x              fclose($handle);
    174
+   175     1x              return false;
    176                 } finally {
+   177     9x              restore_error_handler();
    178                 }
    179             }
    180
    181             #[Override]
+   182     9x      public function unlock(string $key): void
    183             {
+   184     9x          if (isset($this->locks[$key])) {
+   185     7x              flock($this->locks[$key], LOCK_UN);
+   186     7x              fclose($this->locks[$key]);
+   187     7x              unset($this->locks[$key]);
    188                 }
    189             }
    190
    191             #[Override]
+   192   380x      public function clear(): bool
    193             {
+   194   380x          if (!is_dir($this->root)) {
+   195   283x              return true;
    196                 }
    197
+   198   100x          $trash = $this->directory . '/.trash-' . bin2hex(random_bytes(8));
+   199   100x          set_error_handler(static fn(): bool => true);
    200
    201                 try {
+   202   100x              if (!rename($this->root, $trash)) {
+   203     1x                  return !is_dir($this->root);
    204                     }
    205
+   206    99x              self::remove($trash);
    207
+   208    98x              return true;
+   209     1x          } catch (UnexpectedValueException) {
+   210     1x              return true;
    211                 } finally {
+   212   100x              restore_error_handler();
    213                 }
    214             }
    215
+   216     4x      public function prune(float $now): int
    217             {
+   218     4x          $removed = 0;
+   219     4x          set_error_handler(static fn(): bool => true);
    220
    221                 try {
+   222     4x              $trashes = glob($this->directory . '/.trash-*', GLOB_ONLYDIR);
    223
+   224     4x              foreach (is_array($trashes) ? $trashes : [] as $trash) {
+   225     2x                  self::remove($trash);
    226                     }
    227
+   228     4x              foreach (is_dir($this->root) ? self::files($this->root, RecursiveIteratorIterator::LEAVES_ONLY) : [] as $file) {
+   229     3x                  $path = $file->getPathname();
    230
+   231     3x                  if (str_ends_with($path, '.lock')) {
+   232     2x                      self::pruneLock($path);
    233
+   234     2x                      continue;
    235                         }
    236
+   237     3x                  if (str_starts_with($file->getFilename(), '.tmp-')) {
+   238     1x                      if ($file->getMTime() < time() - 60) {
+   239     1x                          unlink($path);
    240                             }
    241
+   242     1x                      continue;
    243                         }
    244
+   245     3x                  $expiry = FileFormat::expiry((string) file_get_contents($path, false, null, 0, 13));
    246
+   247     3x                  if ($expiry !== null && $expiry <= $now && unlink($path)) {
+   248     1x                      ++$removed;
    249                         }
    250                     }
+   251     1x          } catch (UnexpectedValueException) {
+   252     1x              return $removed;
    253                 } finally {
+   254     4x              restore_error_handler();
    255                 }
    256
+   257     3x          return $removed;
    258             }
    259
    260             /**
    261              * @return Entry|int|null
    262              */
+   263   191x      private function read(string $key): array|int|null
    264             {
+   265   191x          $path = $this->path($key);
+   266   191x          $bytes = str_contains($key, '@') ? self::readLocked($path) : file_get_contents($path);
    267
+   268   191x          return is_string($bytes) ? FileFormat::decode($bytes, $key) : null;
    269             }
    270
+   271   195x      private function path(string $key): string
    272             {
+   273   195x          $hash = hash('xxh128', $key);
    274
+   275   195x          return $this->root . '/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2) . '/' . $hash;
    276             }
    277
+   278    27x      private static function readLocked(string $path): string|false
    279             {
+   280    27x          $handle = fopen($path, 'r');
    281
+   282    27x          if ($handle === false) {
+   283    27x              return false;
    284                 }
    285
+   286    21x          flock($handle, LOCK_SH);
+   287    21x          $bytes = stream_get_contents($handle);
+   288    21x          fclose($handle);
    289
+   290    21x          return $bytes;
    291             }
    292
+   293   154x      private function write(string $path, string $bytes, bool $exclusive): bool
    294             {
+   295   154x          $temp = dirname($path) . '/.tmp-' . bin2hex(random_bytes(8));
+   296   154x          $handle = $this->open($temp, 'x');
    297
+   298   154x          if ($handle === false) {
+   299     1x              return false;
    300                 }
    301
+   302   154x          $written = chmod($temp, $this->fileMode) && fwrite($handle, $bytes) === strlen($bytes);
+   303   154x          fclose($handle);
+   304   154x          $placed = $written && ($exclusive ? link($temp, $path) : rename($temp, $path));
    305
+   306   154x          if ($exclusive || !$placed) {
+   307    30x              unlink($temp);
    308                 }
    309
+   310   154x          return $placed;
    311             }
    312
    313             /**
    314              * @return resource|false
    315              */
+   316   154x      private function open(string $path, string $mode)
    317             {
+   318   154x          $handle = fopen($path, $mode);
    319
+   320   154x          if ($handle === false && $this->directories(dirname($path))) {
+   321   154x              $handle = fopen($path, $mode);
    322                 }
    323
+   324   154x          return $handle;
    325             }
    326
+   327   154x      private function directories(string $leaf): bool
    328             {
+   329   154x          foreach ([$this->root, dirname($leaf), $leaf] as $directory) {
+   330   154x              if (!is_dir($directory) && mkdir($directory, 0o700)) {
+   331   154x                  if ($this->group !== null) {
+   332     1x                      chgrp($directory, $this->group);
    333                         }
    334
+   335   154x                  chmod($directory, $this->directoryMode);
    336                     }
    337                 }
    338
+   339   154x          return is_dir($leaf);
    340             }
    341
+   342   101x      private static function remove(string $directory): void
    343             {
+   344   101x          if (is_link($directory)) {
+   345     1x              unlink($directory);
    346
+   347     1x              return;
    348                 }
    349
+   350   100x          foreach (self::files($directory, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
+   351    99x              $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    352                 }
    353
+   354    99x          rmdir($directory);
    355             }
    356
+   357     2x      private static function pruneLock(string $path): void
    358             {
+   359     2x          if (is_file(substr($path, 0, -5))) {
+   360     2x              return;
    361                 }
    362
+   363     1x          $handle = fopen($path, 'r');
    364
+   365     1x          if ($handle !== false && flock($handle, LOCK_EX | LOCK_NB)) {
+   366     1x              unlink($path);
    367                 }
    368
+   369     1x          if ($handle !== false) {
+   370     1x              fclose($handle);
    371                 }
    372             }
    373
    374             /**
    375              * @param RecursiveIteratorIterator::LEAVES_ONLY|RecursiveIteratorIterator::CHILD_FIRST $mode
    376              * @return iterable<SplFileInfo>
    377              */
+   378   102x      private static function files(string $directory, int $mode): iterable
    379             {
+   380   102x          foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), $mode) as $file) {
+   381   101x              if ($file instanceof SplFileInfo) {
+   382   101x                  yield $file;
    383                     }
    384                 }
    385             }
    386         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
