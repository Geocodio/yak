<?php

use App\Models\Repository;
use Illuminate\Support\Facades\Route;
use Tests\Support\VisibilityWorld;

beforeEach(function (): void {
    $this->withoutVite();
});

it('keeps task reads open to a share recipient', function (): void {
    $world = VisibilityWorld::build();

    $this->actingAs($world->sharedViewer)->get("/tasks/{$world->task->public_id}")->assertRedirect(route('threads.show', $world->thread));
    $this->actingAs($world->sharedViewer)->get(route('threads.show', $world->thread))->assertOk();
    $this->actingAs($world->sharedViewer)->get("/tasks/{$world->task->public_id}/pr-images/abc123")->assertNotFound();
});

it('gates every mutating task route with task.drive', function (): void {
    $ungated = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'tasks.')
            && str_contains($route->uri(), '{task}')
            && array_diff($route->methods(), ['GET', 'HEAD']) !== [])
        ->reject(fn ($route) => in_array('task.drive', $route->gatherMiddleware(), true))
        ->map(fn ($route) => $route->getName())
        ->values()->all();

    expect($ungated)->toBe([]);
});

it('answers a person a private thread is not shared with like a missing task on a task.drive route', function (): void {
    $world = VisibilityWorld::build();
    $repository = Repository::query()->where('slug', VisibilityWorld::REPO)->firstOrFail();

    $this->actingAs($world->other)->post(route('repos.runs.retry', [$repository, $world->task]))->assertNotFound();
});
