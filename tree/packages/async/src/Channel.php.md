[psr-components/psr-components](../../../../README.md) / [packages](../../README.md) / [async](../README.md) / [src](README.md) / `Channel.php`

# `packages/async/src/Channel.php`

**100.0%** of lines covered: 93 of 93.

[View on GitHub](https://github.com/psr-components/psr-components/blob/2b67f7238d857c50d45619720f824a7cd25b920b/packages/async/src/Channel.php) at `2b67f72`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | added | 100.0% | [#102 feat\(async\): add the core runtime](https://github.com/psr-components/psr-components/pull/102) |

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Async;
      6
      7         use Generator;
      8         use IteratorAggregate;
      9         use Override;
     10         use PsrComponents\Async\Exceptions\ChannelClosed;
     11         use PsrComponents\Async\Exceptions\InvalidOption;
     12         use PsrComponents\Async\Internal\Loop;
     13         use PsrComponents\Async\Internal\Queue;
     14         use PsrComponents\Async\Internal\Selection;
     15         use PsrComponents\Async\Internal\Strand;
     16         use PsrComponents\Async\Internal\Waiter;
     17
     18         /**
     19          * @template T
     20          * @implements IteratorAggregate<int, T>
     21          */
     22         final class Channel implements IteratorAggregate
     23         {
     24             /** @var array<int, T> */
     25             private array $buffer = [];
     26
     27             private int $head = 0;
     28
     29             private bool $closed = false;
     30
     31             private readonly Queue $senders;
     32
     33             private readonly Queue $receivers;
     34
+    35    26x      public function __construct(private readonly int $capacity = 0)
     36             {
+    37    26x          if ($capacity < 0) {
+    38     1x              throw new InvalidOption('capacity', sprintf('must be at least 0, not %d; pass 0 for a channel whose every send waits for a receiver', $capacity));
     39                 }
     40
+    41    25x          $this->senders = new Queue();
+    42    25x          $this->receivers = new Queue();
     43             }
     44
     45             /** @param T $value */
+    46    24x      public function send(mixed $value): void
     47             {
+    48    24x          $strand = Loop::strand();
     49
+    50    24x          if (!$strand instanceof Strand) {
+    51     5x              Loop::outside(function () use ($value): void {
+    52     5x                  $this->send($value);
+    53     5x              });
     54
+    55     5x              return;
     56                 }
     57
+    58    24x          $loop = $strand->loop;
     59
+    60    24x          if (!$this->closed && (count($this->buffer) < $this->capacity || !$this->receivers->isEmpty())) {
+    61    20x              $loop->tick();
     62                 }
     63
+    64    24x          if ($this->closed) {
+    65     1x              throw new ChannelClosed(true);
     66                 }
     67
+    68    24x          while (($receiver = $this->receivers->shift()) instanceof Waiter) {
+    69     8x              if ($receiver instanceof Strand) {
+    70     4x                  $receiver->loop->wake($receiver, $value);
     71
+    72     4x                  return;
     73                     }
     74
+    75     7x              if ($receiver instanceof Selection && $receiver->strand->state === Strand::WAITING) {
+    76     7x                  $receiver->strand->loop->wake($receiver->strand, [$receiver->key, $value]);
     77
+    78     7x                  return;
     79                     }
     80                 }
     81
+    82    21x          if (count($this->buffer) < $this->capacity) {
+    83    15x              $this->buffer[] = $value;
     84
+    85    15x              return;
     86                 }
     87
+    88    10x          $strand->value = $value;
     89
     90                 try {
+    91    10x              $loop->park($this->senders);
     92                 } finally {
+    93    10x              $strand->value = null;
     94                 }
     95             }
     96
     97             /** @return T */
+    98    17x      public function receive(): mixed
     99             {
+   100    17x          $strand = Loop::strand();
    101
+   102    17x          if (!$strand instanceof Strand) {
+   103     5x              return Loop::outside(fn(): mixed => $this->receive());
    104                 }
    105
+   106    17x          if ($this->buffer !== [] || !$this->senders->isEmpty()) {
+   107    14x              $strand->loop->tick();
    108
+   109    14x              if ($this->buffer !== [] || !$this->senders->isEmpty()) {
+   110    14x                  return $this->take();
    111                     }
    112                 }
    113
+   114     8x          if ($this->closed) {
+   115     3x              throw new ChannelClosed(false);
    116                 }
    117
    118                 /** @var T */
+   119     6x          return $strand->loop->park($this->receivers);
    120             }
    121
+   122     8x      public function close(): void
    123             {
+   124     8x          if ($this->closed) {
+   125     1x              return;
    126                 }
    127
+   128     8x          $this->closed = true;
    129
+   130     8x          while (($sender = $this->senders->shift()) instanceof Strand) {
+   131     1x              $sender->loop->fail($sender, new ChannelClosed(true));
    132                 }
    133
+   134     8x          while (($receiver = $this->receivers->shift()) instanceof Waiter) {
+   135     5x              if ($receiver instanceof Strand) {
+   136     2x                  $receiver->loop->fail($receiver, new ChannelClosed(false));
+   137     3x              } elseif ($receiver instanceof Selection) {
+   138     3x                  $receiver->strand->loop->wake($receiver->strand);
    139                     }
    140                 }
    141             }
    142
    143             /** @return Generator<int, T, mixed, void> */
    144             #[Override]
+   145     2x      public function getIterator(): Generator
    146             {
+   147     2x          for ($key = 0; ; ++$key) {
    148                     try {
+   149     2x                  $value = $this->receive();
+   150     2x              } catch (ChannelClosed) {
+   151     2x                  return;
    152                     }
    153
+   154     2x              yield $key => $value;
    155                 }
    156             }
    157
    158             /**
    159              * @param Channel<mixed> ...$from
    160              * @return array{int|string, mixed}
    161              */
+   162    15x      public static function select(Channel ...$from): array
    163             {
+   164    15x          if ($from === []) {
+   165     1x              throw new InvalidOption('from', 'must hold at least one channel, since a select on none could never receive a value');
    166                 }
    167
+   168    14x          $strand = Loop::strand();
    169
+   170    14x          if (!$strand instanceof Strand) {
+   171     4x              return Loop::outside(static fn(): array => self::select(...$from));
    172                 }
    173
+   174    14x          $loop = $strand->loop;
+   175    14x          $ticked = false;
    176
    177                 for (;;) {
+   178    14x              $open = false;
    179
+   180    14x              foreach ($from as $key => $channel) {
+   181    14x                  if ($channel->buffer !== [] || !$channel->senders->isEmpty()) {
+   182     6x                      if ($ticked) {
+   183     6x                          return [$key, $channel->take()];
    184                             }
    185
+   186     6x                      $ticked = true;
+   187     6x                      $loop->tick();
    188
+   189     6x                      continue 2;
    190                         }
    191
+   192    12x                  $open = $open || !$channel->closed;
    193                     }
    194
+   195     9x              if (!$open) {
+   196     1x                  throw new ChannelClosed(false);
    197                     }
    198
+   199     9x              $waiting = [];
    200
+   201     9x              foreach ($from as $key => $channel) {
+   202     9x                  if (!$channel->closed) {
+   203     9x                      $selection = new Selection($strand, $key);
+   204     9x                      $channel->receivers->push($selection);
+   205     9x                      $waiting[] = $selection;
    206                         }
    207                     }
    208
    209                     try {
    210                         /** @var ?array{int|string, mixed} $chosen */
+   211     9x                  $chosen = $loop->park();
    212                     } finally {
+   213     9x                  foreach ($waiting as $selection) {
+   214     9x                      $selection->queue?->remove($selection);
    215                         }
    216                     }
    217
+   218     8x              if ($chosen !== null) {
+   219    14x                  return $chosen;
    220                     }
    221                 }
    222             }
    223
    224             /** @return T */
+   225    18x      private function take(): mixed
    226             {
+   227    18x          $sender = $this->senders->shift();
    228
+   229    18x          if ($this->buffer === [] && $sender instanceof Strand) {
    230                     /** @var T $value */
+   231     4x              $value = $sender->value;
    232                 } else {
+   233    14x              $value = $this->buffer[$this->head];
+   234    14x              unset($this->buffer[$this->head++]);
    235
+   236    14x              if (!$sender instanceof Strand) {
+   237    14x                  return $value;
    238                     }
    239
    240                     /** @var T $moved */
+   241     3x              $moved = $sender->value;
+   242     3x              $this->buffer[] = $moved;
    243                 }
    244
+   245     7x          $sender->loop->wake($sender);
    246
+   247     7x          return $value;
    248             }
    249         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
