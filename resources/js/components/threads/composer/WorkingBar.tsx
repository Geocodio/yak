import { Elapsed } from '@/components/activity/Elapsed';
import { TerrainMark } from '@/components/terrain/TerrainWait';

/** The row on top of the composer while Yak works on a turn, so it shows even when the person has scrolled away from the live line. */
export function WorkingBar({ since }: { since: string | null }) {
    return (
        <div className="flex items-center gap-2.5 rounded-t-[inherit] border-b border-(--accent-edge) bg-accent-soft px-3.5 py-2 text-[13px] text-muted max-lg:basis-full" data-testid="thread-working-bar">
            <TerrainMark />
            <span>
                <span className="font-semibold text-body">Yak is working</span>
                {since !== null && (
                    <>
                        {' · '}
                        <Elapsed since={since} className="tnum" />
                    </>
                )}
            </span>
        </div>
    );
}
