import { AccountPicker } from '@/components/accounts/AccountPicker';
import { ModelPicker } from '@/components/accounts/ModelPicker';
import type { AutomationRow, AutomationsPageProps } from '@/types/automations';
import { patchAutomation } from './automationActions';
import { accountsFor } from './automationText';

/** "Runs on {account} with {model}" for one automation. A change is saved at once. */
export function RunsOnChips({ row, picker, disabled }: { row: AutomationRow; picker: AutomationsPageProps['picker']; disabled?: boolean }) {
    const { account, model, effort } = row.runsOn;
    const isDefault = row.claudeAccountId === null;

    return (
        <div className="grid grid-cols-[auto_minmax(0,1fr)] items-center gap-x-2 gap-y-1.5 sm:flex sm:flex-wrap">
            <span>Runs on</span>
            <AccountPicker
                variant="chip"
                label={`Claude account for ${row.name || 'this automation'}`}
                value={isDefault ? '' : String(row.claudeAccountId)}
                accounts={accountsFor(picker, row.isPrivate)}
                onChange={(id) => patchAutomation(row.id, { claudeAccountId: id === '' ? null : Number(id) })}
                disabled={disabled}
                defaultLabel={account === null ? (row.isPrivate ? 'Default account' : 'No shared account') : isDefault ? `${account.name} (default)` : 'Default account'}
                defaultAccount={isDefault ? picker.accounts.find((each) => each.id === account?.id) : undefined}
                className="justify-self-start"
            />
            <span>with</span>
            <ModelPicker
                variant="chip"
                models={picker.models}
                value={model}
                onChange={(next) => patchAutomation(row.id, { model: next })}
                effort={effort}
                onEffortChange={(next) => patchAutomation(row.id, { effort: next })}
                disabled={disabled}
                testId={`automation-model-${row.id}`}
                className="justify-self-start"
            />
        </div>
    );
}
