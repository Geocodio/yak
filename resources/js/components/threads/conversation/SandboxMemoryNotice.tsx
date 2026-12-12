import type { ThreadSandboxMemory } from '@/types/threads';

/** A notice that the sandbox ran short of memory: what Yak did, and the processes that held the memory. */
export function SandboxMemoryNotice({ notice }: { notice: ThreadSandboxMemory }) {
    return (
        <section className="rounded-card bg-warn-soft p-4" aria-label={notice.title} data-testid="sandbox-memory-notice" data-kind={notice.kind}>
            <h3 className="flex items-center gap-2 text-[13px] font-medium text-body">
                <span className="size-2 shrink-0 rounded-full bg-warn" aria-hidden />
                {notice.title}
            </h3>
            <p className="mt-1 text-[13px] text-muted">{notice.body}</p>
            {notice.processes.length > 0 && (
                <table className="mt-3 w-full max-w-sm text-left text-[12px]" data-testid="sandbox-memory-processes">
                    <thead className="text-muted">
                        <tr>
                            <th className="py-1 pr-4 font-medium">Process</th>
                            <th className="py-1 pr-4 font-medium">Count</th>
                            <th className="py-1 font-medium">Memory</th>
                        </tr>
                    </thead>
                    <tbody className="font-mono">
                        {notice.processes.map((process) => (
                            <tr key={process.command}>
                                <td className="py-0.5 pr-4">{process.command}</td>
                                <td className="py-0.5 pr-4">{process.count}</td>
                                <td className="py-0.5">{process.memory}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            <p className="mt-3 text-[12.5px] text-muted">{notice.footer}</p>
        </section>
    );
}
