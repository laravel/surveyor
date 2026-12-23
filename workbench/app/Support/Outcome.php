<?php

namespace App\Support;

use App\Models\User;

/**
 * @template T
 * @template E
 */
abstract class Outcome
{
    /**
     * @return Outcome<User, string>
     */
    abstract public static function ofUser(): self;

    /**
     * @template R
     *
     * @param  callable(T): R  $ok
     * @param  callable(E): R  $err
     * @return R
     */
    abstract public function match(callable $ok, callable $err): mixed;

    /**
     * @template TClass
     *
     * @param  class-string<TClass>  $class
     * @return TClass|null
     */
    abstract public function find(string $class): mixed;
}
