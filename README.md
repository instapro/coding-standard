# Instapro Coding Standard

The Instapro Coding Standard is a set of [PHP CS Fixer][] rules that we use in the Instapro projects.

## How to use

1. Install the package as a dev requirement
   ```shell
   composer require --dev instapro/coding-standard
   ```
2. Add/update your `.php-cs-fixer.dist.php` configuration file to load the configuration from the package. Be sure to
   update the finder configuration to match the files you want to enforce the coding standard for. 

   ```php
   <?php
   
   declare(strict_types=1);
   
   use Instapro\CodingStandard\Load;
   
   return Load::configuration(
       PhpCsFixer\Finder::create()
           ->exclude('Files')
           ->in([
               __DIR__ . '/src',
               __DIR__ . '/tests',
           ])
           ->name('*.php'),
   );
   ```

## Rules

Besides the standard PHP CS Fixer rule sets, the configuration enables custom rules that live in this package.

### `Instapro/constructor_arguments_on_new_lines`

Puts each constructor parameter on its own line.

### `Instapro/named_arguments`

Calls must use named arguments. By default only multiline calls are checked, and calls on a single line can use
positional or named arguments. The `scope` option changes that.

```php
// Allowed: single-line call
foo($a, $b);

// Allowed: multiline call with named arguments (unpacking is fine too)
foo(
    bar: $a,
    baz: $b,
    ...$rest,
);

// Not allowed: multiline call with positional arguments
foo(
    $a,
    $b,
);
```

It covers function calls, method calls (including `?->`), static calls, `new` (including anonymous classes) and
invokable expressions such as `$fn(...)`. It doesn't check declarations (functions, methods, closures, arrow
functions), attributes, language constructs (`isset`, `match`, `catch`, `if`, ...) or first-class callable syntax
(`foo(...)`).

A call is multiline when its arguments are split across lines: there is a line break after the opening parenthesis,
after a comma, or before the closing parenthesis. Arguments that hug the parentheses, like
`foo($a, function () {` or `foo([`, don't make the call multiline. Nested calls are checked on their own:
in `outer(inner($a, $b), ...)`, `inner` is a single-line call and is never flagged.

#### How it behaves in CI

PHP CS Fixer works on one file at a time, so the rule can't know the parameter names of the function being called, and
it can't rewrite the arguments for you. Instead, it marks every positional argument of a multiline call with a comment:

```php
foo(
    /* TODO: use named argument */
    $a,
    /* TODO: use named argument */
    $b,
);
```

Because the marker doesn't exist in code that wasn't checked yet, `php-cs-fixer fix --dry-run` reports the file and
exits with a non-zero status, which fails the CI job. Running `php-cs-fixer fix` adds the markers; they are never
duplicated, so running it again changes nothing. Replace each marked argument with a named one and delete the comment:

```php
foo(
    bar: $a,
    baz: $b,
);
```

Once the markers are committed, `--dry-run` passes again, so the markers don't keep the job red. If you want CI to
reject them, search for them as an extra step:

```shell
! grep -rn --include='*.php' 'TODO: use named argument' src tests
```

The rule doesn't fix anything automatically, not even when the function is declared in the same file, to keep the
behaviour the same everywhere.

#### Configuration

`scope` picks which calls are checked:

| Value               | Checks                                                       |
|---------------------|--------------------------------------------------------------|
| `multiline`         | Only multiline calls. This is the default.                   |
| `single_line`       | Only single-line calls.                                      |
| `all`               | Every call.                                                  |

In a single-line call the marker goes inline: `foo(/* TODO: use named argument */ $a, /* TODO: use named argument */ $b);`.
Calls without arguments are never flagged.

`ignored_functions` is a list of functions and methods that can keep using positional arguments, for the ones with
variadic or unstable parameters. The default is `sprintf`, `vsprintf`, `printf`, `array_merge`, `array_replace`,
`in_array` and `compact`. Setting the option replaces the default list.

| Entry           | Matches                                                                             |
|-----------------|-------------------------------------------------------------------------------------|
| `sprintf`       | Calls to the global function `sprintf()` or `\sprintf()`. Case-insensitive.          |
| `Foo::bar`      | Static calls `Foo::bar()`. `Foo::__construct` also matches `new Foo(...)`.          |
| `->bar`         | Calls to a method named `bar` on any object, including `?->`.                       |

Use the configuration from the package and override the rule in your `.php-cs-fixer.dist.php`:

```php
$config = Load::configuration($finder);

return $config->setRules([
    ...$config->getRules(),
    'Instapro/named_arguments' => [
        'scope' => 'all',
        'ignored_functions' => ['sprintf', 'array_merge', 'Foo::bar', '->legacyMethod'],
    ],
]);
```

Set the rule to `false` to disable it.

[PHP CS Fixer]: https://github.com/PHP-CS-Fixer/PHP-CS-Fixer
