import { router } from '@inertiajs/react';
import { ConfirmDialog } from '@geocodio/console-ui';
import { destroy } from '@/routes/settings/claude-accounts';
import { repoLabel, WORK_LABEL } from './routing/routes';
import type { ClaudeAccount } from '@/types/claudeAccounts';

export function RemoveAccountDialog({ account, onClose }: { account: ClaudeAccount | null; onClose: () => void }) {
    const routes = account?.routes ?? [];

    return (
        <ConfirmDialog
            open={account !== null}
            onOpenChange={(open) => !open && onClose()}
            title={`Remove ${account?.name ?? ''}?`}
            body={[
                ...(routes.length > 0 ? [`${routes.slice(0, 5).map((route) => `${repoLabel(route.repo)} ${WORK_LABEL[route.work].toLowerCase()}`).join(', ')}${routes.length > 5 ? ` and ${routes.length - 5} more` : ''} will run on the account of all repositories.`] : []),
                `Threads already running on it are blocked${account?.isSystem ? ' until an admin adds an account again' : ', and you will need to start a new thread to continue'}. The secret is deleted and cannot be recovered.`,
            ].join(' ')}
            confirmLabel="Remove account"
            onConfirm={() => account && router.delete(destroy.url(account.id), { preserveScroll: true, onSuccess: onClose })}
        />
    );
}
