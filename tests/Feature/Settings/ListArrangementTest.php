<?php

use App\Enums\TaskStatus;
use App\Models\BranchDeployment;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Support\LoadedPages;
use Illuminate\Database\Eloquent\Factories\Sequence;

beforeEach(function () {
    $this->travelTo('2026-05-14 12:00:00');
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

/** Saves the groups of a list the way the page does. */
function arrange(string $list, ?string $group, ?string $subgroup = null, array $hidden = []): void
{
    test()->patch(route('settings.lists.update', $list), ['group' => $group, 'subgroup' => $subgroup, 'hidden' => $hidden])->assertRedirect()->assertSessionHasNoErrors();
}

/** @return list<array<string, mixed>> */
function rowsOf(string $route, string $prop, array $query = []): array
{
    return test()->get(route($route, $query))->assertOk()->viewData('page')['props'][$prop]['data'];
}

test('an arrangement is saved for one list, and the page gets it back', function () {
    arrange('repositories', 'status', 'ci', ['base']);

    $this->get(route('repos'))->assertInertia(fn ($page) => $page->where('arrangement', ['group' => 'status', 'subgroup' => 'ci', 'hidden' => ['base']]));
    $this->get(route('deployments'))->assertInertia(fn ($page) => $page->where('arrangement', ['group' => null, 'subgroup' => null, 'hidden' => []]));
});

test('a save keeps the other lists, also one that another request stored after this one began', function () {
    // The signed-in person of these requests was read before the first save, as in two requests at the same time.
    $this->user->newQuery()->whereKey($this->user->id)->update(['list_arrangements' => json_encode(['deployments' => ['group' => 'status', 'subgroup' => null, 'hidden' => ['url']], 'threads' => ['order' => 'title']])]);

    arrange('repositories', 'ci');
    $this->patchJson(route('settings.thread-list.update'), ['subgroup' => 'state'])->assertNoContent();

    expect($this->user->fresh()->list_arrangements)->toBe([
        'deployments' => ['group' => 'status', 'subgroup' => null, 'hidden' => ['url']],
        'threads' => ['order' => 'title', 'subgroup' => 'state'],
        'repositories' => ['group' => 'ci', 'subgroup' => null, 'hidden' => []],
    ]);
});

test('an unknown list, group or column is refused', function () {
    $this->patch('/settings/lists/people', ['group' => null, 'subgroup' => null, 'hidden' => []])->assertNotFound();
    $this->patch(route('settings.lists.update', 'deployments'), ['group' => 'severity', 'subgroup' => null, 'hidden' => ['branch']])->assertSessionHasErrors(['group', 'hidden.0']);
});

test('a stored value this release does not know is left out', function () {
    $this->user->forceFill(['list_arrangements' => ['deployments' => ['group' => 'size', 'subgroup' => 'repo', 'hidden' => ['colour', 'url']]]])->save();

    $this->get(route('deployments'))->assertInertia(fn ($page) => $page->where('arrangement', ['group' => null, 'subgroup' => null, 'hidden' => ['url']]));
});

test('the thread log keeps each status together, in the order that needs a person first', function () {
    $withTask = fn (string $title, TaskStatus $status, array $attributes = []) => YakTask::factory()->create(['thread_id' => Thread::factory()->create(['title' => $title, ...$attributes])->id, 'status' => $status]);
    $withTask('Done', TaskStatus::Success, ['last_activity_at' => now()]);
    $withTask('Working', TaskStatus::AwaitingCi, ['last_activity_at' => now()->subHour()]);
    $withTask('Asks', TaskStatus::AwaitingClarification, ['last_activity_at' => now()->subHours(2)]);
    $withTask('Failed', TaskStatus::Failed, ['last_activity_at' => now()->subHours(3)]);
    $withTask('Closed while it asked', TaskStatus::AwaitingClarification, ['last_activity_at' => now()->subHours(4), 'status' => 'closed']);
    $withTask('Done before', TaskStatus::Success, ['last_activity_at' => now()->subHours(5)]);

    arrange('thread-log', 'status');
    $rows = rowsOf('threads.log', 'rows');

    expect(array_column($rows, 'title'))->toBe(['Asks', 'Working', 'Failed', 'Done', 'Done before', 'Closed while it asked'])
        ->and(array_map(fn (array $row): string => $row['status']['key'], $rows))->toBe(['needs_you', 'working', 'stopped', 'done', 'done', 'closed']);
});

test('the thread log sorts inside two levels of groups', function () {
    Thread::factory()->create(['title' => 'App old', 'repo' => 'acme/app', 'last_activity_at' => now()->subMonth()]);
    Thread::factory()->create(['title' => 'No repository', 'repo' => Thread::UNKNOWN_REPOSITORY, 'last_activity_at' => now()]);
    Thread::factory()->create(['title' => 'Docs today', 'repo' => 'acme/docs', 'last_activity_at' => now()]);
    Thread::factory()->create(['title' => 'App today', 'repo' => 'acme/app', 'last_activity_at' => now()->subHour()]);
    Thread::factory()->create(['title' => 'App this week', 'repo' => 'acme/app', 'last_activity_at' => now()->subDays(2)]);

    arrange('thread-log', 'repo', 'day');
    $rows = rowsOf('threads.log', 'rows');

    expect(array_column($rows, 'title'))->toBe(['App today', 'App this week', 'App old', 'Docs today', 'No repository'])
        ->and(array_column($rows, 'day'))->toBe(['today', 'this_week', 'older', 'today', 'today']);

    // Oldest first turns the threads around inside a day group, and the groups stay in their order.
    Thread::factory()->create(['title' => 'App this morning', 'repo' => 'acme/app', 'last_activity_at' => now()->subHours(4)]);
    $oldestFirst = rowsOf('threads.log', 'rows', ['repo' => 'acme/app', 'sort' => 'last_activity', 'direction' => 'asc']);

    expect(array_column($oldestFirst, 'title'))->toBe(['App this morning', 'App today', 'App this week', 'App old']);
});

test('the thread log takes several repositories and several pull request states', function () {
    foreach (['acme/app', 'acme/docs', 'acme/site'] as $repo) {
        Thread::factory()->create(['title' => $repo, 'repo' => $repo]);
    }

    expect(array_column(rowsOf('threads.log', 'rows', ['repo' => ['acme/app', 'acme/docs'], 'pull_request' => ['open', 'none']]), 'title'))->toEqualCanonicalizing(['acme/app', 'acme/docs'])
        ->and(rowsOf('threads.log', 'rows', ['pull_request' => ['open']]))->toBe([]);
});

test('deployments group by status and repository, filter by both and sort by branch', function () {
    $app = Repository::factory()->create(['slug' => 'acme/app']);
    $docs = Repository::factory()->create(['slug' => 'acme/docs']);
    BranchDeployment::factory()->hibernated()->for($app)->create(['branch_name' => 'b-app-asleep']);
    BranchDeployment::factory()->running()->for($docs)->create(['branch_name' => 'c-docs-up']);
    BranchDeployment::factory()->running()->for($app)->create(['branch_name' => 'd-app-up']);
    BranchDeployment::factory()->running()->for($app)->create(['branch_name' => 'a-app-up']);

    arrange('deployments', 'status', 'repo');

    expect(array_column(rowsOf('deployments', 'deployments', ['sort' => 'branch']), 'branch'))->toBe(['a-app-up', 'd-app-up', 'c-docs-up', 'b-app-asleep'])
        ->and(array_column(rowsOf('deployments', 'deployments', ['status' => ['running'], 'repo' => ['acme/docs']]), 'branch'))->toBe(['c-docs-up']);
});

test('review comments group by pull request, then severity', function () {
    // Newest first without groups: the older pull request was reviewed last, and its comments come in the opposite order.
    $newer = PrReview::factory()->create(['repo' => 'acme/app', 'pr_number' => 12, 'submitted_at' => now()->subDay()]);
    $older = PrReview::factory()->create(['repo' => 'acme/app', 'pr_number' => 9, 'submitted_at' => now()]);
    PrReviewComment::factory()->for($newer, 'review')->create(['severity' => 'must_fix', 'file_path' => 'newer-must.php']);
    PrReviewComment::factory()->for($newer, 'review')->create(['severity' => 'consider', 'file_path' => 'newer-consider.php']);
    PrReviewComment::factory()->for($older, 'review')->create(['severity' => 'must_fix', 'file_path' => 'older.php']);
    expect(array_column(rowsOf('pr-reviews', 'comments'), 'filePath'))->toBe(['older.php', 'newer-consider.php', 'newer-must.php']);

    arrange('pr-reviews', 'pull_request', 'severity');

    expect(array_column(rowsOf('pr-reviews', 'comments'), 'filePath'))->toBe(['newer-must.php', 'newer-consider.php', 'older.php']);
});

test('review comments take several values of each filter', function (string $filter, array $picked, array $files) {
    foreach (['app' => ['must_fix', 'Security'], 'docs' => ['should_fix', 'Tests'], 'site' => ['consider', 'Performance']] as $name => [$severity, $category]) {
        $review = PrReview::factory()->create(['repo' => "acme/{$name}"]);
        PrReviewComment::factory()->for($review, 'review')->create(['severity' => $severity, 'category' => $category, 'file_path' => "{$name}.php"]);
    }

    expect(array_column(rowsOf('pr-reviews', 'comments', [$filter => $picked]), 'filePath'))->toEqualCanonicalizing($files);
})->with([
    'severity' => ['severity', ['must_fix', 'consider'], ['app.php', 'site.php']],
    'category' => ['category', ['Security', 'Tests'], ['app.php', 'docs.php']],
    'repository' => ['repo', ['acme/docs', 'acme/site'], ['docs.php', 'site.php']],
]);

test('a refresh of a grouped list sends every page on screen, and the scroll goes on after them', function () {
    BranchDeployment::factory()->running()->for(Repository::factory())->count(60)->sequence(fn (Sequence $sequence): array => ['branch_name' => "branch-{$sequence->index}"])->create();
    arrange('deployments', 'status');
    $version = $this->get(route('deployments'))->viewData('page')['version'];
    $refresh = fn (string $pages) => $this->get(route('deployments'), [
        'X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Component' => 'Deployments/Index', 'X-Inertia-Partial-Data' => 'deployments', 'X-Inertia-Reset' => 'deployments', LoadedPages::HEADER => $pages,
    ])->assertOk();

    $refresh('2')->assertJsonCount(50, 'props.deployments.data')
        ->assertJsonPath('props.deployments.per_page', 25)
        ->assertJsonPath('scrollProps.deployments', ['pageName' => 'page', 'previousPage' => null, 'nextPage' => 3, 'currentPage' => 2, 'reset' => true])
        ->assertJsonMissingPath('mergeProps');
    $refresh('900')->assertJsonCount(60, 'props.deployments.data')->assertJsonPath('scrollProps.deployments.nextPage', null);
    $refresh('nonsense')->assertJsonCount(25, 'props.deployments.data')->assertJsonPath('scrollProps.deployments.nextPage', 2);
});
