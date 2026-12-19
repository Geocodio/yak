<?php

return [
    /*
     * The names of the code steps a card may list. One place: the card form request validates against it.
     */
    'steps' => ['ci_timing', 'flaky_tests', 'sentry_issues', 'review_feedback', 'ci_failures', 'connection_check'],

    /*
     * The kinds of work in the "inside Yak" outcome level. Each is set to by_itself, draft or never.
     */
    'outcome_kinds' => ['threads', 'thread_messages', 'thread_notes', 'branch_pushes', 'cleanup', 'requests', 'plans', 'rule_prs'],
];
