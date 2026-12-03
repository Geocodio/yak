<?php

// The player page and its video route show a task from a private thread to any signed-in member once the task has a
// pull request, and to nobody else outside the thread. WalkthroughPageTest proves both halves for each route.
return [
    'classified' => ['walkthroughs.show', 'walkthroughs.video'],
];
