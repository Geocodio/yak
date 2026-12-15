<?php

return [
    // Automations are rows of their own. A run row carries the public id of its thread and nothing else of it: no title, text or people.
    // A run of a built-in automation also has the title of its task, only for a person who may open the thread.
    'global' => ['automations.index', 'automations.store', 'automations.update', 'automations.destroy', 'automations.toggle', 'automations.run-now', 'automations.runs', 'automations.built-in.update', 'automations.built-in.sentry-policy.update', 'automations.built-in.runs', 'webhooks.automations'],
];
