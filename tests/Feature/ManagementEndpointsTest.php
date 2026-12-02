<?php

declare(strict_types=1);

use Grazulex\ShareLink\Models\ShareLink;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

function enableCreatedByColumn(): void
{
    config()->set('sharelink.user_tracking.enabled', true);
    Schema::table('share_links', function (Blueprint $table): void {
        $table->unsignedBigInteger('created_by')->nullable();
    });
}

it('can revoke a link via HTTP endpoint', function (): void {
    config()->set('sharelink.management.enabled', true);
    config()->set('sharelink.management.gate', 'manage-sharelinks');
    Gate::define('manage-sharelinks', fn (?object $user, ShareLink $link): bool => true);

    $model = ShareLink::create([
        'resource' => '/tmp/foo.txt',
        'token' => 'revoke-'.bin2hex(random_bytes(6)),
    ]);

    $this->post('/share/'.$model->token.'/revoke')
        ->assertOk()
        ->assertJsonStructure(['data' => ['token', 'resource', 'metadata', 'clicks']]);

    expect($model->fresh()->revoked_at)->not->toBeNull();
});

it('can extend a link via HTTP endpoint', function (): void {
    config()->set('sharelink.management.enabled', true);
    config()->set('sharelink.management.gate', 'manage-sharelinks');
    Gate::define('manage-sharelinks', fn (?object $user, ShareLink $link): bool => true);

    $model = ShareLink::create([
        'resource' => '/tmp/foo.txt',
        'token' => 'extend-'.bin2hex(random_bytes(6)),
        'expires_at' => now()->addHour(),
    ]);

    $this->post('/share/'.$model->token.'/extend', ['hours' => 2])
        ->assertOk()
        ->assertJsonStructure(['data' => ['token', 'resource', 'metadata', 'clicks']]);

    expect($model->fresh()->expires_at->greaterThan(now()->addHours(2)->subMinute()))->toBeTrue();
});

it('refuses management actions to a guest holding the token when no gate is configured', function (): void {
    config()->set('sharelink.management.gate', null);

    $model = ShareLink::create([
        'resource' => '/tmp/foo.txt',
        'token' => 'mgmt-guest-'.bin2hex(random_bytes(6)),
        'password' => bcrypt('secret'),
        'expires_at' => now()->subDay(),
        'metadata' => ['notify' => 'owner@example.com'],
    ]);

    $this->post('/share/'.$model->token.'/extend', ['hours' => 876000])
        ->assertStatus(403)
        ->assertJsonPath('code', 'sharelink.forbidden')
        ->assertJsonMissingPath('data');
    $this->post('/share/'.$model->token.'/revoke')
        ->assertStatus(403)
        ->assertJsonPath('code', 'sharelink.forbidden');

    $fresh = $model->fresh();
    expect($fresh->revoked_at)->toBeNull()
        ->and($fresh->expires_at->isPast())->toBeTrue();
    $this->get('/share/'.$model->token)->assertStatus(410);
});

it('refuses management actions to an authenticated user who did not create the link', function (): void {
    enableCreatedByColumn();

    $model = ShareLink::create([
        'resource' => '/tmp/foo.txt',
        'token' => 'mgmt-other-'.bin2hex(random_bytes(6)),
        'created_by' => 1,
    ]);

    $this->actingAs(new GenericUser(['id' => 2]));

    $this->post('/share/'.$model->token.'/revoke')->assertStatus(403);
    $this->post('/share/'.$model->token.'/extend', ['hours' => 1])->assertStatus(403);
    expect($model->fresh()->revoked_at)->toBeNull();
});

it('refuses management actions on a link without a recorded creator when no gate is configured', function (): void {
    enableCreatedByColumn();

    $model = ShareLink::create([
        'resource' => '/tmp/foo.txt',
        'token' => 'mgmt-orphan-'.bin2hex(random_bytes(6)),
    ]);

    $this->actingAs(new GenericUser(['id' => 1]));

    $this->post('/share/'.$model->token.'/revoke')->assertStatus(403);
});

it('lets the authenticated creator manage the link when no gate is configured', function (): void {
    enableCreatedByColumn();

    $model = ShareLink::create([
        'resource' => '/tmp/foo.txt',
        'token' => 'mgmt-owner-'.bin2hex(random_bytes(6)),
        'created_by' => 1,
        'expires_at' => now()->addHour(),
    ]);

    $this->actingAs(new GenericUser(['id' => 1]));

    $this->post('/share/'.$model->token.'/extend', ['hours' => 2])->assertOk();
    $this->post('/share/'.$model->token.'/revoke')->assertOk();

    expect($model->fresh()->revoked_at)->not->toBeNull();
});
