<?php

return [
    // Automations are rows of their own. A run row carries the public id of its thread and nothing else of it: no title, text or people.
    'global' => ['automations.index', 'automations.store', 'automations.update', 'automations.destroy', 'automations.toggle', 'automations.run-now', 'automations.runs', 'webhooks.automations'],
];
