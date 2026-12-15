import { Menu } from '@geocodio/console-ui';
import { MoreHorizontal } from 'lucide-react';

type Props = {
    isBodyReady: boolean;
    canCopyAsCurl: boolean;
    canDelete: boolean;
    onCopy: () => void;
    onDownload: () => void;
    onCopyAsCurl: () => void;
    onDelete: () => void;
};

/** The actions on the shown response and its request. */
export function ResponseMenu({ isBodyReady, canCopyAsCurl, canDelete, onCopy, onDownload, onCopyAsCurl, onDelete }: Props) {
    return (
        <Menu
            trigger={<MoreHorizontal size={14} aria-hidden />}
            aria-label="Response actions"
            align="end"
            className="h-6 w-6 justify-center rounded-control border border-hair px-0"
            data-testid="api-response-menu"
            items={[
                { key: 'copy', label: 'Copy response', disabled: !isBodyReady, onSelect: onCopy },
                { key: 'download', label: 'Download', disabled: !isBodyReady, onSelect: onDownload },
                { key: 'curl', label: 'Copy as curl', disabled: !canCopyAsCurl, onSelect: onCopyAsCurl },
                { key: 'delete', label: 'Delete request', danger: true, dividerAbove: true, disabled: !canDelete, onSelect: onDelete },
            ]}
        />
    );
}
