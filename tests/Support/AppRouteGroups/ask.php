<?php

// Tests\Feature\Ask\AskPrivacyTest checks these: they answer with the signed-in person's own questions only.
return [
    'classified' => ['ask.index', 'ask.store', 'ask.stop', 'ask.seen', 'ask.threads.store'],
];
