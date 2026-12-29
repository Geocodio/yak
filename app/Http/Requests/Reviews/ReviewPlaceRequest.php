<?php

namespace App\Http\Requests\Reviews;

use App\Models\Repository;
use App\Services\Ask\AskSandboxes;
use Illuminate\Foundation\Http\FormRequest;

/** A request about one pull request. A repository the person cannot open on GitHub does not exist for them. */
class ReviewPlaceRequest extends FormRequest
{
    /** One place in a review: see the `review_place` of a question. */
    public const string PLACE = '/^(code:[^\n]+:[A-Za-z]+:\d+|pr:\d+|issue:[A-Za-z0-9]+-\d+:\d+|video:\d+|app:[^\n]+|all)$/';

    public function authorize(): bool
    {
        return true;
    }

    public function repository(): Repository
    {
        $person = $this->user() ?? abort(401);

        return app(AskSandboxes::class)->repositoriesFor($person)->firstWhere('slug', $this->route('repoSlug')) ?? abort(404);
    }

    public function number(): int
    {
        return (int) $this->route('number');
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }
}
