import { router } from '@inertiajs/react';
import { useEffect, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import { AskConversation } from './AskConversation';
import { closeOnOtherPage, connectAsk, openConversation, toggleConversation, useAsk } from './askStore';
import { isCalm, SOFT_SPRING } from './motion';

const CLOSE_MS = 420;

/** The page, and the conversation behind it. The page drops down to show the conversation and comes back up over it. */
export function AskStage({ userId, children }: { userId: number; children: ReactNode }) {
    const { isOpen } = useAsk();
    const [phase, setPhase] = useState<'closed' | 'open' | 'closing'>(isOpen ? 'open' : 'closed');
    const stage = useRef<HTMLDivElement>(null);

    useEffect(() => connectAsk(userId), [userId]);

    useEffect(() => {
        const open = () => openConversation();
        window.addEventListener('yak:toggle-conversation', toggleConversation);
        window.addEventListener('yak:open-conversation', open);
        // A visit to another page brings that page up, also when the new page draws the shell anew.
        closeOnOtherPage();
        const off = router.on('navigate', closeOnOtherPage);

        return () => {
            window.removeEventListener('yak:toggle-conversation', toggleConversation);
            window.removeEventListener('yak:open-conversation', open);
            off();
        };
    }, []);

    useEffect(() => {
        if (isOpen) {
            setPhase('open');

            return;
        }
        setPhase((current) => (current === 'closed' ? current : 'closing'));
        const timer = setTimeout(() => setPhase('closed'), isCalm() ? 0 : CLOSE_MS);

        return () => clearTimeout(timer);
    }, [isOpen]);

    return (
        <div ref={stage} className="ask-stage relative h-dvh w-full" data-ask={phase} style={{ '--ask-spring': SOFT_SPRING } as CSSProperties} data-testid="ask-stage">
            {phase !== 'closed' && <AskConversation isClosing={phase === 'closing'} />}
            <div className="ask-page relative h-full" inert={phase === 'open'}>{children}</div>
        </div>
    );
}
