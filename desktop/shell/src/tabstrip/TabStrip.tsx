import { useEffect, useRef, useState } from 'react';
import { shortTitle } from '../main/shortTitle';
import type { NavState, StripState } from '../main/shell';
import type { TabStripBridge } from '../preload/tabstrip';

declare global {
    interface Window {
        tabStrip: TabStripBridge;
    }
}

/** What a tab says: its page's title, or its path while the page has none. */
function tabLabel(title: string, url: string): string {
    const stripped = shortTitle(title);
    if (stripped !== '') return stripped;
    try {
        return new URL(url).pathname;
    } catch {
        return title;
    }
}

const DOT_LABEL = { working: 'Working', needsYou: 'Needs you', failed: 'Failed' } as const;

function Chevron({ direction }: { direction: 'left' | 'right' }) {
    return (
        <svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round">
            {direction === 'left' ? <path d="M10 3.5 5.5 8 10 12.5" /> : <path d="m6 3.5 4.5 4.5L6 12.5" />}
        </svg>
    );
}

export function TabStrip() {
    const [state, setState] = useState<StripState>({ tabs: [], activeId: null, installations: [], activeInstallationId: null });
    const [nav, setNav] = useState<NavState>({ canGoBack: false, canGoForward: false });
    const dragFrom = useRef<number | null>(null);

    useEffect(() => window.tabStrip.onState(setState), []);
    useEffect(() => window.tabStrip.onNav(setNav), []);

    return (
        <div className="strip">
            {/* Fixed-width block that leaves room for the traffic lights, so the first tab starts to the right of them. */}
            <div className="nav">
                <button className="navbtn" aria-label="Back" disabled={!nav.canGoBack} onClick={() => window.tabStrip.back()}>
                    <Chevron direction="left" />
                </button>
                <button className="navbtn" aria-label="Forward" disabled={!nav.canGoForward} onClick={() => window.tabStrip.forward()}>
                    <Chevron direction="right" />
                </button>
            </div>
            {state.installations.length > 1 && (
                <div className="installations" role="tablist" aria-label="Installations">
                    {state.installations.map((installation) => (
                        <button
                            key={installation.id}
                            role="tab"
                            aria-selected={installation.id === state.activeInstallationId}
                            className={`installation${installation.id === state.activeInstallationId ? ' active' : ''} ${installation.state}`}
                            title={installation.name}
                            onClick={() => window.tabStrip.switchInstallation(installation.id)}
                        >
                            {installation.letter}
                        </button>
                    ))}
                </div>
            )}
            {state.tabs.map((tab, index) => (
                <div
                    key={tab.id}
                    className={`tab${tab.id === state.activeId ? ' active' : ''}${tab.isAsleep ? ' asleep' : ''}`}
                    title={tab.isAsleep ? `${tab.title}\nAsleep to save memory. Click to open it again.` : tab.title}
                    draggable
                    onDragStart={() => (dragFrom.current = index)}
                    onDragOver={(e) => e.preventDefault()}
                    onDrop={() => {
                        if (dragFrom.current !== null && dragFrom.current !== index) {
                            window.tabStrip.reorder(dragFrom.current, index);
                        }
                        dragFrom.current = null;
                    }}
                    onMouseDown={(e) => {
                        // Middle-click closes, like a browser -- but never the last tab.
                        if (e.button === 1 && state.tabs.length > 1) window.tabStrip.closeTab(tab.id);
                    }}
                    onClick={() => window.tabStrip.activate(tab.id)}
                >
                    {tab.status !== 'none' && <span className={`dot ${tab.status}`} role="img" aria-label={DOT_LABEL[tab.status]} />}
                    <span className="title">
                        {tabLabel(tab.title, tab.url)}
                        {tab.isAsleep && <span className="visuallyHidden">, asleep</span>}
                    </span>
                    {state.tabs.length > 1 && (
                        <button
                            className="close"
                            aria-label="Close tab"
                            onClick={(e) => {
                                e.stopPropagation();
                                window.tabStrip.closeTab(tab.id);
                            }}
                        >
                            ×
                        </button>
                    )}
                </div>
            ))}
            <button className="new" aria-label="New tab" onClick={() => window.tabStrip.newTab()}>
                +
            </button>
        </div>
    );
}
