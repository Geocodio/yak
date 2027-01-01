import { cn } from '@geocodio/console-ui';
import { Clock, Gauge, Loader2 } from 'lucide-react';
import { YakMarkFace } from '@/components/brand/YakMark';
import type { ReviewGlyph } from '@/types/reviews';
import { glyphLabel } from './reviewWords';

const TONE_CLASS = { fail: 'bg-fail-soft text-fail', warn: 'bg-warn-soft text-warn', ok: 'bg-ok-soft text-ok' } as const;
const CHIP = 'tnum inline-flex h-[18px] shrink-0 items-center gap-0.5 rounded-chip px-1 text-[11px] font-medium';

/**
 * The review of a pull request as one or two tiny chips: the yak mark with the open must-fix count in the tone
 * of the verdict, and beside it a spinner while Yak reviews, a clock while the deep review waits, or a gauge when the
 * shared account's limit stopped it. The words are for a screen reader.
 */
export function ReviewGlyphChip({ glyph, testId, className }: { glyph: ReviewGlyph | null | undefined; testId?: string; className?: string }) {
    if (glyph === null || glyph === undefined) {
        return null;
    }

    return (
        <span role="img" aria-label={glyphLabel(glyph)} className={cn('inline-flex items-center gap-1', className)} data-testid={testId} data-tone={glyph.tone ?? undefined} data-activity={glyph.activity ?? undefined}>
            {glyph.tone !== null && (
                <span aria-hidden className={cn(CHIP, TONE_CLASS[glyph.tone])}>
                    <YakMarkFace className="size-3" />
                    {glyph.mustFix > 0 && glyph.mustFix}
                </span>
            )}
            {glyph.activity === 'running' && (
                <span aria-hidden className={cn(CHIP, 'bg-info-soft text-info')}>
                    <Loader2 size={11} className="animate-spin motion-reduce:animate-none" />
                </span>
            )}
            {glyph.activity === 'held' && (
                <span aria-hidden className={cn(CHIP, 'bg-warn-soft text-warn')}>
                    <Clock size={11} />
                </span>
            )}
            {glyph.activity === 'limit' && (
                <span aria-hidden className={cn(CHIP, 'bg-fail-soft text-fail')}>
                    <Gauge size={11} />
                </span>
            )}
        </span>
    );
}
