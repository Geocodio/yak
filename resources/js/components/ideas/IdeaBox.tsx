import { cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { PROMPT_CARD, PromptButton } from '@/components/start/PromptParts';
import { openNewThread } from '@/components/Sidebar';
import { store } from '@/routes/threads';

/** One sentence starts an idea with the person's default account, for them alone. When that is not possible, the start form opens with the text. */
export function IdeaBox() {
    const [text, setText] = useState('');
    const [isStarting, setIsStarting] = useState(false);
    const canStart = text.trim().length >= 3 && !isStarting;

    const start = () => {
        if (!canStart) {
            return;
        }
        router.post(store.url(), { mode: 'idea', description: text.trim(), visibility: 'private' }, {
            onStart: () => setIsStarting(true),
            onError: () => openNewThread({ prompt: text, mode: 'idea' }),
            onFinish: () => setIsStarting(false),
        });
    };

    return (
        <form
            className={cn('flex items-end gap-2 bg-panel py-2 pr-2.5 pl-4', PROMPT_CARD)}
            onSubmit={(event) => {
                event.preventDefault();
                start();
            }}
            data-testid="idea-box"
        >
            <textarea
                rows={1}
                value={text}
                onChange={(event) => setText(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                        event.preventDefault();
                        start();
                    }
                }}
                readOnly={isStarting}
                maxLength={10_000}
                aria-label="Your idea in one sentence"
                placeholder="What if customers could..."
                className="max-h-60 min-w-0 flex-1 resize-none border-0 bg-transparent px-0 py-2 text-[16px] leading-6 text-body caret-accent-text outline-none [field-sizing:content] placeholder:text-faint read-only:opacity-70 focus:ring-0"
                data-testid="idea-text"
            />
            <div className="flex h-10 items-center">
                <PromptButton onClick={start} isBusy={isStarting} disabled={!canStart} data-testid="idea-start">
                    {isStarting ? 'Starting' : 'Start'}<span className="sr-only"> idea</span>
                </PromptButton>
            </div>
        </form>
    );
}
