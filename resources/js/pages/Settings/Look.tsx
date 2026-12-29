import { Head } from '@inertiajs/react';
import { Radio } from '@base-ui/react/radio';
import { RadioGroup } from '@base-ui/react/radio-group';
import { Button, cn } from '@geocodio/console-ui';
import { Check, Monitor, Moon, RotateCcw, Sun } from 'lucide-react';
import type { ReactNode } from 'react';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { ThreadDrawing } from '@/look/ThreadDrawing';
import { DEFAULT_LOOK, choiceOf, composeLook, isSameChoice } from '@/look/look';
import { resetLook, tryLook, useLookState } from '@/look/lookStore';
import type { LookChoice, LookPageData, LookTheme } from '@/types/look';
import type { PageProps } from '@/types/shared';

type Props = PageProps<LookPageData>;

const GROUPS = ['Light and dark', 'Light', 'Dark'];
const MODES = [
    { value: 'system', label: 'System', icon: <Monitor size={14} aria-hidden="true" /> },
    { value: 'light', label: 'Light', icon: <Sun size={14} aria-hidden="true" /> },
    { value: 'dark', label: 'Dark', icon: <Moon size={14} aria-hidden="true" /> },
];

/** A segmented control as a radio group, so the arrow keys move between the options. */
function Choices({ label, value, options, disabled, onChange }: { label: string; value: string; options: { value: string; label: string; icon?: ReactNode; font?: string }[]; disabled?: boolean; onChange: (value: string) => void }) {
    return (
        <RadioGroup aria-label={label} value={value} disabled={disabled} onValueChange={(next) => onChange(next as string)} className="inline-flex max-w-full flex-wrap rounded-control bg-panel-2 p-0.5">
            {options.map((option) => (
                <Radio.Root
                    key={option.value}
                    value={option.value}
                    style={option.font ? { fontFamily: option.font } : undefined}
                    className="inline-flex min-h-8 cursor-pointer items-center justify-center gap-1.5 whitespace-nowrap rounded-[6px] px-2.5 text-[12.5px] text-muted hover:text-body data-[checked]:bg-panel data-[checked]:font-medium data-[checked]:text-body data-[checked]:shadow-card data-[disabled]:cursor-not-allowed"
                >
                    {option.icon}
                    {option.label}
                </Radio.Root>
            ))}
        </RadioGroup>
    );
}

function ThemeCard({ theme }: { theme: LookTheme }) {
    return (
        <Radio.Root value={theme.id} data-testid={`look-theme-${theme.id}`} className="group flex min-w-0 cursor-pointer flex-col overflow-hidden rounded-card border-2 border-hair bg-panel text-left hover:border-hair-strong data-[checked]:border-accent data-[disabled]:cursor-not-allowed">
            <span className="flex h-11 w-full" aria-hidden="true">
                {theme.swatches.map((swatch) => (
                    <span key={swatch.strip} className="flex flex-1 items-center justify-center" style={{ background: swatch.strip }}>
                        <span className="h-3 w-[26px] rounded-pill" style={{ background: swatch.accent }} />
                    </span>
                ))}
            </span>
            <span className="flex flex-col gap-0.5 px-2.5 py-2">
                <span className="flex items-center gap-1 text-[12.5px] font-medium">
                    {theme.label}
                    <Check size={13} className="hidden shrink-0 text-accent-text group-data-[checked]:block" aria-hidden="true" />
                </span>
                <span className="text-[11.5px] leading-snug text-muted">{theme.line}</span>
            </span>
        </Radio.Root>
    );
}

function Row({ label, hint, children }: { label: string; hint: string; children: ReactNode }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3.5">
            <div className="min-w-0">
                <div className="text-[13px] font-medium">{label}</div>
                <div className="text-[12px] text-muted">{hint}</div>
            </div>
            {children}
        </div>
    );
}

function Heading({ id, title, line }: { id: string; title: string; line: string }) {
    return (
        <>
            <h2 id={id} className="text-[14px] font-semibold">
                {title}
            </h2>
            <p className="mb-3 text-[12.5px] text-muted">{line}</p>
        </>
    );
}

export default function Look({ themes, fontOptions, parts }: Props) {
    const { saved, trial, status } = useLookState();
    const current = trial ?? saved ?? DEFAULT_LOOK;
    const isSaving = status === 'saving';
    const pick = (change: Partial<LookChoice>) => tryLook(composeLook({ ...choiceOf(current), ...change }, parts));
    const theme = themes.find((candidate) => candidate.id === current.theme);
    const oneSide = parts.palettes[current.theme]?.side;

    return (
        <>
            <Head title="Look" />
            <div className="@container flex flex-col gap-8">
                <section aria-labelledby="look-theme-heading">
                    <Heading id="look-theme-heading" title="Theme" line="Yak has a light and a dark version. Every other theme is one palette that always looks the same." />
                    <RadioGroup aria-labelledby="look-theme-heading" value={current.theme} disabled={isSaving} onValueChange={(next) => pick({ theme: next as string })} className="flex flex-col gap-4">
                        {GROUPS.map((group) => (
                            <div key={group}>
                                <h3 className="mb-1.5 text-[12px] font-medium text-muted">{group}</h3>
                                <div className="grid grid-cols-3 gap-2.5 @2xl:grid-cols-4">
                                    {themes
                                        .filter((candidate) => candidate.group === group)
                                        .map((candidate) => (
                                            <ThemeCard key={candidate.id} theme={candidate} />
                                        ))}
                                </div>
                            </div>
                        ))}
                    </RadioGroup>
                </section>

                <section aria-labelledby="look-every-heading">
                    <Heading id="look-every-heading" title="For every theme" line="These stay when you change the theme." />
                    <div className="divide-y divide-hair rounded-card border border-hair bg-panel">
                        <Row label="Light or dark" hint={oneSide ? `${theme?.label} sets this: it is always ${oneSide}. Your choice counts again with Yak.` : 'Yak follows your computer until you pick a side'}>
                            <div inert={oneSide !== undefined} aria-disabled={oneSide !== undefined} className={cn(oneSide !== undefined && 'opacity-50')} data-testid="look-mode">
                                <Choices label="Light or dark" value={current.mode} options={MODES} disabled={isSaving} onChange={(mode) => pick({ mode: mode as LookChoice['mode'] })} />
                            </div>
                        </Row>
                        <Row label="Font" hint="For all text. Inter comes with JetBrains Mono for code">
                            <Choices label="Font" value={current.font} disabled={isSaving} options={fontOptions.map((font) => ({ value: font.id, label: font.label, font: font.stack }))} onChange={(font) => pick({ font })} />
                        </Row>
                    </div>
                </section>

                <section aria-labelledby="look-preview-heading">
                    <Heading id="look-preview-heading" title="Preview" line="A thread in this look, in a window of 1440 px." />
                    <div className="overflow-hidden rounded-card border border-hair">
                        <ThreadDrawing />
                    </div>
                </section>
            </div>
        </>
    );
}

function ResetButton() {
    const { saved, trial, status } = useLookState();
    const isUnchanged = trial === null && isSameChoice(saved ?? DEFAULT_LOOK, DEFAULT_LOOK);

    return (
        <Button icon={<RotateCcw size={14} aria-hidden="true" />} disabled={isUnchanged || status === 'saving'} onClick={resetLook} data-testid="look-reset">
            Reset everything
        </Button>
    );
}

Look.layout = (page: ReactNode) => (
    <AppLayout>
        <SettingsLayout slug="look" action={<ResetButton />}>
            {page}
        </SettingsLayout>
    </AppLayout>
);
