<?php

it('keeps what a ternary or match condition proves inside that expression', function () {
    $types = returnTypesOf(<<<'PHP'
        public function berth(): ?string
        {
            return $this->unread();
        }

        public function afterTernary()
        {
            $first = $this->berth();
            $second = $this->berth();
            $label = $first === null && $second === null ? 'none' : 'some';

            return $first;
        }

        public function afterMatch()
        {
            $first = $this->berth();
            $second = $this->berth();
            $label = match (true) {
                $first === null && $second === null => 'none',
                default => 'some',
            };

            return $first;
        }

        public function eitherSide()
        {
            $first = $this->berth();
            $second = $this->berth();

            if ($first === null || $second === null) {
                return $first;
            }

            return 2;
        }
    PHP);

    expect($types['afterTernary'])->toBe('?string')
        ->and($types['afterMatch'])->toBe('?string')
        ->and($types['eitherSide'])->toBe('?string|int');
});
