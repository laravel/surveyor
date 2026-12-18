<?php

namespace App\Support;

class ConstantArrayCatalog
{
    public const TAGS = ['new', 'sale'];

    /**
     * @return array{tags: array<int, string>}
     */
    public static function other(): array
    {
        return ['tags' => ConstantArrayTags::TAGS];
    }

    /**
     * @return array{tags: array<int, string>}
     */
    public static function own(): array
    {
        return ['tags' => self::TAGS];
    }

    public function callsOther()
    {
        return self::other();
    }

    public function callsOwn()
    {
        return self::own();
    }
}
