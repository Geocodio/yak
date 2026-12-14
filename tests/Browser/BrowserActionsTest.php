<?php

use Illuminate\Support\Facades\Route;

it('does an action once, also when it takes longer than a second', function (): void {
    Route::get('/slow-action', fn (): string => '<!doctype html><input id="text">');

    visit('/slow-action')
        ->typeSlowly('text', 'typed only once', 120)
        ->assertValue('#text', 'typed only once');
});

it('waits for the element of an action that comes late', function (): void {
    Route::get('/late-element', fn (): string => <<<'HTML'
        <!doctype html><output id="count">0</output>
        <script>
            setTimeout(() => {
                const button = Object.assign(document.createElement('button'), { id: 'late', textContent: 'Count' });
                button.onclick = () => document.querySelector('#count').textContent++;
                document.body.append(button);
            }, 1500);
        </script>
        HTML);

    visit('/late-element')->click('late')->assertSeeIn('#count', '1');
});
