[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Monorepo](README.md) / `Validator.php`

# `tools/src/Monorepo/Validator.php`

**100.0%** of lines covered: 196 of 196.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/tools/src/Monorepo/Validator.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\Tools\Monorepo;
      6
      7         use FilesystemIterator;
      8         use JsonException;
      9         use PhpParser\ErrorHandler\Collecting;
     10         use PhpParser\Node\Stmt\ClassLike;
     11         use PhpParser\Node\Stmt\Namespace_;
     12         use PhpParser\ParserFactory;
     13         use PsrComponents\Tools\Docs\Markdown;
     14         use RecursiveDirectoryIterator;
     15         use RecursiveIteratorIterator;
     16         use SplFileInfo;
     17
     18         final readonly class Validator
     19         {
     20             private const array LICENSE = ['MIT', 'Apache-2.0'];
     21
     22             private const string PHP = '^8.5';
     23
     24             private const string DEPENDENCY = '/^(php|ext-[a-z0-9_]+|psr\/[a-z0-9-]+|psr-components\/[a-z0-9-]+)$/';
     25
     26             private const string TEMPLATE = 'tools/templates/close-pull-request.yml';
     27
     28             private const string WORKFLOW = '.github/workflows/close-pull-request.yml';
     29
     30             private const string CI = '.github/workflows/ci.yml';
     31
     32             private const array SECTIONS = ['Installation', 'Quickstart', 'Usage', 'Testing', 'Errors'];
     33
     34             private const array REQUIRED_SECTIONS = ['Installation' => null, 'Quickstart' => 'src', 'Testing' => 'src/Testing', 'Errors' => 'src/Exceptions'];
     35
     36             private const array OPTIONAL_SECTIONS = ['Quickstart', 'Usage', 'Testing'];
     37
     38             private const array ERRORS_COLUMNS = ['Exception', 'Thrown when'];
     39
+    40    61x      public function __construct(public string $root) {}
     41
     42             /**
     43              * @return list<Violation>
     44              */
+    45    61x      public function validate(): array
     46             {
+    47    61x          $rootManifest = self::decode($this->root . '/composer.json') ?? [];
+    48    61x          $alias = self::branchAlias($rootManifest);
+    49    61x          $manifests = [];
     50
+    51    61x          foreach ($this->packages() as $package) {
+    52    60x              $manifests[$package] = self::decode("{$this->root}/packages/{$package}/composer.json");
     53                 }
     54
+    55    61x          $namespaces = [];
     56
+    57    61x          foreach ($manifests as $package => $manifest) {
+    58    60x              if (null !== $manifest) {
+    59    57x                  foreach (array_keys(self::psr4($manifest)) as $namespace) {
+    60    57x                      $namespaces[(string) $namespace][] = $package;
     61                         }
     62                     }
     63                 }
     64
+    65    61x          $published = $this->published();
+    66    61x          $metapackages = array_keys(array_filter($manifests, static fn(?array $manifest): bool => 'metapackage' === ($manifest['type'] ?? null)));
+    67    61x          $violations = [];
     68
+    69    61x          foreach ($manifests as $package => $manifest) {
+    70    60x              if (null === $manifest) {
+    71     3x                  $violations[] = new Violation($package, 'json', 'composer.json is missing or is not valid JSON.');
     72
+    73     3x                  continue;
     74                     }
     75
+    76    57x              array_push(
+    77    57x                  $violations,
+    78    57x                  ...$this->checkPackage($package, $manifest, $rootManifest, $alias, array_keys($manifests), $namespaces, $metapackages, $published),
+    79    57x              );
     80                 }
     81
+    82    61x          return $violations;
     83             }
     84
     85             /**
     86              * @param array<array-key, mixed> $manifest
     87              * @param array<array-key, mixed> $rootManifest
     88              * @param list<string> $packages
     89              * @param array<string, list<string>> $namespaces
     90              * @param list<string> $metapackages
     91              * @param list<string> $published
     92              *
     93              * @return list<Violation>
     94              */
+    95    57x      private function checkPackage(string $package, array $manifest, array $rootManifest, ?string $alias, array $packages, array $namespaces, array $metapackages, array $published): array
     96             {
+    97    57x          $directory = "{$this->root}/packages/{$package}";
+    98    57x          $metapackage = in_array($package, $metapackages, true);
+    99    57x          $found = [];
+   100    57x          $add = static function (string $rule, string $message) use (&$found, $package): void {
+   101    44x              $found[] = new Violation($package, $rule, $message);
+   102    57x          };
    103
+   104    57x          if ("psr-components/{$package}" !== ($manifest['name'] ?? null)) {
+   105     2x              $add('name', "Package name must be \"psr-components/{$package}\"; found " . self::show($manifest['name'] ?? null) . '.');
    106                 }
    107
+   108    57x          if (self::LICENSE !== ($manifest['license'] ?? null)) {
+   109     2x              $add('license', 'License must be ' . self::show(self::LICENSE) . '; found ' . self::show($manifest['license'] ?? null) . '.');
    110                 }
    111
+   112    57x          $require = self::map($manifest['require'] ?? null);
    113
+   114    57x          if (self::PHP !== ($require['php'] ?? null)) {
+   115     2x              $add('php', 'require.php must be "' . self::PHP . '"; found ' . self::show($require['php'] ?? null) . '.');
    116                 }
    117
+   118    57x          foreach (array_keys($require) as $dependency) {
+   119    57x              $dependency = (string) $dependency;
    120
+   121    57x              if (1 !== preg_match(self::DEPENDENCY, $dependency)) {
+   122     1x                  $add('dependencies', "\"{$dependency}\" is not allowed; packages may require only php, ext-*, psr/* and psr-components/* packages.");
    123                     }
    124                 }
    125
+   126    57x          foreach (array_keys($require) as $dependency) {
+   127    57x              $constraint = self::string($require[$dependency]);
+   128    57x              $dependency = (string) $dependency;
    129
+   130    57x              if (!str_starts_with($dependency, 'psr-components/')) {
+   131    57x                  continue;
    132                     }
    133
+   134    15x              if (!in_array(substr($dependency, strlen('psr-components/')), $packages, true)) {
+   135     1x                  $add('sibling', "\"{$dependency}\" is not a package in this repository.");
    136
+   137     1x                  continue;
    138                     }
    139
+   140    14x              $expected = self::siblingConstraint($alias, $metapackage);
    141
+   142    14x              if ($expected !== $constraint) {
+   143     4x                  $add('sibling', "\"{$dependency}\" must be required as " . self::show($expected) . '; found ' . self::show($constraint) . '.');
    144                     }
    145                 }
    146
+   147    57x          $packageAlias = self::branchAlias($manifest);
    148
+   149    57x          if ($alias !== $packageAlias) {
+   150     2x              $add('version', 'extra.branch-alias.dev-main must be ' . self::show($alias) . ' to match the root; found ' . self::show($packageAlias) . '.');
    151                 }
    152
+   153    57x          $psr4 = self::psr4($manifest);
    154
+   155    57x          if ($metapackage) {
+   156    13x              if (array_key_exists('autoload', $manifest)) {
+   157     1x                  $add('metapackage', 'A metapackage holds no code; remove "autoload".');
    158                     }
    159
+   160    13x              if (is_dir("{$directory}/src")) {
+   161     1x                  $add('metapackage', 'A metapackage holds no code; remove src/.');
    162                     }
    163
+   164    13x              $missing = array_filter(
+   165    13x                  $published,
+   166    13x                  static fn(string $other): bool => !in_array($other, $metapackages, true) && !array_key_exists("psr-components/{$other}", $require),
+   167    13x              );
    168
+   169    13x              sort($missing);
    170
+   171    13x              if ([] !== $missing) {
+   172     2x                  $add('metapackage', 'A metapackage must require every package in the split matrix of ' . self::CI . '; missing ' . implode(', ', array_map(static fn(string $other): string => "\"psr-components/{$other}\"", $missing)) . '.');
    173                     }
    174
+   175    13x              foreach (array_keys($require) as $dependency) {
+   176    13x                  $sibling = substr((string) $dependency, strlen('psr-components/'));
    177
+   178    13x                  if (str_starts_with((string) $dependency, 'psr-components/') && in_array($sibling, $packages, true) && !in_array($sibling, $published, true)) {
+   179     1x                      $add('metapackage', "A metapackage may require only published packages; \"{$dependency}\" has no entry in the split matrix of " . self::CI . '.');
    180                         }
    181                     }
+   182    57x          } elseif (1 !== count($psr4)) {
+   183     1x              $add('autoload', 'autoload.psr-4 must have exactly one entry; found ' . count($psr4) . '.');
    184                 } else {
+   185    56x              $namespace = (string) array_key_first($psr4);
+   186    56x              $path = $psr4[$namespace];
    187
+   188    56x              if (!str_starts_with($namespace, 'PsrComponents\\')) {
+   189     1x                  $add('autoload', 'The PSR-4 namespace must start with "PsrComponents\\"; found "' . $namespace . '".');
+   190    55x              } elseif ('src/' !== $path) {
+   191     1x                  $add('autoload', "PSR-4 namespace \"{$namespace}\" must map to \"src/\"; found " . self::show($path) . '.');
    192                     }
    193
+   194    56x              foreach ($namespaces[$namespace] ?? [] as $other) {
+   195    56x                  if ($other !== $package) {
+   196     1x                      $add('autoload', "PSR-4 namespace \"{$namespace}\" is also used by \"{$other}\".");
    197                         }
    198                     }
    199                 }
    200
+   201    57x          if (!is_file("{$directory}/README.md")) {
+   202     2x              $add('files', 'README.md is missing.');
    203                 }
    204
+   205    57x          foreach (['LICENSE-MIT', 'LICENSE-APACHE'] as $licenseFile) {
+   206    57x              if (!self::identical("{$directory}/{$licenseFile}", "{$this->root}/{$licenseFile}")) {
+   207     1x                  $add('files', "{$licenseFile} must be identical to the root copy.");
    208                     }
    209                 }
    210
+   211    57x          if (!self::identical("{$directory}/" . self::WORKFLOW, "{$this->root}/" . self::TEMPLATE)) {
+   212     1x              $add('files', self::WORKFLOW . ' must be identical to ' . self::TEMPLATE . '.');
    213                 }
    214
+   215    57x          $phpunit = is_file("{$this->root}/phpunit.xml.dist") ? (string) file_get_contents("{$this->root}/phpunit.xml.dist") : '';
    216
+   217    57x          if (!$metapackage && !str_contains($phpunit, "<directory>packages/{$package}/tests</directory>")) {
+   218     1x              $add('testsuite', "phpunit.xml.dist has no <directory>packages/{$package}/tests</directory> entry.");
    219                 }
    220
+   221    57x          $requireDev = self::map($rootManifest['require-dev'] ?? null);
    222
+   223    57x          if ('@dev' !== ($requireDev["psr-components/{$package}"] ?? null)) {
+   224     2x              $add('root', "Root composer.json require-dev must contain \"psr-components/{$package}\": \"@dev\".");
    225                 }
    226
+   227    57x          if (is_file("{$directory}/README.md")) {
+   228    55x              $readme = (string) file_get_contents("{$directory}/README.md");
    229
+   230    55x              foreach ([...self::sectionProblems($readme, $directory), ...self::errorsProblems($readme, $directory)] as $message) {
+   231    16x                  $add('readme', $message);
    232                     }
    233                 }
    234
+   235    57x          if (is_dir("{$directory}/src")) {
+   236    57x              foreach (self::unmarkedInternals($directory) as $message) {
+   237     2x                  $add('internal', $message);
    238                     }
    239                 }
    240
+   241    57x          return $found;
    242             }
    243
    244             /**
    245              * @return list<string>
    246              */
+   247    57x      private static function unmarkedInternals(string $directory): array
    248             {
+   249    57x          $parser = new ParserFactory()->createForNewestSupportedVersion();
+   250    57x          $paths = [];
    251
    252                 /** @var iterable<SplFileInfo> $files */
+   253    57x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$directory}/src", FilesystemIterator::SKIP_DOTS));
    254
+   255    57x          foreach ($files as $file) {
+   256    57x              if ('php' === $file->getExtension()) {
+   257    57x                  $paths[] = $file->getPathname();
    258                     }
    259                 }
    260
+   261    57x          sort($paths);
+   262    57x          $problems = [];
    263
+   264    57x          foreach ($paths as $path) {
+   265    57x              foreach ($parser->parse((string) file_get_contents($path), new Collecting()) ?? [] as $namespace) {
+   266    57x                  if (!$namespace instanceof Namespace_ || !in_array('Internal', $namespace->name?->getParts() ?? [], true)) {
+   267    57x                      continue;
    268                         }
    269
+   270    57x                  foreach ($namespace->stmts as $type) {
+   271    57x                      if ($type instanceof ClassLike && !str_contains((string) $type->getDocComment()?->getText(), '@internal')) {
+   272     2x                          $problems[] = substr($path, strlen($directory) + 1) . " declares {$type->name?->toString()} without @internal.";
    273                             }
    274                         }
    275                     }
    276                 }
    277
+   278    57x          return $problems;
    279             }
    280
    281             /**
    282              * @return list<string>
    283              */
+   284    55x      private static function sectionProblems(string $readme, string $directory): array
    285             {
+   286    55x          $problems = [];
+   287    55x          $seen = [];
+   288    55x          $furthest = null;
    289
+   290    55x          foreach (Markdown::headings($readme, 2) as $heading) {
+   291    55x              $rank = array_search($heading, self::SECTIONS, true);
    292
+   293    55x              if (false === $rank) {
+   294     2x                  $problems[] = "README.md has a \"## {$heading}\" section; the only sections allowed are " . implode(', ', self::SECTIONS) . '.';
+   295    55x              } elseif (in_array($heading, $seen, true)) {
+   296     1x                  $problems[] = "README.md has more than one \"## {$heading}\" section.";
+   297    55x              } elseif (null !== $furthest && $rank < array_search($furthest, self::SECTIONS, true)) {
+   298     1x                  $problems[] = "README.md has \"## {$heading}\" after \"## {$furthest}\"; sections must follow the order " . implode(', ', self::SECTIONS) . '.';
+   299     1x                  $seen[] = $heading;
    300                     } else {
+   301    55x                  $seen[] = $heading;
+   302    55x                  $furthest = $heading;
    303                     }
    304                 }
    305
+   306    55x          foreach (self::REQUIRED_SECTIONS as $section => $source) {
+   307    55x              $required = null === $source || is_dir("{$directory}/{$source}");
    308
+   309    55x              if ($required && !in_array($section, $seen, true)) {
+   310     5x                  $problems[] = "README.md is missing a \"## {$section}\" section.";
+   311    55x              } elseif (!$required && !in_array($section, self::OPTIONAL_SECTIONS, true) && in_array($section, $seen, true)) {
+   312     2x                  $problems[] = "README.md has a \"## {$section}\" section, but the package has no {$source}/.";
    313                     }
    314                 }
    315
+   316    55x          return $problems;
    317             }
    318
    319             /**
    320              * @return list<string>
    321              */
+   322    55x      private static function errorsProblems(string $readme, string $directory): array
    323             {
+   324    55x          if (!is_dir("{$directory}/src/Exceptions") || !in_array('Errors', Markdown::headings($readme, 2), true)) {
+   325    20x              return [];
    326                 }
    327
+   328    52x          $rows = self::errorsTable($readme);
    329
+   330    52x          if (self::ERRORS_COLUMNS !== ($rows[0] ?? null)) {
+   331     3x              return ['README.md\'s "## Errors" section must start its table with the columns ' . implode(' | ', self::ERRORS_COLUMNS) . '.'];
    332                 }
    333
+   334    49x          $named = implode("\n", array_map(static fn(array $row): string => $row[0], array_slice($rows, 1)));
+   335    49x          $problems = [];
    336
+   337    49x          foreach (self::exceptions("{$directory}/src/Exceptions") as $exception) {
+   338    49x              if (1 !== preg_match('/(?<![\w\\\\])' . preg_quote($exception, '/') . '(?!\w)/', $named)) {
+   339     3x                  $problems[] = "README.md's \"## Errors\" table does not name {$exception}.";
    340                     }
    341                 }
    342
+   343    49x          return $problems;
    344             }
    345
    346             /**
    347              * @return list<list<string>>
    348              */
+   349    52x      private static function errorsTable(string $readme): array
    350             {
+   351    52x          $inErrors = false;
+   352    52x          $rows = [];
    353
+   354    52x          foreach (Markdown::lines($readme) as $line) {
+   355    52x              if (1 === preg_match('/^ {0,3}##[ \t]+(.+?)[ \t]*$/', $line, $matches)) {
+   356    52x                  $inErrors = 'Errors' === $matches[1] && [] === $rows;
    357
+   358    52x                  continue;
    359                     }
    360
+   361    52x              if ($inErrors && str_starts_with(ltrim($line), '|')) {
+   362    50x                  $cells = array_map(trim(...), explode('|', trim(trim($line), '|')));
    363
+   364    50x                  if (1 !== preg_match('/^[\s|:-]+$/', $line)) {
+   365    50x                      $rows[] = $cells;
    366                         }
    367
+   368    50x                  continue;
    369                     }
    370
+   371    52x              if ([] !== $rows) {
+   372    50x                  break;
    373                     }
    374                 }
    375
+   376    52x          return $rows;
    377             }
    378
    379             /**
    380              * @return list<string>
    381              */
+   382    49x      private static function exceptions(string $directory): array
    383             {
+   384    49x          $names = [];
    385
    386                 /** @var iterable<SplFileInfo> $files */
+   387    49x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    388
+   389    49x          foreach ($files as $file) {
+   390    49x              if ('php' === $file->getExtension()) {
+   391    49x                  $names[] = $file->getBasename('.php');
    392                     }
    393                 }
    394
+   395    49x          sort($names);
    396
+   397    49x          return $names;
    398             }
    399
    400             /**
    401              * @return list<string>
    402              */
+   403    61x      private function published(): array
    404             {
+   405    61x          $ci = is_file("{$this->root}/" . self::CI) ? (string) file_get_contents("{$this->root}/" . self::CI) : '';
+   406    61x          preg_match_all('/^\s*-\s*package:\s*([a-z0-9-]+)\s*$/m', $ci, $matches);
    407
+   408    61x          return $matches[1];
    409             }
    410
    411             /**
    412              * @return list<string>
    413              */
+   414    61x      private function packages(): array
    415             {
+   416    61x          $packages = [];
    417
+   418    61x          $directories = glob($this->root . '/packages/*', GLOB_ONLYDIR);
    419
+   420    61x          foreach (false === $directories ? [] : $directories as $directory) {
+   421    60x              $packages[] = basename($directory);
    422                 }
    423
+   424    61x          sort($packages);
    425
+   426    61x          return $packages;
    427             }
    428
    429             /**
    430              * @return array<array-key, mixed>|null
    431              */
+   432    61x      private static function decode(string $path): ?array
    433             {
+   434    61x          if (!is_file($path)) {
+   435     1x              return null;
    436                 }
    437
    438                 try {
+   439    61x              return self::arrayOrNull(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
+   440     1x          } catch (JsonException) {
+   441     1x              return null;
    442                 }
    443             }
    444
    445             /**
    446              * @return array<array-key, mixed>|null
    447              */
+   448    61x      private static function arrayOrNull(mixed $value): ?array
    449             {
+   450    61x          return is_array($value) ? $value : null;
    451             }
    452
    453             /**
    454              * @return array<array-key, mixed>
    455              */
+   456    61x      private static function map(mixed $value): array
    457             {
+   458    61x          return is_array($value) ? $value : [];
    459             }
    460
+   461    61x      private static function string(mixed $value): ?string
    462             {
+   463    61x          return is_string($value) ? $value : null;
    464             }
    465
    466             /**
    467              * @param array<array-key, mixed> $manifest
    468              */
+   469    61x      private static function branchAlias(array $manifest): ?string
    470             {
+   471    61x          return self::string(self::map(self::map($manifest['extra'] ?? null)['branch-alias'] ?? null)['dev-main'] ?? null);
    472             }
    473
    474             /**
    475              * @param array<array-key, mixed> $manifest
    476              *
    477              * @return array<array-key, string|null>
    478              */
+   479    57x      private static function psr4(array $manifest): array
    480             {
+   481    57x          return array_map(self::string(...), self::map(self::map($manifest['autoload'] ?? null)['psr-4'] ?? null));
    482             }
    483
+   484    14x      private static function siblingConstraint(?string $alias, bool $metapackage): ?string
    485             {
+   486    14x          if (null === $alias || 1 !== preg_match('/^(\d+\.\d+)\.x-dev$/', $alias, $matches)) {
+   487     1x              return null;
    488                 }
    489
+   490    13x          return $metapackage ? "~{$matches[1]}.0" : '^' . $matches[1];
    491             }
    492
+   493    57x      private static function identical(string $path, string $reference): bool
    494             {
+   495    57x          return is_file($path) && is_file($reference) && file_get_contents($path) === file_get_contents($reference);
    496             }
    497
+   498    11x      private static function show(mixed $value): string
    499             {
+   500    11x          return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    501             }
    502         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
