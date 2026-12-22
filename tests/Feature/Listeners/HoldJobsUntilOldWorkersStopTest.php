<?php

use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\WorkerOptions;

beforeEach(function () {
    $this->file = tempnam(sys_get_temp_dir(), 'hold');
    config(['yak.hold_jobs_file' => $this->file]);
});

afterEach(fn () => @unlink($this->file));

/** What every pass of a queue worker asks before it takes a job. */
function mayTakeJob(): bool
{
    return event(new Looping('database', 'default', new WorkerOptions), [], true) !== false;
}

it('takes no job until the deploy removes the file', function () {
    expect(mayTakeJob())->toBeFalse();

    unlink($this->file);

    expect(mayTakeJob())->toBeTrue();
});

it('takes jobs again when a deploy died and left the file behind', function () {
    touch($this->file, time() - 901);

    expect(mayTakeJob())->toBeTrue();
});
