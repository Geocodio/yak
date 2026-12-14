<?php

return [
    'classified' => [
        // Mints a hand-off code for the signed-in Mac's own user; reads no thread.
        'app.desktop-session.store',
        // Redeems a code for the Mac's web session; the code names the user, no thread is read.
        'desktop.session',
    ],
];
