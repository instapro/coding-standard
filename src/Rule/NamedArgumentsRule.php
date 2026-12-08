<?php

declare(strict_types=1);

namespace Instapro\CodingStandard\Rule;

use PhpCsFixer\AbstractFixer;
use PhpCsFixer\Fixer\ConfigurableFixerInterface;
use PhpCsFixer\Fixer\ConfigurableFixerTrait;
use PhpCsFixer\FixerConfiguration\FixerConfigurationResolver;
use PhpCsFixer\FixerConfiguration\FixerConfigurationResolverInterface;
use PhpCsFixer\FixerConfiguration\FixerOptionBuilder;
use PhpCsFixer\FixerDefinition\CodeSample;
use PhpCsFixer\FixerDefinition\FixerDefinition;
use PhpCsFixer\FixerDefinition\FixerDefinitionInterface;
use PhpCsFixer\Tokenizer\Analyzer\ArgumentsAnalyzer;
use PhpCsFixer\Tokenizer\CT;
use PhpCsFixer\Tokenizer\FCT;
use PhpCsFixer\Tokenizer\Token;
use PhpCsFixer\Tokenizer\Tokens;
use SplFileInfo;
use function array_fill_keys;
use function array_map;
use function array_reverse;
use function is_string;
use function ltrim;
use function preg_match;
use function str_contains;
use function strrpos;
use function strtolower;
use function substr;
use function trim;
use const T_CLASS;
use const T_COMMENT;
use const T_DECLARE;
use const T_DOUBLE_COLON;
use const T_ELLIPSIS;
use const T_ELSEIF;
use const T_FN;
use const T_FOR;
use const T_FOREACH;
use const T_FUNCTION;
use const T_IF;
use const T_NAMESPACE;
use const T_NEW;
use const T_NS_SEPARATOR;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_STATIC;
use const T_STRING;
use const T_SWITCH;
use const T_VARIABLE;
use const T_WHILE;
use const T_WHITESPACE;

/**
 * Flags positional arguments in multiline calls by prefixing them with a marker comment.
 *
 * A token-based fixer only sees one file, so it cannot know the parameter names of the function being called. Instead
 * of guessing, it marks every positional argument with `MARKER`; the code then no longer matches what the fixer
 * expects, so `php-cs-fixer fix --dry-run` fails in CI until a developer replaces the marked argument with a named one.
 *
 * @phpstan-type Call array{kind: 'function'|'method'|'static'|'new'|'other', name: string, class: ?string}
 */
final class NamedArgumentsRule extends AbstractFixer implements ConfigurableFixerInterface
{
    use ConfigurableFixerTrait;

    public const MARKER = '/* TODO: use named argument */';

    public const SCOPE_ALL = 'all';

    public const SCOPE_MULTILINE = 'multiline';

    public const SCOPE_SINGLE_LINE = 'single_line';

    public const DEFAULT_IGNORED_FUNCTIONS = [
        'sprintf',
        'vsprintf',
        'printf',
        'array_merge',
        'array_replace',
        'in_array',
        'compact',
    ];

    private const SAMPLE_NAMED = <<<'PHP'
        <?php
        foo($a, $b);
        foo(
            $a,
            bar: $b,
            ...$rest,
        );

        PHP;

    private const SAMPLE_IGNORED = <<<'PHP'
        <?php
        foo(
            $a,
            $b,
        );
        sprintf(
            '%s %s',
            $a,
            $b,
        );

        PHP;

    private const CONTROL_STRUCTURES = [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE];

    /** @var array<string, true> */
    private array $ignored = [];

    public function isCandidate(Tokens $tokens): bool
    {
        return $tokens->isTokenKindFound('(');
    }

    public function isRisky(): bool
    {
        return false;
    }

    public function getName(): string
    {
        return 'Instapro/named_arguments';
    }

    public function getPriority(): int
    {
        // Run after the layout fixers (e.g. method_argument_space, priority 30), so we decide on whether a call is
        // multiline once its layout is final.
        return -100;
    }

    public function getDefinition(): FixerDefinitionInterface
    {
        $description = 'A call is multiline when its arguments are split across lines: there is a line break after the '
            . 'opening parenthesis, after a comma or before the closing parenthesis. The "scope" option picks which '
            . 'calls are checked: only multiline calls (default), only single-line calls, or all of them. The fixer '
            . 'only sees one file, so it cannot know the parameter names of the callee. It marks every positional '
            . 'argument (not named, not unpacked with "...") with the comment "' . self::MARKER . '", '
            . 'which makes "php-cs-fixer fix --dry-run" fail until the argument is named and the comment removed. '
            . 'Marked arguments are left alone, so running the fixer again changes nothing.';
        $summary = 'Arguments of function, method and constructor calls must be named.';
        $samples = [
            new CodeSample(self::SAMPLE_NAMED),
            new CodeSample(self::SAMPLE_IGNORED, ['ignored_functions' => ['sprintf']]),
            new CodeSample(self::SAMPLE_NAMED, ['scope' => self::SCOPE_ALL]),
        ];

        return new FixerDefinition($summary, $samples, $description);
    }

    protected function createConfigurationDefinition(): FixerConfigurationResolverInterface
    {
        $scopes = [self::SCOPE_MULTILINE, self::SCOPE_SINGLE_LINE, self::SCOPE_ALL];
        $scope = new FixerOptionBuilder('scope', 'Which calls must use named arguments.');
        $scope->setAllowedValues($scopes);
        $scope->setDefault(self::SCOPE_MULTILINE);

        $description = 'Functions and methods that are allowed to use positional arguments. Use "name" for functions, '
            . '"Class::method" for static methods and constructors ("Class::__construct", also for "new Class"), '
            . 'and "->method" for instance methods of any object.';
        $ignored = new FixerOptionBuilder('ignored_functions', $description);
        $ignored->setAllowedTypes(['string[]']);
        $ignored->setDefault(self::DEFAULT_IGNORED_FUNCTIONS);

        return new FixerConfigurationResolver([$scope->getOption(), $ignored->getOption()]);
    }

    protected function configurePostNormalisation(): void
    {
        $names = array_map(self::normalizeName(...), $this->configuration['ignored_functions']);

        $this->ignored = array_fill_keys(keys: $names, value: true);
    }

    protected function applyFix(SplFileInfo $file, Tokens $tokens): void
    {
        $attributeRanges = $this->findAttributeRanges($tokens);
        $argumentsAnalyzer = new ArgumentsAnalyzer();

        // Walk backwards, so inserting tokens never shifts the indexes we still have to visit.
        for ($open = $tokens->count() - 1; $open >= 0; --$open) {
            if (!$tokens[$open]->equals('(') || $this->isInsideRange($open, $attributeRanges)) {
                continue;
            }

            $call = $this->analyzeCall($tokens, $open);
            if ($call === null || $this->isIgnored($call)) {
                continue;
            }

            $close = $tokens->findBlockEnd(Tokens::BLOCK_TYPE_PARENTHESIS_BRACE, $open);
            if (!$this->isInScope($this->isMultiline($tokens, $open, $close))) {
                continue;
            }

            $arguments = $argumentsAnalyzer->getArguments($tokens, $open, $close);
            foreach (array_reverse($arguments, true) as $start => $end) {
                $this->flagPositionalArgument($tokens, $start, $end);
            }
        }
    }

    private function isInScope(bool $multiline): bool
    {
        return match ($this->configuration['scope']) {
            self::SCOPE_MULTILINE => $multiline,
            self::SCOPE_SINGLE_LINE => !$multiline,
            default => true,
        };
    }

    private static function normalizeName(string $name): string
    {
        return strtolower(ltrim(trim($name), '\\'));
    }

    private function flagPositionalArgument(Tokens $tokens, int $start, int $end): void
    {
        $first = null;
        $marked = false;
        for ($index = $start; $index <= $end; ++$index) {
            $token = $tokens[$index];
            if ($token->isWhitespace()) {
                continue;
            }

            if ($token->isComment()) {
                $marked = $marked || trim($token->getContent()) === self::MARKER;

                continue;
            }

            $first = $index;

            break;
        }

        if ($first === null || $marked) {
            return;
        }

        // Unpacking (`...$args`) and first-class callable syntax (`foo(...)`).
        if ($tokens[$first]->isGivenKind([T_ELLIPSIS, CT::T_FIRST_CLASS_CALLABLE]) || $this->isNamedArgument($tokens, $first)) {
            return;
        }

        // When the argument starts a line, the marker goes on its own line above it. That is the layout that
        // method_argument_space gives to a comment that precedes an argument, so it will not be moved around later.
        $separator = ' ';
        $whitespace = $tokens[$first - 1];
        if ($whitespace->isWhitespace() && str_contains($whitespace->getContent(), "\n")) {
            $separator = substr($whitespace->getContent(), (int) strrpos($whitespace->getContent(), "\n"));
        }

        $tokens->insertAt($first, [
            new Token([T_COMMENT, self::MARKER]),
            new Token([T_WHITESPACE, $separator]),
        ]);
    }

    private function isNamedArgument(Tokens $tokens, int $first): bool
    {
        if ($tokens[$first]->isGivenKind(CT::T_NAMED_ARGUMENT_NAME)) {
            return true;
        }

        // Names that are reserved words (`class:`, `array:`, ...) are not turned into named argument tokens.
        $next = $tokens->getNextMeaningfulToken($first);

        return $next !== null
            && $tokens[$next]->getContent() === ':'
            && preg_match('/^[a-z_\x80-\xff][a-z0-9_\x80-\xff]*$/i', $tokens[$first]->getContent()) === 1;
    }

    /**
     * A call is multiline when there is a line break at argument level: right after the opening parenthesis, right
     * after a comma or right before the closing parenthesis. Arguments that merely contain line breaks, such as
     * `foo($a, function () {` or `foo([`, "hug" the parentheses and don't make the call multiline.
     */
    private function isMultiline(Tokens $tokens, int $open, int $close): bool
    {
        $afterSeparator = true;
        $pendingLineBreak = false;

        for ($index = $open + 1; $index < $close; ++$index) {
            $token = $tokens[$index];

            if ($token->isWhitespace() || $token->isComment()) {
                if (str_contains($token->getContent(), "\n")) {
                    if ($afterSeparator) {
                        return true;
                    }

                    $pendingLineBreak = true;
                }

                continue;
            }

            $pendingLineBreak = false;
            $afterSeparator = $token->equals(',');

            $block = Tokens::detectBlockType($token);
            if ($block !== null && $block['isStart']) {
                $index = $tokens->findBlockEnd($block['type'], $index);
            }
        }

        return $pendingLineBreak;
    }

    /** @return Call|null null when the parenthesis does not open the arguments of a call */
    private function analyzeCall(Tokens $tokens, int $open): ?array
    {
        $prev = $tokens->getPrevMeaningfulToken($open);
        if ($prev === null) {
            return null;
        }

        $token = $tokens[$prev];
        $before = $tokens->getPrevMeaningfulToken($prev);
        $beforeToken = $before === null ? null : $tokens[$before];

        if ($beforeToken?->isGivenKind([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
            return ['kind' => 'method', 'name' => $token->getContent(), 'class' => null];
        }

        if ($beforeToken?->isGivenKind(T_DOUBLE_COLON)) {
            return [
                'kind' => 'static',
                'name' => $token->getContent(),
                'class' => $this->readName($tokens, $tokens->getPrevMeaningfulToken($before))[0],
            ];
        }

        if ($token->isGivenKind(T_CLASS)) {
            return ['kind' => 'new', 'name' => 'class@anonymous', 'class' => null];
        }

        if ($token->isGivenKind([T_STRING, T_STATIC])) {
            [$name, $nameStart] = $this->readName($tokens, $prev);
            $beforeName = $tokens->getPrevMeaningfulToken($nameStart);
            $beforeNameToken = $beforeName === null ? null : $tokens[$beforeName];

            if ($beforeNameToken?->isGivenKind(T_NEW)) {
                return ['kind' => 'new', 'name' => (string) $name, 'class' => null];
            }

            if ($token->isGivenKind(T_STATIC) || $this->isDeclaration($tokens, $beforeName)) {
                return null;
            }

            return ['kind' => 'function', 'name' => (string) $name, 'class' => null];
        }

        if ($token->isGivenKind(T_VARIABLE) || $token->equals(']') || $token->isGivenKind(CT::T_ARRAY_SQUARE_BRACE_CLOSE)) {
            return ['kind' => 'other', 'name' => '', 'class' => null];
        }

        if ($token->isGivenKind([CT::T_DYNAMIC_PROP_BRACE_CLOSE, CT::T_DYNAMIC_VAR_BRACE_CLOSE, CT::T_ARRAY_INDEX_CURLY_BRACE_CLOSE])) {
            return ['kind' => 'other', 'name' => '', 'class' => null];
        }

        if ($token->equals(')')) {
            $groupStart = $tokens->findBlockStart(Tokens::BLOCK_TYPE_PARENTHESIS_BRACE, $prev);
            $beforeGroup = $tokens->getPrevMeaningfulToken($groupStart);
            if ($beforeGroup !== null && $tokens[$beforeGroup]->isGivenKind(self::CONTROL_STRUCTURES)) {
                return null;
            }

            // `foo()()`, `(function () {})()`, `($this->callback)()`
            return ['kind' => 'other', 'name' => '', 'class' => null];
        }

        // Language constructs (`isset`, `array`, `match`, `catch`, ...), declarations (`function`, `fn`, `use`) and
        // plain grouping parentheses.
        return null;
    }

    private function isDeclaration(Tokens $tokens, ?int $beforeName): bool
    {
        if ($beforeName === null) {
            return false;
        }

        if ($tokens[$beforeName]->isGivenKind([T_FUNCTION, T_FN])) {
            return true;
        }

        // `function &name(`
        if ($tokens[$beforeName]->isGivenKind(CT::T_RETURN_REF) || $tokens[$beforeName]->equals('&')) {
            $beforeAmpersand = $tokens->getPrevMeaningfulToken($beforeName);

            return $beforeAmpersand !== null && $tokens[$beforeAmpersand]->isGivenKind([T_FUNCTION, T_FN]);
        }

        return false;
    }

    /**
     * Reads a possibly qualified name ending at the given index.
     *
     * @return array{string|null, int} the name (null when there is none) and the index of its first token
     */
    private function readName(Tokens $tokens, ?int $end): array
    {
        if ($end === null || !$tokens[$end]->isGivenKind([T_STRING, T_STATIC, T_NAMESPACE])) {
            return [null, $end ?? 0];
        }

        $name = '';
        $start = $end;
        $index = $end;

        while (true) {
            $name = $tokens[$index]->getContent() . $name;
            $start = $index;

            $separator = $tokens->getPrevMeaningfulToken($index);
            if ($separator === null || !$tokens[$separator]->isGivenKind(T_NS_SEPARATOR)) {
                break;
            }

            $name = '\\' . $name;
            $start = $separator;

            $index = $tokens->getPrevMeaningfulToken($separator);
            if ($index === null || !$tokens[$index]->isGivenKind([T_STRING, T_NAMESPACE])) {
                break;
            }
        }

        return [$name, $start];
    }

    /** @param Call $call */
    private function isIgnored(array $call): bool
    {
        $name = self::normalizeName($call['name']);

        $key = match ($call['kind']) {
            'function' => $name,
            'method' => '->' . $name,
            'static' => is_string($call['class']) ? self::normalizeName($call['class']) . '::' . $name : null,
            'new' => $name . '::__construct',
            default => null,
        };

        return $key !== null && isset($this->ignored[$key]);
    }

    /** @return list<array{int, int}> */
    private function findAttributeRanges(Tokens $tokens): array
    {
        $ranges = [];
        foreach ($tokens as $index => $token) {
            if ($token->isGivenKind(FCT::T_ATTRIBUTE)) {
                $ranges[] = [$index, $tokens->findBlockEnd(Tokens::BLOCK_TYPE_ATTRIBUTE, $index)];
            }
        }

        return $ranges;
    }

    /** @param list<array{int, int}> $ranges */
    private function isInsideRange(int $index, array $ranges): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($index > $start && $index < $end) {
                return true;
            }
        }

        return false;
    }
}
