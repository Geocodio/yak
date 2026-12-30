import { router, usePage } from '@inertiajs/react';
import { ToastHost, toast } from '@geocodio/console-ui';
import { useEffect } from 'react';
import { refreshThreadList } from '@/lib/threadStar';
import type { SharedProps } from '@/types/shared';

/**
 * The toast stack, and the server's flash shown in it. The host is a child, so its effects run before this
 * component's: it listens before a flash that arrived with a full page load is raised, and that toast is not lost.
 */
export function Toasts({ className }: { className?: string }) {
    const { flash } = usePage<SharedProps>().props;
    useEffect(() => {
        if (flash.success) {
            const { undo } = flash;
            toast.success(flash.success, undo ? { action: { label: 'Undo', onClick: () => router.post(undo, {}, { preserveScroll: true, onSuccess: refreshThreadList }) } } : flash.link ? { action: { label: flash.link.label, onClick: () => router.visit(flash.link!.href) } } : undefined);
        }
        if (flash.error) {
            toast.error(flash.error);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [flash.id]);

    return <ToastHost className={className} />;
}
