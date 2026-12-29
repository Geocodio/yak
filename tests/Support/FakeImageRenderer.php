<?php

namespace Tests\Support;

use App\Services\PullRequestDescription\ImageRenderer;
use RuntimeException;

/** Writes a stand-in PNG for each Remotion still and records which compositions were drawn. */
class FakeImageRenderer extends ImageRenderer
{
    /** @var list<string> */
    public array $rendered = [];

    public function __construct(private bool $fails = false)
    {
        parent::__construct('video');
    }

    public function render(string $composition, array $props, array $stagedFiles = []): string
    {
        if ($this->fails) {
            throw new RuntimeException('remotion exploded');
        }

        $this->rendered[] = $composition;
        $path = (string) tempnam(sys_get_temp_dir(), 'still');
        file_put_contents($path, 'png-bytes');

        return $path;
    }
}
