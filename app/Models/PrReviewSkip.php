<?php

namespace App\Models;

use App\Enums\ReviewSkipCode;
use App\Models\Concerns\BumpsPullRequestThreads;
use App\Models\Scopes\VisibleRepoColumnScope;
use Carbon\CarbonImmutable;
use Database\Factories\PrReviewSkipFactory;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A pull request Yak left unreviewed, and why. One row per pull request; a later review removes it.
 *
 * @property string $repo
 * @property int $pr_number
 * @property string $pr_url
 * @property string|null $head_sha
 * @property string $code a {@see ReviewSkipCode} value
 * @property string $reason
 * @property CarbonImmutable $skipped_at
 */
#[ScopedBy(VisibleRepoColumnScope::class)]
class PrReviewSkip extends Model
{
    use BumpsPullRequestThreads;

    /** @use HasFactory<PrReviewSkipFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['skipped_at' => 'datetime'];
    }
}
