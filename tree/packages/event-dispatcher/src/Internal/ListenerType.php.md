[psr-components/psr-components](../../../../../README.md) / [packages](../../../README.md) / [event-dispatcher](../../README.md) / [src](../README.md) / [Internal](README.md) / `ListenerType.php`

# `packages/event-dispatcher/src/Internal/ListenerType.php`

**100.0%** of lines covered: 57 of 57.

[View on GitHub](https://github.com/psr-components/psr-components/blob/dafbbc2945bd0984f7ce4fe03333766c26333ba0/packages/event-dispatcher/src/Internal/ListenerType.php) at `dafbbc2`

## Uncovered lines

None.

## Source

Lines starting with + (green) ran during the tests, lines starting with - (red) never ran, and unmarked lines are not executable. The column after the line number is how many times the line ran.

```diff
      1         <?php
      2
      3         declare(strict_types=1);
      4
      5         namespace PsrComponents\EventDispatcher\Internal;
      6
      7         use Closure;
      8         use PsrComponents\EventDispatcher\Exceptions\InvalidListener;
      9         use ReflectionClass;
     10         use ReflectionFunction;
     11         use ReflectionFunctionAbstract;
     12         use ReflectionIntersectionType;
     13         use ReflectionMethod;
     14         use ReflectionNamedType;
     15         use ReflectionType;
     16         use ReflectionUnionType;
     17
     18         /**
     19          * @internal
     20          */
     21         final class ListenerType
     22         {
     23             /** @return list<string> */
+    24    47x      public static function of(ReflectionFunctionAbstract $function, string $listener): array
     25             {
+    26    47x          $parameters = $function->getParameters();
     27
+    28    47x          if ($parameters === []) {
+    29     1x              throw new InvalidListener($listener, 'takes no parameter; give it one parameter typed with the event class it handles');
     30                 }
     31
+    32    46x          self::arity($function, $listener);
     33
+    34    45x          $type = $parameters[0]->getType();
+    35    45x          $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
+    36    45x          $types = [];
     37
+    38    45x          foreach ($members as $member) {
+    39    45x              if ($member instanceof ReflectionIntersectionType) {
+    40     1x                  throw new InvalidListener($listener, 'has an intersection type; type it with one class or interface, or register it with listenTo()');
     41                     }
     42
+    43    44x              if (!$member instanceof ReflectionNamedType || $member->getName() === 'mixed') {
+    44     3x                  throw new InvalidListener($listener, 'has an untyped first parameter; type it with the event class it handles, or object for every event');
     45                     }
     46
+    47    42x              $name = $member->getName();
     48
+    49    42x              if ($name === 'null') {
+    50     1x                  continue;
     51                     }
     52
+    53    42x              if ($name === 'object') {
+    54     5x                  return ['object'];
     55                     }
     56
+    57    41x              if ($name === 'self') {
+    58     2x                  $name = self::scope($function) ?? $name;
     59                     }
     60
+    61    41x              if ($member->isBuiltin()) {
+    62     2x                  throw new InvalidListener($listener, "has a first parameter of type {$name}, which is not a class; type it with the event class it handles");
     63                     }
     64
+    65    40x              $types[] = self::known($name, $listener);
     66                 }
     67
+    68    38x          return $types;
     69             }
     70
+    71    15x      public static function accepts(ReflectionFunctionAbstract $function, string $event, string $listener): void
     72             {
+    73    15x          $parameters = $function->getParameters();
     74
+    75    15x          if ($parameters === []) {
+    76     1x              throw new InvalidListener($listener, 'takes no parameter; give it one parameter typed with the event class it handles');
     77                 }
     78
+    79    14x          self::arity($function, $listener);
     80
+    81    14x          $type = $parameters[0]->getType();
     82
+    83    14x          if ($type === null) {
+    84     1x              return;
     85                 }
     86
+    87    13x          foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
+    88    13x              if (self::receives($function, $member, $event)) {
+    89     9x                  return;
     90                     }
     91                 }
     92
+    93     4x          if ($type instanceof ReflectionNamedType && $type->isBuiltin()) {
+    94     1x              throw new InvalidListener($listener, "has a first parameter of type {$type->getName()}, which is not a class; type it with the event class it handles");
     95                 }
     96
+    97     3x          throw new InvalidListener($listener, "has a first parameter of type {$type}, which cannot receive every {$event}; widen the parameter type or register it for a narrower class");
     98             }
     99
+   100    59x      public static function arity(ReflectionFunctionAbstract $function, string $listener): void
    101             {
+   102    59x          $required = $function->getNumberOfRequiredParameters();
    103
+   104    59x          if ($required > 1) {
+   105     2x              throw new InvalidListener($listener, "requires {$required} parameters, but a dispatcher passes only the event; make the others optional");
    106                 }
    107             }
    108
+   109    54x      public static function known(string $class, string $listener): string
    110             {
+   111    54x          if (!class_exists($class) && !interface_exists($class)) {
+   112     2x              throw new InvalidListener($listener, "listens to {$class}, which is not a class or interface; check the name and that it autoloads");
    113                 }
    114
+   115    53x          return $class;
    116             }
    117
+   118    56x      public static function describe(Closure $listener): string
    119             {
+   120    56x          $function = new ReflectionFunction($listener);
    121
+   122    56x          if (str_starts_with($function->getName(), '{closure')) {
+   123    53x              return "closure at {$function->getFileName()}:{$function->getStartLine()}";
    124                 }
    125
+   126     4x          $class = $function->getClosureScopeClass();
    127
+   128     4x          return $class instanceof ReflectionClass ? "{$class->getName()}::{$function->getName()}" : $function->getName();
    129             }
    130
+   131    13x      private static function receives(ReflectionFunctionAbstract $function, ReflectionType $member, string $event): bool
    132             {
+   133    13x          if ($member instanceof ReflectionNamedType && in_array($member->getName(), ['mixed', 'object'], true)) {
+   134     3x              return true;
    135                 }
    136
+   137    11x          foreach ($member instanceof ReflectionIntersectionType ? $member->getTypes() : [$member] as $part) {
+   138    11x              if (!$part instanceof ReflectionNamedType || $part->isBuiltin()) {
+   139     1x                  return false;
    140                     }
    141
+   142    10x              $name = $part->getName() === 'self' ? self::scope($function) ?? 'self' : $part->getName();
    143
+   144    10x              if (!class_exists($name) && !interface_exists($name) || !is_a($event, $name, true)) {
+   145     4x                  return false;
    146                     }
    147                 }
    148
+   149     7x          return true;
    150             }
    151
+   152     2x      private static function scope(ReflectionFunctionAbstract $function): ?string
    153             {
+   154     2x          return $function instanceof ReflectionMethod ? $function->getDeclaringClass()->getName() : $function->getClosureScopeClass()?->getName();
    155             }
    156         }
```

<sub>Generated by [Coverlint](https://github.com/evansims/coverlint).</sub>
