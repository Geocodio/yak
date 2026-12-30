<?php

use App\Http\Controllers\Settings\AccountController;
use App\Http\Controllers\Settings\AgentsMdController;
use App\Http\Controllers\Settings\AskAccountController;
use App\Http\Controllers\Settings\ClaudeAccountController;
use App\Http\Controllers\Settings\ClaudeAccountRouteController;
use App\Http\Controllers\Settings\DatasetLoginController;
use App\Http\Controllers\Settings\DeviceController as SettingsDeviceController;
use App\Http\Controllers\Settings\DevicePairingCodeController;
use App\Http\Controllers\Settings\EmailAddressController;
use App\Http\Controllers\Settings\GitHubAccountController;
use App\Http\Controllers\Settings\LimitsController;
use App\Http\Controllers\Settings\LinearConnectionController;
use App\Http\Controllers\Settings\LinearTicketListPreferenceController;
use App\Http\Controllers\Settings\ListArrangementController;
use App\Http\Controllers\Settings\LookController;
use App\Http\Controllers\Settings\NotificationController;
use App\Http\Controllers\Settings\OnePasswordController;
use App\Http\Controllers\Settings\PeopleController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\PrReviewSettingsController;
use App\Http\Controllers\Settings\PushDeviceController;
use App\Http\Controllers\Settings\SshKeyController;
use App\Http\Controllers\Settings\ThreadListPreferenceController;
use App\Http\Controllers\Settings\VideoThemeController;
use App\Http\Controllers\Settings\WritingStyleController;
use App\Http\Middleware\EnsureAskPerson;
use App\Support\ListArrangement;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::patch('settings/profile/direct-messages', [ProfileController::class, 'updateDirectMessages'])->name('profile.direct-messages.update');
    Route::patch('settings/profile/default-thread-visibility', [ProfileController::class, 'updateDefaultThreadVisibility'])->name('profile.default-thread-visibility.update');
    Route::post('settings/profile/resend-verification', [ProfileController::class, 'resendVerification'])->name('verification.resend');

    Route::post('settings/profile/email-addresses', [EmailAddressController::class, 'store'])->middleware('not.desktop')->name('profile.email-addresses.store');
    Route::post('settings/profile/email-addresses/{emailAddress}/resend', [EmailAddressController::class, 'resend'])->middleware('not.desktop')->name('profile.email-addresses.resend');
    Route::delete('settings/profile/email-addresses/{emailAddress}', [EmailAddressController::class, 'destroy'])->name('profile.email-addresses.destroy');
    Route::get('email-addresses/{emailAddress}/confirm', [EmailAddressController::class, 'show'])->middleware('signed')->name('email-addresses.confirm.show');
    Route::post('email-addresses/{emailAddress}/confirm', [EmailAddressController::class, 'confirm'])->middleware('signed')->name('email-addresses.confirm');

    Route::get('settings/github/connect', [GitHubAccountController::class, 'connect'])->middleware('not.desktop')->name('settings.github.connect');
    Route::get('settings/github/callback', [GitHubAccountController::class, 'callback'])->middleware('not.desktop')->name('settings.github.callback');
    Route::delete('settings/github', [GitHubAccountController::class, 'disconnect'])->name('settings.github.disconnect');

    Route::delete('settings/account', [AccountController::class, 'destroy'])->name('account.destroy');

    Route::get('settings/linear', [LinearConnectionController::class, 'edit'])->name('settings.linear');
    Route::patch('settings/linear', [LinearConnectionController::class, 'update'])->name('settings.linear.update');
    Route::delete('settings/linear', [LinearConnectionController::class, 'disconnect'])->name('settings.linear.disconnect');

    Route::get('settings/agents-md', [AgentsMdController::class, 'edit'])->name('settings.agents-md');
    Route::put('settings/agents-md/{scope}', [AgentsMdController::class, 'update'])->whereIn('scope', ['team', 'personal'])->name('settings.agents-md.update');
    Route::put('settings/writing-style', [WritingStyleController::class, 'update'])->name('settings.writing-style.update');

    Route::get('settings/look', [LookController::class, 'edit'])->name('settings.look');
    Route::patch('settings/look', [LookController::class, 'update'])->name('settings.look.update');
    Route::delete('settings/look', [LookController::class, 'destroy'])->name('settings.look.reset');

    Route::get('settings/notifications', [NotificationController::class, 'edit'])->name('settings.notifications');
    Route::put('settings/notifications', [NotificationController::class, 'updatePreferences'])->name('settings.notifications.preferences');
    Route::patch('settings/thread-list', ThreadListPreferenceController::class)->name('settings.thread-list.update');
    Route::patch('settings/linear-ticket-list', LinearTicketListPreferenceController::class)->name('settings.linear-ticket-list.update');
    Route::patch('settings/lists/{list}', ListArrangementController::class)->whereIn('list', array_keys(ListArrangement::GROUPINGS))->name('settings.lists.update');
    Route::post('settings/notifications/devices', [PushDeviceController::class, 'store'])->middleware('not.desktop')->name('settings.notifications.devices.store');
    Route::patch('settings/notifications/devices/{pushDevice}', [PushDeviceController::class, 'update'])->name('settings.notifications.devices.update');
    Route::delete('settings/notifications/devices/{pushDevice}', [PushDeviceController::class, 'destroy'])->name('settings.notifications.devices.destroy');
    Route::post('settings/notifications/devices/{pushDevice}/test', [PushDeviceController::class, 'test'])->name('settings.notifications.devices.test');

    Route::get('settings/video', [VideoThemeController::class, 'edit'])->name('settings.video');
    Route::put('settings/video', [VideoThemeController::class, 'update'])->name('settings.video.update');
    Route::post('settings/video/reset', [VideoThemeController::class, 'reset'])->name('settings.video.reset');
    Route::delete('settings/video/logo', [VideoThemeController::class, 'destroyLogo'])->name('settings.video.logo.destroy');
    Route::post('settings/video/sample', [VideoThemeController::class, 'sample'])->name('settings.video.sample');

    // Claude accounts, devices and ssh keys.
    Route::get('settings/claude-accounts', [ClaudeAccountController::class, 'index'])->name('settings.claude-accounts');
    Route::put('settings/claude-accounts/routes', [ClaudeAccountRouteController::class, 'update'])->name('settings.claude-accounts.routes.update');
    Route::put('settings/claude-accounts/conversation', [AskAccountController::class, 'update'])->middleware(EnsureAskPerson::class)->name('settings.claude-accounts.conversation.update');
    Route::put('settings/claude-accounts/fallback', [ClaudeAccountRouteController::class, 'fallback'])->name('settings.claude-accounts.fallback.update');
    Route::post('settings/claude-accounts/{account}/stand-in', [ClaudeAccountRouteController::class, 'standIn'])->name('settings.claude-accounts.stand-in.store');
    Route::delete('settings/claude-accounts/{account}/stand-in', [ClaudeAccountRouteController::class, 'endStandIn'])->name('settings.claude-accounts.stand-in.destroy');
    Route::post('settings/claude-accounts/{account}/stopped-reviews', [ClaudeAccountRouteController::class, 'runStoppedReviews'])->name('settings.claude-accounts.stopped-reviews.run');
    Route::post('settings/claude-accounts', [ClaudeAccountController::class, 'store'])->name('settings.claude-accounts.store');
    Route::post('settings/claude-accounts/{account}/rotate', [ClaudeAccountController::class, 'rotate'])->name('settings.claude-accounts.rotate');
    Route::patch('settings/claude-accounts/{account}', [ClaudeAccountController::class, 'update'])->name('settings.claude-accounts.update');
    Route::delete('settings/claude-accounts/{account}', [ClaudeAccountController::class, 'destroy'])->name('settings.claude-accounts.destroy');
    Route::get('settings/devices', [SettingsDeviceController::class, 'index'])->name('settings.devices');
    Route::post('settings/devices/pairing-codes', [DevicePairingCodeController::class, 'store'])->middleware(['throttle:10,1', 'not.desktop'])->name('settings.devices.pairing-codes.store');
    Route::get('settings/devices/pairing-codes/{devicePairingCode}', [DevicePairingCodeController::class, 'show'])->name('settings.devices.pairing-codes.show');
    Route::delete('settings/devices/{device}', [SettingsDeviceController::class, 'destroy'])->name('settings.devices.destroy');
    Route::get('settings/dataset-logins', [DatasetLoginController::class, 'index'])->name('settings.dataset-logins');
    Route::post('settings/dataset-logins', [DatasetLoginController::class, 'store'])->name('settings.dataset-logins.store');
    Route::patch('settings/dataset-logins/{login}', [DatasetLoginController::class, 'update'])->name('settings.dataset-logins.update');
    Route::delete('settings/dataset-logins/{login}', [DatasetLoginController::class, 'destroy'])->name('settings.dataset-logins.destroy');

    Route::get('settings/limits', [LimitsController::class, 'index'])->name('settings.limits');
    Route::put('settings/limits', [LimitsController::class, 'update'])->name('settings.limits.update');
    Route::post('settings/limits/reset', [LimitsController::class, 'reset'])->name('settings.limits.reset');
    Route::get('settings/pr-review', [PrReviewSettingsController::class, 'index'])->name('settings.pr-review');
    Route::put('settings/pr-review', [PrReviewSettingsController::class, 'update'])->name('settings.pr-review.update');
    Route::post('settings/pr-review/reset', [PrReviewSettingsController::class, 'reset'])->name('settings.pr-review.reset');
    Route::get('settings/people', [PeopleController::class, 'index'])->name('settings.people');
    Route::patch('settings/people/{user}', [PeopleController::class, 'update'])->name('settings.people.update');
    Route::get('settings/1password', [OnePasswordController::class, 'index'])->name('settings.one-password');
    Route::post('settings/1password', [OnePasswordController::class, 'store'])->middleware('throttle:10,1')->name('settings.one-password.store');
    Route::post('settings/1password/check', [OnePasswordController::class, 'check'])->middleware('throttle:10,1')->name('settings.one-password.check');
    Route::delete('settings/1password', [OnePasswordController::class, 'destroy'])->name('settings.one-password.destroy');
    Route::get('settings/ssh-keys', [SshKeyController::class, 'index'])->name('settings.ssh-keys');
    Route::post('settings/ssh-keys', [SshKeyController::class, 'store'])->middleware('not.desktop')->name('settings.ssh-keys.store');
    Route::post('settings/ssh-keys/refresh', [SshKeyController::class, 'refresh'])->name('settings.ssh-keys.refresh');
    Route::delete('settings/ssh-keys/{key}', [SshKeyController::class, 'destroy'])->name('settings.ssh-keys.destroy');
});
