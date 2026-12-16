<?php

// The API client routes sit behind the thread drive middleware, so a hidden thread answers exactly like a missing
// one. ThreadApiRequestControllerTest proves it for each route.
return [
    'classified' => [
        'threads.api-requests.index',
        'threads.api-requests.store',
        'threads.api-requests.endpoints',
        'threads.api-requests.missing',
        'threads.api-requests.keys.reset',
        'threads.api-requests.show',
        'threads.api-requests.update',
        'threads.api-requests.destroy',
        'threads.api-requests.responses.show',
        'threads.api-requests.responses.cancel',
    ],
];
