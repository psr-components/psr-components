[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [link](../../README.md) / [src](../README.md) / [Internal](README.md) / `Resolver.php`

# `packages/link/src/Internal/Resolver.php`

**100.0%** of lines covered: 55 of 55.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/link/src/Internal/Resolver.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Link\Internal;
      6
      7         use PsrComponents\Link\Exceptions\InvalidBaseUri;
      8
      9         /**
     10          * @internal
     11          */
     12         final class Resolver
     13         {
+    14     4x      public static function base(string $base): string
     15             {
+    16     4x          $encoded = Uri::encode($base);
     17
+    18     4x          if (preg_match('/^[A-Za-z][A-Za-z0-9+.\-]*:/', $encoded) !== 1) {
+    19     3x              throw new InvalidBaseUri($base);
     20                 }
     21
+    22     1x          return $encoded;
     23             }
     24
+    25    63x      public static function resolve(string $reference, string $base): string
     26             {
+    27    63x          [$scheme, $authority, $path, $query, $fragment] = self::split($reference);
     28
+    29    63x          if ($scheme !== null) {
+    30     7x              $path = self::dots($path);
     31                 } else {
+    32    56x              [$scheme, $baseAuthority, $basePath, $baseQuery] = self::split($base);
     33
+    34    56x              if ($authority !== null) {
+    35     1x                  $path = self::dots($path);
+    36    55x              } elseif ($path === '') {
+    37     5x                  $authority = $baseAuthority;
+    38     5x                  $path = $basePath;
+    39     5x                  $query ??= $baseQuery;
     40                     } else {
+    41    52x                  $authority = $baseAuthority;
+    42    52x                  $path = self::dots($path[0] === '/' ? $path : self::merge($baseAuthority, $basePath, $path));
     43                     }
     44                 }
     45
+    46    63x          return ($scheme === null ? '' : $scheme . ':')
+    47    63x              . ($authority === null ? '' : '//' . $authority)
+    48    63x              . $path
+    49    63x              . ($query === null ? '' : '?' . $query)
+    50    63x              . ($fragment === null ? '' : '#' . $fragment);
     51             }
     52
     53             /**
     54              * @return array{?string, ?string, string, ?string, ?string}
     55              */
+    56    63x      private static function split(string $uri): array
     57             {
+    58    63x          preg_match('~^(?:([^:/?#]+):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~sD', $uri, $match, PREG_UNMATCHED_AS_NULL);
     59
+    60    63x          return [$match[1] ?? null, $match[2] ?? null, $match[3] ?? '', $match[4] ?? null, $match[5] ?? null];
     61             }
     62
+    63    42x      private static function merge(?string $authority, string $basePath, string $path): string
     64             {
+    65    42x          if ($authority !== null && $basePath === '') {
+    66     1x              return '/' . $path;
     67                 }
     68
+    69    42x          $slash = strrpos($basePath, '/');
     70
+    71    42x          return ($slash === false ? '' : substr($basePath, 0, $slash + 1)) . $path;
     72             }
     73
+    74    60x      private static function dots(string $path): string
     75             {
+    76    60x          if (!str_contains($path, '.')) {
+    77    26x              return $path;
     78                 }
     79
+    80    35x          $kept = [];
+    81    35x          $at = 0;
+    82    35x          $length = \strlen($path);
     83
+    84    35x          while ($at < $length) {
+    85    35x              $rest = $length - $at;
     86
+    87    35x              if (substr_compare($path, '../', $at, 3) === 0) {
+    88     1x                  $at += 3;
+    89    35x              } elseif (substr_compare($path, './', $at, 2) === 0 || substr_compare($path, '/./', $at, 3) === 0) {
+    90    10x                  $at += 2;
+    91    35x              } elseif ($rest === 2 && substr_compare($path, '/.', $at, 2) === 0) {
+    92     3x                  $kept[] = '/';
+    93     3x                  $at = $length;
+    94    35x              } elseif (substr_compare($path, '/../', $at, 4) === 0) {
+    95    17x                  $at += 3;
+    96    17x                  array_pop($kept);
+    97    35x              } elseif ($rest === 3 && substr_compare($path, '/..', $at, 3) === 0) {
+    98     4x                  array_pop($kept);
+    99     4x                  $kept[] = '/';
+   100     4x                  $at = $length;
+   101    35x              } elseif (($rest === 1 && $path[$at] === '.') || ($rest === 2 && substr_compare($path, '..', $at, 2) === 0)) {
+   102     2x                  $at = $length;
    103                     } else {
+   104    33x                  $end = strpos($path, '/', $at + 1);
+   105    33x                  $end = $end === false ? $length : $end;
+   106    33x                  $kept[] = substr($path, $at, $end - $at);
+   107    33x                  $at = $end;
    108                     }
    109                 }
    110
+   111    35x          return implode('', $kept);
    112             }
    113         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
