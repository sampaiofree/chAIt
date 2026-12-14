<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('privacy is off by default and available to ordinary users', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('privacy.edit'))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/privacy')->where('hidePhoneNumbers', false));
});

test('privacy belongs to the user and can be enabled and disabled', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    foreach ([true, false] as $enabled) {
        $this->actingAs($user)->from('/dashboard')
            ->patch(route('privacy.update'), ['hide_phone_numbers' => $enabled])
            ->assertRedirect('/dashboard');
        expect($user->fresh()->hide_phone_numbers)->toBe($enabled)
            ->and($other->fresh()->hide_phone_numbers)->toBeFalse();
        $this->get(route('privacy.edit'))->assertInertia(fn (Assert $page) => $page
            ->where('hidePhoneNumbers', $enabled));
    }
});

test('invalid privacy preferences do not change the saved value', function () {
    $user = User::factory()->create(['hide_phone_numbers' => true]);
    $this->actingAs($user)->patch(route('privacy.update'), ['hide_phone_numbers' => 'invalid'])
        ->assertSessionHasErrors('hide_phone_numbers');
    expect($user->fresh()->hide_phone_numbers)->toBeTrue();
});

test('privacy requires authentication', function () {
    $this->get(route('privacy.edit'))->assertRedirect(route('login'));
    $this->patch(route('privacy.update'), ['hide_phone_numbers' => true])
        ->assertRedirect(route('login'));
});
