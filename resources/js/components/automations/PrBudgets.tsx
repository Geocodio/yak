import { router } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { Button, TextInput, toast } from '@geocodio/console-ui';
import { useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { update } from '@/routes/repos/automation-budget';
import { firstError } from './automationActions';

const MAX_BUDGET = 100;

/** The number of pull requests that automations may have open at once in each repository. Zero means none. */
export function PrBudgets({ repositories }: { repositories: { slug: string; prBudget: number }[] }) {
    return (
        <section aria-labelledby="budgets-heading" className="flex flex-col gap-2" data-testid="pr-budgets">
            <h3 id="budgets-heading" className="text-[14px] font-semibold">Pull requests per repository</h3>
            <p className="text-[12.5px] text-muted">The most pull requests that all automations together may have open in a repository. Zero keeps automations from opening any there.</p>
            {repositories.length === 0
                ? <Card className="px-3.5 py-4 text-[12.5px] text-muted">No repository yet. Add one and its budget shows here.</Card>
                : <Card className="divide-y divide-hair overflow-hidden">{repositories.map((repository) => <BudgetRow key={repository.slug} repository={repository} />)}</Card>}
        </section>
    );
}

function BudgetRow({ repository }: { repository: { slug: string; prBudget: number } }) {
    const [text, setText] = useState(String(repository.prBudget));
    const [isSaving, setIsSaving] = useState(false);
    const [isSaved, setIsSaved] = useState(false);
    const value = Number(text);
    const isValid = text.trim() !== '' && Number.isInteger(value) && value >= 0 && value <= MAX_BUDGET;
    const isChanged = isValid && value !== repository.prBudget;

    const save = () => {
        router.put(update.url(repository.slug), { automation_pr_budget: value }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => { setIsSaving(true); setIsSaved(false); },
            onSuccess: () => setIsSaved(true),
            onError: (errors) => toast.error(firstError(errors)),
            onFinish: () => setIsSaving(false),
        });
    };

    return (
        <form className="flex items-center gap-3 px-3.5 py-2.5" onSubmit={(event) => { event.preventDefault(); if (isChanged) { save(); } }} data-testid="pr-budget-row">
            <label htmlFor={`budget-${repository.slug}`} className="min-w-0 flex-1 truncate font-medium" title={repository.slug}>{repository.slug}</label>
            {isSaved && !isChanged && <span className="row-enter inline-flex items-center gap-1 text-[12px] text-ok" role="status"><Check size={13} aria-hidden="true" />Saved</span>}
            <TextInput id={`budget-${repository.slug}`} value={text} onChange={(event) => { setText(event.target.value); setIsSaved(false); }} inputMode="numeric" aria-label={`Pull request budget of ${repository.slug}`} aria-invalid={!isValid || undefined} className="w-16 text-right tabular-nums" />
            <Button type="submit" variant="secondary" pending={isSaving} disabled={!isChanged}>Save</Button>
        </form>
    );
}
