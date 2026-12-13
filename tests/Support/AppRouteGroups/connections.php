<?php

return [
    'global' => [
        // Settings, Connections: deploy-wide configuration and each person's own sign-in; no thread data. The page shows
        // the thread titles of its call log only for threads the viewer can open (ConnectionControllerTest).
        'connections.index', 'connections.store', 'connections.update', 'connections.destroy', 'connections.check',
        'connections.sign-in', 'connections.sign-out', 'connections.callback',
    ],
];
