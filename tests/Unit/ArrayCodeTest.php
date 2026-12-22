<?php

use Laravel\Surveyor\Analyzer\AnalyzedCache;

beforeEach(fn () => AnalyzedCache::clear());

it('follows writes into an array', function () {
    expect(returnTypesOf('
        public function named(int $id) {
            $book = [];
            $book["id"] = $id;
            $book["author"]["name"] = "Ann";
            return $book;
        }

        public function pushed(string $title) {
            $books = [];
            $books[] = ["title" => $title];
            return $books;
        }

        public function sometimes(bool $sold, int $price) {
            $book = ["id" => 1];
            if ($sold) {
                $book["price"] = $price;
            }
            return $book;
        }
    '))->toBe([
        'named' => '{id: int, author: {name: string}}',
        'pushed' => 'array<int, {title: string}>',
        'sometimes' => '{id: int, price?: int}',
    ]);
});

it('knows a loop may not run', function () {
    expect(returnTypesOf('
        /** @param list<string> $names */
        public function byName(array $names) {
            $lengths = [];
            foreach ($names as $name) {
                $lengths[$name] = strlen($name);
            }
            return $lengths;
        }

        /** @param list<string> $names */
        public function last(array $names) {
            $last = null;
            foreach ($names as $name) {
                $last = $name;
            }
            return $last;
        }
    '))->toBe([
        'byName' => '[]|array<string, int>',
        'last' => '?string',
    ]);
});

it('reads destructured values', function () {
    expect(returnTypesOf('
        public function positions() {
            [$id, $name] = [1, "Ann"];
            return ["id" => $id, "name" => $name];
        }

        /** @param list<array{id: int, tags: list<string>}> $books */
        public function keys(array $books) {
            $found = null;
            foreach ($books as ["tags" => $tags]) {
                $found = $tags;
            }
            return $found;
        }
    '))->toBe([
        'positions' => '{id: int, name: string}',
        'keys' => '?array<int, string>',
    ]);
});

it('fills in a missing key with ??= and +', function () {
    expect(returnTypesOf('
        public function assigned(?string $title) {
            $title ??= 5;
            return $title;
        }

        public function added(int $id) {
            $book = ["id" => $id];
            $book += ["title" => "Dune"];
            return $book;
        }
    '))->toBe([
        'assigned' => 'int|string',
        'added' => '{id: int, title: string}',
    ]);
});

it('types the results of array functions', function () {
    expect(returnTypesOf('
        /** @param list<int> $ids */
        public function mapped(array $ids) { return array_map(fn (int $id) => ["id" => $id], $ids); }

        /** @param array<string, int> $stock */
        public function keys(array $stock) { return array_keys($stock); }

        /** @param array<string, int> $stock */
        public function values(array $stock) { return array_values($stock); }

        /** @param list<array{id: int, title: string}> $books */
        public function column(array $books) { return array_column($books, "title"); }

        public function merged(int $id) { return array_merge(["id" => $id], ["title" => "Dune"]); }

        public function exploded(string $tags) { return explode(",", $tags); }
    '))->toBe([
        'mapped' => 'array<int, {id: int}>',
        'keys' => 'array<int, string>',
        'values' => 'array<int, int>',
        'column' => 'array<int, string>',
        'merged' => '{id: int, title: string}',
        'exploded' => 'array<int, string>',
    ]);
});
