<?php

return [
    'classified' => [
        // Mints a hand-off code for the signed-in Mac's or phone's own user; reads no thread.
        'app.desktop-session.store',
        // Redeems a code for the full web session of a Mac or a phone; the code names the user, no thread is read.
        'desktop.session',
    ],
];
