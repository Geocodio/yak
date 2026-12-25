import { Button } from '@geocodio/console-ui';
import { CircleCheck, CircleHelp, Eye, FlaskConical, type LucideIcon } from 'lucide-react';
import type { IdeaParts } from '@/types/threads';

const PARTS: { key: keyof IdeaParts; title: string; empty: string; icon: LucideIcon }[] = [
    { key: 'decided', title: 'You decided', empty: 'Nothing is decided yet.', icon: CircleCheck },
    { key: 'open', title: 'Still open', empty: 'No open questions.', icon: CircleHelp },
    { key: 'looked', title: 'Looked at', empty: 'Yak looked at nothing yet.', icon: Eye },
    { key: 'tested', title: 'Tested', empty: 'Nothing is tested yet.', icon: FlaskConical },
];

/** The four parts of where the idea stands, drawn by Yak from the words of the agent's page. */
export function WhereWeAre({ parts, onAnswer }: { parts: IdeaParts; /** Starts a message about a question; undefined where the person cannot write. */ onAnswer?: (question: string) => void }) {
    return (
        <div className="@container min-h-0 flex-1 overflow-y-auto bg-app px-5 py-5" data-testid="where-we-are">
            <div className="mx-auto grid max-w-[980px] gap-x-8 gap-y-6 @min-[42rem]:grid-cols-2">
                {PARTS.map(({ key, title, empty, icon: Icon }) => (
                    <section key={key} aria-labelledby={`where-${key}`} className="min-w-0" data-testid={`where-${key}`}>
                        <h3 id={`where-${key}`} className="m-0 mb-1.5 flex items-center gap-2 text-[14px] font-semibold text-body">
                            <Icon size={15} className="text-muted" aria-hidden />
                            {title}
                        </h3>
                        {parts[key].length === 0 ? <p className="m-0 text-[13px] text-muted">{empty}</p> : (
                            <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0">
                                {parts[key].map((point, index) => (
                                    <li key={index} className="flex items-start gap-3 py-2 text-[13.5px] leading-normal text-body [overflow-wrap:anywhere]">
                                        <span className="min-w-0 flex-1">
                                            {point.url === null ? point.text : <a href={point.url} target="_blank" rel="noopener noreferrer" className="text-accent-text underline underline-offset-2">{point.text}</a>}
                                        </span>
                                        {key === 'open' && onAnswer !== undefined && (
                                            <Button variant="secondary" onClick={() => onAnswer(point.text)} aria-label={`Answer: ${point.text}`} className="h-7 shrink-0 px-2.5 text-[12.5px] max-lg:h-10">
                                                Answer
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                ))}
            </div>
        </div>
    );
}
