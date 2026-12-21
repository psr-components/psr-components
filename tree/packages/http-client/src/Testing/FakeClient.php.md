[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Testing](README.md) / `FakeClient.php`

# `packages/http-client/src/Testing/FakeClient.php`

**100.0%** of lines covered: 73 of 73.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-client/src/Testing/FakeClient.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Testing;
      6
      7         use Closure;
      8         use Override;
      9         use Psr\Http\Client\ClientInterface;
     10         use Psr\Http\Message\RequestInterface;
     11         use Psr\Http\Message\ResponseInterface;
     12         use PsrComponents\Http\Client\Exceptions\NetworkError;
     13         use PsrComponents\Http\Client\Internal\RequestValidator;
     14         use PsrComponents\Http\Client\NetworkFailure;
     15         use PsrComponents\Http\Client\Testing\Internal\Assertions;
     16         use PsrComponents\Http\Client\Testing\Internal\Pattern;
     17
     18         final class FakeClient implements ClientInterface
     19         {
     20             /** @var list<array{Pattern, Closure|list<ResponseInterface|NetworkFailure>|NetworkFailure}> */
     21             private array $definitions = [];
     22
     23             /** @var array<int, int> */
     24             private array $positions = [];
     25
     26             /** @var list<RequestInterface> */
     27             private array $sent = [];
     28
     29             /**
     30              * @param ResponseInterface|Closure(RequestInterface): ResponseInterface|list<ResponseInterface|NetworkFailure> $response
     31              */
+    32   208x      public function respond(string $pattern, ResponseInterface|Closure|array $response): void
     33             {
+    34   208x          $parsed = Pattern::parse($pattern);
     35
+    36   207x          if (is_array($response)) {
+    37    45x              $response = self::responses($parsed, $response);
     38                 }
     39
+    40   205x          $this->definitions[] = [$parsed, $response instanceof ResponseInterface ? [$response] : $response];
     41             }
     42
+    43    17x      public function fail(string $pattern, NetworkFailure $failure = NetworkFailure::Connect): void
     44             {
+    45    17x          $this->definitions[] = [Pattern::parse($pattern), $failure];
     46             }
     47
     48             #[Override]
+    49   220x      public function sendRequest(RequestInterface $request): ResponseInterface
     50             {
+    51   220x          RequestValidator::check($request);
+    52   213x          $this->sent[] = $request;
     53
+    54   213x          foreach ($this->definitions as $index => [$pattern, $answer]) {
+    55   212x              if ($pattern->matches($request)) {
+    56   211x                  return $this->answer($index, $pattern, $answer, $request);
     57                     }
     58                 }
     59
+    60     3x          Assertions::fail('No response is defined for ' . Pattern::describe($request) . '. ' . $this->defined());
     61             }
     62
     63             /** @return list<RequestInterface> */
+    64    71x      public function sent(): array
     65             {
+    66    71x          return $this->sent;
     67             }
     68
+    69     1x      public function reset(): void
     70             {
+    71     1x          $this->sent = [];
     72             }
     73
+    74    36x      public function assertSent(Closure|string $match, ?int $times = null): void
     75             {
+    76    36x          if ($times !== null && $times < 0) {
+    77     1x              throw new InvalidExpectation('times', "The expected number of sent requests must be zero or greater; got {$times}.");
     78                 }
     79
+    80    35x          [$description, $found] = $this->count($match);
     81
+    82    33x          if ($times === null && $found === 0) {
+    83     3x              Assertions::fail("Expected a request matching {$description} to be sent. " . $this->listing());
     84                 }
     85
+    86    30x          if ($times !== null && $found !== $times) {
+    87     1x              Assertions::fail("Expected a request matching {$description} to be sent " . ($times === 1 ? '1 time' : "{$times} times") . ', but ' . self::were($found) . '. ' . $this->listing());
     88                 }
     89
+    90    29x          Assertions::pass();
     91             }
     92
+    93     3x      public function assertNotSent(Closure|string $match): void
     94             {
+    95     3x          [$description, $found] = $this->count($match);
     96
+    97     2x          if ($found > 0) {
+    98     1x              Assertions::fail("Expected no request matching {$description} to be sent, but " . self::were($found) . '. ' . $this->listing());
     99                 }
    100
+   101     1x          Assertions::pass();
    102             }
    103
+   104     3x      public function assertNothingSent(): void
    105             {
+   106     3x          if ($this->sent !== []) {
+   107     1x              Assertions::fail('Expected nothing to be sent. ' . $this->listing());
    108                 }
    109
+   110     2x          Assertions::pass();
    111             }
    112
    113             /**
    114              * @param array<mixed> $responses
    115              * @return list<ResponseInterface|NetworkFailure>
    116              */
+   117    45x      private static function responses(Pattern $pattern, array $responses): array
    118             {
+   119    45x          if ($responses === []) {
+   120     1x              throw new InvalidExpectation('response', "The list of responses for {$pattern->text} is empty. Pass at least one response.");
    121                 }
    122
+   123    44x          $list = [];
    124
+   125    44x          foreach (array_values($responses) as $index => $response) {
+   126    44x              if (!$response instanceof ResponseInterface && !$response instanceof NetworkFailure) {
+   127     1x                  throw new InvalidExpectation('response', "The list of responses for {$pattern->text} must hold only ResponseInterface objects or NetworkFailure cases; item {$index} is " . get_debug_type($response) . '.');
    128                     }
    129
+   130    44x              $list[] = $response;
    131                 }
    132
+   133    43x          return $list;
    134             }
    135
    136             /** @param Closure|list<ResponseInterface|NetworkFailure>|NetworkFailure $answer */
+   137   211x      private function answer(int $index, Pattern $pattern, Closure|array|NetworkFailure $answer, RequestInterface $request): ResponseInterface
    138             {
+   139   211x          if ($answer instanceof NetworkFailure) {
+   140    15x              self::simulate($answer, $request);
    141                 }
    142
+   143   198x          if ($answer instanceof Closure) {
+   144    31x              $response = $answer($request);
    145
+   146    20x              if (!$response instanceof ResponseInterface) {
+   147     1x                  throw new InvalidExpectation('response', "The response callback for {$pattern->text} must return a ResponseInterface; it returned " . get_debug_type($response) . '.');
    148                     }
    149
+   150    19x              return self::rewound($response);
    151                 }
    152
+   153   170x          $position = $this->positions[$index] ?? 0;
+   154   170x          $this->positions[$index] = min($position + 1, count($answer) - 1);
+   155   170x          $next = $answer[$position];
    156
+   157   170x          if ($next instanceof NetworkFailure) {
+   158    10x              self::simulate($next, $request);
    159                 }
    160
+   161   169x          return self::rewound($next);
    162             }
    163
+   164    25x      private static function simulate(NetworkFailure $failure, RequestInterface $request): never
    165             {
+   166    25x          throw new NetworkError($request, $failure, self::mayHaveBeenSent($failure), "the fake client simulated a {$failure->name} failure");
    167             }
    168
+   169    25x      private static function mayHaveBeenSent(NetworkFailure $failure): bool
    170             {
    171                 return match ($failure) {
+   172    25x              NetworkFailure::Resolve, NetworkFailure::Connect, NetworkFailure::Tls => false,
+   173    25x              NetworkFailure::Timeout, NetworkFailure::Closed => true,
    174                 };
    175             }
    176
+   177   187x      private static function rewound(ResponseInterface $response): ResponseInterface
    178             {
+   179   187x          $body = $response->getBody();
    180
+   181   187x          if ($body->isSeekable()) {
+   182   187x              $body->rewind();
    183                 }
    184
+   185   187x          return $response;
    186             }
    187
    188             /** @return array{string, int} */
+   189    36x      private function count(Closure|string $match): array
    190             {
+   191    36x          $pattern = is_string($match) ? Pattern::parse($match) : null;
+   192    35x          $found = 0;
    193
+   194    35x          foreach ($this->sent as $request) {
+   195    34x              if ($pattern instanceof Pattern ? $pattern->matches($request) : self::matches($match, $request)) {
+   196    31x                  ++$found;
    197                     }
    198                 }
    199
+   200    34x          return [$pattern instanceof Pattern ? $pattern->text : 'the given callback', $found];
    201             }
    202
+   203     3x      private static function matches(Closure|string $match, RequestInterface $request): bool
    204             {
+   205     3x          $result = $match instanceof Closure ? $match($request) : null;
    206
+   207     3x          if (!is_bool($result)) {
+   208     1x              throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
    209                 }
    210
+   211     2x          return $result;
    212             }
    213
+   214     2x      private static function were(int $found): string
    215             {
+   216     2x          return $found === 1 ? '1 was' : "{$found} were";
    217             }
    218
+   219     3x      private function defined(): string
    220             {
+   221     3x          if ($this->definitions === []) {
+   222     1x              return 'Nothing is defined; call respond() first.';
    223                 }
    224
+   225     2x          return "Defined:\n- " . implode("\n- ", array_map(static fn(array $definition): string => $definition[0]->text, $this->definitions));
    226             }
    227
+   228     6x      private function listing(): string
    229             {
+   230     6x          if ($this->sent === []) {
+   231     1x              return 'Nothing was sent.';
    232                 }
    233
+   234     5x          return "Sent:\n- " . implode("\n- ", array_map(Pattern::describe(...), $this->sent));
    235             }
    236         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
