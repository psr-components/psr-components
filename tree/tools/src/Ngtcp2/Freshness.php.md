[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Ngtcp2](README.md) / `Freshness.php`

# `tools/src/Ngtcp2/Freshness.php`

**100.0%** of lines covered: 44 of 44.

[View on GitHub](https://github.com/psr-components/psr-components/blob/bc864b6bf7be4d46b5e7267a30e10f30aecc71a9/tools/src/Ngtcp2/Freshness.php) at `bc864b6`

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
      7         use RuntimeException;
      8
      9         final readonly class Freshness
     10         {
     11             /**
     12              * @param list<string> $tags
     13              * @param list<array{id: string, patched: string}> $advisories
     14              *
     15              * @return list<string>
     16              */
+    17    12x      public static function problems(string $pinned, array $tags, array $advisories): array
     18             {
+    19    12x          $problems = [];
+    20    12x          $newest = null;
     21
+    22    12x          foreach ($tags as $tag) {
+    23     4x              if (preg_match('/^v(\d+\.\d+\.\d+)$/', $tag, $match) === 1 && ($newest === null || version_compare($match[1], $newest, '>'))) {
+    24     4x                  $newest = $match[1];
     25                     }
     26                 }
     27
+    28    12x          if ($newest !== null && version_compare($newest, $pinned, '>')) {
+    29     3x              $problems[] = \sprintf('ngtcp2 %1$s is out and %2$s is vendored. Run php tools/bin/ngtcp2 update %1$s, then build and test the extension.', $newest, $pinned);
     30                 }
     31
+    32    12x          foreach ($advisories as $advisory) {
+    33    11x              preg_match_all('/\d+\.\d+\.\d+/', $advisory['patched'], $found);
+    34    11x              $fixed = null;
     35
+    36    11x              foreach ($found[0] as $version) {
+    37     9x                  if ($fixed === null || version_compare($version, $fixed, '>')) {
+    38     9x                      $fixed = $version;
     39                         }
     40                     }
     41
+    42    11x              if ($fixed === null) {
+    43     2x                  $problems[] = \sprintf('Advisory %s names no fixed version this check can read ("%s"). Read it and decide whether the vendored ngtcp2 %s must be updated.', $advisory['id'], $advisory['patched'], $pinned);
+    44     9x              } elseif (version_compare($fixed, $pinned, '>')) {
+    45     5x                  $problems[] = \sprintf('Advisory %1$s affects the vendored ngtcp2 %2$s; it is fixed in %3$s. Run php tools/bin/ngtcp2 update %3$s.', $advisory['id'], $pinned, $fixed);
     46                     }
     47                 }
     48
+    49    12x          return $problems;
     50             }
     51
     52             /** @return list<string> */
+    53     1x      public static function tags(string $output): array
     54             {
+    55     1x          return array_values(array_filter(array_map(trim(...), explode("\n", $output)), static fn(string $tag): bool => $tag !== ''));
     56             }
     57
     58             /** @return list<array{id: string, patched: string}> */
+    59    12x      public static function advisories(mixed $pages): array
     60             {
+    61    12x          if (!\is_array($pages) || !array_is_list($pages)) {
+    62     2x              throw new RuntimeException('The ngtcp2 security advisories payload is not a list of pages. Check that gh api --paginate --slurp answered with the advisories.');
     63                 }
     64
+    65    10x          $advisories = [];
     66
+    67    10x          foreach ($pages as $number => $page) {
+    68    10x              if (!\is_array($page) || !array_is_list($page)) {
+    69     2x                  throw new RuntimeException(\sprintf('In the ngtcp2 security advisories, page %d is not a list of advisories. Check that gh api answered with the advisories.', $number));
     70                     }
     71
+    72     8x              foreach ($page as $index => $entry) {
+    73     8x                  if (!\is_array($entry)) {
+    74     1x                      throw new RuntimeException(\sprintf('In the ngtcp2 security advisories, entry %d of page %d is not an object. Check that gh api answered with the advisories.', $index, $number));
     75                         }
     76
+    77     7x                  $id = $entry['ghsa_id'] ?? null;
     78
+    79     7x                  if (!\is_string($id)) {
+    80     2x                      throw new RuntimeException(\sprintf('In the ngtcp2 security advisories, entry %d of page %d has no ghsa_id. Check that gh api answered with the advisories.', $index, $number));
     81                         }
     82
+    83     5x                  $vulnerabilities = $entry['vulnerabilities'] ?? null;
     84
+    85     5x                  if (!\is_array($vulnerabilities) || !array_is_list($vulnerabilities)) {
+    86     2x                      throw new RuntimeException(\sprintf('Advisory %s has no list of vulnerabilities. Read it on GitHub and decide whether the vendored ngtcp2 is affected.', $id));
     87                         }
     88
+    89     3x                  if ($vulnerabilities === []) {
+    90     1x                      $advisories[] = ['id' => $id, 'patched' => ''];
     91                         }
     92
+    93     3x                  foreach ($vulnerabilities as $vulnerability) {
+    94     3x                      if (!\is_array($vulnerability)) {
+    95     1x                          throw new RuntimeException(\sprintf('Advisory %s lists a vulnerability that is not an object. Read it on GitHub and decide whether the vendored ngtcp2 is affected.', $id));
     96                             }
     97
+    98     2x                      $patched = $vulnerability['patched_versions'] ?? '';
     99
+   100     2x                      if (!\is_string($patched)) {
+   101     1x                          throw new RuntimeException(\sprintf('Advisory %s has a patched_versions that is not a string. Read it on GitHub and decide whether the vendored ngtcp2 is affected.', $id));
    102                             }
    103
+   104     1x                      $advisories[] = ['id' => $id, 'patched' => $patched];
    105                         }
    106                     }
    107                 }
    108
+   109     1x          return $advisories;
    110             }
    111         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
