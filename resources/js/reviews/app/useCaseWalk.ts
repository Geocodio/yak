import { useEffect, useRef, useState } from 'react';
import type { OutputFrame } from '@/threads/output/useOutputFrame';
import { nextTask, walkStart, withAnswer, type Walk } from './caseWalk';
import type { ShownCase } from './types';

/** The script in the page gives up on a step after 8 seconds. A page that says nothing at all is broken or gone. */
const ANSWER_MS = 20_000;

/** Takes the steps of a case in the frame, so the person lands at the place that matters. Every page that starts in the frame gets the next task. */
export function useCaseWalk(frame: OutputFrame, shown: ShownCase | null, openPath: (path: string) => void): Walk {
    const [walk, setWalk] = useState<{ run: string | null; at: Walk }>({ run: null, at: walkStart });
    const run = shown?.status === 'ready' ? shown.run : null;
    const at = walk.run === run ? walk.at : walkStart;
    const open = useRef(openPath);
    open.current = openPath;
    const { isReady, startCount, askCase, onCase } = frame;
    const steps = shown?.steps;
    const expect = shown?.expect;

    useEffect(() => {
        if (run === null || steps === undefined || expect === undefined || !isReady) {
            return undefined;
        }

        const task = nextTask(at, steps);

        if (task.kind === 'none') {
            return undefined;
        }

        if (task.kind === 'open') {
            setWalk({ run, at: { ...at, position: at.position + 1 } });
            open.current(task.path);

            return undefined;
        }

        const stop = onCase((answer) => setWalk({ run, at: withAnswer(at, steps, answer) }));
        const timer = setTimeout(() => setWalk({ run, at: { ...at, error: 'The page did not answer.' } }), ANSWER_MS);
        askCase(task.kind === 'step' ? { id: task.id, step: task.step } : { id: task.id, expect });

        return () => {
            stop();
            clearTimeout(timer);
        };
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- `steps` and `expect` come new with every poll and are the same for one run; `startCount` sends the task again to a new page
    }, [run, at, isReady, startCount, askCase, onCase]);

    return at;
}
