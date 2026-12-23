<?php

class IntersectionBerth
{
    public string $name = 'Quay';

    public function length(): int
    {
        return 12;
    }
}

it('reads what either half of an intersection has', function () {
    $types = returnTypesOf(<<<'PHP'
        /** @return \IntersectionBerth&object{pivot: array{position: int}} */
        public function berth()
        {
            return $this->unread();
        }

        public function name()
        {
            return $this->berth()->name;
        }

        public function pivot()
        {
            return $this->berth()->pivot;
        }

        public function length()
        {
            return $this->berth()->length();
        }

        public function missing()
        {
            return $this->berth()->nowhere;
        }
    PHP);

    expect($types['name'])->toBe('string')
        ->and($types['pivot'])->toBe('{position: int}')
        ->and($types['length'])->toBe('int')
        ->and($types['missing'])->toBe('mixed');
});
