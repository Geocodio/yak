<?php

it('sends an Inertia visit without a session to a full visit of the same address', function () {
    $this->get('/tasks?tab=log', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/tasks?tab=log'));
});

it('redirects a plain visit without a session to the login page', function () {
    $this->get('/tasks')->assertRedirect('/login');
});
