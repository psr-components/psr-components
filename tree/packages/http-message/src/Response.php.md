[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-message](../README.md) / [src](README.md) / `Response.php`

# `packages/http-message/src/Response.php`

**100.0%** of lines covered: 43 of 43.

[View on GitHub](https://github.com/psr-components/psr-components/blob/715b9508118504c29e845c67e083abcbbdbef31f/packages/http-message/src/Response.php) at `715b950`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Http\Message;
      6
      7         use NoDiscard;
      8         use Override;
      9         use Psr\Http\Message\ResponseInterface;
     10         use Psr\Http\Message\StreamInterface;
     11         use PsrComponents\Http\Message\Exceptions\InvalidReasonPhrase;
     12         use PsrComponents\Http\Message\Exceptions\InvalidStatusCode;
     13         use PsrComponents\Http\Message\Internal\Headers;
     14         use PsrComponents\Http\Message\Internal\Message;
     15
     16         final class Response implements ResponseInterface
     17         {
     18             use Message;
     19
     20             private const array PHRASES = [
     21                 100 => 'Continue', 101 => 'Switching Protocols', 102 => 'Processing', 103 => 'Early Hints',
     22                 200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information', 204 => 'No Content',
     23                 205 => 'Reset Content', 206 => 'Partial Content', 207 => 'Multi-Status', 208 => 'Already Reported', 226 => 'IM Used',
     24                 300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other', 304 => 'Not Modified',
     25                 305 => 'Use Proxy', 307 => 'Temporary Redirect', 308 => 'Permanent Redirect',
     26                 400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden', 404 => 'Not Found',
     27                 405 => 'Method Not Allowed', 406 => 'Not Acceptable', 407 => 'Proxy Authentication Required', 408 => 'Request Timeout',
     28                 409 => 'Conflict', 410 => 'Gone', 411 => 'Length Required', 412 => 'Precondition Failed', 413 => 'Content Too Large',
     29                 414 => 'URI Too Long', 415 => 'Unsupported Media Type', 416 => 'Range Not Satisfiable', 417 => 'Expectation Failed',
     30                 418 => "I'm a teapot", 421 => 'Misdirected Request', 422 => 'Unprocessable Content', 423 => 'Locked',
     31                 424 => 'Failed Dependency', 425 => 'Too Early', 426 => 'Upgrade Required', 428 => 'Precondition Required',
     32                 429 => 'Too Many Requests', 431 => 'Request Header Fields Too Large', 451 => 'Unavailable For Legal Reasons',
     33                 500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway', 503 => 'Service Unavailable',
     34                 504 => 'Gateway Timeout', 505 => 'HTTP Version Not Supported', 506 => 'Variant Also Negotiates',
     35                 507 => 'Insufficient Storage', 508 => 'Loop Detected', 510 => 'Not Extended', 511 => 'Network Authentication Required',
     36             ];
     37
     38             private int $status;
     39
     40             private string $reason;
     41
     42             /** @var array<string, list<string>> */
     43             private array $headers;
     44
     45             /** @var array<string, string> */
     46             private array $headerNames;
     47
     48             private ?StreamInterface $body;
     49
     50             private string $protocol;
     51
     52             /** @param array<array-key, mixed> $headers */
+    53  1255x      public function __construct(
     54                 int $status = 200,
     55                 array $headers = [],
     56                 StreamInterface|string $body = '',
     57                 string $protocolVersion = '1.1',
     58                 string $reason = '',
     59             ) {
+    60  1255x          if ($reason === '' && isset(self::PHRASES[$status])) {
+    61  1252x              $this->status = $status;
+    62  1252x              $this->reason = self::PHRASES[$status];
     63                 } else {
+    64     8x              $this->status = self::status($status);
+    65     6x              $this->reason = self::reason($status, $reason);
     66                 }
     67
+    68  1255x          if ($headers === []) {
+    69  1151x              $this->headers = [];
+    70  1151x              $this->headerNames = [];
     71                 } else {
+    72   117x              [$this->headers, $this->headerNames] = Headers::parse($headers);
     73                 }
     74
+    75  1255x          $this->body = $body === '' ? null : (is_string($body) ? new Stream($body) : $body);
+    76  1255x          $this->protocol = $protocolVersion === '1.1' ? '1.1' : self::protocol($protocolVersion);
     77             }
     78
     79             /**
     80              * @return array{status: int, reason: string, headers: array<string, list<string>>, body: ?StreamInterface, protocol: string}
     81              */
+    82     1x      public function __serialize(): array
     83             {
+    84     1x          return [
+    85     1x              'status' => $this->status,
+    86     1x              'reason' => $this->reason,
+    87     1x              'headers' => $this->headers,
+    88     1x              'body' => $this->body,
+    89     1x              'protocol' => $this->protocol,
+    90     1x          ];
     91             }
     92
     93             /**
     94              * @param array<array-key, mixed> $data
     95              */
+    96     1x      public function __unserialize(array $data): void
     97             {
+    98     1x          $status = $data['status'] ?? null;
+    99     1x          $reason = $data['reason'] ?? null;
    100
+   101     1x          if (!is_int($status) || !is_string($reason)) {
+   102     1x              throw self::invalidSerialization();
    103                 }
    104
+   105     1x          $this->status = self::status($status);
+   106     1x          $this->reason = self::reason($status, $reason);
+   107     1x          $this->restoreMessage($data);
    108             }
    109
    110             #[Override]
+   111   723x      public function getStatusCode(): int
    112             {
+   113   723x          return $this->status;
    114             }
    115
    116             #[Override]
    117             #[NoDiscard]
+   118   515x      public function withStatus(int $code, string $reasonPhrase = ''): static
    119             {
+   120   515x          $new = clone $this;
    121
+   122   515x          if ($reasonPhrase === '' && isset(self::PHRASES[$code])) {
+   123   308x              $new->status = $code;
+   124   308x              $new->reason = self::PHRASES[$code];
    125
+   126   308x              return $new;
    127                 }
    128
+   129   212x          $new->status = self::status($code);
+   130   205x          $new->reason = self::reason($code, $reasonPhrase);
    131
+   132   204x          return $new;
    133             }
    134
    135             #[Override]
+   136    28x      public function getReasonPhrase(): string
    137             {
+   138    28x          return $this->reason;
    139             }
    140
+   141   215x      private static function status(int $status): int
    142             {
+   143   215x          if ($status < 100 || $status > 599) {
+   144     9x              throw new InvalidStatusCode($status);
    145                 }
    146
+   147   208x          return $status;
    148             }
    149
+   150   208x      private static function reason(int $status, string $reason): string
    151             {
+   152   208x          if ($reason === '') {
+   153     4x              return self::PHRASES[$status] ?? '';
    154                 }
    155
+   156   206x          if (preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*$/D', $reason) !== 1) {
+   157     3x              throw new InvalidReasonPhrase($reason);
    158                 }
    159
+   160   205x          return $reason;
    161             }
    162         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
