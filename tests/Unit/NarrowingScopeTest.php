<?php

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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

it('keeps types on the non-null branch of a strict null comparison in a ternary', function () {
    forgetAnalysis();
    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
    });

    config()->set('auth.providers.users.model', User::class);

    try {
        $types = returnTypesOf(<<<'PHP'
            protected ?User $currentUser = null;

            public function share(Request $request, string $role): array
            {
                $user = $request->user();

                return [
                    'eqNull' => $user === null ? null : [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                    ],
                    'nullEq' => null === $user ? null : [
                        'id' => $user->id,
                        'name' => $user->name,
                    ],
                    'neqNull' => $user !== null ? [
                        'id' => $user->id,
                        'name' => $user->name,
                    ] : null,
                    'notEqNull' => ! ($user === null) ? [
                        'id' => $user->id,
                        'name' => $user->name,
                    ] : null,
                    'propEqNull' => $this->currentUser === null ? null : [
                        'id' => $this->currentUser->id,
                        'name' => $this->currentUser->name,
                    ],
                    'nonNullValue' => $user === null ? 'guest' : $user,
                    'otherLiteral' => $role === 'admin' ? 'yes' : $role,
                ];
            }
        PHP, "use Illuminate\\Http\\Request;\nuse App\\Models\\User;");
    } finally {
        Schema::dropIfExists('users');
        forgetAnalysis();
    }

    expect($types['share'])->toBe(
        '{eqNull: ?{id: int, name: string, email: string}, nullEq: ?{id: int, name: string}, neqNull: ?{id: int, name: string}, notEqNull: ?{id: int, name: string}, propEqNull: ?{id: int, name: string}, nonNullValue: User|string, otherLiteral: string|string}'
    );
});
