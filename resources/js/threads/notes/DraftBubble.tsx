import { useEffect, useState } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { pagePosition, type FrameRect } from '@/threads/output/frameMessages';
import type { PersonRef } from '@/types/people';
import { FloatingBox } from './FloatingBox';

/** How long the caret shows after the last change of the text. */
const TYPING_MILLISECONDS = 1000;

/** A teammate's note while they write it: who, "writing", and the text so far as text. Nothing here can be saved or edited. */
export function DraftBubble({ person, text, isTyping }: { person: PersonRef; text: string; isTyping: boolean }) {
    return (
        <div className="flex w-[260px] max-w-full flex-col gap-1.5 font-sans text-[12.5px]" data-testid="live-draft" data-person-id={person.id} data-person-colour={person.colour ?? undefined}>
            <div className="flex items-center gap-1.5">
                <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} initials={person.initials} colour={person.colour} size={16} />
                <span className="font-semibold text-body">{person.firstName}</span>
                <span className="text-[11px] text-[var(--person)]">writing</span>
            </div>
            <p className="break-words whitespace-pre-wrap text-body">
                {text}
                {isTyping && <span className="live-draft-caret" aria-hidden />}
            </p>
        </div>
    );
}

/** True for a second after each change of the text, which is how long the caret shows. */
function useIsTyping(text: string): boolean {
    const [isTyping, setIsTyping] = useState(false);

    useEffect(() => {
        setIsTyping(true);
        const timer = window.setTimeout(() => setIsTyping(false), TYPING_MILLISECONDS);

        return () => window.clearTimeout(timer);
    }, [text]);

    return isTyping;
}

/** A teammate's draft hung from the element it is about; the caret shows while text keeps arriving. */
export function TeammateDraft({ person, text, rect, scroll }: { person: PersonRef; text: string; rect: FrameRect; scroll: { x: number; y: number } }) {
    const [slot, setSlot] = useState<HTMLElement | null>(null);
    const isTyping = useIsTyping(text);
    const { left, top } = pagePosition(rect, scroll);

    return (
        <>
            <span ref={setSlot} style={{ position: 'absolute', left, top, width: rect.width, height: rect.height }} aria-hidden />
            <FloatingBox anchor={slot} watch={`${left},${top},${rect.height}`}>
                <DraftBubble person={person} text={text} isTyping={isTyping} />
            </FloatingBox>
        </>
    );
}

/** A teammate's draft hung from a line of code; `anchor` is the element of that line, null while the line is not on screen. */
export function LineDraft({ person, text, anchor }: { person: PersonRef; text: string; anchor: HTMLElement | null }) {
    const isTyping = useIsTyping(text);

    return (
        <FloatingBox anchor={anchor} placement="below">
            <DraftBubble person={person} text={text} isTyping={isTyping} />
        </FloatingBox>
    );
}
