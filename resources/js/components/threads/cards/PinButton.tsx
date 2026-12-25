import { Button, cn } from '@geocodio/console-ui';
import { Pin } from 'lucide-react';
import { useContext } from 'react';
import { QuestionPinContext } from './questionPin';

/** Holds the question in place while the thread scrolls behind it, or lets it scroll along. */
export function PinButton({ className }: { className?: string }) {
    const pin = useContext(QuestionPinContext);

    if (pin === null) {
        return null;
    }

    return (
        <Button variant="tertiary" onClick={pin.toggle} title={pin.isPinned ? 'Let the question scroll with the thread' : 'Keep the question in view while you scroll'} className={cn('h-7 px-2 text-[12px]', className)} data-testid="question-pin">
            <Pin className={cn('size-3.5 transition-[rotate,fill] duration-200 ease-(--ease-out-quart) motion-reduce:transition-none', pin.isPinned ? 'fill-current' : 'rotate-45 fill-transparent')} aria-hidden />
            {pin.isPinned ? 'Unpin' : 'Pin'}
        </Button>
    );
}
