import { RadioGroup } from '@geocodio/console-ui';
import { useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { browserStorage, readMacAppChoice, saveMacAppChoice, type MacAppChoice } from '@/lib/openInMacApp';

type Option = 'ask' | 'app' | 'browser';

const toOption = (choice: MacAppChoice): Option => choice ?? 'ask';

/** Where links to Yak open in this browser: the same choice the one-time question saves, changed at any time. */
export function OpenLinksCard() {
    const [option, setOption] = useState<Option>(() => toOption(readMacAppChoice(browserStorage('localStorage'))));

    return (
        <Card className="flex flex-col gap-3 px-4 py-3.5" data-testid="open-links">
            <div className="flex flex-col gap-1">
                <h4 className="text-[14px] font-semibold">Open links to Yak</h4>
                <p className="text-[12px] text-muted">Where a link to Yak opens when you click it in this browser. Other browsers keep their own choice.</p>
            </div>
            <RadioGroup
                label="Open links to Yak"
                orientation="horizontal"
                value={option}
                options={[
                    { value: 'ask', label: 'Ask me' },
                    { value: 'app', label: 'Mac app' },
                    { value: 'browser', label: 'Browser' },
                ]}
                onChange={(next) => {
                    const chosen = next as Option;
                    saveMacAppChoice(browserStorage('localStorage'), chosen === 'ask' ? null : chosen);
                    setOption(chosen);
                }}
            />
        </Card>
    );
}
