/**
 * Best matching Sentry project slug for a repo name, or null when nothing
 * looks like a good fit. Percentage
 * similarity (PHP's `similar_text`) against both the slug and the display
 * name, 60%+ required so we never preselect a random project. Projects another repository already links are skipped: saving them fails validation.
 */
export function guessSentryProject(repoName: string, sentryProjects: { value: string; label: string; linkedTo: string | null }[]): string | null {
    const needle = repoName.toLowerCase();
    let bestValue: string | null = null;
    let bestScore = 0;

    for (const project of sentryProjects) {
        if (project.linkedTo !== null) {
            continue;
        }

        for (const candidate of [project.value.toLowerCase(), project.label.toLowerCase()]) {
            const score = similarity(needle, candidate);
            if (score > bestScore) {
                bestScore = score;
                bestValue = project.value;
            }
        }
    }

    return bestScore >= 60 ? bestValue : null;
}

/** Percentage of matching characters between two strings (longest common substring, recursive) -- a JS approximation of PHP's similar_text. */
function similarity(a: string, b: string): number {
    const matched = similarText(a, b);
    return a.length + b.length === 0 ? 0 : (matched * 2 * 100) / (a.length + b.length);
}

function similarText(a: string, b: string): number {
    if (a === '' || b === '') {
        return 0;
    }

    let max = 0;
    let posA = 0;
    let posB = 0;

    for (let i = 0; i < a.length; i++) {
        for (let j = 0; j < b.length; j++) {
            let k = 0;
            while (i + k < a.length && j + k < b.length && a[i + k] === b[j + k]) {
                k++;
            }
            if (k > max) {
                max = k;
                posA = i;
                posB = j;
            }
        }
    }

    if (max === 0) {
        return 0;
    }

    let sum = max;
    sum += similarText(a.slice(0, posA), b.slice(0, posB));
    sum += similarText(a.slice(posA + max), b.slice(posB + max));

    return sum;
}
