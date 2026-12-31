import '../../../../docs/brand/character/yak.js';
import '../../../../docs/brand/character/variations.js';
import '../../../../docs/brand/character/blowDry.js';
import { Button } from '@geocodio/console-ui';
import { useEffect, useRef } from 'react';
import { checkYakIsBack, dismissYakIsBack, type YakUpdating } from '@/lib/yakUpdating';

const VIEW_BOX = '-52 -78 104 82';

/** The yak gets a blow-dry while Yak is updating. The drawing is in the page's own code: nothing loads during an update. */
function BlowDryYak() {
    const drawing = useRef<SVGSVGElement>(null);

    useEffect(() => {
        if (drawing.current === null) {
            return undefined;
        }

        const yak = new globalThis.Yak(drawing.current);
        globalThis.blowDry(yak);
        drawing.current.setAttribute('viewBox', VIEW_BOX);

        return () => yak.stop();
    }, []);

    return <svg ref={drawing} viewBox={VIEW_BOX} aria-hidden="true" className="-my-1 -ml-2 h-[77px] w-[98px] shrink-0 select-none" />;
}

/** Shown in the place of the new version card while the deploy replaces Yak, instead of an error for every failed request. */
export function UpdatingCard({ updating: { isLate, mayHaveLostAction, isBack } }: { updating: YakUpdating }) {
    return (
        <div data-testid="updating-card" className="flex w-[360px] items-start gap-3 rounded-xl border border-hair bg-panel p-4 text-body shadow-overlay max-sm:w-full motion-safe:animate-[new-version-in_420ms_cubic-bezier(.16,1,.3,1)_both] motion-reduce:animate-[new-version-fade_200ms_both]">
            <BlowDryYak />
            <div className="flex min-w-0 flex-1 flex-col gap-[3px] pt-px">
                <span className="text-sm leading-[1.35] font-semibold">{isBack ? 'Yak is back' : isLate ? 'The update takes longer than usual' : 'Yak is updating'}</span>
                <span className="text-[13px] leading-normal text-muted">
                    {mayHaveLostAction
                        ? `Your last action may not be saved. ${isBack ? 'Check it now.' : 'Check it when Yak is back.'}`
                        : isLate
                          ? 'Yak still does not answer. This page keeps trying.'
                          : 'Hold on, it will be back shortly. You can keep reading this page.'}
                </span>
                {isBack ? (
                    <Button variant="tertiary" data-testid="updating-dismiss" onClick={dismissYakIsBack} className="mt-2 h-[34px] self-start px-3 max-sm:h-11">
                        Dismiss
                    </Button>
                ) : isLate ? (
                    <Button variant="primary" data-testid="updating-try-now" onClick={() => void checkYakIsBack()} className="mt-2 h-[34px] self-start max-sm:h-11">
                        Try now
                    </Button>
                ) : (
                    <span aria-hidden="true" className="mt-2.5 h-1 overflow-hidden rounded-full bg-accent-soft">
                        <span className="block h-full w-[35%] rounded-full bg-accent motion-safe:animate-[updating-slide_1.6s_ease-in-out_infinite] motion-reduce:w-full motion-reduce:opacity-50" />
                    </span>
                )}
            </div>
        </div>
    );
}
