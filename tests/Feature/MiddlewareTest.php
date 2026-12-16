<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;
use VimaTech\LaravelQuotas\Middleware\EnsureFeatureIsAvailable;
use VimaTech\LaravelQuotas\Middleware\EnsureSubscriptionIsActive;

beforeEach(function () {
    Route::get('/subscribed', fn () => 'ok')->middleware(EnsureSubscriptionIsActive::class);
    Route::get('/feature', fn () => 'ok')->middleware(EnsureFeatureIsAvailable::class.':api');
});

it('treats an authenticated user that is not a model as holding no subscription', function () {
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->getJson('/subscribed')->assertStatus(402)->assertJsonPath('reason', 'no_subscription');
    $this->getJson('/feature')->assertStatus(403)->assertJsonPath('reason', 'feature_not_in_plan');
});
