<?php

namespace App\Console\Commands;

use App\Enums\AskMessageState;
use App\Models\AskMessage;
use App\Models\Repository;
use App\Models\User;
use App\Services\Ask\AskSessions;
use App\Support\Percentiles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Asks real questions one after the other and prints how long each took. It prints no question and no answer. It hands the
 * questions to Claude itself, so it needs no queue worker for them.
 */
#[Signature('yak:ask-measure {email : Whose conversation and accounts to use} {file : A text file with one question per line} {--model= : A family alias such as haiku, instead of the configured model} {--review= : owner/repo#number, to ask the questions about this pull request}')]
#[Description('Measure how fast Ask Yak answers a list of questions')]
class AskMeasureCommand extends Command
{
    private const int LONGEST_SECONDS = 600;

    public function handle(AskSessions $sessions): int
    {
        $person = User::query()->where('email', $this->argument('email'))->first();
        $file = $this->argument('file');
        $questions = is_string($file) && is_file($file) ? array_values(array_filter(array_map('trim', file($file) ?: []))) : [];

        if ($person === null || $questions === []) {
            $this->components->error($person === null ? 'There is no person with this email address.' : 'The file has no question.');

            return self::FAILURE;
        }

        $model = is_string($this->option('model')) && $this->option('model') !== '' ? $this->option('model') : null;
        $rows = [];
        $review = null;

        if (is_string($this->option('review'))) {
            [$slug, $number] = explode('#', $this->option('review'), 2) + [1 => ''];
            $repository = Repository::query()->where('slug', $slug)->first();

            if ($repository === null || (int) $number < 1) {
                $this->components->error('Give --review as owner/repo#number of a repository of Yak.');

                return self::FAILURE;
            }

            $review = ['review_repository_id' => $repository->id, 'review_number' => (int) $number, 'review_place' => 'all'];
        }

        foreach ($questions as $index => $question) {
            // A worker can start a question too. The choice ends by itself when this command is stopped halfway.
            $sessions->useModel($person, $model, self::LONGEST_SECONDS + 60);
            $message = AskMessage::query()->create(['user_id' => $person->id, 'state' => AskMessageState::Waiting, 'question' => $question, 'asked_at_ms' => AskMessage::nowInMilliseconds(), ...$review ?? []]);
            $sessions->advance($person);
            $deadline = now()->addSeconds(self::LONGEST_SECONDS);

            while ($message->refresh()->state->isOpen() && now()->lt($deadline)) {
                Sleep::for(200)->milliseconds();
            }

            $rows[] = [$index + 1, $message->state->value, $message->is_new_session ? 'yes' : 'no', $message->first_sign_ms, $message->first_word_ms, $message->answer_ms];
            $this->components->info('Question ' . ($index + 1) . ' of ' . count($questions) . ": {$message->state->value}");
        }

        $sessions->useModel($person, null);
        $this->table(['#', 'State', 'New session', 'First sign (ms)', 'First word (ms)', 'Full answer (ms)'], $rows);

        foreach ([3 => 'First sign', 4 => 'First word', 5 => 'Full answer'] as $column => $label) {
            $times = Percentiles::of(array_column($rows, $column));
            $this->line("{$label}: middle {$times['p50']} ms, 9 of 10 within {$times['p90']} ms");
        }

        return self::SUCCESS;
    }
}
