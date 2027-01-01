<?php

use App\Services\IncusSandboxManager;
use Symfony\Component\Process\Process;

function runGhWrapper(array $arguments, string $realGh = '/bin/echo'): array
{
    $path = tempnam(sys_get_temp_dir(), 'ghwrapper');
    file_put_contents($path, IncusSandboxManager::ghWrapperScript());
    chmod($path, 0755);

    $process = new Process([$path, ...$arguments], null, ['YAK_REAL_GH' => $realGh]);
    $process->run();
    unlink($path);

    return [$process->getExitCode(), trim($process->getOutput()), trim($process->getErrorOutput())];
}

it('passes ordinary commands to the real gh', function (array $arguments) {
    [$exitCode, $output] = runGhWrapper($arguments);

    expect($exitCode)->toBe(0)->and($output)->toBe(implode(' ', $arguments));
})->with([
    'pr view' => [['pr', 'view', '1']],
    'run rerun' => [['run', 'rerun', '123', '--failed']],
    'api read' => [['api', 'repos/o/r/pulls']],
    'protection read' => [['api', 'repos/o/r/branches/main/protection', '--jq', '.required_pull_request_reviews']],
    'rules read' => [['api', '-X', 'GET', 'repos/o/r/rulesets', '-f', 'per_page=100']],
    'graphql read' => [['api', 'graphql', '-f', 'query=query { repository(owner: "o", name: "r") { pullRequest(number: 1) { reviews(states: APPROVED) { totalCount } } } }']],
    'review with comments' => [['api', 'repos/o/r/pulls/1/reviews', '-f', 'event=COMMENT']],
    'thread reply that says approve' => [['api', 'graphql', '-f', 'query=mutation { addPullRequestReviewThreadReply(input: {pullRequestReviewThreadId: "x", body: "I approve of this name"}) { clientMutationId } }']],
    'graphql comment review that says approve' => [['api', 'graphql', '-f', 'query=mutation { addPullRequestReview(input: {pullRequestId: "x", event: COMMENT, body: "A person must approve"}) { clientMutationId } }']],
    'review comment that names a person' => [['api', 'repos/o/r/pulls/1/reviews', '-f', 'event=COMMENT', '-f', 'comments[][body]=@ana look']],
    'attached review comment that names a person' => [['api', 'repos/o/r/pulls/1/reviews', '-fevent=COMMENT', '--raw-field=comments[][body]=@ana look']],
    'label named approve' => [['api', 'repos/o/r/issues/1/labels', '-f', 'labels[]=approve']],
    'workflow input approve' => [['api', 'repos/o/r/actions/workflows/ci.yml/dispatches', '-f', 'ref=main', '-f', 'inputs[mode]=approve']],
    'review that names a person' => [['api', 'repos/o/r/pulls/1/reviews', '-f', 'event=COMMENT', '-f', 'body=@ana please look']],
    'comment from a file' => [['api', 'repos/o/r/issues/1/comments', '--input', 'body.json']],
    'repo flag first' => [['pr', '-R', 'o/r', 'view', '1']],
]);

it('refuses merges and deletes', function (array $arguments) {
    [$exitCode, $output, $error] = runGhWrapper($arguments);

    expect($exitCode)->toBe(2)
        ->and($output)->toBe('')
        ->and($error)->toBe('Yak does not merge or delete with gh. When a person asked for a merge, call the merge_pull_request tool; otherwise a person merges from the pull request menu.');
})->with([
    'pr merge' => [['pr', 'merge', '1']],
    'admin merge' => [['pr', 'merge', '1', '--admin']],
    'merge after a repo flag' => [['pr', '-R', 'o/r', 'merge', '1', '--admin']],
    'merge after a long repo flag' => [['--repo=o/r', 'pr', 'merge', '1']],
    'graphql merge' => [['api', 'graphql', '-f', 'query=mutation { merge:mergePullRequest(input: {pullRequestId: "x"}) { clientMutationId } }']],
    'graphql merge in an attached field' => [['api', 'graphql', '-fquery=mutation { merge:mergePullRequest(input: {}) { clientMutationId } }']],
    'graphql merge that ends like an endpoint' => [['api', 'graphql', '-f', 'query=mutation { merge:mergePullRequest(input: {}) { clientMutationId } } # /reviews']],
    'merge endpoint with a query string' => [['api', '-X', 'PUT', 'repos/o/r/pulls/1/merge?x=1']],
    'graphql auto-merge' => [['api', 'graphql', '-f', 'query=mutation { enablePullRequestAutoMerge(input: {pullRequestId: "x"}) { clientMutationId } }']],
    'graphql merge queue' => [['api', 'graphql', '-f', 'query=mutation { enqueuePullRequest(input: {pullRequestId: "x"}) { clientMutationId } }']],
    'repo delete' => [['repo', 'delete', 'o/r']],
    'merge endpoint' => [['api', '-X', 'PUT', 'repos/o/r/pulls/1/merge']],
    'merges endpoint' => [['api', 'repos/o/r/merges', '-f', 'base=main']],
    'merge through the numeric repository path' => [['api', '-X', 'PUT', 'repositories/1/pulls/1/merge']],
    'merge endpoint as a url with a query string' => [['api', '-X', 'PUT', 'https://api.github.com/repos/o/r/pulls/1/merge?x=1']],
    'graphql branch merge' => [['api', 'graphql', '-f', 'query=mutation { mergeBranch(input: {}) { clientMutationId } }']],
    'ref delete' => [['api', '--method', 'DELETE', 'repos/o/r/git/refs/heads/x']],
    'joined -XDELETE' => [['api', '-XDELETE', 'repos/o/r/git/refs/heads/x']],
    'lowercase -X delete' => [['api', '-X', 'delete', 'repos/o/r/git/refs/heads/x']],
    'lowercase --method=delete' => [['api', '--method=delete', 'repos/o/r/git/refs/heads/x']],
]);

it('refuses to change the rules of a branch or to dismiss a review', function (array $arguments) {
    [$exitCode, $output, $error] = runGhWrapper($arguments);

    expect($exitCode)->toBe(2)
        ->and($output)->toBe('')
        ->and($error)->toBe('Yak does not change branch rules or dismiss reviews. A person does that on GitHub.');
})->with([
    'protection delete' => [['api', '-X', 'DELETE', 'repos/o/r/branches/main/protection']],
    'review rule patch' => [['api', '--method=PATCH', 'repos/o/r/branches/main/protection/required_pull_request_reviews', '-F', 'required_approving_review_count=0']],
    'ruleset update from a file' => [['api', '-XPUT', 'repos/o/r/rulesets/7', '--input', 'rules.json']],
    'ruleset create without a method' => [['api', 'repos/o/r/rulesets', '-f', 'name=x']],
    'grouped short flags' => [['api', '-iXDELETE', 'repos/o/r/branches/main/protection']],
    'attached field' => [['api', 'repos/o/r/rulesets', '-fname=x']],
    'review dismissal' => [['api', '-X', 'PUT', 'repos/o/r/pulls/1/reviews/9/dismissals', '-f', 'message=x']],
    'graphql protection' => [['api', 'graphql', '-f', 'query=mutation { updateBranchProtectionRule(input: {}) { clientMutationId } }']],
    'graphql ruleset' => [['api', 'graphql', '-f', 'query=mutation { updateRepositoryRuleset(input: {}) { clientMutationId } }']],
    'organization ruleset' => [['api', 'orgs/o/rulesets', '-f', 'name=x']],
    'graphql dismissal next to a comment review' => [['api', 'graphql', '-f', 'query=mutation { addPullRequestReview(input: {event: COMMENT}) { clientMutationId } dismissPullRequestReview(input: {}) { clientMutationId } }']],
    'graphql dismissal' => [['api', 'graphql', '-f', 'query=mutation { dismissPullRequestReview(input: {}) { clientMutationId } }']],
]);

it('refuses a body it cannot read where one can merge or approve', function (array $arguments) {
    [$exitCode, , $error] = runGhWrapper($arguments);

    expect($exitCode)->toBe(2)->and($error)->toContain('Pass the query or the fields inline');
})->with([
    'graphql input' => [['api', 'graphql', '--input', 'body.json']],
    'graphql query file' => [['api', 'graphql', '-F', 'query=@merge.graphql']],
    'query variable from a file' => [['api', 'graphql', '-f', 'query=mutation($e: X!) { a(e: $e) }', '-F', 'e=@event.txt']],
    'review text from a file' => [['api', 'repos/o/r/pulls/1/reviews', '-f', 'event=COMMENT', '-F', 'body=@review.md']],
    'attached query variable from a file' => [['api', 'graphql', '-f', 'query=mutation($e: X!) { a(e: $e) }', '-Fe=@event.txt']],
    'long attached query variable from a file' => [['api', 'graphql', '-f', 'query=mutation($e: X!) { a(e: $e) }', '--field=e=@event.txt']],
    'review input with a slash' => [['api', 'repos/o/r/pulls/1/reviews/?x=1', '--input', 'body.json']],
    'review input' => [['api', 'repos/o/r/pulls/1/reviews', '--input=-']],
    'review events input' => [['api', 'repos/o/r/pulls/1/reviews/9/events', '--input', 'body.json']],
    'review input by url' => [['api', 'https://api.github.com/repos/o/r/pulls/1/reviews', '--input', 'body.json']],
    'graphql input by url' => [['api', 'https://api.github.com/graphql', '--input', 'body.json']],
]);

it('refuses an approving review but passes other reviews', function (array $arguments, int $expected) {
    [$exitCode, , $error] = runGhWrapper($arguments);

    expect($exitCode)->toBe($expected);

    if ($expected === 2) {
        expect($error)->toBe('Yak does not approve pull requests. A person reviews and approves.');
    }
})->with([
    'approve' => [['pr', 'review', '1', '--approve'], 2],
    'short approve' => [['pr', 'review', '1', '-a'], 2],
    'approve grouped with a body' => [['pr', 'review', '1', '-ab', 'ok'], 2],
    'approve with body' => [['pr', 'review', '1', '--approve', '-b', 'ok'], 2],
    'approve after a repo flag' => [['pr', '-R', 'o/r', 'review', '1', '--approve'], 2],
    'approve through the api' => [['api', 'repos/o/r/pulls/1/reviews', '-f', 'event=APPROVE'], 2],
    'approve with an attached field' => [['api', 'repos/o/r/pulls/1/reviews', '-fevent=APPROVE'], 2],
    'approve with a long attached field' => [['api', 'repos/o/r/pulls/1/reviews', '--raw-field=event=APPROVE'], 2],
    'approve through a variable before the endpoint' => [['api', '-f', 'e=APPROVE', '-f', 'query=mutation($e: X!) { a(e: $e) }', 'graphql'], 2],
    'approve through the numeric repository path' => [['api', 'repositories/1/pulls/1/reviews', '-f', 'event=APPROVE'], 2],
    'approve through a query variable' => [['api', 'graphql', '-f', 'query=mutation($e: PullRequestReviewEvent!) { addPullRequestReview(input: {event: $e}) { clientMutationId } }', '-f', 'e=APPROVE'], 2],
    'approve through graphql on several lines' => [['api', 'graphql', '-f', "query=mutation {\n  submitPullRequestReview(input: {\n    event:\n      APPROVE\n  }) { clientMutationId }\n}"], 2],
    'approve through a default of a variable' => [['api', 'graphql', '-f', 'query=mutation($e: PullRequestReviewEvent = APPROVE) { addPullRequestReview(input: {event: $e}) { clientMutationId } }'], 2],
    'approve through a default of a required variable' => [['api', 'graphql', '-f', 'query=mutation($e: PullRequestReviewEvent! = APPROVE) { addPullRequestReview(input: {event: $e}) { clientMutationId } }'], 2],
    'approve through graphql' => [['api', 'graphql', '-f', 'query=mutation { addPullRequestReview(input: {pullRequestId: "x", event: APPROVE}) { clientMutationId } }'], 2],
    'comment' => [['pr', 'review', '1', '--comment', '-b', 'looks off'], 0],
    'request changes' => [['pr', 'review', '1', '-r', '-b', 'no'], 0],
]);

it('hands the token file content to the real gh as GH_TOKEN', function () {
    $files = [];
    try {
        $realGh = $files[] = tempnam(sys_get_temp_dir(), 'realgh');
        file_put_contents($realGh, "#!/bin/sh\nprintf '%s' \"\$GH_TOKEN\"\n");
        chmod($realGh, 0755);

        $tokenFile = $files[] = tempnam(sys_get_temp_dir(), 'ghtoken');
        file_put_contents($tokenFile, 'ghu_example');

        $wrapper = $files[] = tempnam(sys_get_temp_dir(), 'ghwrapper');
        file_put_contents($wrapper, str_replace('/home/yak/.config/yak/gh-token', $tokenFile, IncusSandboxManager::ghWrapperScript()));
        chmod($wrapper, 0755);

        $process = new Process([$wrapper, 'pr', 'view'], null, ['YAK_REAL_GH' => $realGh]);
        $process->run();

        expect($process->getOutput())->toBe('ghu_example');
    } finally {
        array_map('unlink', $files);
    }
});

it('passes arguments with spaces and quotes through unchanged', function () {
    $realGh = tempnam(sys_get_temp_dir(), 'realgh');
    try {
        file_put_contents($realGh, "#!/bin/sh\nfor argument in \"\$@\"; do printf '%s\\n' \"\$argument\"; done\n");
        chmod($realGh, 0755);

        $body = 'it\'s a "test" here';
        [$exitCode, $output] = runGhWrapper(['issue', 'comment', '1', '--body', $body], $realGh);

        expect($exitCode)->toBe(0)->and($output)->toBe("issue\ncomment\n1\n--body\n{$body}");
    } finally {
        unlink($realGh);
    }
});

it('gives a person\'s own shell user their placed token and no refusals, and the agent neither', function () {
    $script = IncusSandboxManager::ghWrapperScript();
    $personBranch = "if id -nG 2>/dev/null | tr ' ' '\\n' | grep -qx yakshell; then\n    token=\"\$(cat \"\$HOME/.config/yak/gh-token\" 2>/dev/null)\"";

    expect($script)->toContain($personBranch)
        ->and(strpos($script, $personBranch))->toBeLessThan(strpos($script, 'refuse() {'))
        ->and($script)->toContain('GH_TOKEN="$(cat /home/yak/.config/yak/gh-token 2>/dev/null)" exec');
});
