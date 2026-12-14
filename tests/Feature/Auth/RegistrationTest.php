<?php

use App\Models\User;

test('registration is disabled by default', function () {
    $this->get('/register')->assertNotFound();

    $this->post('/register', [
        'name' => 'Stranger',
        'email' => 'stranger@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
    expect(User::where('email', 'stranger@example.com')->exists())->toBeFalse();
});

test('registration screen can be rendered when enabled', function () {
    config(['pos.registration_enabled' => true]);

    $this->get('/register')->assertStatus(200);
});

test('registered users are not admins and cannot reach the admin area', function () {
    config(['pos.registration_enabled' => true]);

    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();

    $user = User::where('email', 'test@example.com')->firstOrFail();
    expect($user->is_admin)->toBeFalse();

    // Unverified, so first bounced to the verification notice...
    $this->get('/admin/dashboard')->assertRedirect(route('verification.notice'));

    // ...and once verified, signed out because they are not an admin.
    $user->markEmailAsVerified();
    $this->actingAs($user->fresh())->get('/admin/dashboard')->assertRedirect(route('login'));
    $this->assertGuest();
});

test('is_admin cannot be mass assigned through registration', function () {
    config(['pos.registration_enabled' => true]);

    $this->post('/register', [
        'name' => 'Sneaky',
        'email' => 'sneaky@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'is_admin' => true,
    ]);

    expect(User::where('email', 'sneaky@example.com')->firstOrFail()->is_admin)->toBeFalse();
});
