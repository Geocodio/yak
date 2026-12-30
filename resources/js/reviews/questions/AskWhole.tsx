import { Button } from '@geocodio/console-ui';
import { SpotEditor } from '../CommentEditor';
import { useReview } from '../ReviewContext';

/** "Ask about this pull request", which stays at the bottom of the left side. */
export function AskWhole() {
    const { spot, openSpot, headSha, isPhone } = useReview();
    const open = spot?.place === 'all' ? spot : null;

    return (
        <div className="max-h-[60%] shrink-0 overflow-y-auto border-t border-hair p-3">
            {open !== null && !isPhone ? (
                <SpotEditor spot={open} />
            ) : (
                <Button className="w-full justify-center max-lg:h-11" onClick={() => openSpot({ place: 'all', startLine: null, quote: null, headSha, isKept: true, textKey: 'all' })}>Ask about this pull request</Button>
            )}
            {open !== null && isPhone && <SpotEditor spot={open} />}
        </div>
    );
}
