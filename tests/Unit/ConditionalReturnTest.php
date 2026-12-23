<?php

it('picks the branch of a conditional return type that the argument fits', function () {
    $types = returnTypesOf(<<<'PHP'
        /**
         * @param  string|array|null  $key
         * @return ($key is null ? bool : ($key is string ? int : array{all: int}))
         */
        public function read($key = null)
        {
            return $this->unread($key);
        }

        /** @return ($key is null ? int : bool) */
        public function undocumented($key)
        {
            return $this->unread($key);
        }

        public function either()
        {
            return $this->undocumented('berth');
        }

        /**
         * @param  mixed  $key
         * @return ($key is not null ? int : bool)
         */
        public function negated($key)
        {
            return $this->unread($key);
        }

        public function none()
        {
            return $this->read();
        }

        public function literal()
        {
            return $this->read('berth');
        }

        public function list()
        {
            return $this->read(['berth']);
        }

        public function unknown($key)
        {
            return $this->read($key);
        }

        /**
         * @param  mixed  $key
         * @return ($key is string ? mixed : array{all: int})
         */
        public function open($key)
        {
            return $this->unread($key);
        }

        public function anything($key)
        {
            return $this->open($key);
        }

        /**
         * @param  array  $needles
         * @return ($needles is array{} ? bool : int)
         */
        public function search(array $needles)
        {
            return $this->unread($needles);
        }

        public function filled()
        {
            return $this->search(['berth']);
        }

        public function empty()
        {
            return $this->search([]);
        }

        public function given()
        {
            return $this->negated('berth');
        }

        public function missing()
        {
            return $this->negated(null);
        }
    PHP);

    expect($types['none'])->toBe('bool')
        ->and($types['literal'])->toBe('int')
        ->and($types['list'])->toBe('{all: int}')
        ->and($types['unknown'])->toBe('{all: int}')
        ->and($types['anything'])->toBe('mixed')
        ->and($types['filled'])->toBe('int')
        ->and($types['empty'])->toBe('bool')
        ->and($types['given'])->toBe('int')
        ->and($types['missing'])->toBe('bool')
        ->and($types['either'])->toBe('bool');
});
