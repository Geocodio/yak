<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateLinearTicketListRequest;
use App\Support\LinearTicketListOptions;
use App\Support\ListArrangement;
use Illuminate\Http\Response;

/**
 * Saves how the signed-in person groups, sorts and narrows the Linear tickets of the start screen.
 */
class LinearTicketListPreferenceController extends Controller
{
    public function __invoke(UpdateLinearTicketListRequest $request): Response
    {
        ListArrangement::save($request->user() ?? abort(401), LinearTicketListOptions::LIST, $request->validated(), isPatch: true);

        return response()->noContent();
    }
}
