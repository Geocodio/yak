import type { ReviewFindingDetail, ReviewRange } from '@/types/reviews';

/** How many lines either side of a finding still count as "near" it. */
export const NEAR_LINES = 3;

/** `near`: lines at or next to the finding changed. `elsewhere`: the file changed, the finding's lines did not. `unknown`: the file changed but GitHub sent no patch. */
export type Touch = 'near' | 'elsewhere' | 'unknown' | 'untouched';

type RangeFile = ReviewRange['files'][number];

export const TOUCH_LABEL: Record<Exclude<Touch, 'untouched'>, string> = {
    near: 'changed near this finding',
    elsewhere: 'file changed, lines untouched',
    unknown: 'file changed',
};

/**
 * The lines of the file as it was at the reviewed commit that a patch removes, rewrites or inserts beside. A finding's
 * line is a line of that old version, so this is the side to compare against. An insertion touches the two lines it
 * lands between.
 */
export function touchedOldLines(patch: string): Set<number> {
    const touched = new Set<number>();
    let oldNumber = 0;

    for (const line of patch.split('\n')) {
        const header = /^@@ -(\d+)(?:,(\d+))? \+\d+(?:,\d+)? @@/.exec(line);

        if (header !== null) {
            oldNumber = Number(header[1]) + (header[2] === '0' ? 1 : 0);
        } else if (oldNumber > 0 && line.startsWith('-')) {
            touched.add(oldNumber++);
        } else if (oldNumber > 0 && line.startsWith('+')) {
            touched.add(oldNumber - 1);
            touched.add(oldNumber);
        } else if (oldNumber > 0 && line.startsWith(' ')) {
            oldNumber++;
        }
    }

    return touched;
}

/** The file of the range a finding's file became, found by its new or its old path. */
export function rangeFileOf(file: string, files: RangeFile[]): RangeFile | undefined {
    return files.find((candidate) => candidate.path === file || candidate.oldPath === file);
}

export function classifyFinding(finding: Pick<ReviewFindingDetail, 'file' | 'line' | 'startLine'>, files: RangeFile[]): Touch {
    const file = rangeFileOf(finding.file, files);

    if (file === undefined) {
        return 'untouched';
    }

    if (file.status === 'removed') {
        return 'near';
    }

    if (file.patch === null) {
        return 'unknown';
    }

    const touched = touchedOldLines(file.patch);
    const from = (finding.startLine ?? finding.line) - NEAR_LINES;
    const to = finding.line + NEAR_LINES;

    for (let line = from; line <= to; line++) {
        if (touched.has(line)) {
            return 'near';
        }
    }

    return 'elsewhere';
}

/** The open findings whose file the commits changed, each with how, and how many are in files they left alone. */
export function summarizeTouches<Finding extends Pick<ReviewFindingDetail, 'file' | 'line' | 'startLine'>>(findings: Finding[], files: RangeFile[]): { touching: { finding: Finding; touch: Exclude<Touch, 'untouched'> }[]; untouchedCount: number } {
    const touching: { finding: Finding; touch: Exclude<Touch, 'untouched'> }[] = [];

    for (const finding of findings) {
        const touch = classifyFinding(finding, files);

        if (touch !== 'untouched') {
            touching.push({ finding, touch });
        }
    }

    return { touching, untouchedCount: findings.length - touching.length };
}
