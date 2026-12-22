[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-message](../README.md) / [src](README.md) / `Stream.php`

# `packages/http-message/src/Stream.php`

**100.0%** of lines covered: 113 of 113.

[View on GitHub](https://github.com/psr-components/psr-components/blob/ec9752734ada318216771d8b6bdd595887c9e590/packages/http-message/src/Stream.php) at `ec97527`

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
      7         use Closure;
      8         use Override;
      9         use Psr\Http\Message\StreamInterface;
     10         use PsrComponents\Http\Message\Exceptions\InvalidStream;
     11         use PsrComponents\Http\Message\Exceptions\StreamFailed;
     12         use Throwable;
     13
     14         final class Stream implements StreamInterface
     15         {
     16             private const string TEMP = 'php://temp/maxmemory:2097152';
     17
     18             /** @var resource|null */
     19             private mixed $resource = null;
     20
     21             private ?string $string = null;
     22
     23             private int $position = 0;
     24
     25             private bool $readable = true;
     26
     27             private bool $writable = true;
     28
     29             private bool $seekable = true;
     30
     31             private ?bool $sized = false;
     32
+    33  1068x      public function __construct(mixed $body = '')
     34             {
+    35  1068x          if (is_string($body)) {
+    36   880x              $this->string = $body;
     37
+    38   880x              return;
     39                 }
     40
+    41   651x          if (!is_resource($body) || get_resource_type($body) !== 'stream') {
+    42     1x              throw new InvalidStream(get_debug_type($body));
     43                 }
     44
+    45   650x          $this->adopt($body);
     46             }
     47
     48             #[Override]
+    49   506x      public function __toString(): string
     50             {
     51                 try {
+    52   506x              if ($this->seekable) {
+    53   504x                  $this->rewind();
     54                     }
     55
+    56   505x              return $this->getContents();
+    57     3x          } catch (Throwable) {
+    58     3x              return '';
     59                 }
     60             }
     61
     62             #[Override]
+    63    21x      public function close(): void
     64             {
+    65    21x          $resource = $this->detach();
     66
+    67    21x          if (is_resource($resource)) {
+    68    19x              fclose($resource);
     69                 }
     70             }
     71
     72             #[Override]
+    73    29x      public function detach()
     74             {
+    75    29x          $this->materialize();
+    76    29x          $resource = $this->resource;
+    77    29x          $this->resource = null;
+    78    29x          $this->readable = false;
+    79    29x          $this->writable = false;
+    80    29x          $this->seekable = false;
     81
+    82    29x          return $resource;
     83             }
     84
     85             #[Override]
+    86   775x      public function getSize(): ?int
     87             {
+    88   775x          if ($this->string !== null) {
+    89   756x              return strlen($this->string);
     90                 }
     91
+    92    34x          if ($this->sized === false || !is_resource($this->resource)) {
+    93    10x              return null;
     94                 }
     95
+    96    29x          $stat = fstat($this->resource);
+    97    29x          $this->sized ??= $stat !== false && ($stat['mode'] & 0o170000) === 0o100000;
     98
+    99    29x          return $this->sized && $stat !== false ? $stat['size'] : null;
    100             }
    101
    102             #[Override]
+   103   195x      public function tell(): int
    104             {
+   105   195x          if ($this->string !== null) {
+   106   188x              return $this->position;
    107                 }
    108
+   109     8x          $resource = $this->usable('tell');
    110
+   111     7x          return $this->attempt('tell', static fn(): int|false => ftell($resource));
    112             }
    113
    114             #[Override]
+   115    19x      public function eof(): bool
    116             {
+   117    19x          if ($this->string !== null) {
+   118    16x              return $this->position >= strlen($this->string);
    119                 }
    120
+   121     3x          return feof($this->usable('read'));
    122             }
    123
    124             #[Override]
+   125   816x      public function isSeekable(): bool
    126             {
+   127   816x          return $this->seekable && $this->open();
    128             }
    129
    130             #[Override]
+   131   811x      public function seek(int $offset, int $whence = SEEK_SET): void
    132             {
+   133   811x          if ($this->string === null) {
+   134   553x              $resource = $this->usable('seek');
    135
+   136   551x              if (!$this->seekable) {
+   137     2x                  throw new StreamFailed('seek', 'it is not seekable');
    138                     }
    139
+   140   549x              if ($this->attempt('seek', static fn(): int => fseek($resource, $offset, $whence)) === -1) {
+   141     1x                  throw new StreamFailed('seek', 'PHP reported a failure');
    142                     }
    143
+   144   548x              return;
    145                 }
    146
+   147   440x          $position = match ($whence) {
+   148   441x              SEEK_SET => $offset,
+   149     2x              SEEK_CUR => $this->position + $offset,
+   150     2x              SEEK_END => strlen($this->string) + $offset,
+   151     1x              default => throw new StreamFailed('seek', 'whence must be SEEK_SET, SEEK_CUR or SEEK_END'),
    152                 };
    153
+   154   440x          if ($position < 0) {
+   155     1x              throw new StreamFailed('seek', 'the position would be before the start');
    156                 }
    157
+   158   439x          $this->position = $position;
    159             }
    160
    161             #[Override]
+   162   803x      public function rewind(): void
    163             {
+   164   803x          $this->seek(0);
    165             }
    166
    167             #[Override]
+   168     5x      public function isWritable(): bool
    169             {
+   170     5x          return $this->writable && $this->open();
    171             }
    172
    173             #[Override]
+   174   430x      public function write(string $string): int
    175             {
+   176   430x          $this->materialize();
+   177   430x          $resource = $this->usable('write');
    178
+   179   428x          if (!$this->writable) {
+   180     3x              throw new StreamFailed('write', 'it is not writable');
    181                 }
    182
+   183   425x          return $this->attempt('write', static fn(): int|false => fwrite($resource, $string));
    184             }
    185
    186             #[Override]
+   187    21x      public function isReadable(): bool
    188             {
+   189    21x          return $this->readable && $this->open();
    190             }
    191
    192             #[Override]
+   193   210x      public function read(int $length): string
    194             {
+   195   210x          if ($length < 0) {
+   196     1x              throw new StreamFailed('read', 'the length must not be negative');
    197                 }
    198
+   199   209x          if ($this->string !== null) {
+   200   199x              $chunk = substr($this->string, $this->position, $length);
+   201   199x              $this->position += strlen($chunk);
    202
+   203   199x              return $chunk;
    204                 }
    205
+   206    10x          $resource = $this->readableResource();
    207
+   208     5x          return $length === 0 ? '' : $this->attempt('read', static fn(): string|false => fread($resource, $length));
    209             }
    210
    211             #[Override]
+   212   514x      public function getContents(): string
    213             {
+   214   514x          if ($this->string !== null) {
+   215   120x              $contents = substr($this->string, $this->position);
+   216   120x              $this->position = strlen($this->string);
    217
+   218   120x              return $contents;
    219                 }
    220
+   221   395x          $resource = $this->readableResource();
    222
+   223   391x          return $this->attempt('read', static fn(): string|false => stream_get_contents($resource));
    224             }
    225
    226             #[Override]
+   227     4x      public function getMetadata(?string $key = null): mixed
    228             {
+   229     4x          $this->materialize();
    230
+   231     4x          $metadata = is_resource($this->resource) ? stream_get_meta_data($this->resource) : [];
    232
+   233     4x          return $key === null ? $metadata : $metadata[$key] ?? null;
    234             }
    235
    236             /** @param resource $resource */
+   237   664x      private function adopt(mixed $resource): void
    238             {
+   239   664x          $metadata = stream_get_meta_data($resource);
+   240   664x          $mode = $metadata['mode'];
+   241   664x          $this->resource = $resource;
+   242   664x          $this->readable = str_contains($mode, 'r') || str_contains($mode, '+');
+   243   664x          $this->writable = strpbrk($mode, 'waxc+') !== false;
+   244   664x          $this->seekable = $metadata['seekable'];
+   245   664x          $this->sized = match ($metadata['stream_type']) {
+   246   599x              'MEMORY', 'TEMP' => true,
+   247    36x              'STDIO', 'user-space' => null,
+   248    31x              default => false,
    249                 };
    250             }
    251
+   252   821x      private function open(): bool
    253             {
+   254   821x          return $this->string !== null || is_resource($this->resource);
    255             }
    256
+   257   459x      private function materialize(): void
    258             {
+   259   459x          if ($this->string === null) {
+   260   449x              return;
    261                 }
    262
+   263    14x          $resource = $this->attempt('open', static fn(): mixed => fopen(self::TEMP, 'w+b'));
+   264    14x          fwrite($resource, $this->string);
+   265    14x          fseek($resource, $this->position);
+   266    14x          $this->string = null;
+   267    14x          $this->adopt($resource);
    268             }
    269
    270             /** @return resource */
+   271   588x      private function usable(string $operation): mixed
    272             {
+   273   588x          if ($this->resource === null) {
+   274     9x              throw new StreamFailed($operation, 'it has been detached');
    275                 }
    276
+   277   579x          if (get_resource_type($this->resource) !== 'stream') {
+   278     2x              throw new StreamFailed($operation, 'it has been closed');
    279                 }
    280
+   281   577x          return $this->resource;
    282             }
    283
    284             /** @return resource */
+   285   404x      private function readableResource(): mixed
    286             {
+   287   404x          $resource = $this->usable('read');
    288
+   289   398x          if (!$this->readable) {
+   290     2x              throw new StreamFailed('read', 'it is not readable');
    291                 }
    292
+   293   396x          return $resource;
    294             }
    295
    296             /**
    297              * @template T
    298              * @param Closure(): (T|false) $call
    299              * @return T
    300              */
+   301   581x      private function attempt(string $operation, Closure $call): mixed
    302             {
+   303   581x          $error = null;
+   304   581x          set_error_handler(static function (int $level, string $message) use (&$error): bool {
+   305     1x              $error = $message;
    306
+   307     1x              return true;
+   308   581x          });
    309
    310                 try {
+   311   581x              $result = $call();
    312                 } finally {
+   313   581x              restore_error_handler();
    314                 }
    315
+   316   581x          if ($result === false) {
+   317     1x              throw new StreamFailed($operation, $error ?? 'PHP reported a failure');
    318                 }
    319
+   320   580x          return $result;
    321             }
    322         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
