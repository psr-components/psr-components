[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [http-client](../../README.md) / [src](../README.md) / [Internal](README.md) / `Observer.php`

# `packages/http-client/src/Internal/Observer.php`

**100.0%** of lines covered: 26 of 26.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-client/src/Internal/Observer.php) at `715b950`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Client\Internal;
      6
      7         use DateTimeImmutable;
      8         use DateTimeInterface;
      9         use Psr\EventDispatcher\EventDispatcherInterface;
     10         use Psr\Http\Client\ClientExceptionInterface;
     11         use Psr\Http\Message\RequestInterface;
     12         use Psr\Http\Message\ResponseInterface;
     13         use Psr\Log\LoggerInterface;
     14         use Psr\Log\LogLevel;
     15         use PsrComponents\Http\Client\Events\CircuitClosed;
     16         use PsrComponents\Http\Client\Events\CircuitOpened;
     17         use PsrComponents\Http\Client\Events\RequestFailed;
     18         use PsrComponents\Http\Client\Events\RequestSending;
     19         use PsrComponents\Http\Client\Events\ResponseReceived;
     20         use PsrComponents\Http\Client\Events\RetryScheduled;
     21
     22         /**
     23          * @internal
     24          */
     25         final readonly class Observer
     26         {
     27             /** @param list<string> $redact */
+    28   258x      public function __construct(
     29                 private ?EventDispatcherInterface $dispatcher,
     30                 private ?LoggerInterface $logger,
     31                 private array $redact = [],
+    32   258x      ) {}
     33
+    34   182x      public function sending(RequestInterface $request): void
     35             {
+    36   182x          $this->dispatcher?->dispatch(new RequestSending($request));
+    37   182x          $this->logger?->debug('Sending {method} {uri}', [...$this->about($request), 'headers' => Redaction::headers($request->getHeaders(), $this->redact)]);
     38             }
     39
+    40   166x      public function received(RequestInterface $request, ResponseInterface $response, float $seconds): void
     41             {
+    42   166x          $this->dispatcher?->dispatch(new ResponseReceived($request, $response, $seconds));
+    43   166x          $this->logger?->log(
+    44   166x              $response->getStatusCode() >= 500 ? LogLevel::WARNING : LogLevel::INFO,
+    45   166x              '{method} {uri} returned {status} in {seconds}s',
+    46   166x              [...$this->about($request), 'status' => $response->getStatusCode(), 'seconds' => round($seconds, 3)],
+    47   166x          );
     48             }
     49
+    50    15x      public function failed(RequestInterface $request, ClientExceptionInterface $error, float $seconds): void
     51             {
+    52    15x          $this->dispatcher?->dispatch(new RequestFailed($request, $error, $seconds));
+    53    15x          $this->logger?->warning('{method} {uri} failed after {seconds}s: {error}', [...$this->about($request), 'seconds' => round($seconds, 3), 'error' => self::describe($error)]);
     54             }
     55
+    56    32x      public function retrying(RequestInterface $request, int $attempt, float $delay, ResponseInterface|ClientExceptionInterface $cause): void
     57             {
+    58    32x          $this->dispatcher?->dispatch(new RetryScheduled($request, $attempt, $delay, $cause));
+    59    32x          $this->logger?->info('Retrying {method} {uri} in {delay}s, attempt {attempt}, after {reason}', [
+    60    32x              ...$this->about($request),
+    61    32x              'attempt' => $attempt,
+    62    32x              'delay' => round($delay, 3),
+    63    32x              'reason' => $cause instanceof ResponseInterface ? 'status ' . $cause->getStatusCode() : self::describe($cause),
+    64    32x          ]);
     65             }
     66
+    67    23x      public function opened(string $origin, DateTimeImmutable $until): void
     68             {
+    69    23x          $this->dispatcher?->dispatch(new CircuitOpened($origin, $until));
+    70    23x          $this->logger?->warning('The circuit for {origin} opened until {until} after repeated failures', ['origin' => $origin, 'until' => $until->format(DateTimeInterface::RFC3339)]);
     71             }
     72
+    73     8x      public function closed(string $origin): void
     74             {
+    75     8x          $this->dispatcher?->dispatch(new CircuitClosed($origin));
+    76     8x          $this->logger?->info('The circuit for {origin} closed', ['origin' => $origin]);
     77             }
     78
+    79    16x      private static function describe(ClientExceptionInterface $error): string
     80             {
+    81    16x          return str_starts_with($error::class, 'PsrComponents\\Http\\Client\\')
+    82    15x              ? $error->getMessage()
+    83    16x              : get_debug_type($error) . '; its message is not logged because it may hold credentials';
     84             }
     85
     86             /** @return array{method: string, uri: string} */
+    87   180x      private function about(RequestInterface $request): array
     88             {
+    89   180x          return ['method' => $request->getMethod(), 'uri' => Redaction::uri($request->getUri())];
     90             }
     91         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
