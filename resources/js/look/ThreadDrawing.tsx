/*
 * A thread page in a window of 1440 px, drawn with the theme's own variables, so it shows the look of the page around
 * it. An SVG, so it scales to any width without a script.
 */
const LIST_ROWS = [
    { y: 92, width: 190, dot: 'var(--warn)' },
    { y: 148, width: 150, dot: 'var(--info)' },
    { y: 204, width: 176, dot: 'var(--ok)' },
    { y: 260, width: 132, dot: 'var(--merged)' },
    { y: 316, width: 168, dot: 'var(--idle)' },
];
const STEPS = ['Read the import job', 'Added a retry with a delay', 'Ran the tests'];

function Line({ x, y, width, tone = 'var(--text-3)', height = 8 }: { x: number; y: number; width: number; tone?: string; height?: number }) {
    return <rect x={x} y={y} width={width} height={height} rx={height / 2} fill={tone} />;
}

export function ThreadDrawing() {
    return (
        <svg viewBox="0 0 1440 760" className="block h-auto w-full" aria-hidden="true" data-testid="look-preview">
            <rect width="1440" height="760" fill="var(--bg)" />

            {/* The icon rail. */}
            <rect width="56" height="760" fill="var(--sidebar)" />
            <rect x="14" y="14" width="28" height="28" rx="8" fill="var(--brand)" />
            <rect x="10" y="64" width="36" height="36" rx="8" fill="var(--brand-soft)" />
            {[74, 122, 166, 210].map((y) => (
                <rect key={y} x="19" y={y} width="18" height="18" rx="5" fill={y === 74 ? 'var(--brand)' : 'var(--text-3)'} />
            ))}
            <rect x="55" width="1" height="760" fill="var(--border)" />

            {/* The thread list. */}
            <rect x="56" width="280" height="760" fill="var(--sidebar)" />
            <text x="76" y="40" fontSize="17" fontWeight="600" fill="var(--text)">Threads</text>
            <rect x="68" y="78" width="256" height="48" rx="8" fill="var(--panel-2)" />
            {LIST_ROWS.map((row) => (
                <g key={row.y}>
                    <circle cx="84" cy={row.y + 10} r="5" fill={row.dot} />
                    <Line x={100} y={row.y} width={row.width} tone="var(--text)" />
                    <Line x={100} y={row.y + 17} width={row.width - 60} />
                </g>
            ))}
            <rect x="335" width="1" height="760" fill="var(--border)" />

            {/* The conversation. */}
            <text x="368" y="40" fontSize="17" fontWeight="600" fill="var(--text)">Add a retry to the import job</text>
            <rect x="336" y="60" width="784" height="1" fill="var(--border)" />
            <rect x="680" y="92" width="408" height="70" rx="14" fill="var(--panel-2)" />
            <text x="702" y="123" fontSize="15" fill="var(--text)">The import fails when the API is slow.</text>
            <text x="702" y="146" fontSize="15" fill="var(--text)">Can you make it try again?</text>
            <text x="368" y="208" fontSize="15" fill="var(--text)">Yes. The job now tries three times, then tells you.</text>
            {STEPS.map((step, index) => (
                <g key={step}>
                    <circle cx="376" cy={240 + index * 30} r="6" fill="var(--ok-soft)" />
                    <circle cx="376" cy={240 + index * 30} r="2.5" fill="var(--ok)" />
                    <text x="394" y={245 + index * 30} fontSize="14" fill="var(--text-2)">{step}</text>
                </g>
            ))}
            <rect x="368" y="340" width="720" height="152" rx="10" fill="var(--panel)" stroke="var(--border)" />
            <text x="386" y="368" fontSize="13" fill="var(--text-2)" style={{ fontFamily: 'var(--font-mono)' }}>app/Jobs/ImportRows.php</text>
            <rect x="369" y="382" width="718" height="30" fill="var(--fail-soft)" />
            <text x="386" y="402" fontSize="13" fill="var(--fail)" style={{ fontFamily: 'var(--font-mono)' }}>- public int $tries = 1;</text>
            <rect x="369" y="412" width="718" height="30" fill="var(--ok-soft)" />
            <text x="386" y="432" fontSize="13" fill="var(--ok)" style={{ fontFamily: 'var(--font-mono)' }}>+ public int $tries = 3;</text>
            <text x="386" y="470" fontSize="13" fill="var(--accent-text)">Open the changes</text>

            {/* The message box. */}
            <rect x="368" y="640" width="720" height="92" rx="14" fill="var(--panel)" stroke="var(--border-strong)" />
            <text x="388" y="672" fontSize="15" fill="var(--text-3)">Reply to Yak</text>
            <rect x="1036" y="686" width="36" height="32" rx="8" fill="var(--accent)" />
            <path d="M1054 710 v-16 m-7 7 l7 -7 l7 7" fill="none" stroke="var(--accent-ink)" strokeWidth="2.5" />

            {/* The overview. */}
            <rect x="1120" width="320" height="760" fill="var(--sidebar)" />
            <rect x="1120" width="1" height="760" fill="var(--border)" />
            <text x="1144" y="40" fontSize="15" fontWeight="600" fill="var(--text)">Overview</text>
            <rect x="1140" y="64" width="280" height="118" rx="10" fill="var(--panel)" stroke="var(--border)" />
            <Line x={1158} y={86} width={120} tone="var(--text)" />
            <rect x="1158" y="112" width="86" height="24" rx="12" fill="var(--ok-soft)" />
            <text x="1172" y="129" fontSize="12" fill="var(--ok)">3 passed</text>
            <rect x="1252" y="112" width="86" height="24" rx="12" fill="var(--info-soft)" />
            <text x="1270" y="129" fontSize="12" fill="var(--info)">Feedback</text>
            <Line x={1158} y={156} width={200} />
            <rect x="1140" y="198" width="280" height="104" rx="10" fill="var(--panel)" stroke="var(--border)" />
            <Line x={1158} y={220} width={90} tone="var(--text)" />
            <Line x={1158} y={246} width={220} />
            <Line x={1158} y={266} width={170} />
        </svg>
    );
}
