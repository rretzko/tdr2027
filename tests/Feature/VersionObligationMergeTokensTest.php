<?php

declare(strict_types=1);

use App\Models\Version;
use App\Models\VersionObligation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('mergeTokens replaces each token with its own value, not a positionally-swapped one', function () {
    $version = Version::factory()->create([
        'short_name' => 'NJASC',
        'name' => 'New Jersey All-State Chorus',
    ]);

    $result = VersionObligation::mergeTokens(
        'Short: {{versionShortName}} — Full: {{versionName}}',
        $version,
    );

    expect($result)->toBe('Short: NJASC — Full: New Jersey All-State Chorus');
});

test('mergeTokens HTML-escapes the Version names it substitutes', function () {
    $version = Version::factory()->create([
        'short_name' => '<img src=x onerror=alert(1)>',
        'name' => 'Rock & Roll "Chorus"',
    ]);

    $result = VersionObligation::mergeTokens('<p>{{versionShortName}} / {{versionName}}</p>', $version);

    expect($result)->toBe('<p>&lt;img src=x onerror=alert(1)&gt; / Rock &amp; Roll &quot;Chorus&quot;</p>');
});

test('mergeTokens does not expand a token that appears inside a substituted value', function () {
    $version = Version::factory()->create(['short_name' => '{{versionName}}', 'name' => 'Real Name']);

    expect(VersionObligation::mergeTokens('{{versionShortName}}', $version))->toBe('{{versionName}}');
});

test('mergeTokens tolerates a Version with no short name', function () {
    $version = Version::factory()->create(['short_name' => null, 'name' => 'Real Name']);

    expect(VersionObligation::mergeTokens('[{{versionShortName}}]', $version))->toBe('[]');
});
