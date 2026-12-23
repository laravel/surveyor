<?php

it('keeps what every case may have written', function () {
    $types = returnTypesOf(<<<'PHP'
        public function nested(int $code)
        {
            $found = [];

            switch ($code) {
                case 1:
                    $found['first'] = 1;
                    if (rand(0, 1)) {
                        $found['maybe'] = true;
                    }
                    break;
                case 2:
                    $found['second'] = 'two';
                    if (rand(0, 1)) {
                        $found['also'] = true;
                    }
                    break;
            }

            return $found;
        }

        public function scalar(int $code)
        {
            $value = null;

            switch ($code) {
                case 1:
                    $value = 1;
                    break;
                case 2:
                    $value = 'two';
                    break;
            }

            return $value;
        }

        public function returned(int $code)
        {
            $value = 1;

            switch ($code) {
                case 1:
                    $value = 'one';

                    return $value;
                case 2:
                    return true;
            }

            return $value;
        }
    PHP);

    expect($types['nested'])->toContain('first')->toContain('maybe')->toContain('second')->toContain('also')
        ->and($types['scalar'])->toBe('?int|string')
        ->and($types['returned'])->toBe('bool|int|string');
});
