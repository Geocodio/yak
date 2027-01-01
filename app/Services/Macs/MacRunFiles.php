<?php

namespace App\Services\Macs;

use App\Models\MacRun;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** The files of a run on the `artifacts` disk. */
class MacRunFiles
{
    public const int MAX_LOG_PART_BYTES = 1024 ** 2;

    public const int MAX_RESULTS_PART_BYTES = 32 * 1024 ** 2;

    public const int MAX_RESULTS_BYTES = 500 * 1024 ** 2;

    /** A log longer than twice this keeps this much of its start and of its end. */
    private const int LOG_END_BYTES = 5 * 1024 ** 2;

    private const string LOG_CUT = "\n[The middle of this log was cut.]\n";

    private const string LOG = 'log.txt';

    private const string RESULTS = 'results.tar.gz';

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

        // A move keeps the old time, and the sweep goes by the time.
        touch($staged);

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
            // False for a file that a queue took since the listing.
            $modified = @filemtime($disk->path($file));

            if ($modified !== false && $modified < now()->subHour()->getTimestamp()) {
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

    /** The absolute path of the archive that the Mac of an active run downloads. */
    public function archivePath(MacRun $run): string
    {
        if (! $run->state->isActive()) {
            $this->refuseEnded();
        }

        $path = $this->folder($run) . '/' . self::ARCHIVE;

        if (! File::exists($path)) {
            // A run that ended since it was read has had its archive removed.
            if ($run->fresh()?->state->isActive() !== true) {
                $this->refuseEnded();
            }

            abort(404);
        }

        return $path;
    }

    /**
     * Stores a part of the log, and returns how many bytes of it Yak has received in total.
     *
     * @param  resource  $body
     */
    public function appendLog(MacRun $run, int $offset, $body): int
    {
        return $this->append($run, $offset, $body, 'log_bytes', self::MAX_LOG_PART_BYTES, PHP_INT_MAX, $this->writeLog(...));
    }

    /**
     * Stores a part of the results, and returns how many bytes of them Yak has received in total.
     *
     * @param  resource  $body
     */
    public function appendResults(MacRun $run, int $offset, $body): int
    {
        return $this->append($run, $offset, $body, 'results_bytes', self::MAX_RESULTS_PART_BYTES, self::MAX_RESULTS_BYTES, $this->writeResults(...));
    }

    /**
     * A part that starts before the counted end is there already, or its start is: only what is new is written.
     *
     * @param  resource  $body
     * @param  'log_bytes'|'results_bytes'  $counter
     * @param  Closure(MacRun, resource, int, int, int): void  $write  the run, the part, where its new bytes start, how many they are, and the count before them
     */
    private function append(MacRun $run, int $offset, $body, string $counter, int $maxPartBytes, int $maxBytes, Closure $write): int
    {
        // The whole body arrives before the row is locked, so that a slow sender holds no lock.
        $part = tmpfile();

        if ($part === false) {
            throw new RuntimeException('Could not take a part of a Mac run.');
        }

        try {
            $size = stream_copy_to_stream($body, $part, $maxPartBytes + 1);

            if ($size === false) {
                throw new RuntimeException('Could not take a part of a Mac run.');
            }

            if ($size > $maxPartBytes) {
                $this->refuse(413, 'payload_too_large', 'This part is too large.');
            }

            return DB::transaction(function () use ($run, $offset, $part, $size, $counter, $maxBytes, $write): int {
                $current = MacRun::query()->lockForUpdate()->find($run->id);

                if ($current === null || ! $current->state->isActive()) {
                    $this->refuseEnded();
                }

                $total = $counter === 'log_bytes' ? $current->log_bytes : $current->results_bytes;

                if ($offset > $total) {
                    $this->refuse(409, 'wrong_offset', 'This part starts after what Yak has.', ['bytes' => $total]);
                }

                $skip = $total - $offset;

                if ($skip >= $size) {
                    return $total;
                }

                $newTotal = $total + $size - $skip;

                if ($newTotal > $maxBytes) {
                    $this->refuse(413, 'results_too_large', 'The results are too large.');
                }

                // Committed only after the write: a failed write leaves the count as it was.
                $current->update([$counter => $newTotal]);
                File::ensureDirectoryExists($this->folder($current));
                $write($current, $part, $skip, $size - $skip, $total);

                return $newTotal;
            });
        } finally {
            fclose($part);
        }
    }

    /** @param  resource  $part */
    private function writeResults(MacRun $run, $part, int $skip, int $length, int $total): void
    {
        $this->writeAt($this->folder($run) . '/' . self::RESULTS, $total, $part, $skip, $length);
    }

    /**
     * Appends to the log while it is whole. Once it is longer, a new file with both ends replaces it.
     *
     * @param  resource  $part
     */
    private function writeLog(MacRun $run, $part, int $skip, int $length, int $total): void
    {
        $path = $this->folder($run) . '/' . self::LOG;
        $whole = 2 * self::LOG_END_BYTES;
        // The log that a cut replaces stays until the new count is committed. If it is still here, start from it again.
        $replaced = "{$path}.at-{$total}";

        if (File::exists($replaced) && ! File::move($replaced, $path)) {
            throw new RuntimeException('Could not write the log of a Mac run.');
        }

        if ($total + $length <= $whole) {
            $this->writeAt($path, $total, $part, $skip, $length);

            return;
        }

        $sizeOnDisk = $total <= $whole ? $total : $whole + strlen(self::LOG_CUT);
        // A part is smaller than the end that is kept, so the new end is the last bytes of the old file and the part.
        $fromOld = self::LOG_END_BYTES - $length;
        $old = $this->open($path, 'r');
        $new = $this->open("{$path}.new", 'w');

        $this->copy($old, $new, 0, self::LOG_END_BYTES);

        if (fwrite($new, self::LOG_CUT) !== strlen(self::LOG_CUT)) {
            throw new RuntimeException('Could not write the log of a Mac run.');
        }

        $this->copy($old, $new, $sizeOnDisk - $fromOld, $fromOld);
        $this->copy($part, $new, $skip, $length);
        fclose($old);
        fclose($new);

        // A second name for the old log, so that `log.txt` is there the whole time. An earlier attempt may have left one.
        File::delete($replaced);

        if (! link($path, $replaced) || ! File::move("{$path}.new", $path)) {
            throw new RuntimeException('Could not write the log of a Mac run.');
        }

        DB::afterCommit(fn () => File::delete($replaced));
    }

    /**
     * Writes at the counted position, and drops what a failed write may have left after it.
     *
     * @param  resource  $part
     */
    private function writeAt(string $path, int $position, $part, int $skip, int $length): void
    {
        $file = $this->open($path, 'c');

        if (! ftruncate($file, max(0, $position)) || fseek($file, $position) !== 0) {
            throw new RuntimeException('Could not write a file of a Mac run.');
        }

        $this->copy($part, $file, $skip, $length);
        fclose($file);
    }

    /** @return resource */
    private function open(string $path, string $mode)
    {
        $file = fopen($path, $mode);

        if ($file === false) {
            throw new RuntimeException('Could not open a file of a Mac run.');
        }

        return $file;
    }

    /**
     * @param  resource  $from
     * @param  resource  $to
     */
    private function copy($from, $to, int $start, int $length): void
    {
        if (fseek($from, $start) !== 0 || stream_copy_to_stream($from, $to, $length) !== $length) {
            throw new RuntimeException('Could not write a file of a Mac run.');
        }
    }

    private function refuseEnded(): never
    {
        $this->refuse(409, 'run_ended', 'The run has ended. Drop it.');
    }

    /** @param  array<string, int>  $details */
    private function refuse(int $status, string $error, string $message, array $details = []): never
    {
        throw new HttpResponseException(response()->json(['error' => $error, 'message' => $message] + ($details === [] ? [] : ['details' => $details]), $status));
    }
}
