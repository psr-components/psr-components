[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-handlers](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeHandler.php`

# `packages/http-handlers/src/Testing/FakeHandler.php`

**100.0%** of lines covered: 42 of 42.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-handlers/src/Testing/FakeHandler.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Handlers\Testing;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\Http\Message\ResponseInterface;
     10         use Psr\Http\Message\ServerRequestInterface;
     11         use Psr\Http\Server\RequestHandlerInterface;
     12         use PsrComponents\Http\Handlers\Testing\Internal\Assertions;
     13         use PsrComponents\Http\Handlers\Testing\Internal\Pattern;
     14
     15         final class FakeHandler implements RequestHandlerInterface
     16         {
     17             /** @var list<ServerRequestInterface> */
     18             private array $handled = [];
     19
     20             /**
     21              * @param ResponseInterface|Closure(ServerRequestInterface): ResponseInterface $response
     22              */
+    23    18x      public function __construct(
     24                 private readonly ResponseInterface|Closure $response,
+    25    18x      ) {}
     26
     27             #[Override]
+    28    17x      public function handle(ServerRequestInterface $request): ResponseInterface
     29             {
+    30    17x          $this->handled[] = $request;
+    31    17x          $response = $this->response instanceof Closure ? self::call($this->response, $request) : $this->response;
+    32    16x          $body = $response->getBody();
     33
+    34    16x          if ($body->isSeekable()) {
+    35    16x              $body->rewind();
     36                 }
     37
+    38    16x          return $response;
     39             }
     40
     41             /** @return list<ServerRequestInterface> */
+    42     1x      public function handled(): array
     43             {
+    44     1x          return $this->handled;
     45             }
     46
+    47     1x      public function reset(): void
     48             {
+    49     1x          $this->handled = [];
     50             }
     51
+    52    10x      public function assertHandled(Closure|string $match, ?int $times = null): void
     53             {
+    54    10x          if ($times !== null && $times < 0) {
+    55     1x              throw new InvalidExpectation('times', "The expected number of handled requests must be zero or greater; got {$times}.");
     56                 }
     57
+    58    10x          [$description, $found] = $this->count($match);
     59
+    60     8x          if ($times === null && $found === 0) {
+    61     1x              Assertions::fail("Expected a request matching {$description} to be handled. " . $this->listing());
     62                 }
     63
+    64     7x          if ($times !== null && $found !== $times) {
+    65     1x              Assertions::fail("Expected a request matching {$description} to be handled " . ($times === 1 ? '1 time' : "{$times} times") . ', but ' . self::were($found) . '. ' . $this->listing());
     66                 }
     67
+    68     7x          Assertions::pass();
     69             }
     70
+    71     5x      public function assertNotHandled(Closure|string $match): void
     72             {
+    73     5x          [$description, $found] = $this->count($match);
     74
+    75     5x          if ($found > 0) {
+    76     2x              Assertions::fail("Expected no request matching {$description} to be handled, but " . self::were($found) . '. ' . $this->listing());
     77                 }
     78
+    79     4x          Assertions::pass();
     80             }
     81
+    82     1x      public function assertNothingHandled(): void
     83             {
+    84     1x          if ($this->handled !== []) {
+    85     1x              Assertions::fail('Expected nothing to be handled. ' . $this->listing());
     86                 }
     87
+    88     1x          Assertions::pass();
     89             }
     90
+    91     5x      private static function call(Closure $callback, ServerRequestInterface $request): ResponseInterface
     92             {
+    93     5x          $response = $callback($request);
     94
+    95     5x          if (!$response instanceof ResponseInterface) {
+    96     1x              throw new InvalidExpectation('response', 'The response callback must return a ResponseInterface; it returned ' . get_debug_type($response) . '.');
     97                 }
     98
+    99     4x          return $response;
    100             }
    101
    102             /** @return array{string, int} */
+   103    13x      private function count(Closure|string $match): array
    104             {
+   105    13x          $pattern = \is_string($match) ? Pattern::parse($match) : null;
+   106    12x          $found = 0;
    107
+   108    12x          foreach ($this->handled as $request) {
+   109    11x              if ($pattern instanceof Pattern ? $pattern->matches($request) : self::matches($match, $request)) {
+   110     8x                  ++$found;
    111                     }
    112                 }
    113
+   114    12x          return [$pattern instanceof Pattern ? $pattern->text : 'the given callback', $found];
    115             }
    116
+   117     2x      private static function matches(Closure|string $match, ServerRequestInterface $request): bool
    118             {
+   119     2x          $result = $match instanceof Closure ? $match($request) : null;
    120
+   121     2x          if (!\is_bool($result)) {
+   122     1x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    123                 }
    124
+   125     1x          return $result;
    126             }
    127
+   128     3x      private static function were(int $found): string
    129             {
+   130     3x          return $found === 1 ? '1 was' : "{$found} were";
    131             }
    132
+   133     4x      private function listing(): string
    134             {
+   135     4x          if ($this->handled === []) {
+   136     1x              return 'Nothing was handled.';
    137                 }
    138
+   139     3x          return "Handled:\n- " . implode("\n- ", array_map(Pattern::describe(...), $this->handled));
    140             }
    141         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
