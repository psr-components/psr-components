[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [container](../../README.md) / [src](../README.md) / [Internal](README.md) / `PlanFile.php`

# `packages/container/src/Internal/PlanFile.php`

**100.0%** of lines covered: 99 of 99.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/container/src/Internal/PlanFile.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Container\Internal;
      6
      7         use ParseError;
      8         use PsrComponents\Container\Exceptions\PlanFileNotReadable;
      9         use PsrComponents\Container\Exceptions\PlanFileNotWritable;
     10
     11         /**
     12          * @internal
     13          */
     14         final class PlanFile
     15         {
     16             private const string ABSOLUTE = '~^(?:[A-Za-z][A-Za-z0-9+.-]*:)?[/\\\\]~';
     17
     18             private const int HOPS = 40;
     19
     20             private const string NO_DIRECTORY = 'it is a relative path and PHP cannot tell the current directory, which may have been removed; pass an absolute path';
     21
     22             /**
     23              * @return array{array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>, class-string<CompiledPlans>}
     24              */
+    25   231x      public static function read(string $path, ?int $uid = null, string $os = PHP_OS_FAMILY): array
     26             {
+    27   231x          $path = self::absolute($path) ?? throw new PlanFileNotReadable($path, self::NO_DIRECTORY);
     28
+    29   230x          if (str_contains($path, "\0")) {
+    30     1x              throw new PlanFileNotReadable($path, 'its path holds a NUL byte, which no file name can contain');
     31                 }
     32
+    33   229x          $uid ??= self::uid();
+    34   229x          $real = realpath($os === 'Windows' ? $path : self::resolve($path, $uid));
     35
+    36   217x          if ($real === false) {
+    37     3x              throw new PlanFileNotReadable($path, 'it does not exist or cannot be read');
     38                 }
     39
+    40   217x          if ($os !== 'Windows') {
+    41   216x              self::trust($path, $real, 'it', [], $uid);
+    42   214x              self::trust($path, \dirname($real), 'its directory "%s"', [\dirname($real)], $uid);
     43                 }
     44
+    45   214x          set_error_handler(static fn(): bool => true);
     46
     47                 try {
+    48   214x              $plans = include $real;
+    49     1x          } catch (ParseError $failure) {
+    50     1x              throw new PlanFileNotReadable($path, 'it is not valid PHP: ' . $failure->getMessage());
     51                 } finally {
+    52   214x              restore_error_handler();
     53                 }
     54
+    55   213x          if ($plans === false) {
+    56     1x              throw new PlanFileNotReadable($path, 'it does not exist or cannot be read');
     57                 }
     58
+    59   212x          if (!\is_string($plans) || !class_exists($plans, false) || !is_subclass_of($plans, CompiledPlans::class)) {
+    60     4x              throw new PlanFileNotReadable($path, \sprintf('it returns %s, not the plans class writePlans() writes; write the file again with writePlans()', get_debug_type($plans)));
     61                 }
     62
+    63   208x          return [$plans::recipes(), $plans];
     64             }
     65
     66             /**
     67              * @param array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}> $plans
     68              * @param array<string, Alias|Factory|Instance|Autowired> $definitions
     69              */
+    70   159x      public static function write(string $path, array $plans, array $definitions = [], ?string $class = null): void
     71             {
+    72   159x          $path = self::absolute($path) ?? throw new PlanFileNotWritable($path, self::NO_DIRECTORY);
     73
+    74   158x          if ($class !== null && !Compiler::named(ltrim($class, '\\'))) {
+    75     4x              throw new PlanFileNotWritable($path, \sprintf('"%s" is not a class name; pass one such as App\\ContainerPlans', $class));
     76                 }
     77
+    78   154x          $directory = \dirname($path);
     79
+    80   154x          if (!is_dir($directory) || !is_writable($directory)) {
+    81     2x              throw new PlanFileNotWritable($path, 'its directory does not exist or is not writable');
     82                 }
     83
+    84   152x          $temporary = $directory . '/.plans-' . bin2hex(random_bytes(8)) . '.php';
+    85   152x          $code = Compiler::compile($plans, $definitions, $class === null ? null : ltrim($class, '\\'));
+    86   152x          set_error_handler(static fn(): bool => true);
     87
     88                 try {
+    89   152x              $written = file_put_contents($temporary, $code) === \strlen($code) && chmod($temporary, 0o644 & ~umask()) && rename($temporary, $path);
     90                 } finally {
+    91   152x              restore_error_handler();
     92                 }
     93
+    94   152x          if (!$written) {
+    95     1x              if (is_file($temporary)) {
+    96     1x                  unlink($temporary);
     97                     }
     98
+    99     1x              throw new PlanFileNotWritable($path, 'the file could not be written in full or put in place');
    100                 }
    101
+   102   151x          opcache_invalidate($path, true);
    103             }
    104
    105             /**
    106              * @return array{array<class-string, array{bool, bool, list<array{string, ?string, string, bool}>}>, class-string<CompiledPlans>}
    107              */
+   108    27x      public static function load(string $class): array
    109             {
+   110    27x          $name = ltrim($class, '\\');
    111
+   112    27x          if (!class_exists($name)) {
+   113     1x              throw new PlanFileNotReadable($class, 'no class by that name can be loaded; write it with writePlans() and its class argument into a file the autoloader finds');
    114                 }
    115
+   116    26x          if (!is_subclass_of($name, CompiledPlans::class)) {
+   117     1x              throw new PlanFileNotReadable($class, 'it is not a class that writePlans() wrote; write it again with writePlans() and its class argument');
    118                 }
    119
+   120    25x          return [$name::recipes(), $name];
    121             }
    122
+   123   224x      public static function uid(bool $posix = true): int
    124             {
+   125   224x          if ($posix && \function_exists('posix_geteuid')) {
+   126   223x              return posix_geteuid();
    127                 }
    128
+   129     1x          $file = tempnam(sys_get_temp_dir(), 'plans');
+   130     1x          $owner = \is_string($file) ? fileowner($file) : false;
    131
+   132     1x          if (\is_string($file)) {
+   133     1x              unlink($file);
    134                 }
    135
+   136     1x          return \is_int($owner) ? $owner : -1;
    137             }
    138
+   139   264x      private static function absolute(string $path): ?string
    140             {
+   141   264x          if (preg_match(self::ABSOLUTE, $path) === 1) {
+   142   262x              return $path;
    143                 }
    144
+   145     2x          $directory = getcwd();
    146
+   147     2x          return $directory === false ? null : $directory . '/' . $path;
    148             }
    149
+   150   228x      private static function resolve(string $path, int $uid): string
    151             {
+   152   228x          $pending = array_reverse(self::parts($path));
+   153   228x          $resolved = '';
+   154   228x          $hops = 0;
    155
+   156   228x          while ($pending !== []) {
+   157   228x              $part = array_pop($pending);
    158
+   159   228x              if ($part === '..') {
+   160     1x                  $resolved = rtrim(\dirname($resolved), '/');
    161
+   162     1x                  continue;
    163                     }
    164
+   165   228x              $candidate = $resolved . '/' . $part;
+   166   228x              $directory = $resolved === '' ? '/' : $resolved;
+   167   228x              self::traverse($path, $directory, $candidate, $uid);
    168
+   169   228x              if (!is_link($candidate)) {
+   170   228x                  $resolved = $candidate;
    171
+   172   228x                  continue;
    173                     }
    174
+   175     5x              if (++$hops > self::HOPS) {
+   176     1x                  throw new PlanFileNotReadable($path, \sprintf('it is reached through too many symbolic links, more than %d, or a loop of them', self::HOPS));
    177                     }
    178
+   179     5x              self::trust($path, $directory, 'the directory "%s" holding the symbolic link "%s"', [$directory, $part], $uid);
+   180     4x              $target = (string) readlink($candidate);
    181
+   182     4x              foreach (array_reverse(self::parts($target)) as $next) {
+   183     4x                  $pending[] = $next;
    184                     }
    185
+   186     4x              if (str_starts_with($target, '/')) {
+   187     3x                  $resolved = '';
    188                     }
    189                 }
    190
+   191   216x          return $resolved === '' ? '/' : $resolved;
    192             }
    193
    194             /**
    195              * @return list<string>
    196              */
+   197   228x      private static function parts(string $path): array
    198             {
+   199   228x          $parts = [];
    200
+   201   228x          foreach (explode('/', $path) as $part) {
+   202   228x              if ($part !== '' && $part !== '.') {
+   203   228x                  $parts[] = $part;
    204                     }
    205                 }
    206
+   207   228x          return $parts;
    208             }
    209
+   210   228x      private static function traverse(string $path, string $directory, string $candidate, int $uid): void
    211             {
+   212   228x          $mode = is_dir($directory) ? fileperms($directory) : false;
    213
+   214   228x          if ($mode === false) {
+   215     2x              return;
    216                 }
    217
+   218   228x          self::own($path, $directory, 'the directory "%s" on its path', [$directory], $uid);
    219
+   220   228x          if (($mode & 0o022) === 0) {
+   221   228x              return;
    222                 }
    223
+   224   228x          if (($mode & 0o1000) === 0) {
+   225     4x              throw new PlanFileNotReadable($path, \sprintf('the directory "%s" on its path can be written by other users, so one of them could swap what lies below it before PHP includes the file; remove the write permission for its group and others with chmod go-w, or keep only sticky directories, such as /tmp, that belong to root or to the user PHP runs as (%d) on the path', $directory, $uid));
    226                 }
    227
+   228   228x          if (is_link($candidate) || (!is_dir($candidate) && !is_file($candidate) && !file_exists($candidate))) {
+   229     3x              return;
    230                 }
    231
+   232   228x          self::own($path, $candidate, '"%s", in the shared directory "%s",', [$candidate, $directory], $uid);
    233             }
    234
    235             /**
    236              * @param list<string> $values
    237              */
+   238   219x      private static function trust(string $path, string $checked, string $subject, array $values, int $uid): void
    239             {
+   240   219x          self::own($path, $checked, $subject, $values, $uid);
+   241   219x          $mode = fileperms($checked);
    242
+   243   219x          if ($mode === false || ($mode & 0o022) !== 0) {
+   244     5x              throw new PlanFileNotReadable($path, \sprintf('%s can be written by other users, so one of them could change its code; remove the write permission for its group and others with chmod go-w', \sprintf($subject, ...$values)));
    245                 }
    246             }
    247
    248             /**
    249              * @param list<string> $values
    250              */
+   251   228x      private static function own(string $path, string $checked, string $subject, array $values, int $uid): void
    252             {
+   253   228x          $owner = fileowner($checked);
    254
+   255   228x          if ($owner !== $uid && $owner !== 0) {
+   256     5x              throw new PlanFileNotReadable($path, \sprintf('%s belongs to %s, not to the user PHP runs as (%d) or root, so that user could change its code or rename what lies below it before PHP includes the file; write the plans as user %d, or give the file and every directory on its path to that user or root', \sprintf($subject, ...$values), $owner === false ? 'an unknown user' : 'user ' . $owner, $uid, $uid));
    257                 }
    258             }
    259         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
