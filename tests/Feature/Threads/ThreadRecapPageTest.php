<?php

use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../../Support/RecapHelpers.php';

beforeEach(fn () => $this->withoutVite());

it('gives a returning person the recap', function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $priya, 'Hello');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'A remark while she was away');

    $this->actingAs($priya)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Show')
        ->where('recap.items.0.kind', 'comment')
        ->where('recap.items.0.text', 'commented: “A remark while she was away”')
        ->whereNot('recap.since', null)
        ->where('recap.hasEarlier', false));
});

it("gives the app's embedded page the same recap", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $priya, 'Hello');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'A remark while she was away');
    [$device] = phoneWithHeaders(['user_id' => $priya->id]);

    actingAsEmbed(embedSessionData($priya, $device));

    $this->get(route('app.embed.threads.show', $thread))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('recap.items.0.kind', 'comment')
        ->whereNot('recap.since', null));
});

it('gives a thread with one person a null recap', function () {
    [$thread, $priya] = recapWorld();
    recapSeen($thread, $priya);

    $this->actingAs($priya)->get(route('threads.show', $thread))->assertInertia(fn (Assert $page) => $page
        ->where('recap', null));
});

it("keeps the phone API's thread payload as it was", function () {
    [$thread, $priya, $jonas] = recapWorld();
    recapComment($thread, $priya, 'Hello');
    recapSeen($thread, $priya);
    recapComment($thread, $jonas, 'A remark while she was away');

    $this->getJson(route('app.threads.show', $thread), phoneHeadersFor($priya))->assertOk()->assertJsonMissingPath('recap');
});
