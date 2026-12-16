<?php

// Saved views of the sidebar list hold a tab and filter keys only, never a thread. The list they open is the
// threads.list sweep. ThreadListViewTest proves who can see, change, delete and hide a view.
return [
    'classified' => [
        'threads.views.store',
        'threads.views.update',
        'threads.views.destroy',
        'threads.views.hidden',
    ],
];
