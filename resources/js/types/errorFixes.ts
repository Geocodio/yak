import type { ErrorFixRow } from './shell';

export type ErrorKind = 'alert' | 'check' | 'preview';

/** An open error thread that asks for nothing. Mirrors `ErrorFixes::quietRow()`. */
export type QuietError = { id: string; title: string; repo: string; kind: ErrorKind; at: string | null; owner: { name: string; isYou: boolean } | null };

/** Mirrors `ThreadList::errorFixesFor()`. */
export type ErrorFixesData = { rows: ErrorFixRow[]; quiet: QuietError[]; /** Also the ones that `quiet` has no room for. */ quietCount: number };

export type ErrorFixesPageProps = { /** Absent until the first load is in. */ errorFixes?: ErrorFixesData; isSentryDown: boolean };
