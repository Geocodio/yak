<?php

// The Reviews list holds pull requests, not threads, and shows those of repositories that the person can open on GitHub.
// ReviewListTest proves that, for the list, the number and the address of one pull request.
// Questions about a pull request read no thread: a person reaches only their own, and only of a repository they can open.
return [
    'classified' => [
        'reviews',
        'reviews.sync',
        'reviews.views.store',
        'reviews.views.destroy',
        'reviews.show',
        'reviews.questions.index',
        'reviews.questions.store',
    ],
];
