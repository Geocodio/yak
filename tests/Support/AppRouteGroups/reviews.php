<?php

// Questions, running copies and videos of a pull request read no thread: a person reaches only their own questions and copies, and only of a repository they can open. ReviewRouteAccessTest proves that for each route.
// The Reviews list holds pull requests, not threads, and shows those of repositories that the person can open on GitHub.
// ReviewListTest proves that, for the list and the number. The page of one pull request is in VisibilityRoutes::global().
return [
    'classified' => [
        'reviews',
        'reviews.sync',
        'reviews.views.store',
        'reviews.views.destroy',
        'reviews.questions.index',
        'reviews.questions.store',
        'reviews.app.show',
        'reviews.app.output',
        'reviews.app.open',
        'reviews.app.restart',
        'reviews.app.frame',
        'reviews.app.terminal-sessions.store',
        'reviews.app.choose',
        'reviews.app.cases.store',
        'reviews.app.cases.destroy',
        'reviews.app.fix',
        'reviews.video.record',
    ],
];
