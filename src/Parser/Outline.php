<?php

namespace Laravel\Surveyor\Parser;

use Laravel\Surveyor\Analysis\EntityType;
use PhpToken;

/**
 * The parts of a file that say how its names resolve and how its members are
 * declared, without the bodies of its functions.
 */
class Outline
{
    /**
     * @param  string  $imports  The code above the class: its namespace and imports
     * @param  string  $hash  Moves with anything in the file but a function's body
     */
    public function __construct(
        public readonly string $imports,
        public readonly string $className,
        public readonly EntityType $entityType,
        public readonly string $hash,
    ) {
        //
    }

    /**
     * Null for a file that doesn't come down to imports and one class, interface or trait.
     */
    public static function of(string $code): ?self
    {
        $tokens = PhpToken::tokenize($code);
        $declared = '';
        $statementEnd = 0;
        $class = null;
        $previous = null;

        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];
            $declared .= $token->text;

            if ($token->isIgnorable()) {
                continue;
            }

            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && ! $previous?->is([T_DOUBLE_COLON, T_NEW])) {
                if ($class !== null || $token->is(T_ENUM)) {
                    return null;
                }

                $class = $index;
            } elseif ($class === null && $token->is(';')) {
                $statementEnd = $token->pos + 1;
            } elseif ($class === null && $token->is([T_FUNCTION, T_IF]) && ! $previous?->is(T_USE)) {
                return null;
            } elseif ($token->is(T_FUNCTION) && $class !== null) {
                $index = self::skipBody($tokens, $index, $declared);
                $token = $tokens[$index] ?? $token;
            }

            $previous = $token;
        }

        if ($class === null) {
            return null;
        }

        for ($name = $class + 1; isset($tokens[$name]) && $tokens[$name]->isIgnorable(); $name++);

        return new self(
            substr($code, 0, $statementEnd) ?: '<?php',
            $tokens[$name]->text,
            match ($tokens[$class]->id) {
                T_INTERFACE => EntityType::INTERFACE_TYPE,
                T_TRAIT => EntityType::TRAIT_TYPE,
                default => EntityType::CLASS_TYPE,
            },
            hash('xxh128', $declared),
        );
    }

    /**
     * @param  list<PhpToken>  $tokens
     */
    protected static function skipBody(array $tokens, int $index, string &$declared): int
    {
        $last = count($tokens) - 1;

        while ($index < $last && ! $tokens[$index]->is(['{', ';'])) {
            $declared .= $tokens[++$index]->text;
        }

        if (! $tokens[$index]->is('{')) {
            return $index;
        }

        for ($depth = 1; $depth > 0 && $index < $last;) {
            $token = $tokens[++$index];

            if ($token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif ($token->is('}')) {
                $depth--;
            }
        }

        return $index;
    }
}
