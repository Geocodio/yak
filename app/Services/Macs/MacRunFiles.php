<?php

namespace App\Services\Macs;

use App\Models\MacRun;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** The files of a run on the `artifacts` disk. */
class MacRunFiles
{
    private const string ARCHIVE = 'files.tar.gz';

    /** Where the files wait for their run. */
    private const string INCOMING = 'mac-incoming';

    /**
     * Brings the files onto the disk under a temporary name, and returns it. From another file system this copies every
     * byte, so it happens before the line is locked.
     */
    public function stage(string $archivePath): string
    {
        $staged = Storage::disk('artifacts')->path(self::INCOMING . '/' . Str::uuid());
        File::ensureDirectoryExists(dirname($staged));

        if (! File::move($archivePath, $staged)) {
            throw new RuntimeException('Could not store the files of a Mac run.');
        }

        return $staged;
    }

    /** Renames the staged files into the folder of the run. */
    public function store(MacRun $run, string $staged): bool
    {
        File::ensureDirectoryExists($this->folder($run));

        return File::move($staged, $this->folder($run) . '/' . self::ARCHIVE);
    }

    /** Drops staged files that no run took. */
    public function discard(string $staged): void
    {
        File::delete($staged);
    }

    /** Drops the staged files of a queue that was killed before it could. */
    public function discardAbandoned(): void
    {
        $disk = Storage::disk('artifacts');

        foreach ($disk->files(self::INCOMING) as $file) {
            if ($disk->lastModified($file) < now()->subHour()->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }

    /** The absolute path of the folder of the run. */
    public function folder(MacRun $run): string
    {
        return Storage::disk('artifacts')->path($run->folder());
    }

    /** Drops the files that were sent to the Mac. The log and the results stay. */
    public function forget(MacRun $run): void
    {
        Storage::disk('artifacts')->delete($run->folder() . '/' . self::ARCHIVE);
    }
}
