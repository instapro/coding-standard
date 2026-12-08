<?php

declare(strict_types=1);

namespace Instapro\CodingStandard\Test\Rule;

use Instapro\CodingStandard\Rule\NamedArgumentsRule;
use Instapro\CodingStandard\Test\AbstractFixer;
use PhpCsFixer\ConfigurationException\InvalidFixerConfigurationException;
use PhpCsFixer\Fixer\FixerInterface;
use PhpCsFixer\Tokenizer\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\Test;
use function str_replace;

/**
 * @internal
 */
#[Small]
final class NamedArgumentsRuleTest extends AbstractFixer
{
    private const PLACEHOLDER = '[[TODO]]';

    protected function createFixer(): FixerInterface
    {
        return new NamedArgumentsRule();
    }

    /** @param array<string, mixed> $configuration */
    #[Test]
    #[DataProvider('provideFixCases')]
    public function it_requires_named_arguments_in_calls(
        string $expected,
        ?string $input = null,
        array $configuration = [],
    ): void {
        $this->doTest(
            expected: self::expand($expected),
            input: $input === null ? null : self::expand($input),
            configuration: $configuration,
        );
    }

    /** @param array<string, mixed> $configuration */
    #[Test]
    #[DataProvider('provideFlaggedCases')]
    public function it_is_idempotent(string $expected, string $input, array $configuration): void
    {
        $fixer = $this->createFixer();
        $fixer->configure($configuration);
        $file = $this->getTestFile();

        Tokens::clearCache();
        $tokens = Tokens::fromCode(self::expand($input));
        $fixer->fix($file, $tokens);
        $firstPass = $tokens->generateCode();

        self::assertSame(self::expand($expected), $firstPass);

        Tokens::clearCache();
        $tokens = Tokens::fromCode($firstPass);
        $fixer->fix($file, $tokens);

        self::assertFalse($tokens->isChanged(), 'The second pass must not change anything.');
        self::assertSame($firstPass, $tokens->generateCode());
    }

    #[Test]
    public function it_has_a_name_following_the_repository_conventions(): void
    {
        self::assertSame('Instapro/named_arguments', $this->createFixer()->getName());
    }

    /** @param array<string, mixed> $configuration */
    #[Test]
    #[DataProvider('provideInvalidConfigurations')]
    public function it_rejects_invalid_configuration(array $configuration): void
    {
        $this->expectException(InvalidFixerConfigurationException::class);

        (new NamedArgumentsRule())->configure($configuration);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideInvalidConfigurations(): iterable
    {
        yield 'ignored functions is not a list' => [['ignored_functions' => 'sprintf']];

        yield 'unknown scope' => [['scope' => 'sometimes']];
    }

    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function provideFlaggedCases(): iterable
    {
        foreach (self::provideFixCases() as $name => $case) {
            if (isset($case[1])) {
                yield $name => [$case[0], $case[1], $case[2] ?? []];
            }
        }
    }

    /** @return iterable<string, array{0: string, 1?: string, 2?: array<string, mixed>}> */
    public static function provideFixCases(): iterable
    {
        yield 'single-line calls are not checked' => [
            '<?php
foo($a, $b);
$object->bar($a, $b);
$object?->bar($a, $b);
Foo::bar($a, $b);
new Foo($a, $b);
$fn($a, $b);
',
        ];

        yield 'calls without arguments' => [
            '<?php
foo();
foo(
);
',
        ];

        yield 'multiline calls with named arguments' => [
            '<?php
foo(
    bar: $a,
    baz: $b,
);
$object->bar(
    a: $a,
);
new Foo(
    a: $a,
    b: [
        1,
        2,
    ],
);
',
        ];

        yield 'named arguments using reserved words' => [
            '<?php
foo(
    class: $a,
    array: $b,
    default: $c,
);
',
        ];

        yield 'unpacked arguments' => [
            '<?php
foo(
    ...$args,
);
foo(
    ...$args,
    ...$more,
);
',
        ];

        yield 'first-class callable syntax' => [
            '<?php
foo(...);
foo(
    ...
);
$object->bar(...);
Foo::bar(...);
',
        ];

        yield 'multiline function call' => [
            '<?php
foo(
    [[TODO]]
    $a,
    [[TODO]]
    $b
);
',
            '<?php
foo(
    $a,
    $b
);
',
        ];

        yield 'multiline function call with trailing comma' => [
            '<?php
foo(
    [[TODO]]
    $a,
    [[TODO]]
    $b,
);
',
            '<?php
foo(
    $a,
    $b,
);
',
        ];

        yield 'single argument on its own line' => [
            '<?php
foo(
    [[TODO]]
    $a
);
',
            '<?php
foo(
    $a
);
',
        ];

        yield 'arguments on the same line as the opening parenthesis, closing on its own line' => [
            '<?php
foo([[TODO]] $a, [[TODO]] $b
);
',
            '<?php
foo($a, $b
);
',
        ];

        yield 'line break only after a comma' => [
            '<?php
foo([[TODO]] $a,
    [[TODO]]
    $b);
',
            '<?php
foo($a,
    $b);
',
        ];

        yield 'fully qualified and namespaced function calls' => [
            '<?php
\foo(
    [[TODO]]
    $a,
);
Bar\foo(
    [[TODO]]
    $a,
);
namespace\foo(
    [[TODO]]
    $a,
);
',
            '<?php
\foo(
    $a,
);
Bar\foo(
    $a,
);
namespace\foo(
    $a,
);
',
        ];

        yield 'multiline method calls' => [
            '<?php
$object->bar(
    [[TODO]]
    $a,
);
$object?->bar(
    [[TODO]]
    $a,
);
$this->foo->bar(
    [[TODO]]
    $a,
);
$object->list(
    [[TODO]]
    $a,
);
',
            '<?php
$object->bar(
    $a,
);
$object?->bar(
    $a,
);
$this->foo->bar(
    $a,
);
$object->list(
    $a,
);
',
        ];

        yield 'multiline static method calls' => [
            '<?php
Foo::bar(
    [[TODO]]
    $a,
);
self::bar(
    [[TODO]]
    $a,
);
static::bar(
    [[TODO]]
    $a,
);
parent::__construct(
    [[TODO]]
    $a,
);
\Foo\Bar::baz(
    [[TODO]]
    $a,
);
Foo::new(
    [[TODO]]
    $a,
);
',
            '<?php
Foo::bar(
    $a,
);
self::bar(
    $a,
);
static::bar(
    $a,
);
parent::__construct(
    $a,
);
\Foo\Bar::baz(
    $a,
);
Foo::new(
    $a,
);
',
        ];

        yield 'multiline constructor calls' => [
            '<?php
new Foo(
    [[TODO]]
    $a,
);
new \Foo\Bar(
    [[TODO]]
    $a,
);
new static(
    [[TODO]]
    $a,
);
new self(
    [[TODO]]
    $a,
);
new $class(
    [[TODO]]
    $a,
);
new class(
    [[TODO]]
    $a,
) {
};
',
            '<?php
new Foo(
    $a,
);
new \Foo\Bar(
    $a,
);
new static(
    $a,
);
new self(
    $a,
);
new $class(
    $a,
);
new class(
    $a,
) {
};
',
        ];

        yield 'multiline invokable variables and expressions' => [
            '<?php
$fn(
    [[TODO]]
    $a,
);
$object->callbacks[0](
    [[TODO]]
    $a,
);
$object->{$name}(
    [[TODO]]
    $a,
);
foo()(
    [[TODO]]
    $a,
);
(function ($a) {
})(
    [[TODO]]
    $a,
);
',
            '<?php
$fn(
    $a,
);
$object->callbacks[0](
    $a,
);
$object->{$name}(
    $a,
);
foo()(
    $a,
);
(function ($a) {
})(
    $a,
);
',
        ];

        yield 'mixed named and positional arguments only flags the positional ones' => [
            '<?php
foo(
    [[TODO]]
    $a,
    ...$rest,
    b: $b,
    c: $c,
);
',
            '<?php
foo(
    $a,
    ...$rest,
    b: $b,
    c: $c,
);
',
        ];

        yield 'arguments that look like named arguments but are not' => [
            '<?php
foo(
    [[TODO]]
    FOO ? 1 : 2,
    [[TODO]]
    Bar::BAZ,
    [[TODO]]
    \'a:b\',
    [[TODO]]
    $a ?: $b,
);
',
            '<?php
foo(
    FOO ? 1 : 2,
    Bar::BAZ,
    \'a:b\',
    $a ?: $b,
);
',
        ];

        yield 'arguments spanning several lines are flagged once' => [
            '<?php
foo(
    [[TODO]]
    [
        1,
        2,
    ],
    [[TODO]]
    function () {
        return 1;
    },
);
',
            '<?php
foo(
    [
        1,
        2,
    ],
    function () {
        return 1;
    },
);
',
        ];

        yield 'marker goes after comments that precede the argument' => [
            '<?php
foo(
    // The first one
    [[TODO]]
    $a,
    /* The second one */ [[TODO]] $b,
);
',
            '<?php
foo(
    // The first one
    $a,
    /* The second one */ $b,
);
',
        ];

        yield 'arguments that already have the marker are left alone' => [
            '<?php
foo(
    [[TODO]]
    $a,
    [[TODO]]
    $b,
);
',
        ];

        yield 'arguments that already have the marker on the same line are left alone' => [
            '<?php
foo(
    [[TODO]] $a,
    [[TODO]] $b,
);
',
        ];

        yield 'only arguments without the marker are flagged' => [
            '<?php
foo(
    [[TODO]] $a,
    [[TODO]]
    $b,
);
',
            '<?php
foo(
    [[TODO]] $a,
    $b,
);
',
        ];

        yield 'nested single-line call inside a multiline call' => [
            '<?php
outer(
    [[TODO]]
    inner($a, $b),
    [[TODO]]
    $c,
);
',
            '<?php
outer(
    inner($a, $b),
    $c,
);
',
        ];

        yield 'nested multiline call inside a multiline call' => [
            '<?php
outer(
    [[TODO]]
    inner(
        [[TODO]]
        $a,
        b: $b,
    ),
    c: $c,
);
',
            '<?php
outer(
    inner(
        $a,
        b: $b,
    ),
    c: $c,
);
',
        ];

        yield 'nested multiline call inside a single-line call' => [
            '<?php
outer($a, inner(
    [[TODO]]
    $b,
));
',
            '<?php
outer($a, inner(
    $b,
));
',
        ];

        yield 'nested multiline call inside a named argument' => [
            '<?php
outer(
    a: inner(
        [[TODO]]
        $b,
    ),
);
',
            '<?php
outer(
    a: inner(
        $b,
    ),
);
',
        ];

        yield 'multiline method chain' => [
            '<?php
$object
    ->foo(
        [[TODO]]
        $a,
    )
    ->bar($b)
    ->baz(
        c: $c,
    );
',
            '<?php
$object
    ->foo(
        $a,
    )
    ->bar($b)
    ->baz(
        c: $c,
    );
',
        ];

        yield 'arguments that hug the parentheses do not make the call multiline' => [
            '<?php
foo($a, function () {
    return 1;
});
foo([
    1,
    2,
]);
foo($a, [
    1,
    2,
], static fn () => 1);
',
        ];

        yield 'multiline expressions inside an argument do not make the call multiline' => [
            '<?php
foo($a .
    $b);
foo($a
    ? $b
    : $c);
',
        ];

        yield 'function and method declarations' => [
            '<?php
function foo(
    int $a,
    int $b,
): void {
}
function &bar(
    int $a,
) {
}
abstract class Foo
{
    public function __construct(
        private int $a,
        private int $b,
    ) {
    }

    abstract protected function baz(
        int $a,
    ): void;

    public static function qux(
        int $a,
    ): void {
    }
}
interface Bar
{
    public function baz(
        int $a,
    ): void;
}
',
        ];

        yield 'closures and arrow functions' => [
            '<?php
$a = function (
    int $a,
    int $b,
) use (
    $c,
    $d,
) {
};
$b = static function (
    int $a,
): void {
};
$c = fn (
    int $a,
    int $b,
) => $a + $b;
$d = static fn (
    int $a,
) => $a;
',
        ];

        yield 'attributes' => [
            '<?php
#[Attr(
    A,
    B,
)]
class Foo
{
    #[Another(
        A,
    )]
    public function bar(
        #[SensitiveParameter(
            A,
        )]
        string $b,
    ): void {
    }
}
',
        ];

        yield 'language constructs' => [
            '<?php
isset(
    $a,
    $b,
);
empty(
    $a
);
unset(
    $a,
    $b,
);
list(
    $a,
    $b,
) = $c;
$a = array(
    1,
    2,
);
echo(
    $a
);
print(
    $a
);
eval(
    $a
);
include(
    $a
);
require_once(
    $a
);
exit(
    $a
);
declare(
    ticks=1
);
',
        ];

        yield 'control structures' => [
            '<?php
if (
    $a
    && $b
) {
}
while (
    $a
    && $b
) {
}
for (
    $i = 0;
    $i < 10;
    ++$i
) {
}
foreach (
    $a as $b
) {
}
switch (
    $a
) {
    default:
        break;
}
$c = match (
    $a
) {
    default => 1,
};
try {
} catch (
    Exception $e
) {
}
',
        ];

        yield 'grouping parentheses' => [
            '<?php
$a = (
    $b + $c
) * $d;
return (
    $a
);
',
        ];

        yield 'control structure followed by a parenthesised expression' => [
            '<?php
if ($a) (
    $b
);
',
        ];

        yield 'calls inside control structures' => [
            '<?php
if (
    foo(
        [[TODO]]
        $a,
    )
) {
}
',
            '<?php
if (
    foo(
        $a,
    )
) {
}
',
        ];

        yield 'calls inside declarations' => [
            '<?php
function foo(
    int $a = BAR::BAZ,
    array $b = [],
): void {
    baz(
        [[TODO]]
        $a,
    );
}
',
            '<?php
function foo(
    int $a = BAR::BAZ,
    array $b = [],
): void {
    baz(
        $a,
    );
}
',
        ];

        yield 'calls inside attributes are not checked' => [
            '<?php
#[Attr(new Foo(
    A,
))]
class Bar
{
}
',
        ];

        yield 'default ignored functions' => [
            '<?php
sprintf(
    \'%s\',
    $a,
);
\sprintf(
    \'%s\',
    $a,
);
SPRINTF(
    \'%s\',
    $a,
);
vsprintf(
    \'%s\',
    $a,
);
printf(
    \'%s\',
    $a,
);
array_merge(
    $a,
    $b,
);
array_replace(
    $a,
    $b,
);
in_array(
    $a,
    $b,
);
compact(
    \'a\',
    \'b\',
);
',
        ];

        yield 'default ignored functions do not apply to namespaced functions or methods' => [
            '<?php
Foo\sprintf(
    [[TODO]]
    $a,
);
$object->sprintf(
    [[TODO]]
    $a,
);
Foo::sprintf(
    [[TODO]]
    $a,
);
',
            '<?php
Foo\sprintf(
    $a,
);
$object->sprintf(
    $a,
);
Foo::sprintf(
    $a,
);
',
        ];

        yield 'ignored functions option replaces the defaults' => [
            '<?php
sprintf(
    [[TODO]]
    \'%s\',
    [[TODO]]
    $a,
);
foo(
    $a,
);
',
            '<?php
sprintf(
    \'%s\',
    $a,
);
foo(
    $a,
);
',
            ['ignored_functions' => ['foo']],
        ];

        yield 'ignored functions option is case insensitive and accepts a leading backslash' => [
            '<?php
foo(
    $a,
);
FOO(
    $a,
);
\Foo(
    $a,
);
bar(
    [[TODO]]
    $a,
);
',
            '<?php
foo(
    $a,
);
FOO(
    $a,
);
\Foo(
    $a,
);
bar(
    $a,
);
',
            ['ignored_functions' => ['\Foo']],
        ];

        yield 'ignored static methods' => [
            '<?php
Foo::bar(
    $a,
);
\Foo::bar(
    $a,
);
Foo::baz(
    [[TODO]]
    $a,
);
Other::bar(
    [[TODO]]
    $a,
);
bar(
    [[TODO]]
    $a,
);
$object->bar(
    [[TODO]]
    $a,
);
',
            '<?php
Foo::bar(
    $a,
);
\Foo::bar(
    $a,
);
Foo::baz(
    $a,
);
Other::bar(
    $a,
);
bar(
    $a,
);
$object->bar(
    $a,
);
',
            ['ignored_functions' => ['Foo::bar']],
        ];

        yield 'ignored instance methods' => [
            '<?php
$object->bar(
    $a,
);
$object?->bar(
    $a,
);
$this->other->bar(
    $a,
);
$object->baz(
    [[TODO]]
    $a,
);
Foo::bar(
    [[TODO]]
    $a,
);
bar(
    [[TODO]]
    $a,
);
',
            '<?php
$object->bar(
    $a,
);
$object?->bar(
    $a,
);
$this->other->bar(
    $a,
);
$object->baz(
    $a,
);
Foo::bar(
    $a,
);
bar(
    $a,
);
',
            ['ignored_functions' => ['->bar']],
        ];

        yield 'ignored constructors' => [
            '<?php
new Foo(
    $a,
);
new \Foo(
    $a,
);
Foo::__construct(
    $a,
);
new Bar(
    [[TODO]]
    $a,
);
',
            '<?php
new Foo(
    $a,
);
new \Foo(
    $a,
);
Foo::__construct(
    $a,
);
new Bar(
    $a,
);
',
            ['ignored_functions' => ['Foo::__construct']],
        ];

        yield 'ignored functions do not hide calls nested in their arguments' => [
            '<?php
sprintf(
    \'%s\',
    foo(
        [[TODO]]
        $a,
    ),
);
',
            '<?php
sprintf(
    \'%s\',
    foo(
        $a,
    ),
);
',
        ];

        yield 'an empty list of ignored functions flags everything' => [
            '<?php
sprintf(
    [[TODO]]
    \'%s\',
);
',
            '<?php
sprintf(
    \'%s\',
);
',
            ['ignored_functions' => []],
        ];

        yield 'scope all flags single-line and multiline calls' => [
            '<?php
foo([[TODO]] $a, [[TODO]] $b);
$object->bar([[TODO]] $a);
$object?->bar([[TODO]] $a);
Foo::bar([[TODO]] $a);
new Foo([[TODO]] $a, [[TODO]] $b);
$fn([[TODO]] $a);
foo(
    [[TODO]]
    $a,
    b: $b,
);
',
            '<?php
foo($a, $b);
$object->bar($a);
$object?->bar($a);
Foo::bar($a);
new Foo($a, $b);
$fn($a);
foo(
    $a,
    b: $b,
);
',
            ['scope' => 'all'],
        ];

        yield 'scope all leaves named, unpacked and empty calls alone' => [
            '<?php
foo();
foo(a: $a, b: $b);
foo(...$args);
foo(...);
$object->bar(...);
',
            null,
            ['scope' => 'all'],
        ];

        yield 'scope all checks nested calls' => [
            '<?php
outer([[TODO]] inner([[TODO]] $a, [[TODO]] $b));
',
            '<?php
outer(inner($a, $b));
',
            ['scope' => 'all'],
        ];

        yield 'scope all still skips declarations, attributes and language constructs' => [
            '<?php
function foo(int $a, int $b): void
{
    isset($a, $b);
}
#[Attr(A, B)]
class Foo
{
}
$fn = fn (int $a) => $a;
',
            null,
            ['scope' => 'all'],
        ];

        yield 'scope all respects ignored functions' => [
            '<?php
sprintf(\'%s\', $a);
foo([[TODO]] $a);
',
            '<?php
sprintf(\'%s\', $a);
foo($a);
',
            ['scope' => 'all'],
        ];

        yield 'scope single_line flags only single-line calls' => [
            '<?php
foo([[TODO]] $a, [[TODO]] $b);
new Foo([[TODO]] $a);
foo(
    $a,
    $b,
);
$object->bar(
    $a,
);
',
            '<?php
foo($a, $b);
new Foo($a);
foo(
    $a,
    $b,
);
$object->bar(
    $a,
);
',
            ['scope' => 'single_line'],
        ];

        yield 'scope single_line treats arguments that hug the parentheses as single-line' => [
            '<?php
foo([[TODO]] $a, [[TODO]] function () {
    return 1;
});
',
            '<?php
foo($a, function () {
    return 1;
});
',
            ['scope' => 'single_line'],
        ];

        yield 'scope single_line checks calls nested in multiline calls on their own' => [
            '<?php
outer(
    inner([[TODO]] $a, [[TODO]] $b),
    c: $c,
);
',
            '<?php
outer(
    inner($a, $b),
    c: $c,
);
',
            ['scope' => 'single_line'],
        ];

        yield 'scope multiline can be set explicitly' => [
            '<?php
foo($a, $b);
foo(
    [[TODO]]
    $a,
);
',
            '<?php
foo($a, $b);
foo(
    $a,
);
',
            ['scope' => 'multiline'],
        ];
    }

    private static function expand(string $code): string
    {
        return str_replace(self::PLACEHOLDER, NamedArgumentsRule::MARKER, $code);
    }
}
