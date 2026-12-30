<?php

namespace App\Http\Requests\Reviews;

use App\Models\Repository;
use App\Services\Ask\AskSandboxes;
use Illuminate\Foundation\Http\FormRequest;

/** A request about one pull request. A repository the person cannot open on GitHub does not exist for them. */
class ReviewPlaceRequest extends FormRequest
{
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
