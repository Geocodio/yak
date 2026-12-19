import { Elapsed } from '@/components/activity/Elapsed';
import { TerrainMark } from '@/components/terrain/TerrainWait';

/** The row on top of the composer while Yak works on a turn, so it shows even when the person has scrolled away from the live line. */
export function WorkingBar({ label = 'Yak is working', since, next = null }: { label?: string; since: string | null; /** What Yak does after this turn. */ next?: string | null }) {
    return (
        <div className="flex items-center gap-2.5 rounded-t-[inherit] border-b border-(--accent-edge) bg-accent-soft px-3.5 py-2 text-[13px] text-muted max-sm:basis-full" data-testid="thread-working-bar">
            <TerrainMark />
            <span>
                <span className="font-semibold text-body">{label}</span>
                {since !== null && (
                    <>
                        {' · '}
                        <Elapsed since={since} className="tnum" />
                    </>
                )}
                {next !== null && ` · ${next}`}
            </span>
        </div>
    );
}
