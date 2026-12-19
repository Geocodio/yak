<?php

namespace App\Http\Controllers\Repositories;

use App\Http\Controllers\Controller;
use App\Models\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: handoff
 */
class RepositoryAutomationBudgetController extends Controller
{
    public function __invoke(Request $request, Repository $repository): Response
    {
        abort(501);
    }
}
