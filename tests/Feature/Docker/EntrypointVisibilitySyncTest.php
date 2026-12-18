<?php

it('learns unknown repository visibility after migrating without stopping on a failure', function () {
    $script = file_get_contents(base_path('docker/entrypoint.sh'));

    expect($script)->toMatch('/artisan migrate[^\n]*\n( *#[^\n]*\n)? *php artisan yak:sync-repository-visibility --unknown --no-interaction \|\| true/');
});
