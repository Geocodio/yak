<?php

namespace App\Services\Macs;

use App\Models\MacRun;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/** The files of a run on the `artifacts` disk. */
class MacRunFiles
{
    private const string ARCHIVE = 'files.tar.gz';

    /** Moves the files that the thread sends into the folder of the run. */
    public function store(MacRun $run, string $archivePath): bool
    {
        File::ensureDirectoryExists($this->folder($run));

        return File::move($archivePath, $this->folder($run) . '/' . self::ARCHIVE);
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
