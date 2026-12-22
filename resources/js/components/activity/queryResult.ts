type Cell = unknown;

export type QueryColumn = { name: string; kind: 'number' | 'date' | 'text' };

export type QueryResult = {
    columns: QueryColumn[];
    rows: Cell[][];
    /** How many rows the query answered with; `rows` holds fewer when the stored text was cut. */
    returned: number;
    /** The query matches more rows than its row limit let through. */
    hasMore: boolean;
};

export type QueryChart = { kind: 'line' | 'bar'; dimension: number; measures: number[] };

const MAX_BARS = 20;
const MAX_LINES = 4;
/** Lines share one axis, so a measure much smaller than the largest one would lie flat on the ground. */
const MAX_SCALE_RATIO = 20;

/** Keeps an id that is too large for a JavaScript number as its digits. */
function exactNumber(_key: string, value: unknown, context?: { source?: string }): unknown {
    return typeof value === 'number' && Number.isInteger(value) && !Number.isSafeInteger(value) ? (context?.source ?? value) : value;
}

function parse(json: string): Record<string, unknown> | null {
    try {
        return JSON.parse(json, exactNumber) as Record<string, unknown>;
    } catch {
        return null;
    }
}

/** The answer up to its last whole row, for text that was cut before its end. */
function parseCut(json: string): Record<string, unknown> | null {
    const firstRow = json.indexOf('"rows":[');

    for (let end = json.lastIndexOf('],['); firstRow !== -1 && end > firstRow; end = json.lastIndexOf('],[', end - 1)) {
        const answer = parse(`${json.slice(0, end)}]]}`);

        if (answer !== null) {
            return answer;
        }
    }

    return null;
}

function columnKind(type: unknown): QueryColumn['kind'] {
    const name = String(type);

    return /Integer|Float|Decimal|Number/.test(name) ? 'number' : /Date|Instant/.test(name) ? 'date' : 'text';
}

/** The rows of a Metabase answer, which is one line of JSON between two marker lines; null for any other text. */
export function parseQueryResult(output: string): QueryResult | null {
    const json = output.split('\n').find((line) => line.startsWith('{'));
    const answer = json === undefined ? null : (parse(json) ?? parseCut(json));

    if (answer === null || !Array.isArray(answer.cols) || !Array.isArray(answer.rows) || !answer.rows.every(Array.isArray)) {
        return null;
    }

    return {
        columns: (answer.cols as Record<string, unknown>[]).map((column) => ({ name: String(column.name), kind: columnKind(column.effective_type ?? column.base_type) })),
        rows: answer.rows as Cell[][],
        returned: typeof answer.returned === 'number' ? answer.returned : answer.rows.length,
        hasMore: answer.truncated === true,
    };
}

export function rowCountText({ rows, returned, hasMore }: QueryResult): string {
    if (rows.length < returned) {
        return `First ${rows.length} of ${returned}${hasMore ? '+' : ''} rows`;
    }

    return hasMore ? `First ${returned} rows, the query has more` : `${returned} ${returned === 1 ? 'row' : 'rows'}`;
}

/** The time a date cell names, in the time zone of the database: its offset is dropped and the clock reads as UTC. */
export function wallClock(value: Cell): number {
    return typeof value !== 'string' ? Number.NaN : Date.parse(value.length > 10 ? `${value.slice(0, 19)}Z` : value);
}

const isMidnight = (value: Cell): boolean => value === null || wallClock(value) % 86_400_000 === 0;

/** Whether a date column holds days only, so its clock says nothing. */
export const holdsDays = (rows: Cell[][], column: number): boolean => rows.every((row) => isMidnight(row[column]));

export function formatDate(time: number, isDay: boolean): string {
    return new Date(time).toLocaleString('en-US', { timeZone: 'UTC', dateStyle: 'medium', ...(isDay ? {} : { timeStyle: 'medium' }) });
}

/** A cell as text. Numbers stay as the database gave them: a separator would break up an id or a year. */
export function cellText(value: Cell, kind: QueryColumn['kind'], isDay: boolean): string {
    if (kind === 'date' && !Number.isNaN(wallClock(value))) {
        return formatDate(wallClock(value), isDay);
    }

    return typeof value === 'object' && value !== null ? JSON.stringify(value) : String(value);
}

/**
 * The chart the rows make: lines over a date column, or bars for a short list of named amounts. Null when they make none,
 * and when some rows are missing, because a chart of a part reads as the whole.
 */
export function chartOf({ columns, rows, returned, hasMore }: QueryResult): QueryChart | null {
    const isMeasure = ({ name, kind }: QueryColumn) => kind === 'number' && !/(^|_)id$/i.test(name);
    const indexes = columns.map((_, index) => index);
    const measures = indexes.filter((index) => isMeasure(columns[index]));
    const dimensions = indexes.filter((index) => !isMeasure(columns[index]));
    const [dimension] = dimensions;

    if (hasMore || rows.length < returned || rows.length < 2 || dimensions.length !== 1 || measures.length === 0) {
        return null;
    }

    const labels = rows.map((row) => row[dimension]);
    const isNumberOrNull = (value: Cell) => value === null || typeof value === 'number';

    if (new Set(labels).size !== rows.length || !rows.every((row) => measures.every((index) => isNumberOrNull(row[index])))) {
        return null;
    }

    if (columns[dimension].kind === 'date') {
        const peaks = measures.map((index) => Math.max(...rows.map((row) => Math.abs(Number(row[index])))));
        const fitsOneAxis = Math.max(...peaks) <= Math.min(...peaks) * MAX_SCALE_RATIO;

        return labels.every((label) => !Number.isNaN(wallClock(label))) && measures.length <= MAX_LINES && (measures.length === 1 || fitsOneAxis) ? { kind: 'line', dimension, measures } : null;
    }

    return measures.length === 1 && rows.length <= MAX_BARS && rows.every((row) => typeof row[measures[0]] === 'number' && (row[measures[0]] as number) >= 0) ? { kind: 'bar', dimension, measures } : null;
}
