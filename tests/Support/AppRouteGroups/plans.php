<?php

// The plan board, checklist and "Send now" routes sit behind the thread drive middleware, so a hidden thread answers
// exactly like a missing one. PlanRoutesTest and PublicTextChecksTest prove it for each route.
return [
    'classified' => ['threads.plan.start', 'threads.plan.parts.update', 'threads.plan.parts.destroy', 'threads.plan.parts.retry', 'threads.checklist.update', 'threads.notes.send-now', 'threads.public-text.send', 'threads.public-text.leave-out'],
];
