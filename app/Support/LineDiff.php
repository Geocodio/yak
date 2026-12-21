<?php

namespace App\Support;

/**
 * The lines one text removes and adds against another, in order, with the two lines around each change and a gap where
 * shared lines are left out: a short diff a person reads at a glance. A long change of many lines on both sides falls
 * back to all removed, then all added.
 */
final class LineDiff
{
    /** Above this many cells the longest common subsequence costs too much memory, and the fallback is used. */
    private const int MAX_CELLS = 250_000;

    private const int CONTEXT_LINES = 2;

    /**
     * @return list<array{type: 'add'|'remove'|'context'|'gap', text: string}>
     */
    public static function changes(?string $from, ?string $to): array
    {
        $old = self::lines($from);
        $new = self::lines($to);

        // Lines both ends share are context at most, so the table only covers the middle.
        $start = 0;
        while ($start < count($old) && $start < count($new) && $old[$start] === $new[$start]) {
            $start++;
        }

        $endOld = count($old);
        $endNew = count($new);
        while ($endOld > $start && $endNew > $start && $old[$endOld - 1] === $new[$endNew - 1]) {
            $endOld--;
            $endNew--;
        }

        $before = self::marked(array_slice($old, 0, $start), 'context');
        $after = self::marked(array_slice($old, $endOld), 'context');
        $old = array_slice($old, $start, $endOld - $start);
        $new = array_slice($new, $start, $endNew - $start);

        if (count($old) * count($new) > self::MAX_CELLS) {
            return self::nearChanges([...$before, ...self::marked($old, 'remove'), ...self::marked($new, 'add'), ...$after]);
        }

        $rows = count($old);
        $columns = count($new);
        $lengths = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));

        for ($row = $rows - 1; $row >= 0; $row--) {
            for ($column = $columns - 1; $column >= 0; $column--) {
                $lengths[$row][$column] = $old[$row] === $new[$column] ? $lengths[$row + 1][$column + 1] + 1 : max($lengths[$row + 1][$column], $lengths[$row][$column + 1]);
            }
        }

        $changes = [];
        $row = 0;
        $column = 0;

        while ($row < $rows || $column < $columns) {
            if ($row < $rows && $column < $columns && $old[$row] === $new[$column]) {
                $changes[] = ['type' => 'context', 'text' => $old[$row++]];
                $column++;
            } elseif ($row < $rows && ($column === $columns || $lengths[$row + 1][$column] >= $lengths[$row][$column + 1])) {
                $changes[] = ['type' => 'remove', 'text' => $old[$row++]];
            } else {
                $changes[] = ['type' => 'add', 'text' => $new[$column++]];
            }
        }

        return self::nearChanges([...$before, ...$changes, ...$after]);
    }

    /**
     * Drops the shared lines further than two lines from a change, with a gap between the parts that stay.
     *
     * @param  list<array{type: 'add'|'remove'|'context'|'gap', text: string}>  $lines
     * @return list<array{type: 'add'|'remove'|'context'|'gap', text: string}>
     */
    private static function nearChanges(array $lines): array
    {
        $kept = [];

        foreach ($lines as $index => $line) {
            if ($line['type'] !== 'context') {
                foreach (range(max(0, $index - self::CONTEXT_LINES), min(count($lines) - 1, $index + self::CONTEXT_LINES)) as $near) {
                    $kept[$near] = true;
                }
            }
        }

        ksort($kept);
        $indexes = array_keys($kept);

        return array_merge(...array_map(fn (int $index, int $position): array => [
            ...self::marked($position > 0 && $index > $indexes[$position - 1] + 1 ? [''] : [], 'gap'),
            $lines[$index],
        ], $indexes, array_keys($indexes)));
    }

    /**
     * @return list<string>
     */
    private static function lines(?string $text): array
    {
        return $text === null || $text === '' ? [] : array_map(rtrim(...), explode("\n", rtrim(str_replace("\r\n", "\n", $text), "\n")));
    }

    /**
     * @param  list<string>  $lines
     * @param  'add'|'remove'|'context'|'gap'  $type
     * @return list<array{type: 'add'|'remove'|'context'|'gap', text: string}>
     */
    private static function marked(array $lines, string $type): array
    {
        return array_map(fn (string $text): array => ['type' => $type, 'text' => $text], $lines);
    }
}
