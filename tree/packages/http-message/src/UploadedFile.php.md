[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [http-message](../README.md) / [src](README.md) / `UploadedFile.php`

# `packages/http-message/src/UploadedFile.php`

**100.0%** of lines covered: 78 of 78.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/http-message/src/UploadedFile.php) at `dafbbc2`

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
      8         use Error;
      9         use Exception;
     10         use Override;
     11         use Psr\Http\Message\StreamInterface;
     12         use Psr\Http\Message\UploadedFileInterface;
     13         use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
     14         use PsrComponents\Http\Message\Exceptions\UploadedFileMoveFailed;
     15
     16         final class UploadedFile implements UploadedFileInterface
     17         {
     18             private const array ERRORS = [UPLOAD_ERR_OK, UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION];
     19
     20             private bool $moved = false;
     21
     22             private ?string $path = null;
     23
     24             private ?StreamInterface $stream = null;
     25
+    26    32x      public function __construct(
     27                 StreamInterface|string $file,
     28                 private readonly ?int $size = null,
     29                 private readonly int $error = UPLOAD_ERR_OK,
     30                 private readonly ?string $clientFilename = null,
     31                 private readonly ?string $clientMediaType = null,
     32             ) {
+    33    32x          if (!in_array($error, self::ERRORS, true)) {
+    34     1x              throw new InvalidUploadedFile((string) $error, "{$error} is not an upload error code; use one of the UPLOAD_ERR_* constants.");
     35                 }
     36
+    37    32x          if (is_string($file)) {
+    38     6x              $this->path = $file;
     39                 } else {
+    40    27x              $this->stream = $file;
     41                 }
     42             }
     43
     44             /** @return array{stream: ?StreamInterface, size: ?int, error: int, clientFilename: ?string, clientMediaType: ?string, moved: bool} */
+    45     3x      public function __serialize(): array
     46             {
+    47     3x          if ($this->path !== null) {
+    48     1x              throw new Exception(\sprintf("Serialization of '%s' is not allowed for a file on disk, which PHP deletes when the request ends; build the upload from a stream to serialize it", self::class));
     49                 }
     50
+    51     2x          return [
+    52     2x              'stream' => $this->stream,
+    53     2x              'size' => $this->size,
+    54     2x              'error' => $this->error,
+    55     2x              'clientFilename' => $this->clientFilename,
+    56     2x              'clientMediaType' => $this->clientMediaType,
+    57     2x              'moved' => $this->moved,
+    58     2x          ];
     59             }
     60
     61             /** @param array<array-key, mixed> $data */
+    62     3x      public function __unserialize(array $data): void
     63             {
+    64     3x          $stream = $data['stream'] ?? null;
+    65     3x          $size = $data['size'] ?? null;
+    66     3x          $error = $data['error'] ?? null;
+    67     3x          $clientFilename = $data['clientFilename'] ?? null;
+    68     3x          $clientMediaType = $data['clientMediaType'] ?? null;
+    69     3x          $moved = $data['moved'] ?? null;
     70
+    71     3x          if (!$stream instanceof StreamInterface || !\is_int($error) || !\is_bool($moved) || ($size !== null && !\is_int($size)) || ($clientFilename !== null && !\is_string($clientFilename)) || ($clientMediaType !== null && !\is_string($clientMediaType))) {
+    72     2x              throw new Error(\sprintf('Invalid serialization data for %s object', self::class));
     73                 }
     74
+    75     2x          if (!in_array($error, self::ERRORS, true)) {
+    76     1x              throw new InvalidUploadedFile((string) $error, "{$error} is not an upload error code; use one of the UPLOAD_ERR_* constants.");
     77                 }
     78
+    79     2x          $this->stream = $stream;
+    80     2x          $this->size = $size;
+    81     2x          $this->error = $error;
+    82     2x          $this->clientFilename = $clientFilename;
+    83     2x          $this->clientMediaType = $clientMediaType;
+    84     2x          $this->moved = $moved;
     85             }
     86
     87             #[Override]
+    88    16x      public function getStream(): StreamInterface
     89             {
+    90    16x          $this->available();
     91
+    92    15x          if (!$this->stream instanceof StreamInterface) {
+    93     2x              $path = (string) $this->path;
+    94     2x              $this->stream = new Stream(self::attempt(null, static fn(): mixed => fopen($path, 'rb')));
     95                 }
     96
+    97    14x          return $this->stream;
     98             }
     99
    100             #[Override]
+   101    12x      public function moveTo(string $targetPath): void
    102             {
+   103    12x          $this->available();
    104
+   105    11x          if ($targetPath === '') {
+   106     1x              throw new InvalidUploadedFile('', 'moveTo() needs a target path; got an empty string.');
    107                 }
    108
+   109    10x          $path = $this->path;
    110
+   111    10x          if ($path === null) {
+   112     9x              self::copy($this->getStream(), $targetPath);
    113                 } else {
+   114     2x              $this->stream?->close();
+   115     2x              self::attempt($targetPath, static fn(): bool => PHP_SAPI === 'cli' ? rename($path, $targetPath) : move_uploaded_file($path, $targetPath));
    116                 }
    117
+   118     7x          $this->moved = true;
    119             }
    120
    121             #[Override]
+   122     8x      public function getSize(): ?int
    123             {
+   124     8x          return $this->size;
    125             }
    126
    127             #[Override]
+   128     7x      public function getError(): int
    129             {
+   130     7x          return $this->error;
    131             }
    132
    133             #[Override]
+   134     6x      public function getClientFilename(): ?string
    135             {
+   136     6x          return $this->clientFilename;
    137             }
    138
    139             #[Override]
+   140     5x      public function getClientMediaType(): ?string
    141             {
+   142     5x          return $this->clientMediaType;
    143             }
    144
+   145    17x      private function available(): void
    146             {
+   147    17x          if ($this->moved) {
+   148     3x              throw new UploadedFileMoveFailed(null, 'it has already been moved');
    149                 }
    150
+   151    17x          if ($this->error !== UPLOAD_ERR_OK) {
+   152     1x              throw new UploadedFileMoveFailed(null, "the upload failed with error {$this->error}");
    153                 }
    154             }
    155
+   156     9x      private static function copy(StreamInterface $stream, string $targetPath): void
    157             {
+   158     9x          $target = self::attempt($targetPath, static fn(): mixed => fopen($targetPath, 'wb'));
+   159     8x          $complete = false;
    160
    161                 try {
+   162     8x              if ($stream->isSeekable()) {
+   163     8x                  $stream->rewind();
    164                     }
    165
+   166     8x              while (!$stream->eof()) {
+   167     8x                  $chunk = $stream->read(8192);
    168
+   169     8x                  if (self::attempt($targetPath, static fn(): int|false => fwrite($target, $chunk)) !== strlen($chunk)) {
+   170     1x                      throw new UploadedFileMoveFailed($targetPath, 'the target accepted only part of the file');
    171                         }
    172                     }
    173
+   174     6x              $complete = true;
    175                 } finally {
+   176     8x              fclose($target);
    177
+   178     8x              if (!$complete) {
+   179     2x                  self::discard($targetPath);
    180                     }
    181                 }
    182             }
    183
+   184     2x      private static function discard(string $path): void
    185             {
+   186     2x          set_error_handler(static fn(): bool => true);
    187
    188                 try {
+   189     2x              unlink($path);
    190                 } finally {
+   191     2x              restore_error_handler();
    192                 }
    193             }
    194
    195             /**
    196              * @template T
    197              * @param Closure(): (T|false) $call
    198              * @return T
    199              */
+   200    11x      private static function attempt(?string $target, Closure $call): mixed
    201             {
+   202    11x          $error = 'PHP reported a failure';
+   203    11x          set_error_handler(static function (int $level, string $message) use (&$error): bool {
+   204     3x              $error = $message;
    205
+   206     3x              return true;
+   207    11x          });
    208
    209                 try {
+   210    11x              $result = $call();
    211                 } finally {
+   212    11x              restore_error_handler();
    213                 }
    214
+   215    11x          if ($result === false) {
+   216     3x              throw new UploadedFileMoveFailed($target, $error);
    217                 }
    218
+   219     9x          return $result;
    220             }
    221         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
