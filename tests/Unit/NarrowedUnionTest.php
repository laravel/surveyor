<?php

it('keeps every member of a union that a type check allows', function () {
    $types = returnTypesOf(<<<'PHP'
        /** @return array{berths: int}|mixed */
        public function anything($value)
        {
            if (is_object($value)) {
                return ['berths' => 2];
            }

            return $value;
        }

        public function ternary(int $kind)
        {
            $value = $kind === 1 ? 'full' : ($kind === 2 ? ['berths' => 2] : ['name' => 'Quay']);

            return is_array($value) ? $value : 1;
        }

        public function text(int $kind)
        {
            $value = $kind === 1 ? ['berths' => 2] : ($kind === 2 ? 'full' : null);

            return is_string($value) ? $value : 1;
        }

        public function open($given)
        {
            $value = $this->anything($given);

            return is_array($value) ? $value : 1;
        }
    PHP);

    expect($types['ternary'])->toBe('int|{berths?: int, name?: string} or []')
        ->and($types['text'])->toBe('int|string')
        ->and($types['open'])->not->toBe('int|{berths: int}');
});
