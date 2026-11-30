<?php

declare(strict_types=1);

use App\Livewire\Founder\Runbook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

test('a non-founder cannot view the run book', function () {
    $user = User::factory()->create();

    actingAs($user)->get(route('founder.runbook'))->assertNotFound();
});

test('the founder sees the run book rendered from resources/docs', function () {
    expect(resource_path(Runbook::PATH))->toBeFile();

    actingAs(makeFounder())
        ->get(route('founder.runbook'))
        ->assertOk()
        ->assertSee('TheDirectorsRoom.com runbook')
        ->assertSee('<h2 id="1-the-system-at-a-glance">', false)
        ->assertSee('<a href="#1-the-system-at-a-glance">', false)
        ->assertSee('<div class="overflow-x-auto"><table>', false);
});

test('every contents link in the run book points at a heading on the page', function () {
    $html = (new Runbook)->html();

    preg_match_all('/<a href="#([^"]+)">/', $html, $links);
    preg_match_all('/<h[1-6] id="([^"]+)">/', $html, $ids);

    expect($links[1])->not->toBeEmpty()
        ->and(array_diff($links[1], $ids[1]))->toBe([]);
});

test('raw HTML in the run book is escaped, not rendered', function () {
    $html = (new Runbook)->html();

    expect($html)->not->toContain('<script');
});

test('the Founder menu links to the run book', function () {
    actingAs(makeFounder())
        ->get(route('founder.issues'))
        ->assertSee(route('founder.runbook'))
        ->assertSee('Run Book');
});
