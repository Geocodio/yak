<?php

use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Http;

it('loosens the level after confirming, then stands down in one click', function () {
    $repository = Repository::factory()->create();
    $repository->setApproval(2, 'shadow', null);
    fakeYakFiles([]);
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/*/rules/branches/*' => Http::response([]),
        'api.github.com/repos/*/branches/*' => Http::response(['protection' => ['enabled' => true, 'required_status_checks' => ['enforcement_level' => 'everyone', 'checks' => [['context' => 'ci']], 'contexts' => ['ci']]]]),
        'api.github.com/repos/*/pulls*' => Http::response([]),
        // The tab bar loads the Reviews page ahead of time, which reads the open pull requests.
        'api.github.com/graphql' => Http::response(['data' => ['repository' => ['pullRequests' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => []]]]]),
    ]);
    $this->actingAs(User::factory()->admin()->create());

    $page = visit(route('repos.approvals.show', $repository))
        ->click('[data-testid="approvals-level-3"]')
        ->click('[data-testid="approvals-transmit"]')
        ->assertVisible('[data-testid="approvals-confirm"]')
        ->click('[data-testid="approvals-confirm"]')
        ->assertSee('DEFCON 3 ROUND HOUSE, shadow is live.');

    $repository->refresh();
    expect($repository->approvalLevel())->toBe(3)->and($repository->approvalMode())->toBe('shadow');

    $page->click('[data-testid="approvals-stand-down"]')
        ->assertSee('DEFCON 1 COCKED PISTOL, review only is live.')
        ->assertNoJavascriptErrors();

    expect($repository->fresh()->approvalLevel())->toBe(1);
});
