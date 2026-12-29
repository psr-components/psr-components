[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Attempts.php`

# `packages/async/src/Internal/Attempts.php`

**100.0%** of lines covered: 45 of 45.

[View on GitHub](https://github.com/psr-components/psr-components/blob/c86345e0c1db9c3e4799c3edba13649fc3b8766c/packages/async/src/Internal/Attempts.php) at `c86345e`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-29 | added | 100.0% | [#106 feat\(async\): add sockets, TLS, UDP and signals](https://github.com/psr-components/psr-components/pull/106) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async\Internal;
      6
      7         use LogicException;
      8         use PsrComponents\Async\Condition;
      9         use PsrComponents\Async\Exceptions\ConnectFailed;
     10         use PsrComponents\Async\Scope;
     11         use Throwable;
     12
     13         /** @internal */
     14         final class Attempts
     15         {
     16             public const int STAGGER = 250_000_000;
     17
     18             private ?Socket $winner = null;
     19
     20             /** @var array<int, array<string, string>> */
     21             private array $answers = [];
     22
     23             private readonly Condition $settled;
     24
     25             /** @param non-empty-list<Endpoint> $to */
+    26    32x      private function __construct(private readonly Operations $via, private readonly array $to)
     27             {
+    28    32x          $this->settled = new Condition();
     29             }
     30
     31             /** @param non-empty-list<Endpoint> $to */
+    32   293x      public static function race(Operations $via, array $to, ?int $until, int $stagger = self::STAGGER): ?Socket
     33             {
+    34   293x          if (count($to) === 1) {
+    35   261x              return $via->connect(self::strand(), $to[0], $until);
     36                 }
     37
+    38    32x          $attempts = new self($via, $to);
     39
+    40    32x          if ($until === 0) {
+    41     4x              foreach (array_keys($to) as $index) {
+    42     4x                  if ($attempts->attempt($index, 0)) {
+    43     2x                      break;
     44                         }
     45                     }
     46                 } else {
     47                     try {
+    48    28x                  Scope::open(static function (Scope $scope) use ($attempts, $until, $stagger): void {
+    49    28x                      $attempts->stagger($scope, $until, $stagger);
+    50    28x                  });
+    51     4x              } catch (Throwable $thrown) {
+    52     4x                  $attempts->winner?->close();
     53
+    54     4x                  throw $thrown;
     55                     }
     56                 }
     57
+    58    28x          return $attempts->outcome();
     59             }
     60
+    61   293x      private static function strand(): Strand
     62             {
+    63   293x          return Loop::strand() ?? throw new LogicException('Only a running task can connect; call Tcp::connect() from inside Runtime::run().');
     64             }
     65
+    66    28x      private function stagger(Scope $scope, ?int $until, int $stagger): void
     67             {
+    68    28x          $count = count($this->to);
+    69    28x          $next = 0;
     70
+    71    28x          while (!$this->winner instanceof Socket && count($this->answers) < $count) {
+    72    28x              $left = $until === null ? null : $until - hrtime(true);
     73
+    74    28x              if ($left !== null && $left <= 0) {
+    75     2x                  break;
     76                     }
     77
+    78    28x              if ($next < $count) {
+    79    28x                  $index = $next++;
+    80    28x                  $scope->spawn(fn(): bool => $this->attempt($index, null));
     81                     }
     82
+    83    28x              $wait = $next < $count ? min($stagger, $left ?? $stagger) : $left;
+    84    28x              $this->settled->wait($wait === null ? null : $wait / 1_000_000_000);
     85                 }
     86
+    87    24x          $scope->cancel();
     88             }
     89
+    90    32x      private function attempt(int $index, ?int $until): bool
     91             {
     92                 try {
+    93    32x              $socket = $this->via->connect(self::strand(), $this->to[$index], $until);
+    94    24x          } catch (ConnectFailed $failed) {
+    95    16x              $this->answers[$index] = $failed->answers;
+    96    16x              $this->settled->wake();
     97
+    98    16x              return false;
     99                 }
    100
+   101    24x          if (!$socket instanceof Socket) {
+   102     2x              return false;
    103                 }
    104
+   105    22x          if ($this->winner instanceof Socket) {
+   106     2x              $socket->close();
    107
+   108     2x              return false;
    109                 }
    110
+   111    22x          $this->winner = $socket;
+   112    22x          $this->settled->wake();
    113
+   114    22x          return true;
    115             }
    116
+   117    28x      private function outcome(): ?Socket
    118             {
+   119    28x          if ($this->winner instanceof Socket || count($this->answers) < count($this->to)) {
+   120    24x              return $this->winner;
    121                 }
    122
+   123     6x          ksort($this->answers);
    124
+   125     6x          throw new ConnectFailed($this->to[0]->port, array_replace(...$this->answers));
    126             }
    127         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
