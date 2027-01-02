<?php

return [
    // The routes of automations v2 answer with rows and ids of automations only, never the text or people of a thread.
    'global' => [
        'automations.show', 'automations.memory.show', 'automations.memory.update', 'automations.memory.restore', 'automations.drafts.start', 'automations.drafts.skip', 'automations.adopt',
        'repos.automation-budget.update', 'automations.versions.index', 'automations.versions.restore', 'automations.effects.undo', 'automations.suggestions.accept', 'automations.suggestions.dismiss',
        'settings.digest.update', 'automations.setup.store', 'automations.proposal.turn-on', 'automations.proposal.dismiss', 'automations.reset', 'automations.duplicate', 'settings.automations.show', 'settings.automations.update',
        'automations.digest.open',
    ],
];
