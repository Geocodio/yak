<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner: ledger
 */
class DigestPreferenceController extends Controller
{
    public function update(Request $request): Response
    {
        abort(501);
    }
}
