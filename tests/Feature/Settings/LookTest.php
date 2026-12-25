<?php

use App\DataTransferObjects\Look;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Database\QueryException;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

function storedLook(User $user): ?array
{
    return $user->fresh()->look;
}

it('reads each field on its own and falls back for the ones it does not know', function (mixed $stored, array $expected): void {
    expect(Look::read($stored)->toArray())->toBe($expected);
})->with([
    'nothing stored' => [null, ['theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
    'not a document' => ['forest', ['theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
    'one unknown value' => [['version' => 1, 'theme' => 'own:7', 'font' => 'inter', 'mode' => 'dark'], ['theme' => 'yak', 'font' => 'inter', 'mode' => 'dark']],
    'values of the wrong type' => [['version' => 'one', 'theme' => ['forest'], 'font' => 4, 'mode' => 'light'], ['theme' => 'yak', 'font' => 'plex', 'mode' => 'light']],
    'a higher version' => [['version' => 2, 'theme' => 'forest', 'font' => 'inter', 'mode' => 'dark'], ['theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
]);

it('changes one part at a time, keeps unknown keys and answers with the look before and after', function (): void {
    $this->user->forceFill(['look' => ['version' => 1, 'font' => 'inter', 'template' => 'build']])->save();

    $this->patchJson(route('settings.look.update'), ['theme' => 'forest'])
        ->assertOk()
        ->assertJsonPath('look.theme', 'forest')
        ->assertJsonPath('look.side', 'dark')
        ->assertJsonPath('look.themeColor', '#0a120c')
        ->assertJsonPath('previous.theme', 'yak')
        ->assertJsonPath('previous.font', 'inter');

    expect(storedLook($this->user))->toEqual(['version' => 1, 'theme' => 'forest', 'font' => 'inter', 'template' => 'build']);
});

it('refuses an unknown part or value by name and stores nothing', function (array $body, string $field): void {
    $this->patchJson(route('settings.look.update'), $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(storedLook($this->user))->toBeNull();
})->with([
    'an unknown theme' => [['theme' => 'own:7'], 'theme'],
    'an unknown font' => [['font' => 'comic'], 'font'],
    'an empty mode' => [['mode' => null], 'mode'],
    'an unknown part' => [['css' => 'body{}'], 'css'],
    'the version' => [['version' => 2], 'version'],
]);

it('leaves a look that a newer version saved as it is', function (string $method): void {
    $newer = ['version' => 2, 'theme' => 'forest'];
    $this->user->forceFill(['look' => $newer])->save();

    $this->json($method, route('settings.look.update'), $method === 'PATCH' ? ['font' => 'inter'] : [])
        ->assertStatus(409)
        ->assertJsonPath('message', 'A newer version of Yak saved your look. Reload the page and try again.');

    expect(storedLook($this->user))->toEqual($newer);
})->with(['PATCH', 'DELETE']);

it('merges into the look another device saved after this request read the person', function (): void {
    $stale = $this->user->fresh();
    $this->user->forceFill(['look' => ['version' => 1, 'font' => 'inter']])->save();

    ['previous' => $previous, 'look' => $look] = $stale->changeLook(['theme' => 'forest']);

    expect($previous->toArray())->toBe(['theme' => 'yak', 'font' => 'inter', 'mode' => 'system'])
        ->and($look->toArray())->toBe(['theme' => 'forest', 'font' => 'inter', 'mode' => 'system'])
        ->and($stale->look)->toEqual(['version' => 1, 'theme' => 'forest', 'font' => 'inter'])
        ->and(storedLook($this->user))->toEqual(['version' => 1, 'theme' => 'forest', 'font' => 'inter']);
});

it('answers 503 when another change to the look holds the row too long', function (string $method): void {
    $timeout = new PDOException('database error');
    $timeout->errorInfo = ['HY000', 1205, 'Lock wait timeout exceeded'];
    User::updating(fn () => throw new QueryException('mysql', 'select 1', [], $timeout));

    $this->user->newQuery()->whereKey($this->user->id)->update(['look' => json_encode(['version' => 1, 'font' => 'inter'])]);

    $this->json($method, route('settings.look.update'), $method === 'PATCH' ? ['theme' => 'forest'] : [])
        ->assertStatus(503)
        ->assertJsonPath('message', 'Yak is still saving another change to your look. Try again in a moment.');

    expect(storedLook($this->user))->toEqual(['version' => 1, 'font' => 'inter']);
})->with(['PATCH', 'DELETE']);

it('resets the parts it knows and stores null when nothing is left', function (): void {
    $this->user->forceFill(['look' => ['version' => 1, 'theme' => 'volt', 'template' => 'build']])->save();

    $this->deleteJson(route('settings.look.reset'))->assertOk()->assertJsonPath('look.css', '')->assertJsonPath('previous.theme', 'volt');
    expect(storedLook($this->user))->toBe(['template' => 'build']);

    $this->user->forceFill(['look' => ['version' => 1, 'theme' => 'volt']])->save();
    $this->deleteJson(route('settings.look.reset'))->assertOk();
    expect(storedLook($this->user))->toBeNull();
});

it('writes nothing into a page for the default look', function (?array $stored): void {
    $this->user->forceFill(['look' => $stored])->save();

    $this->get(route('profile.edit'))
        ->assertDontSee('yak-look', false)
        ->assertDontSee('data-theme', false)
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('look'));
})->with([
    'nothing stored' => [null],
    'the default, stored' => [['version' => 1, 'theme' => 'yak', 'font' => 'plex', 'mode' => 'system']],
]);

it('writes the look into the page', function (array $stored, ?string $side, array $has, array $lacks): void {
    $this->user->forceFill(['look' => $stored])->save();

    $response = $this->get(route('profile.edit'));
    $html = $response->getContent();
    preg_match('#<style id="yak-look">(.*?)</style>#s', $html, $style);
    preg_match('#<html[^>]*>#', $html, $root);

    expect($style[1])->toStartWith('html:root{')->not->toContain('light-dark')->toContain(...$has);
    foreach ($lacks as $absent) {
        expect($style[1])->not->toContain($absent);
    }
    expect(str_contains($root[0], 'data-theme'))->toBe($side !== null)
        ->and($side === null || str_contains($root[0], "data-theme=\"{$side}\""))->toBeTrue();
    $response->assertInertia(fn (AssertableInertia $page) => $page->where('look.css', $style[1])->where('look.side', $side));
})->with([
    'a preset' => [['theme' => 'forest'], 'dark', ['--bg:#0a120c;', '--brand-soft:', '--note-bg:'], ['--font-sans', '--accent-ring']],
    'a preset with a font' => [['theme' => 'slate', 'font' => 'inter'], 'light', ['--bg:#f8fbff;', "--font-mono:'JetBrains Mono'"], []],
    'Yak with a fixed side' => [['mode' => 'dark'], 'dark', ['--bg:#0f1011;', '--accent:#d58f71;'], ['--font-sans', '--loading-bar']],
    'Yak with another font' => [['font' => 'system'], null, ['--font-sans:ui-sans-serif'], ['--bg:']],
]);

it('gives the browser bar one colour under a one-sided look', function (): void {
    $this->user->forceFill(['look' => ['theme' => 'forest']])->save();

    expect($this->get(route('profile.edit'))->getContent())->not->toContain('#fbfbfc')->not->toContain('#0f1011');
});

it('opens a page without the look for ?look=classic and changes nothing', function (): void {
    $stored = ['version' => 1, 'theme' => 'forest'];
    $this->user->forceFill(['look' => $stored])->save();

    $this->get(route('profile.edit', ['look' => 'classic']))
        ->assertDontSee('yak-look', false)
        ->assertDontSee('data-theme', false)
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('look'));

    $this->get(route('settings.look', ['look' => 'classic']))
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Settings/Look')->missing('look')->where('saved.theme', 'forest'));

    expect(storedLook($this->user))->toEqual($stored);
});

it('writes no look into the web view of the phone app', function (): void {
    [$person, $device] = embedPhone();
    $person->forceFill(['look' => ['theme' => 'forest']])->save();
    $thread = Thread::factory()->create(['created_by_user_id' => $person->id, 'owner_user_id' => $person->id]);
    actingAsEmbed(embedSessionData($person, $device));

    $this->get(route('app.embed.threads.show', $thread))
        ->assertOk()
        ->assertDontSee('yak-look', false)
        ->assertDontSee('data-theme', false)
        ->assertInertia(fn (AssertableInertia $page) => $page->missing('look'));
});
