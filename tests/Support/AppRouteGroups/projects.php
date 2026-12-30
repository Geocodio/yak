<?php

// Tests\Feature\Projects\ProjectPagesTest and ProjectMovesTest check these: a project is for the whole team, holds no private thread, and only counts what the viewer cannot open.
return [
    'classified' => [
        'projects.index', 'projects.list', 'projects.store', 'projects.show', 'projects.update',
        'projects.close', 'projects.open', 'projects.open.undo', 'projects.pin', 'projects.unpin',
        'projects.linear.use', 'projects.linear.retry', 'projects.linear.link', 'projects.linear.unlink',
        'projects.moves.undo', 'projects.moves.answer', 'projects.moves.undo-batch', 'projects.roadmap',
        'projects.files.store', 'projects.files.show', 'projects.files.destroy', 'projects.files.restore',
        'projects.decisions.store', 'projects.decisions.destroy', 'projects.decisions.undo', 'projects.decisions.restore',
    ],
];
