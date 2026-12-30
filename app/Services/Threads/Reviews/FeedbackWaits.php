<?php

namespace App\Services\Threads\Reviews;

use App\Enums\FeedbackIntent;
use App\Http\Resources\ThreadFeedbackData;
use App\Models\PrTeammateComment;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\ReviewAddressItem;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who waits for an answer on the pull requests of a whole list of threads, in one short line each: "Sam asks you
 * something". One query finds the few pull requests where something can wait, and a fixed number of
 * queries reads those in full.
 *
 * @phpstan-import-type FeedbackAuthor from ThreadFeedbackData
 *
 * @phpstan-type FeedbackWait array{line: string, person: FeedbackAuthor}
 */
final class FeedbackWaits
{
    /**
     * @param  Collection<int, ThreadRepository>  $repositories
     * @return array<string, FeedbackWait> by pull request URL
     */
    public static function for(Collection $repositories, User $viewer): array
    {
        $open = $repositories->filter(fn (ThreadRepository $row): bool => $row->pull_request_url !== null && $row->pull_request_state === 'open');
        $repos = $open->mapWithKeys(fn (ThreadRepository $row): array => [(string) $row->pull_request_url => $row->repo])->all();
        $urls = $repos === [] ? [] : self::urls(array_keys($repos));
        $found = [];

        foreach ($urls === [] ? [] : app(TeammateFeedback::class)->subjectsOfEach(array_intersect_key($repos, array_flip($urls))) as $url => $subjects) {
            $first = collect($subjects)
                ->map(fn (array $subject): array => ['subject' => $subject, 'state' => FeedbackState::of($subject, true, null, [])])
                ->filter(fn (array $waiting): bool => FeedbackState::urgency($waiting['state']) !== null)
                ->sortBy(fn (array $waiting): int => (int) FeedbackState::urgency($waiting['state']))->first();

            if ($first === null) {
                continue;
            }

            $logins = $first['subject']['clash'] === null ? [$first['subject']['author']] : array_values(array_unique(array_column(array_filter($subjects, fn (array $subject): bool => $subject['clash'] === $first['subject']['clash']), 'author')));
            $found[$url] = ['state' => $first['state'] === 'answer' && FeedbackState::isReply($first['subject']) ? 'reply' : $first['state'], 'logins' => $logins];
        }

        $authors = $found === [] ? [] : ThreadFeedbackData::authors(array_merge(...array_column($found, 'logins')), $viewer);
        $waits = [];

        foreach ($found as $url => ['state' => $state, 'logins' => $logins]) {
            $people = array_map(fn (string $login): array => $authors[strtolower($login)], $logins);

            if ($people !== []) {
                $waits[$url] = ['line' => self::line($state, $people), 'person' => $people[0]];
            }
        }

        return $waits;
    }

    /**
     * @param  non-empty-list<FeedbackAuthor>  $people
     */
    private static function line(string $state, array $people): string
    {
        $name = $people[0]['name'];

        return match (true) {
            $state === 'not_posted' => "Your reply to {$name} did not post",
            $state === 'reply' => 'A reply to ' . ($people[0]['isViewer'] ? 'you' : $name) . ' is ready',
            $state === 'choose' => implode(' and ', array_column(array_slice($people, 0, 2), 'name')) . ' want different things',
            $state === 'outside' => 'A comment from outside',
            $state === 'unclear' && ! $people[0]['isViewer'] => "Yak is not sure what {$name} wants",
            $people[0]['isViewer'] => $state === 'answer' ? 'Yak answered your question' : 'Yak asks what you want',
            default => "{$name} asks you something",
        };
    }

    /**
     * The pull requests with a comment that Yak cannot act on by itself, or with a reply that did not go out.
     *
     * @param  list<string>  $urls
     * @return list<string>
     */
    private static function urls(array $urls): array
    {
        $said = fn (string $model) => $model::query()->toBase()->select('pr_url')->whereIn('pr_url', $urls)
            ->where(fn ($query) => $query->where('intent', FeedbackIntent::Unclear->value)->orWhereNotNull('clash')->orWhere('author_permitted', false));

        return array_values($said(PrTeammateReviewThread::class)->where('is_resolved', false)
            ->union($said(PrTeammateReview::class)->where('state', '!=', 'dismissed'))
            ->union($said(PrTeammateComment::class))
            ->union(ReviewAddressItem::query()->toBase()->select('pr_url')->whereIn('pr_url', $urls)->where('source', 'teammate')->whereIn('reply_status', ['ready', 'failed']))
            ->pluck('pr_url')->all());
    }
}
