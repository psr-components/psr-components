[psr-components/psr-components](../../../../README.md) / [tools](../../README.md) / [src](../README.md) / [Monorepo](README.md) / `Validator.php`

# `tools/src/Monorepo/Validator.php`

**100.0%** of lines covered: 273 of 273.

[View on GitHub](https://github.com/psr-components/psr-components/blob/d0ca37c33804438b158c84d5ad6f31ce13c67bfd/tools/src/Monorepo/Validator.php) at `d0ca37c`

## Uncovered lines

None.

## History

| Date | Change | Coverage | Pull request |
| :--- | ---: | ---: | :--- |
| 2026-12-26 | no change | 100.0% | [#101 ci: give each split job only its own deploy key](https://github.com/psr-components/psr-components/pull/101) |
| 2026-12-23 | no change | 100.0% | [#66 feat\(http-client\): run the QUIC transport for HTTP/3 in the optional psr\_http extension](https://github.com/psr-components/psr-components/pull/66) |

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
     30             private const string SPLIT = '.github/workflows/split.yml';
     31
     32             private const array SECTIONS = ['Installation', 'Quickstart', 'Usage', 'Testing', 'Errors'];
     33
     34             private const array REQUIRED_SECTIONS = ['Installation' => null, 'Quickstart' => 'src', 'Testing' => 'src/Testing', 'Errors' => 'src/Exceptions'];
     35
     36             private const array OPTIONAL_SECTIONS = ['Quickstart', 'Usage', 'Testing'];
     37
     38             private const array ERRORS_COLUMNS = ['Exception', 'Thrown when'];
     39
+    40    88x      public function __construct(public string $root) {}
     41
     42             /**
     43              * @return list<Violation>
     44              */
+    45    88x      public function validate(): array
     46             {
+    47    88x          $rootManifest = self::decode($this->root . '/composer.json') ?? [];
+    48    88x          $alias = self::branchAlias($rootManifest);
+    49    88x          $manifests = [];
     50
+    51    88x          foreach ($this->packages() as $package) {
+    52    87x              $manifests[$package] = self::decode("{$this->root}/packages/{$package}/composer.json");
     53                 }
     54
+    55    88x          $namespaces = [];
     56
+    57    88x          foreach ($manifests as $package => $manifest) {
+    58    87x              if (null !== $manifest) {
+    59    84x                  foreach (array_keys(self::psr4($manifest)) as $namespace) {
+    60    84x                      $namespaces[(string) $namespace][] = $package;
     61                         }
     62                     }
     63                 }
     64
+    65    88x          $extensions = $this->extensions();
+    66    88x          $splits = $this->splits();
+    67    88x          $extensionEntries = array_map(static fn(string $extension): string => "ext-{$extension}", $extensions);
+    68    88x          $published = array_values(array_diff(array_keys($splits), $extensionEntries));
+    69    88x          $metapackages = array_keys(array_filter($manifests, static fn(?array $manifest): bool => 'metapackage' === ($manifest['type'] ?? null)));
+    70    88x          $violations = [];
     71
+    72    88x          foreach ($manifests as $package => $manifest) {
+    73    87x              if (null === $manifest) {
+    74     3x                  $violations[] = new Violation($package, 'json', 'composer.json is missing or is not valid JSON.');
     75
+    76     3x                  continue;
     77                     }
     78
+    79    84x              array_push(
+    80    84x                  $violations,
+    81    84x                  ...$this->checkPackage($package, $manifest, $rootManifest, $alias, array_keys($manifests), $namespaces, $metapackages, $published),
+    82    84x              );
     83                 }
     84
+    85    88x          $required = [];
     86
+    87    88x          foreach ($metapackages as $metapackage) {
+    88    16x              $required[$metapackage] = array_keys(self::map($manifests[$metapackage]['require'] ?? null));
     89                 }
     90
+    91    88x          foreach ($extensions as $extension) {
+    92    26x              array_push($violations, ...$this->checkExtension($extension, $alias, $splits, $required));
     93                 }
     94
+    95    88x          return $violations;
     96             }
     97
     98             /**
     99              * @param array<string, string|null> $splits
    100              * @param array<string, list<array-key>> $required
    101              *
    102              * @return list<Violation>
    103              */
+   104    26x      private function checkExtension(string $extension, ?string $alias, array $splits, array $required): array
    105             {
+   106    26x          $directory = "{$this->root}/extensions/{$extension}";
+   107    26x          $label = "extensions/{$extension}";
+   108    26x          $manifest = self::decode("{$directory}/composer.json");
    109
+   110    26x          if (null === $manifest) {
+   111     1x              return [new Violation($label, 'json', 'composer.json is missing or is not valid JSON.')];
    112                 }
    113
+   114    25x          $found = [];
+   115    25x          $add = static function (string $rule, string $message) use (&$found, $label): void {
+   116    20x              $found[] = new Violation($label, $rule, $message);
+   117    25x          };
    118
+   119    25x          if ("psr-components/ext-{$extension}" !== ($manifest['name'] ?? null)) {
+   120     1x              $add('name', "Package name must be \"psr-components/ext-{$extension}\"; found " . self::show($manifest['name'] ?? null) . '.');
    121                 }
    122
+   123    25x          if ('php-ext' !== ($manifest['type'] ?? null)) {
+   124     1x              $add('type', 'Type must be "php-ext"; found ' . self::show($manifest['type'] ?? null) . '.');
    125                 }
    126
+   127    25x          $name = self::string(self::map($manifest['php-ext'] ?? null)['extension-name'] ?? null);
    128
+   129    25x          if ("psr_{$extension}" !== $name) {
+   130     1x              $add('extension-name', "php-ext.extension-name must be \"psr_{$extension}\"; found " . self::show($name) . '.');
    131                 }
    132
+   133    25x          if (self::LICENSE !== ($manifest['license'] ?? null)) {
+   134     1x              $add('license', 'License must be ' . self::show(self::LICENSE) . '; found ' . self::show($manifest['license'] ?? null) . '.');
    135                 }
    136
+   137    25x          foreach (['LICENSE-MIT', 'LICENSE-APACHE'] as $licenseFile) {
+   138    25x              if (!self::identical("{$directory}/{$licenseFile}", "{$this->root}/{$licenseFile}")) {
+   139     1x                  $add('files', "{$licenseFile} must be identical to the root copy.");
    140                     }
    141                 }
    142
+   143    25x          $packageAlias = self::branchAlias($manifest);
    144
+   145    25x          if ($alias !== $packageAlias) {
+   146     1x              $add('version', 'extra.branch-alias.dev-main must be ' . self::show($alias) . ' to match the root; found ' . self::show($packageAlias) . '.');
    147                 }
    148
+   149    25x          $require = self::map($manifest['require'] ?? null);
    150
+   151    25x          if (self::PHP !== ($require['php'] ?? null)) {
+   152     1x              $add('php', 'require.php must be "' . self::PHP . '"; found ' . self::show($require['php'] ?? null) . '.');
    153                 }
    154
+   155    25x          foreach (array_keys($require) as $dependency) {
+   156    25x              if (1 !== preg_match('/^(php|ext-[a-z0-9_]+)$/', (string) $dependency)) {
+   157     1x                  $add('dependencies', "\"{$dependency}\" is not allowed; an extension may require only php and ext-* packages.");
    158                     }
    159                 }
    160
+   161    25x          if (array_key_exists('autoload', $manifest)) {
+   162     1x              $add('autoload', 'An extension holds no PHP code; remove "autoload".');
    163                 }
    164
+   165    25x          if (!is_file("{$directory}/config.m4")) {
+   166     1x              $add('files', 'config.m4 is missing.');
    167                 }
    168
+   169    25x          if (!is_file("{$directory}/README.md")) {
+   170     1x              $add('files', 'README.md is missing.');
+   171    24x          } elseif (!in_array('Installation', Markdown::headings((string) file_get_contents("{$directory}/README.md"), 2), true)) {
+   172     1x              $add('readme', 'README.md is missing a "## Installation" section.');
    173                 }
    174
+   175    25x          if ([] === glob("{$directory}/tests/*.phpt")) {
+   176     1x              $add('files', 'tests/ holds no *.phpt test.');
    177                 }
    178
+   179    25x          foreach (self::directories("{$directory}/vendor/*") as $library) {
+   180    24x              if (!is_file("{$library}/VERSION")) {
+   181     1x                  $add('vendor', 'vendor/' . basename($library) . ' has no VERSION file; record the version and checksum of what was copied.');
    182                     }
    183                 }
    184
+   185    25x          $constant = 'PHP_PSR_' . strtoupper(str_replace('-', '_', $extension)) . '_VERSION';
+   186    25x          $header = "php_psr_{$extension}.h";
+   187    25x          $expected = self::show($alias);
    188
+   189    25x          if (!is_file("{$directory}/{$header}")) {
+   190     1x              $add('header', "{$header} is missing; it must define {$constant} as {$expected}.");
+   191    24x          } elseif (1 !== preg_match('/^#define\s+' . $constant . '\s+"([^"]*)"/m', (string) file_get_contents("{$directory}/{$header}"), $matches)) {
+   192     1x              $add('header', "{$header} must define {$constant} as {$expected}.");
+   193    23x          } elseif ($alias !== $matches[1]) {
+   194     1x              $add('header', "{$constant} in {$header} must be {$expected} to match the root; found " . self::show($matches[1]) . '.');
    195                 }
    196
+   197    25x          foreach ($required as $metapackage => $dependencies) {
+   198     3x              if (in_array("psr-components/ext-{$extension}", $dependencies, true)) {
+   199     1x                  $add('all', "\"{$metapackage}\" must not require \"psr-components/ext-{$extension}\"; install an extension with PIE.");
    200                     }
    201                 }
    202
+   203    25x          if (array_key_exists("ext-{$extension}", $splits) && "extensions/{$extension}" !== $splits["ext-{$extension}"]) {
+   204     2x              $add('split', "The split job for \"ext-{$extension}\" in " . self::SPLIT . " must pass \"path: extensions/{$extension}\"; found " . (null === $splits["ext-{$extension}"] ? 'none' : self::show($splits["ext-{$extension}"])) . '.');
    205                 }
    206
+   207    25x          return $found;
    208             }
    209
    210             /**
    211              * @param array<array-key, mixed> $manifest
    212              * @param array<array-key, mixed> $rootManifest
    213              * @param list<string> $packages
    214              * @param array<string, list<string>> $namespaces
    215              * @param list<string> $metapackages
    216              * @param list<string> $published
    217              *
    218              * @return list<Violation>
    219              */
+   220    84x      private function checkPackage(string $package, array $manifest, array $rootManifest, ?string $alias, array $packages, array $namespaces, array $metapackages, array $published): array
    221             {
+   222    84x          $directory = "{$this->root}/packages/{$package}";
+   223    84x          $metapackage = in_array($package, $metapackages, true);
+   224    84x          $found = [];
+   225    84x          $add = static function (string $rule, string $message) use (&$found, $package): void {
+   226    45x              $found[] = new Violation($package, $rule, $message);
+   227    84x          };
    228
+   229    84x          if ("psr-components/{$package}" !== ($manifest['name'] ?? null)) {
+   230     2x              $add('name', "Package name must be \"psr-components/{$package}\"; found " . self::show($manifest['name'] ?? null) . '.');
    231                 }
    232
+   233    84x          if (self::LICENSE !== ($manifest['license'] ?? null)) {
+   234     2x              $add('license', 'License must be ' . self::show(self::LICENSE) . '; found ' . self::show($manifest['license'] ?? null) . '.');
    235                 }
    236
+   237    84x          $require = self::map($manifest['require'] ?? null);
    238
+   239    84x          if (self::PHP !== ($require['php'] ?? null)) {
+   240     2x              $add('php', 'require.php must be "' . self::PHP . '"; found ' . self::show($require['php'] ?? null) . '.');
    241                 }
    242
+   243    84x          foreach (array_keys($require) as $dependency) {
+   244    84x              $dependency = (string) $dependency;
    245
+   246    84x              if (1 !== preg_match(self::DEPENDENCY, $dependency)) {
+   247     1x                  $add('dependencies', "\"{$dependency}\" is not allowed; packages may require only php, ext-*, psr/* and psr-components/* packages.");
    248                     }
    249                 }
    250
+   251    84x          foreach (array_keys($require) as $dependency) {
+   252    84x              $constraint = self::string($require[$dependency]);
+   253    84x              $dependency = (string) $dependency;
    254
+   255    84x              if (!str_starts_with($dependency, 'psr-components/')) {
+   256    84x                  continue;
    257                     }
    258
+   259    18x              if (!in_array(substr($dependency, strlen('psr-components/')), $packages, true)) {
+   260     2x                  $add('sibling', "\"{$dependency}\" is not a package in this repository.");
    261
+   262     2x                  continue;
    263                     }
    264
+   265    17x              $expected = self::siblingConstraint($alias, $metapackage);
    266
+   267    17x              if ($expected !== $constraint) {
+   268     4x                  $add('sibling', "\"{$dependency}\" must be required as " . self::show($expected) . '; found ' . self::show($constraint) . '.');
    269                     }
    270                 }
    271
+   272    84x          $packageAlias = self::branchAlias($manifest);
    273
+   274    84x          if ($alias !== $packageAlias) {
+   275     2x              $add('version', 'extra.branch-alias.dev-main must be ' . self::show($alias) . ' to match the root; found ' . self::show($packageAlias) . '.');
    276                 }
    277
+   278    84x          $psr4 = self::psr4($manifest);
    279
+   280    84x          if ($metapackage) {
+   281    16x              if (array_key_exists('autoload', $manifest)) {
+   282     1x                  $add('metapackage', 'A metapackage holds no code; remove "autoload".');
    283                     }
    284
+   285    16x              if (is_dir("{$directory}/src")) {
+   286     1x                  $add('metapackage', 'A metapackage holds no code; remove src/.');
    287                     }
    288
+   289    16x              $missing = array_filter(
+   290    16x                  $published,
+   291    16x                  static fn(string $other): bool => !in_array($other, $metapackages, true) && !array_key_exists("psr-components/{$other}", $require),
+   292    16x              );
    293
+   294    16x              sort($missing);
    295
+   296    16x              if ([] !== $missing) {
+   297     2x                  $add('metapackage', 'A metapackage must require every package with a split job in ' . self::SPLIT . '; missing ' . implode(', ', array_map(static fn(string $other): string => "\"psr-components/{$other}\"", $missing)) . '.');
    298                     }
    299
+   300    16x              foreach (array_keys($require) as $dependency) {
+   301    16x                  $sibling = substr((string) $dependency, strlen('psr-components/'));
    302
+   303    16x                  if (str_starts_with((string) $dependency, 'psr-components/') && in_array($sibling, $packages, true) && !in_array($sibling, $published, true)) {
+   304     1x                      $add('metapackage', "A metapackage may require only published packages; \"{$dependency}\" has no split job in " . self::SPLIT . '.');
    305                         }
    306                     }
+   307    84x          } elseif (1 !== count($psr4)) {
+   308     1x              $add('autoload', 'autoload.psr-4 must have exactly one entry; found ' . count($psr4) . '.');
    309                 } else {
+   310    83x              $namespace = (string) array_key_first($psr4);
+   311    83x              $path = $psr4[$namespace];
    312
+   313    83x              if (!str_starts_with($namespace, 'PsrComponents\\')) {
+   314     1x                  $add('autoload', 'The PSR-4 namespace must start with "PsrComponents\\"; found "' . $namespace . '".');
+   315    82x              } elseif ('src/' !== $path) {
+   316     1x                  $add('autoload', "PSR-4 namespace \"{$namespace}\" must map to \"src/\"; found " . self::show($path) . '.');
    317                     }
    318
+   319    83x              foreach ($namespaces[$namespace] ?? [] as $other) {
+   320    83x                  if ($other !== $package) {
+   321     1x                      $add('autoload', "PSR-4 namespace \"{$namespace}\" is also used by \"{$other}\".");
    322                         }
    323                     }
    324                 }
    325
+   326    84x          if (!is_file("{$directory}/README.md")) {
+   327     2x              $add('files', 'README.md is missing.');
    328                 }
    329
+   330    84x          foreach (['LICENSE-MIT', 'LICENSE-APACHE'] as $licenseFile) {
+   331    84x              if (!self::identical("{$directory}/{$licenseFile}", "{$this->root}/{$licenseFile}")) {
+   332     1x                  $add('files', "{$licenseFile} must be identical to the root copy.");
    333                     }
    334                 }
    335
+   336    84x          if (!self::identical("{$directory}/" . self::WORKFLOW, "{$this->root}/" . self::TEMPLATE)) {
+   337     1x              $add('files', self::WORKFLOW . ' must be identical to ' . self::TEMPLATE . '.');
    338                 }
    339
+   340    84x          $phpunit = is_file("{$this->root}/phpunit.xml.dist") ? (string) file_get_contents("{$this->root}/phpunit.xml.dist") : '';
    341
+   342    84x          if (!$metapackage && !str_contains($phpunit, "<directory>packages/{$package}/tests</directory>")) {
+   343     1x              $add('testsuite', "phpunit.xml.dist has no <directory>packages/{$package}/tests</directory> entry.");
    344                 }
    345
+   346    84x          $requireDev = self::map($rootManifest['require-dev'] ?? null);
    347
+   348    84x          if ('@dev' !== ($requireDev["psr-components/{$package}"] ?? null)) {
+   349     2x              $add('root', "Root composer.json require-dev must contain \"psr-components/{$package}\": \"@dev\".");
    350                 }
    351
+   352    84x          if (is_file("{$directory}/README.md")) {
+   353    82x              $readme = (string) file_get_contents("{$directory}/README.md");
    354
+   355    82x              foreach ([...self::sectionProblems($readme, $directory), ...self::errorsProblems($readme, $directory)] as $message) {
+   356    16x                  $add('readme', $message);
    357                     }
    358                 }
    359
+   360    84x          if (is_dir("{$directory}/src")) {
+   361    84x              foreach (self::unmarkedInternals($directory) as $message) {
+   362     2x                  $add('internal', $message);
    363                     }
    364                 }
    365
+   366    84x          return $found;
    367             }
    368
    369             /**
    370              * @return list<string>
    371              */
+   372    84x      private static function unmarkedInternals(string $directory): array
    373             {
+   374    84x          $parser = new ParserFactory()->createForNewestSupportedVersion();
+   375    84x          $paths = [];
    376
    377                 /** @var iterable<SplFileInfo> $files */
+   378    84x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$directory}/src", FilesystemIterator::SKIP_DOTS));
    379
+   380    84x          foreach ($files as $file) {
+   381    84x              if ('php' === $file->getExtension()) {
+   382    84x                  $paths[] = $file->getPathname();
    383                     }
    384                 }
    385
+   386    84x          sort($paths);
+   387    84x          $problems = [];
    388
+   389    84x          foreach ($paths as $path) {
+   390    84x              foreach ($parser->parse((string) file_get_contents($path), new Collecting()) ?? [] as $namespace) {
+   391    84x                  if (!$namespace instanceof Namespace_ || !in_array('Internal', $namespace->name?->getParts() ?? [], true)) {
+   392    84x                      continue;
    393                         }
    394
+   395    84x                  foreach ($namespace->stmts as $type) {
+   396    84x                      if ($type instanceof ClassLike && !str_contains((string) $type->getDocComment()?->getText(), '@internal')) {
+   397     2x                          $problems[] = substr($path, strlen($directory) + 1) . " declares {$type->name?->toString()} without @internal.";
    398                             }
    399                         }
    400                     }
    401                 }
    402
+   403    84x          return $problems;
    404             }
    405
    406             /**
    407              * @return list<string>
    408              */
+   409    82x      private static function sectionProblems(string $readme, string $directory): array
    410             {
+   411    82x          $problems = [];
+   412    82x          $seen = [];
+   413    82x          $furthest = null;
    414
+   415    82x          foreach (Markdown::headings($readme, 2) as $heading) {
+   416    82x              $rank = array_search($heading, self::SECTIONS, true);
    417
+   418    82x              if (false === $rank) {
+   419     2x                  $problems[] = "README.md has a \"## {$heading}\" section; the only sections allowed are " . implode(', ', self::SECTIONS) . '.';
+   420    82x              } elseif (in_array($heading, $seen, true)) {
+   421     1x                  $problems[] = "README.md has more than one \"## {$heading}\" section.";
+   422    82x              } elseif (null !== $furthest && $rank < array_search($furthest, self::SECTIONS, true)) {
+   423     1x                  $problems[] = "README.md has \"## {$heading}\" after \"## {$furthest}\"; sections must follow the order " . implode(', ', self::SECTIONS) . '.';
+   424     1x                  $seen[] = $heading;
    425                     } else {
+   426    82x                  $seen[] = $heading;
+   427    82x                  $furthest = $heading;
    428                     }
    429                 }
    430
+   431    82x          foreach (self::REQUIRED_SECTIONS as $section => $source) {
+   432    82x              $required = null === $source || is_dir("{$directory}/{$source}");
    433
+   434    82x              if ($required && !in_array($section, $seen, true)) {
+   435     5x                  $problems[] = "README.md is missing a \"## {$section}\" section.";
+   436    82x              } elseif (!$required && !in_array($section, self::OPTIONAL_SECTIONS, true) && in_array($section, $seen, true)) {
+   437     2x                  $problems[] = "README.md has a \"## {$section}\" section, but the package has no {$source}/.";
    438                     }
    439                 }
    440
+   441    82x          return $problems;
    442             }
    443
    444             /**
    445              * @return list<string>
    446              */
+   447    82x      private static function errorsProblems(string $readme, string $directory): array
    448             {
+   449    82x          if (!is_dir("{$directory}/src/Exceptions") || !in_array('Errors', Markdown::headings($readme, 2), true)) {
+   450    23x              return [];
    451                 }
    452
+   453    79x          $rows = self::errorsTable($readme);
    454
+   455    79x          if (self::ERRORS_COLUMNS !== ($rows[0] ?? null)) {
+   456     3x              return ['README.md\'s "## Errors" section must start its table with the columns ' . implode(' | ', self::ERRORS_COLUMNS) . '.'];
    457                 }
    458
+   459    76x          $named = implode("\n", array_map(static fn(array $row): string => $row[0], array_slice($rows, 1)));
+   460    76x          $problems = [];
    461
+   462    76x          foreach (self::exceptions("{$directory}/src/Exceptions") as $exception) {
+   463    76x              if (1 !== preg_match('/(?<![\w\\\\])' . preg_quote($exception, '/') . '(?!\w)/', $named)) {
+   464     3x                  $problems[] = "README.md's \"## Errors\" table does not name {$exception}.";
    465                     }
    466                 }
    467
+   468    76x          return $problems;
    469             }
    470
    471             /**
    472              * @return list<list<string>>
    473              */
+   474    79x      private static function errorsTable(string $readme): array
    475             {
+   476    79x          $inErrors = false;
+   477    79x          $rows = [];
    478
+   479    79x          foreach (Markdown::lines($readme) as $line) {
+   480    79x              if (1 === preg_match('/^ {0,3}##[ \t]+(.+?)[ \t]*$/', $line, $matches)) {
+   481    79x                  $inErrors = 'Errors' === $matches[1] && [] === $rows;
    482
+   483    79x                  continue;
    484                     }
    485
+   486    79x              if ($inErrors && str_starts_with(ltrim($line), '|')) {
+   487    77x                  $cells = array_map(trim(...), explode('|', trim(trim($line), '|')));
    488
+   489    77x                  if (1 !== preg_match('/^[\s|:-]+$/', $line)) {
+   490    77x                      $rows[] = $cells;
    491                         }
    492
+   493    77x                  continue;
    494                     }
    495
+   496    79x              if ([] !== $rows) {
+   497    77x                  break;
    498                     }
    499                 }
    500
+   501    79x          return $rows;
    502             }
    503
    504             /**
    505              * @return list<string>
    506              */
+   507    76x      private static function exceptions(string $directory): array
    508             {
+   509    76x          $names = [];
    510
    511                 /** @var iterable<SplFileInfo> $files */
+   512    76x          $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    513
+   514    76x          foreach ($files as $file) {
+   515    76x              if ('php' === $file->getExtension()) {
+   516    76x                  $names[] = $file->getBasename('.php');
    517                     }
    518                 }
    519
+   520    76x          sort($names);
    521
+   522    76x          return $names;
    523             }
    524
    525             /**
    526              * @return array<string, string|null>
    527              */
+   528    88x      private function splits(): array
    529             {
+   530    88x          $workflow = is_file("{$this->root}/" . self::SPLIT) ? (string) file_get_contents("{$this->root}/" . self::SPLIT) : '';
+   531    88x          $entries = [];
    532
+   533    88x          $jobs = preg_split('/^  (?=[A-Za-z_][\w-]*:\s*$)/m', $workflow);
    534
+   535    88x          foreach (false === $jobs ? [] : $jobs as $job) {
+   536    88x              if (1 === preg_match('/^\s+package:\s*([a-z0-9-]+)\s*$/m', $job, $package)) {
+   537    87x                  $entries[$package[1]] = 1 === preg_match('/^\s+path:\s*(\S+)\s*$/m', $job, $path) ? $path[1] : null;
    538                     }
    539                 }
    540
+   541    88x          return $entries;
    542             }
    543
    544             /**
    545              * @return list<string>
    546              */
+   547    88x      private function extensions(): array
    548             {
+   549    88x          $extensions = [];
    550
+   551    88x          foreach (self::directories($this->root . '/extensions/*') as $directory) {
+   552    26x              $extensions[] = basename($directory);
    553                 }
    554
+   555    88x          sort($extensions);
    556
+   557    88x          return $extensions;
    558             }
    559
    560             /**
    561              * @return list<string>
    562              */
+   563    88x      private function packages(): array
    564             {
+   565    88x          $packages = [];
    566
+   567    88x          $directories = glob($this->root . '/packages/*', GLOB_ONLYDIR);
    568
+   569    88x          foreach (false === $directories ? [] : $directories as $directory) {
+   570    87x              $packages[] = basename($directory);
    571                 }
    572
+   573    88x          sort($packages);
    574
+   575    88x          return $packages;
    576             }
    577
    578             /**
    579              * @return array<array-key, mixed>|null
    580              */
+   581    88x      private static function decode(string $path): ?array
    582             {
+   583    88x          if (!is_file($path)) {
+   584     1x              return null;
    585                 }
    586
    587                 try {
+   588    88x              return self::arrayOrNull(json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));
+   589     2x          } catch (JsonException) {
+   590     2x              return null;
    591                 }
    592             }
    593
    594             /**
    595              * @return array<array-key, mixed>|null
    596              */
+   597    88x      private static function arrayOrNull(mixed $value): ?array
    598             {
+   599    88x          return is_array($value) ? $value : null;
    600             }
    601
    602             /**
    603              * @return array<array-key, mixed>
    604              */
+   605    88x      private static function map(mixed $value): array
    606             {
+   607    88x          return is_array($value) ? $value : [];
    608             }
    609
+   610    88x      private static function string(mixed $value): ?string
    611             {
+   612    88x          return is_string($value) ? $value : null;
    613             }
    614
    615             /**
    616              * @param array<array-key, mixed> $manifest
    617              */
+   618    88x      private static function branchAlias(array $manifest): ?string
    619             {
+   620    88x          return self::string(self::map(self::map($manifest['extra'] ?? null)['branch-alias'] ?? null)['dev-main'] ?? null);
    621             }
    622
    623             /**
    624              * @param array<array-key, mixed> $manifest
    625              *
    626              * @return array<array-key, string|null>
    627              */
+   628    84x      private static function psr4(array $manifest): array
    629             {
+   630    84x          return array_map(self::string(...), self::map(self::map($manifest['autoload'] ?? null)['psr-4'] ?? null));
    631             }
    632
+   633    17x      private static function siblingConstraint(?string $alias, bool $metapackage): ?string
    634             {
+   635    17x          if (null === $alias || 1 !== preg_match('/^(\d+\.\d+)\.x-dev$/', $alias, $matches)) {
+   636     1x              return null;
    637                 }
    638
+   639    16x          return $metapackage ? "~{$matches[1]}.0" : '^' . $matches[1];
    640             }
    641
    642             /**
    643              * @return list<string>
    644              */
+   645    88x      private static function directories(string $pattern): array
    646             {
+   647    88x          $directories = glob($pattern, GLOB_ONLYDIR);
    648
+   649    88x          return false === $directories ? [] : $directories;
    650             }
    651
+   652    84x      private static function identical(string $path, string $reference): bool
    653             {
+   654    84x          return is_file($path) && is_file($reference) && file_get_contents($path) === file_get_contents($reference);
    655             }
    656
+   657    36x      private static function show(mixed $value): string
    658             {
+   659    36x          return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    660             }
    661         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
