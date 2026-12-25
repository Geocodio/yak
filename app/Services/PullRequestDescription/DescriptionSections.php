<?php

namespace App\Services\PullRequestDescription;

use App\Channels\GitHub\GitHubIssue;
use App\Channels\GitHub\PullRequestAuthor;
use App\DataTransferObjects\AgentSummaryParts;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\BranchPreviewLookup;
use App\Services\PreviewRepair\PreviewFailureReporter;
use App\Services\PullRequestBodySections;
use App\Services\Threads\ThreadRequesters;
use App\Support\MarkdownText;
use App\Support\TaskPageUrl;
use App\Support\TaskTrigger;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The text of each marked block of a pull request description. Every method
 * returns a block already wrapped in its markers, or an empty string when
 * the section has nothing to say.
 */
final class DescriptionSections
{
    public const string RISK_HEADING = '### Where the risk is';

    /** The width of every tile in a row of images; two tiles and the gap fit GitHub's description column. */
    public const int TILE_WIDTH = 480;

    /** The width of the header banner, which fills the description column. */
    public const int BANNER_WIDTH = 974;

    /** An em space; GitHub strips `style` and `class`, so a space is all that separates two tiles. */
    public const string TILE_GAP = '&emsp;';

    /** The widest screen on which GitHub shows the header card instead of the banner. */
    private const int NARROW_SCREEN_WIDTH = 699;

    private const int MAXIMUM_CAPTION_LENGTH = 200;

    private const string PROJECT_URL = 'https://github.com/Geocodio/yak';

    /** From GitHub and not from this install, whose address stays out of public pull requests. */
    private const string MASCOT_URL = 'https://raw.githubusercontent.com/Geocodio/yak/main/public/mascot-avatar.png';

    /** @var array<string, string> */
    private const array AUTOMATED_SOURCES = [
        'sentry' => 'a Sentry alert',
        'flaky-test' => 'a flaky test',
        'ci-failure' => 'a failing CI job',
        PreviewFailureReporter::SOURCE => 'a failed preview',
    ];

    /** @var array<string, array{title: string, icon: string}> */
    private const array AUTOMATED_CARDS = [
        'sentry' => ['title' => 'Sentry alert', 'icon' => 'alert'],
        'flaky-test' => ['title' => 'Flaky test', 'icon' => 'test'],
        'ci-failure' => ['title' => 'Failing CI job', 'icon' => 'ci'],
        PreviewFailureReporter::SOURCE => ['title' => 'Failed preview', 'icon' => 'preview'],
    ];

    /**
     * The sentence that opens the description. `$images` is the header image, placed above it once images exist.
     * The starter and the trigger are the root task's, because a follow-up's author is whoever asked for the
     * follow-up; the responsible person is the task's own, which the chain carries forward and a co-owner's
     * approval can change. `$row` is the extra repository of a thread, whose branch the preview link names.
     *
     * @param  array{light: string, dark: ?string, narrow: array{light: string, dark: ?string}|null, isCard: bool}|null  $images  see `DescriptionImages::header`
     */
    public static function header(YakTask $task, ?array $images = null, ?ThreadRepository $row = null): string
    {
        $root = $task->rootTask();

        if (Repository::isPublicByName($row === null ? (string) $task->repo : $row->repo)) {
            return self::publicHeader($root, $row);
        }

        $threadUrl = TaskPageUrl::for($task);
        $thread = $threadUrl === null ? '**Yak thread**' : "**[Yak thread]({$threadUrl})**";
        $starter = self::personLabel($root->author, $root->author_name);
        $automatedKind = self::AUTOMATED_SOURCES[(string) $root->source] ?? null;
        $trigger = $automatedKind === null ? self::personTrigger($root) : null;

        if ($automatedKind !== null) {
            $sentence = "{$thread} started by {$automatedKind}" . self::automatedTrigger($root) . '.';
        } elseif ($starter !== null) {
            $sentence = "{$thread} started by {$starter}" . ($trigger !== null ? " from {$trigger}" : '') . '.';
        } else {
            $sentence = "{$thread} started" . ($trigger !== null ? " from {$trigger}" : '') . '.';
        }

        $responsible = self::personLabel($task->responsibleUser, $task->responsible_name);

        if ($responsible !== null && ($automatedKind !== null || ! self::isSamePerson($root, $task))) {
            $sentence .= " {$responsible} is responsible.";
        }

        $sentence .= self::requestedBySentence($task, $root) . self::fixesSentence($root, $row);

        $content = $sentence . ($row === null ? self::previewSentence($task->repo, $task->branch_name) : self::previewSentence($row->repo, $row->branch));

        if ($images !== null) {
            $content = self::headerImage($images, (string) self::headerCardAlt($task), $threadUrl) . "\n\n" . $content;
        }

        return PullRequestBodySections::wrap(PullRequestBodySections::HEADER, $content);
    }

    /**
     * The header block of a public pull request holds only the sentence that closes the issue. Who made the pull
     * request is in the closing line.
     */
    private static function publicHeader(YakTask $root, ?ThreadRepository $row): string
    {
        return PullRequestBodySections::wrap(PullRequestBodySections::HEADER, trim(self::fixesSentence($root, $row)));
    }

    /**
     * GitHub closes the issue when a pull request that says this merges, so only the one in the issue's own repository
     * does: the pull request of an extra repository is one part of the work, and in another repository the number is
     * somebody else's issue.
     */
    private static function fixesSentence(YakTask $root, ?ThreadRepository $row): string
    {
        $issue = $row === null ? GitHubIssue::of($root) : null;

        return $issue === null || ! $issue->isInRepositoryOf($root) ? '' : " Fixes #{$issue->number}.";
    }

    /**
     * " Requested by A, B and C." when two or more people asked since an earlier conversation's pull request opened;
     * the header is rewritten after its own pull request opens, so that conversation's `pr_opened_at` is not the
     * boundary.
     */
    private static function requestedBySentence(YakTask $task, YakTask $root): string
    {
        $thread = $task->thread;

        if ($thread === null) {
            return '';
        }

        $earlier = $thread->tasks()->whereNull('parent_task_id')->where('id', '!=', $root->id)->max('pr_opened_at');
        $labels = app(ThreadRequesters::class)
            ->since($thread, $earlier === null ? null : Carbon::parse($earlier))
            ->map(fn (array $requester): ?string => self::personLabel($requester['user'], $requester['name']))
            ->filter()
            ->values();

        // A sub-thread's pull request names the person who asked even when only one did.
        if ($labels->count() < ($thread->isChild() ? 1 : 2)) {
            return '';
        }

        return ' Requested by ' . ($labels->count() === 1 ? $labels->first() : $labels->slice(0, -1)->implode(', ') . ' and ' . $labels->last()) . '.';
    }

    /**
     * The banner for wide screens with the card as its narrow-screen source, linked to the thread. The order of
     * the sources matters: the first one that matches wins. Without a banner the card stands alone as a tile.
     *
     * @param  array{light: string, dark: ?string, narrow: array{light: string, dark: ?string}|null, isCard: bool}  $images
     */
    private static function headerImage(array $images, string $alt, ?string $href): string
    {
        if ($images['isCard']) {
            return self::picture($images, $alt, $href, align: null);
        }

        return self::picture($images, $alt, $href, align: null, width: self::BANNER_WIDTH, narrow: $images['narrow']);
    }

    /**
     * Rows of two tiles, each row one paragraph, so GitHub keeps its two tiles side by side; an odd last tile
     * stands alone.
     *
     * @param  list<string>  $tiles
     */
    public static function rows(array $tiles): string
    {
        return implode("\n\n", array_map(fn (array $row): string => implode(self::TILE_GAP, $row), array_chunk($tiles, 2)));
    }

    /** Users are compared by id; the names are compared only when the starter or the responsible person has no user. */
    private static function isSamePerson(YakTask $root, YakTask $task): bool
    {
        if ($root->author !== null && $task->responsibleUser !== null) {
            return $root->author->is($task->responsibleUser);
        }

        $starterName = trim((string) ($root->author_name ?? $root->author?->name));
        $responsibleName = trim((string) ($task->responsible_name ?? $task->responsibleUser?->name));

        return $starterName !== '' && strcasecmp($starterName, $responsibleName) === 0;
    }

    /**
     * What the header card says, as plain text: who or what started the run, the line under it and the icon.
     * It describes the root task of the chain. Null when that task has neither an author nor an automated source.
     *
     * @return array{title: string, subtitle: string, icon: string, isPerson: bool}|null
     */
    public static function headerCardText(YakTask $task): ?array
    {
        $task = $task->rootTask();
        $automated = self::AUTOMATED_CARDS[(string) $task->source] ?? null;

        if ($automated !== null) {
            return [
                'title' => $automated['title'],
                'subtitle' => self::automatedTitle($task) ?? 'started this run',
                'icon' => $automated['icon'],
                'isPerson' => false,
            ];
        }

        $name = trim((string) ($task->author->name ?? $task->author_name));

        if ($name === '') {
            return null;
        }

        $trigger = self::personTriggerLabel($task);

        return [
            'title' => $name,
            'subtitle' => $trigger === null ? 'started this run' : "started this from {$trigger}",
            'icon' => 'person',
            'isPerson' => true,
        ];
    }

    public static function headerCardAlt(YakTask $task): ?string
    {
        $card = self::headerCardText($task);

        if ($card === null) {
            return null;
        }

        if (! $card['isPerson']) {
            return "{$card['title']}: {$card['subtitle']}";
        }

        return 'Started by ' . $card['title'] . (str_starts_with($card['subtitle'], 'started this from ') ? ' from ' . Str::after($card['subtitle'], 'started this from ') : '');
    }

    public static function summary(AgentSummaryParts $parts): string
    {
        return PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, $parts->summary);
    }

    /**
     * The media rows: the walkthrough poster first when there is one, then every screenshot, two to a row. A
     * caption is the image's `alt` and `title`. The block is empty, with its markers, when there is no media,
     * so a later write can fill it.
     *
     * @param  array<int, array{caption: ?string, url: string}>  $screenshots
     * @param  string|null  $posterTile  the walkthrough's tile, from `WalkthroughPrSection::posterTile`
     */
    public static function screenshots(array $screenshots, ?string $posterTile = null): string
    {
        $tiles = array_map(function (array $screenshot): string {
            // A caption is one line: a blank line would end the row's paragraph inside the tag.
            $caption = $screenshot['caption'] === null ? '' : MarkdownText::flatten($screenshot['caption'], self::MAXIMUM_CAPTION_LENGTH);

            return self::picture(['light' => $screenshot['url'], 'dark' => null], $caption === '' ? 'Screenshot' : $caption, title: $caption === '' ? null : $caption);
        }, $screenshots);

        return PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, self::rows(array_values($posterTile === null ? $tiles : [$posterTile, ...$tiles])));
    }

    /**
     * The first screenshot with its caption, the rest in one collapsed section: the block of a body written
     * before the media rows.
     *
     * @param  array<int, array{caption: ?string, url: string}>  $screenshots
     */
    public static function legacyScreenshots(array $screenshots): string
    {
        if ($screenshots === []) {
            return '';
        }

        $render = function (array $screenshot): string {
            $caption = $screenshot['caption'] === null ? null : MarkdownText::inline($screenshot['caption']);
            $block = '![' . ($caption ?? 'screenshot') . "]({$screenshot['url']})";

            return $caption === null ? $block : "{$block}\n\n_{$caption}_";
        };

        $content = $render($screenshots[0]);
        $rest = array_slice($screenshots, 1);

        if ($rest !== []) {
            $count = count($rest);
            $label = $count === 1 ? '1 more screenshot' : "{$count} more screenshots";
            $content .= "\n\n<details><summary>{$label}</summary>\n\n" . implode("\n\n", array_map($render, $rest)) . "\n\n</details>";
        }

        return PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, $content);
    }

    /**
     * The risk block holds the files changed map, when there is one, and the sentences under it. A block with a
     * map has no heading; a block with text only keeps it.
     *
     * @param  array{light: string, dark: ?string}|null  $filesMap
     */
    public static function risk(PullRequestRiskReport $report, ?string $concernsUrl, ?string $coOwnerName = null, ?array $filesMap = null, ?PullRequestChangeReport $changeReport = null): string
    {
        $paragraphs = $filesMap === null ? [] : [self::rows([self::picture($filesMap, self::filesMapAlt($changeReport))])];
        $paragraphs[] = self::concernsSentence($report, $concernsUrl);

        if ($coOwnerName !== null) {
            $paragraphs[] = self::coOwnerSentence($coOwnerName);
        }

        return PullRequestBodySections::wrap(PullRequestBodySections::RISK, ($filesMap === null ? self::RISK_HEADING . "\n\n" : '') . implode("\n\n", $paragraphs));
    }

    public static function filesMapAlt(?PullRequestChangeReport $changeReport): string
    {
        return $changeReport === null
            ? 'Files changed'
            : ($changeReport->fileCount === 1 ? '1 file' : "{$changeReport->fileCount} files") . " changed, {$changeReport->additions} lines added and {$changeReport->deletions} removed";
    }

    /** The risk block of a PR that has no report yet but was approved by a co-owner. */
    public static function coOwnerApproval(string $coOwnerName): string
    {
        return PullRequestBodySections::wrap(PullRequestBodySections::RISK, self::RISK_HEADING . "\n\n" . self::coOwnerSentence($coOwnerName));
    }

    /** The merge danger, what to check and the evidence, each under its own heading; empty when none has text. */
    public static function notes(AgentSummaryParts $parts): string
    {
        $content = array_filter([
            '### Merge danger' => $parts->mergeDanger,
            '### What to check' => $parts->whatToCheck,
            '### Verified' => $parts->verified,
        ], fn (?string $text): bool => $text !== null && trim($text) !== '');

        if ($content === []) {
            return '';
        }

        return PullRequestBodySections::wrap(PullRequestBodySections::NOTES, implode("\n\n", array_map(
            fn (string $heading, string $text): string => "{$heading}\n\n{$text}",
            array_keys($content),
            $content,
        )));
    }

    /**
     * The changes block holds only the collapsed "Changes in detail" element; the files changed map is in the
     * risk block.
     *
     * @param  string|null  $detailBlock  An already rendered "Changes in detail" element, kept as it is instead of being built from the agent's part.
     */
    public static function changes(AgentSummaryParts $parts, ?string $detailBlock = null): string
    {
        $changes = $parts->changes !== null && trim($parts->changes) !== '' ? $parts->changes : null;

        if ($detailBlock === null && $changes !== null) {
            $detailBlock = "<details><summary>Changes in detail</summary>\n\n{$changes}\n\n</details>";
        }

        return $detailBlock === null ? '' : PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, $detailBlock);
    }

    /**
     * What the body's changes block holds besides the heading and the map a body of the previous shape has: the
     * agent's "Changes in detail" element, or whatever else a person left there. Null when nothing else is there.
     */
    public static function changesDetail(string $body): ?string
    {
        if (! PullRequestBodySections::has($body, PullRequestBodySections::CHANGES)) {
            return null;
        }

        $block = trim(Str::between($body, PullRequestBodySections::startMarker(PullRequestBodySections::CHANGES), PullRequestBodySections::endMarker(PullRequestBodySections::CHANGES)));
        $block = preg_replace('/\A### What changed\s*/', '', $block) ?? $block;
        $block = preg_replace('/\A(?:<picture>.*?<\/picture>|<img\b[^>]*>)\s*/s', '', $block) ?? $block;
        $block = trim($block);

        return $block === '' ? null : $block;
    }

    /**
     * Points at `/yak`, the short summon every install answers, not the longer @-mention of the app's handle. In a
     * public pull request the line also signs the work, with nothing private: only the GitHub login of the person
     * behind `$task`, and no thread link, channel, ticket or name.
     */
    public static function closing(string $repo, ?YakTask $task = null): string
    {
        $howToAsk = 'Start a comment with `/yak` to ask for a change.';

        if (! Repository::isPublicByName($repo)) {
            return PullRequestBodySections::wrap(PullRequestBodySections::CLOSING, $howToAsk);
        }

        $root = $task?->rootTask();
        // Work started in Yak itself has no message author, only the person the pull request opens as.
        $person = $root === null ? null : ($root->author ?? PullRequestAuthor::forTask($root));
        $login = trim((string) $person?->github_login);
        $mascot = '<a href="' . self::PROJECT_URL . '" aria-label="Yak"><img src="' . self::MASCOT_URL . '" alt="" width="20" align="absmiddle"></a>';
        $signature = ($login === '' ? 'Made with' : "**@{$login}** made this with") . ' [Yak](' . self::PROJECT_URL . ').';

        return PullRequestBodySections::wrap(PullRequestBodySections::CLOSING, "---\n\n{$mascot} {$signature} {$howToAsk}");
    }

    /**
     * A tile of a row of images, following the reader's colour scheme, optionally linked. `$align` is `top` so
     * two tiles of different heights share a top edge. A `$title` shows on hover. `$narrow` is the image
     * shown on screens up to `NARROW_SCREEN_WIDTH`; its sources come first, because the first source that
     * matches wins. Every image tag of the description is written here.
     *
     * @param  array{light: string, dark: ?string}  $image
     * @param  array{light: string, dark: ?string}|null  $narrow
     */
    public static function picture(array $image, string $alt, ?string $href = null, ?string $align = 'top', ?string $title = null, int $width = self::TILE_WIDTH, ?array $narrow = null): string
    {
        $img = '<img src="' . htmlspecialchars($image['light'], ENT_QUOTES) . '" alt="' . htmlspecialchars($alt, ENT_QUOTES) . '"'
            . ($title === null ? '' : ' title="' . htmlspecialchars($title, ENT_QUOTES) . '"')
            . ' width="' . $width . '"' . ($align === null ? '' : " align=\"{$align}\"") . '>';
        $source = fn (string $media, string $url): string => '<source media="' . $media . '" srcset="' . htmlspecialchars($url, ENT_QUOTES) . '">';
        $narrowQuery = '(max-width: ' . self::NARROW_SCREEN_WIDTH . 'px)';
        $sources = '';

        if ($narrow !== null) {
            $sources .= ($narrow['dark'] === null ? '' : $source("(prefers-color-scheme: dark) and {$narrowQuery}", $narrow['dark'])) . $source($narrowQuery, $narrow['light']);
        }

        $sources .= ($image['dark'] ?? null) === null ? '' : $source('(prefers-color-scheme: dark)', $image['dark']);
        $picture = $sources === '' ? $img : "<picture>{$sources}{$img}</picture>";

        return $href === null ? $picture : '<a href="' . htmlspecialchars($href, ENT_QUOTES) . "\">{$picture}</a>";
    }

    private static function concernsSentence(PullRequestRiskReport $report, ?string $concernsUrl): string
    {
        $link = $concernsUrl === null ? 'concerns' : "[concerns]({$concernsUrl})";
        $count = $report->concernCount === 0 ? '' : "{$report->concernCount} ";

        return match ($report->status) {
            'touched' => 'This change touches ' . count($report->touched) . " of this repository's {$count}{$link}:\n\n" . implode("\n", array_map(
                fn (array $concern): string => '- **' . MarkdownText::inline($concern['name']) . '**, '
                    . ($concern['approval'] === 'when_tested' ? 'needs a test change' : 'always needs a human')
                    . '. ' . MarkdownText::inline($concern['evidence']),
                $report->touched,
            )),
            'clear' => "This change touches none of this repository's {$count}{$link}.",
            'unsure' => "Yak could not tell whether this change touches one of this repository's {$link}, so a human should look before merging.",
            'too-large' => "Yak could not check this change against the repository's {$link} (this PR changes more than " . RiskReporter::MAX_FILES . ' files).',
            'failed' => "Yak could not check this change against the repository's {$link} (" . self::failureReason($report->failure) . ').',
            default => 'This repository has no concerns file yet, so Yak did not check this change for risk.' . ($concernsUrl === null ? '' : " [Draft one in Yak]({$concernsUrl})."),
        };
    }

    private static function failureReason(?ConcernCheckFailure $failure): string
    {
        return match ($failure) {
            ConcernCheckFailure::TooLarge => 'the diff is too large to classify',
            ConcernCheckFailure::PatchMissing => "a file's diff is not available",
            ConcernCheckFailure::NoFiles => 'no changed file has a diff to classify',
            default => 'the classifier did not give a usable answer',
        };
    }

    private static function coOwnerSentence(string $coOwnerName): string
    {
        return MarkdownText::inline($coOwnerName) . ' approved the touched concerns before this PR opened.';
    }

    /** `@login` when the person linked GitHub, else their plain name in bold. */
    private static function personLabel(?User $user, ?string $fallbackName): ?string
    {
        if ($user?->github_login !== null && $user->github_login !== '') {
            return "**@{$user->github_login}**";
        }

        $name = trim((string) ($fallbackName ?? $user?->name));

        if ($name === '') {
            return null;
        }

        // Escaping leaves a bare URL or a `www.` name linkable, so such a name is shown as code.
        return '**' . (preg_match('~://|www\.|mailto:~i', $name) === 1 ? MarkdownText::code($name) : MarkdownText::inline($name)) . '**';
    }

    private static function personTrigger(YakTask $task): ?string
    {
        $label = self::personTriggerLabel($task);

        if ($label === null) {
            return null;
        }

        return '[' . str_replace(['[', ']', '\\'], ['\\[', '\\]', '\\\\'], $label) . "]({$task->external_url})";
    }

    /** The Linear ID, `a Slack message` or the external ID, as plain text; null without a link to the trigger. */
    private static function personTriggerLabel(YakTask $task): ?string
    {
        if ((string) $task->external_url === '') {
            return null;
        }

        $externalId = (string) $task->external_id;

        $label = match (true) {
            str_starts_with($externalId, 'LINEAR-') => substr($externalId, strlen('LINEAR-')),
            $task->source === 'slack' => 'a Slack message',
            default => $externalId,
        };

        return trim((string) preg_replace('/\s+/', ' ', $label));
    }

    /** What an automated run is about, as plain text: the error, the test or the job. */
    private static function automatedTitle(YakTask $task): ?string
    {
        $trigger = TaskTrigger::describe($task);

        if ($trigger === null) {
            return null;
        }

        return $task->source === 'ci-failure'
            ? Str::chopStart($trigger['label'], 'CI job ')
            : ($trigger['lines'][0]['text'] ?? Str::chopStart($trigger['label'], 'Failed preview of '));
    }

    /** `: [`title`](url)` for an automated run, or an empty string when the source has nothing to name. */
    private static function automatedTrigger(YakTask $task): string
    {
        $trigger = TaskTrigger::describe($task);
        $title = self::automatedTitle($task);

        if ($trigger === null || $title === null) {
            return '';
        }

        $title = MarkdownText::code($title);

        return ': ' . ($trigger['url'] !== null ? "[{$title}]({$trigger['url']})" : $title);
    }

    private static function previewSentence(?string $repoSlug, ?string $branch): string
    {
        $deployment = app(BranchPreviewLookup::class)->forBranch($repoSlug, $branch);

        if ($deployment === null) {
            return '';
        }

        $fullName = $deployment->repository->github_full_name;
        $name = Str::ucfirst(Str::afterLast($fullName, '/'));

        return " The [{$name} Preview](https://{$deployment->hostname}) serves this branch.";
    }
}
