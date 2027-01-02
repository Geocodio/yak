<?php

use App\Http\Controllers\Automations\AutomationAdoptController;
use App\Http\Controllers\Automations\AutomationDigestLinkController;
use App\Http\Controllers\Automations\AutomationDraftController;
use App\Http\Controllers\Automations\AutomationDuplicateController;
use App\Http\Controllers\Automations\AutomationEffectController;
use App\Http\Controllers\Automations\AutomationMemoryController;
use App\Http\Controllers\Automations\AutomationPageController;
use App\Http\Controllers\Automations\AutomationProposalController;
use App\Http\Controllers\Automations\AutomationResetController;
use App\Http\Controllers\Automations\AutomationSetupController;
use App\Http\Controllers\Automations\AutomationSuggestionController;
use App\Http\Controllers\Automations\AutomationVersionController;
use App\Http\Controllers\Repositories\RepositoryAutomationBudgetController;
use App\Http\Controllers\Settings\AutomationTeamSettingsController;
use App\Http\Controllers\Settings\DigestPreferenceController;
use Illuminate\Support\Facades\Route;

/*
 * The routes of automations v2. Required from routes/web.php inside its auth group. Each block belongs to one owner:
 * add a route only at the end of your own block.
 */

// board
Route::get('automations/{automation}', [AutomationPageController::class, 'show'])->name('automations.show');

// lifecycle
Route::get('automations/{automation}/memory/{repository}', [AutomationMemoryController::class, 'show'])->name('automations.memory.show')->where('repository', '.+');
Route::put('automations/{automation}/memory/{repository}', [AutomationMemoryController::class, 'update'])->name('automations.memory.update')->where('repository', '.+');
Route::post('automations/{automation}/memory/{repository}/{memoryVersion}/restore', [AutomationMemoryController::class, 'restore'])->name('automations.memory.restore')->where('repository', '.+');

// handoff
Route::post('automations/{automation}/drafts/{draft}/start', [AutomationDraftController::class, 'start'])->name('automations.drafts.start');
Route::post('automations/{automation}/drafts/{draft}/skip', [AutomationDraftController::class, 'skip'])->name('automations.drafts.skip');
Route::post('automations/{automation}/adopt', AutomationAdoptController::class)->name('automations.adopt');
Route::put('repos/{repository}/automation-budget', RepositoryAutomationBudgetController::class)->name('repos.automation-budget.update')->middleware('can:manageRepository,repository')->where('repository', '.+');

// versions
Route::get('automations/{automation}/versions', [AutomationVersionController::class, 'index'])->name('automations.versions.index');
Route::post('automations/{automation}/versions/{version}/restore', [AutomationVersionController::class, 'restore'])->name('automations.versions.restore');

// ledger
Route::post('automations/{automation}/effects/{effect}/undo', [AutomationEffectController::class, 'undo'])->name('automations.effects.undo');
Route::post('automations/{automation}/suggestions/{suggestion}/accept', [AutomationSuggestionController::class, 'accept'])->name('automations.suggestions.accept');
Route::post('automations/{automation}/suggestions/{suggestion}/dismiss', [AutomationSuggestionController::class, 'dismiss'])->name('automations.suggestions.dismiss');
Route::put('settings/digest', [DigestPreferenceController::class, 'update'])->name('settings.digest.update');

// setup
Route::post('automations/setup', [AutomationSetupController::class, 'store'])->name('automations.setup.store');
Route::post('automations/{automation}/proposal/turn-on', AutomationProposalController::class)->name('automations.proposal.turn-on');
Route::delete('automations/{automation}/proposal', [AutomationProposalController::class, 'dismiss'])->name('automations.proposal.dismiss');

// builtins
Route::post('automations/{automation}/reset', AutomationResetController::class)->name('automations.reset');
Route::post('automations/{automation}/duplicate', AutomationDuplicateController::class)->name('automations.duplicate');

// list
Route::get('settings/automations', [AutomationTeamSettingsController::class, 'show'])->name('settings.automations.show');
Route::put('settings/automations', [AutomationTeamSettingsController::class, 'update'])->name('settings.automations.update');

// digest
Route::get('automations-digest/open', AutomationDigestLinkController::class)->middleware('signed')->name('automations.digest.open');
