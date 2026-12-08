<?php

namespace App\Http\Requests\Api\App;

use App\Http\Requests\Tasks\TagCoOwnerRequest;

/**
 * The person to tag is looked up after the requester check, so someone who is not the requester learns nothing about which ids exist.
 */
class TagAppCoOwnerRequest extends TagCoOwnerRequest
{
    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['user_id' => ['required', 'integer']];
    }
}
