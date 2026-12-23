<?php

namespace App\Support;

use App\Models\Observation;
use Illuminate\Support\Str;

/**
 * What a machine kind such as `ci_failure.already_claimed` means to a person: the decision in a few words, why Yak
 * made it, and the checks that ran before it. The checks of a kind are fixed, because every intake runs its checks
 * in one order and the kind names the check that ended them.
 *
 * Kinds with the same label share one reason, so the page groups and filters them together.
 */
final readonly class ObservationKind
{
    public const string ACTED = 'Opened a thread';

    private const string ALREADY_ON_IT = 'Already on it';

    private const string FLAKY_SCAN = 'Left to the flaky test scan';

    private const string NOT_TRUSTED = 'Not a trusted run';

    private const array TURNED_OFF = ['Turned off', 'An admin turned this job off, or keeps it out of this repository, on the Automations page.'];

    /** @var array<string, string> */
    private const array ACTED_WHY = [
        'flaky_test' => 'It fails on the default branch, and nothing else covers it.',
        'ci_failure' => 'No single branch causes it, and nothing else covers it.',
        'preview_repair' => 'It is a new cause on a commit Yak had not looked at.',
        'sentry' => 'It is a new issue in a linked repository.',
        'email' => 'It came from a confirmed sender.',
    ];

    /**
     * Label, why, the checks that passed, and the check that ended them (null when Yak opened a thread).
     *
     * @var array<string, array{0: string, 1: string, 2: list<string>, 3: ?string}>
     */
    private const array KINDS = [
        'flaky_test.task_created' => [self::ACTED, self::ACTED_WHY['flaky_test'], ['Fails on the default branch', 'No thread yet', 'No pull request yet'], null],
        'flaky_test.below_threshold' => ['Not on the default branch', 'It never failed on the default branch, so it belongs to the branch that broke it.', [], 'Never failed on the default branch'],
        'flaky_test.no_commit' => ['No commit reported', 'The build names no commit, so Yak cannot tell which failures belong together.', ['Fails on the default branch'], 'No commit'],
        'flaky_test.already_claimed' => [self::ALREADY_ON_IT, 'Earlier work already covers this test.', ['Fails on the default branch'], 'Already covered'],
        'flaky_test.ci_failure_in_flight' => [self::ALREADY_ON_IT, 'A thread for the failing CI job already covers this test.', ['Fails on the default branch'], 'Already covered'],
        'flaky_test.existing_pr' => ['A pull request already fixes it', 'A pull request already changes this test.', ['Fails on the default branch', 'No thread yet'], 'Pull request found'],

        'flaky_test.turned_off' => [...self::TURNED_OFF, [], 'Turned off'],

        'ci_failure.task_created' => [self::ACTED, self::ACTED_WHY['ci_failure'], ['Trusted run', 'Still failing', 'Not tied to one branch', 'No thread yet'], null],
        'ci_failure.fork_run' => [self::NOT_TRUSTED, 'The run came from a fork, and Yak only acts on runs of the repository itself.', [], 'From a fork'],
        'ci_failure.untrusted_event' => [self::NOT_TRUSTED, 'Yak does not act on runs that this kind of event starts.', ['Not from a fork'], 'Started by another event'],
        'ci_failure.stale_after_green' => ['Already passing again', 'The job has passed on the default branch since this failure.', ['Trusted run'], 'Passed since'],
        'ci_failure.deferred_to_flaky_scan' => [self::FLAKY_SCAN, 'One failure can be chance. The flaky test scan decides if it needs a fix.', ['Trusted run', 'Still failing'], 'Only failed here'],
        'ci_failure.shared_parent' => ['Comes from a parent branch', 'The failing branches share a parent branch, so the cause is probably there.', ['Trusted run', 'Still failing', 'Seen on another branch'], 'Same parent branch'],
        'ci_failure.different_causes' => ['Different causes', 'The job fails on several branches, but each has its own error.', ['Trusted run', 'Still failing', 'Seen on another branch'], 'Different errors'],
        'ci_failure.turned_off' => [...self::TURNED_OFF, ['Trusted run', 'Still failing', 'Not tied to one branch'], 'Turned off'],
        'ci_failure.flaky_claimed' => [self::FLAKY_SCAN, 'The flaky test scan already covers these tests.', ['Trusted run', 'Still failing', 'Not tied to one branch'], 'Already covered'],
        'ci_failure.already_claimed' => [self::ALREADY_ON_IT, 'Earlier work already covers this job.', ['Trusted run', 'Still failing', 'Not tied to one branch'], 'Already covered'],
        'ci_failure.task_in_flight' => ['Too many at once', 'Yak is already fixing as many CI failures here as it may. The next failure gets a thread when one has a pull request.', ['Trusted run', 'Still failing', 'Not tied to one branch', 'No thread yet'], 'No free slot'],

        'preview_repair.task_created' => [self::ACTED, self::ACTED_WHY['preview_repair'], ['Not a repair branch', 'New cause', 'New commit', 'Under the daily limit'], null],
        'preview_repair.turned_off' => [...self::TURNED_OFF, [], 'Turned off'],
        'preview_repair.loop_guard' => ['A repair of its own', 'This branch is itself a preview repair, and Yak does not repair its repairs.', [], 'Repair branch'],
        'preview_repair.duplicate' => ['Same cause as another preview', 'An open thread already looks at this cause.', ['Not a repair branch'], 'Known cause'],
        'preview_repair.already_investigated' => ['Already investigated', 'Yak already looked at this preview at the same commit.', ['Not a repair branch', 'New cause'], 'Same commit'],
        'preview_repair.capped' => ['Daily limit reached', 'Yak investigates a limited number of failed previews per repository each day, as the preview repair automation sets.', ['Not a repair branch', 'New cause', 'New commit'], 'Limit reached'],

        'sentry.task_created' => [self::ACTED, self::ACTED_WHY['sentry'], ['Fixable in code', 'Linked to a repository', 'New issue'], null],
        'sentry.missing_tag' => ['Missing tag', 'The issue lacks the tag that opts it in to Yak.', [], 'No opt-in tag'],
        'sentry.csp_violation' => ['No fix in code', 'It is a Content Security Policy report, which no code change fixes.', [], 'Security policy report'],
        'sentry.transient_error' => ['Temporary error', 'It is a passing infrastructure error, not a fault in the code.', [], 'Passing error'],
        'sentry.unknown_project' => ['No linked repository', 'The Sentry project is not linked to an active repository.', ['Fixable in code'], 'Project not linked'],
        'sentry.duplicate' => [self::ALREADY_ON_IT, 'A thread already covers this issue.', ['Fixable in code', 'Linked to a repository'], 'Already covered'],
        'sentry.turned_off' => [...self::TURNED_OFF, ['Fixable in code', 'Linked to a repository', 'New issue'], 'Turned off'],
        'sentry.over_daily_limit' => ['Daily limit reached', 'Yak starts at most as many Sentry threads per repository each day as the limit on the Automations page allows. The issue waits for the next day.', ['Fixable in code', 'Linked to a repository', 'New issue'], 'Limit reached'],
        'sentry.backlog_swept' => ['Backlog checked', 'Once a day Yak reads the unresolved issues of each linked project and starts threads for the most frequent ones, up to the daily limit.', [], 'Backlog sweep'],
        'sentry.alert_replaced' => ['Replaced by Yak\'s alert', 'An alert in Sentry sent issues to the same integration as the alert Yak keeps up to date, so Yak deleted it.', [], 'Alert replaced'],

        'email.task_created' => [self::ACTED, self::ACTED_WHY['email'], ['Known sender', 'Sent to Yak', 'Sender verified', 'Not a repeat'], null],
        'email.malformed' => ['Unreadable email', 'The email has no sender that Yak can read.', [], 'No sender'],
        'email.auto_submitted' => ['Automatic email', 'Yak does not act on automatic or bulk messages.', [], 'Automatic message'],
        'email.unknown_sender' => ['Unknown sender', 'The address is not a confirmed sender for Yak.', ['From a person'], 'Unknown sender'],
        'email.wrong_recipient' => ['Not sent to Yak', 'The message was not addressed to Yak.', ['From a person', 'Known sender'], 'Another address'],
        'email.dkim_failed' => ['Sender not verified', 'The message has no valid signature from the domain of its sender.', ['From a person', 'Known sender', 'Sent to Yak'], 'Not verified'],
        'email.repository_refused' => ['No access to the repository', 'The sender cannot open the repository on GitHub, or has not connected GitHub.', ['Known sender', 'Sent to Yak', 'Sender verified', 'Not a repeat'], 'No access'],
        'email.duplicate' => [self::ALREADY_ON_IT, 'This email already started a thread.', ['Known sender', 'Sent to Yak', 'Sender verified'], 'Already handled'],
        'email.duplicate_forward' => [self::ALREADY_ON_IT, 'The same person already forwarded this email.', ['Known sender', 'Sent to Yak', 'Sender verified'], 'Already forwarded'],
        'email.thread_follow_up' => [self::ALREADY_ON_IT, 'It replies to an email that already started a thread.', ['Known sender', 'Sent to Yak', 'Sender verified'], 'Reply to a known email'],
        'email.rate_limited' => ['Hourly limit reached', 'This sender reached the limit of email threads per hour.', ['Known sender', 'Sent to Yak', 'Sender verified', 'Not a repeat'], 'Limit reached'],
    ];

    /**
     * @param  list<array{label: string, state: string}>  $checks  state is passed, stopped or acted
     */
    private function __construct(
        public string $label,
        public string $why,
        public array $checks,
    ) {}

    public static function of(Observation $observation): self
    {
        return self::named($observation->kind);
    }

    /**
     * A kind without an entry still reads as words, so a new one is never shown as a machine key.
     */
    public static function named(string $kind): self
    {
        [$label, $why, $passed, $stoppedAt] = self::KINDS[$kind] ?? [self::headline($kind), '', [], self::headline($kind)];

        return new self($label, $why, [
            ...array_map(fn (string $check): array => ['label' => $check, 'state' => 'passed'], $passed),
            $stoppedAt === null ? ['label' => self::ACTED, 'state' => 'acted'] : ['label' => $stoppedAt, 'state' => 'stopped'],
        ]);
    }

    public function reason(): string
    {
        return Str::slug($this->label);
    }

    /**
     * The kinds that a reason covers; the reason itself when it belongs to no known kind, so a filter on it finds nothing.
     *
     * @param  list<string>  $recorded  kinds in the table, for those without an entry
     * @return list<string>
     */
    public static function withReason(string $reason, array $recorded = []): array
    {
        return array_values(array_filter(
            array_unique([...array_keys(self::KINDS), ...$recorded]),
            fn (string $kind): bool => self::named($kind)->reason() === $reason,
        ));
    }

    private static function headline(string $kind): string
    {
        return Str::ucfirst(str_replace(['_', '-'], ' ', Str::afterLast($kind, '.')));
    }
}
