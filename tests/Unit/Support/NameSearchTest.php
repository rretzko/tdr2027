<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\NameSearch;

test('terms lowercases and splits on any whitespace', function () {
    expect(NameSearch::terms('  Eve   Faith Raisch '))->toBe(['eve', 'faith', 'raisch'])
        ->and(NameSearch::terms('   '))->toBe([]);
});

test('matches requires every word to appear in some field, in any order', function () {
    $user = (new User)->forceFill(['first_name' => 'Eve', 'middle_name' => 'Faith', 'last_name' => 'Raisch']);
    $fields = NameSearch::userFields($user);

    foreach (['', 'eve', 'Eve Raisch', 'raisch eve', 'ai', 'EVE FAITH RAISCH'] as $search) {
        expect(NameSearch::matches($search, $fields))->toBeTrue("search: {$search}");
    }

    foreach (['Eva', 'Eve Smith', 'eve raisch x'] as $search) {
        expect(NameSearch::matches($search, $fields))->toBeFalse("search: {$search}");
    }
});

test('matches tolerates null fields and still finds part of a hyphenated name', function () {
    expect(NameSearch::matches('jones ann', ['Ann', null, 'Smith-Jones']))->toBeTrue()
        ->and(NameSearch::userFields(null))->toBe([]);
});
