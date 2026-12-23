<?php

it('reads every return in a closure, however deep', function () {
    $types = returnTypesOf(<<<'PHP'
        public function early()
        {
            $find = function (): ?array {
                if (rand(0, 1)) {
                    return null;
                }

                return ['id' => 1];
            };

            return $find();
        }

        public function nested(array $codes)
        {
            $find = function () use ($codes) {
                foreach ($codes as $code) {
                    if ($code === 1) {
                        return 'one';
                    }
                }

                return false;
            };

            return $find();
        }
    PHP);

    expect($types['early'])->toBe('?{id: int}')
        ->and($types['nested'])->toBe('bool|string');
});
