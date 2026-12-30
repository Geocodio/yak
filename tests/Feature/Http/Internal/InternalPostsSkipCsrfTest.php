<?php

it('demands a CSRF token on web POSTs but not on token-authenticated internal POSTs', function () {
    // CSRF checks are skipped while the app runs as "testing"; pretend otherwise.
    $this->app['env'] = 'local';

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->postJson('/internal/ssh/terminal/redeem', [])->assertStatus(401);
    $this->postJson('/threads', [])->assertStatus(419);
});
