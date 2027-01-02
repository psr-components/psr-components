[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [async](../../README.md) / [src](../README.md) / [Internal](README.md) / `Attempts.php`

# `packages/async/src/Internal/Attempts.php`

**100.0%** of lines covered: 51 of 51.

[View on GitHub](https://github.com/psr-components/psr-components/blob/b4c370c2e950064491f6b4318d9c760989bbea7a/packages/async/src/Internal/Attempts.php) at `b4c370c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-31 | no change | 100.0% | [#108 feat\(http-client\): open connections on async's sockets through the dns resolver](https://github.com/psr-components/psr-components/pull/108) |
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
     20             private int $started = 0;
     21
     22             /** @var array<int, array<string, string>> */
     23             private array $answers = [];
     24
     25             private readonly Condition $settled;
     26
     27             /** @param non-empty-list<Endpoint> $to */
+    28    75x      private function __construct(private readonly Operations $via, private readonly array $to)
     29             {
+    30    75x          $this->settled = new Condition();
     31             }
     32
     33             /**
     34              * @param non-empty-list<Endpoint> $to
     35              * @return Socket|array<string, ?string>
     36              */
+    37  1119x      public static function race(Operations $via, array $to, ?int $until, int $stagger = self::STAGGER): Socket|array
     38             {
+    39  1119x          if (count($to) === 1) {
+    40  1047x              return $via->connect(self::strand(), $to[0], $until) ?? [$to[0]->address => null];
     41                 }
     42
+    43    75x          $attempts = new self($via, $to);
     44
+    45    75x          if ($until === 0) {
+    46     6x              foreach (array_keys($to) as $index) {
+    47     6x                  if ($attempts->attempt($index, 0)) {
+    48     2x                      break;
     49                         }
     50                     }
     51                 } else {
     52                     try {
+    53    69x                  Scope::open(static function (Scope $scope) use ($attempts, $until, $stagger): void {
+    54    69x                      $attempts->stagger($scope, $until, $stagger);
+    55    69x                  });
+    56     4x              } catch (Throwable $thrown) {
+    57     4x                  $attempts->winner?->close();
     58
+    59     4x                  throw $thrown;
     60                     }
     61                 }
     62
+    63    71x          return $attempts->outcome();
     64             }
     65
+    66  1119x      private static function strand(): Strand
     67             {
+    68  1119x          return Loop::strand() ?? throw new LogicException('Only a running task can connect; call Tcp::connect() from inside Runtime::run().');
     69             }
     70
+    71    69x      private function stagger(Scope $scope, ?int $until, int $stagger): void
     72             {
+    73    69x          $count = count($this->to);
+    74    69x          $next = 0;
     75
+    76    69x          while (!$this->winner instanceof Socket && count($this->answers) < $count) {
+    77    69x              $left = $until === null ? null : $until - hrtime(true);
     78
+    79    69x              if ($left !== null && $left <= 0) {
+    80     6x                  break;
     81                     }
     82
+    83    69x              if ($next < $count) {
+    84    69x                  $index = $next++;
+    85    69x                  $scope->spawn(fn(): bool => $this->attempt($index, null));
     86                     }
     87
+    88    69x              $wait = $next < $count ? min($stagger, $left ?? $stagger) : $left;
+    89    69x              $this->settled->wait($wait === null ? null : $wait / 1_000_000_000);
     90                 }
     91
+    92    65x          $scope->cancel();
     93             }
     94
+    95    75x      private function attempt(int $index, ?int $until): bool
     96             {
+    97    75x          ++$this->started;
     98
     99                 try {
+   100    75x              $socket = $this->via->connect(self::strand(), $this->to[$index], $until);
+   101    64x          } catch (ConnectFailed $failed) {
+   102    54x              $this->answers[$index] = $failed->answers;
+   103    54x              $this->settled->wake();
    104
+   105    54x              return false;
    106                 }
    107
+   108    60x          if (!$socket instanceof Socket) {
+   109     4x              return false;
    110                 }
    111
+   112    56x          if ($this->winner instanceof Socket) {
+   113     2x              $socket->close();
    114
+   115     2x              return false;
    116                 }
    117
+   118    56x          $this->winner = $socket;
+   119    56x          $this->settled->wake();
    120
+   121    56x          return true;
    122             }
    123
    124             /** @return Socket|array<string, ?string> */
+   125    71x      private function outcome(): Socket|array
    126             {
+   127    71x          if ($this->winner instanceof Socket) {
+   128    54x              return $this->winner;
    129                 }
    130
+   131    19x          if (count($this->answers) < count($this->to)) {
+   132    10x              $tried = [];
    133
+   134    10x              for ($index = 0; $index < $this->started; ++$index) {
+   135    10x                  $tried[] = $this->answers[$index] ?? [$this->to[$index]->address => null];
    136                     }
    137
+   138    10x              return array_replace([], ...$tried);
    139                 }
    140
+   141     9x          ksort($this->answers);
    142
+   143     9x          throw new ConnectFailed($this->to[0]->port, array_replace(...$this->answers));
    144             }
    145         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
