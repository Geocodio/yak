import { useEffect, useRef, useState } from 'react';
import type { NavState, StripState } from '../main/shell';
import type { TabStripBridge } from '../preload/tabstrip';

declare global {
    interface Window {
        tabStrip: TabStripBridge;
    }
}

/** Strip the " - Yak" suffix pages put on their titles. */
function shortTitle(title: string, url: string): string {
    const stripped = title.replace(/\s*[-\u2013\u2014]\s*Yak$/, '').trim();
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
            {/* Fixed-width block so the first tab lands flush with the app's
                conversation list (sidebar is w-56 = 224px; traffic lights 84px). */}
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
                    className={`tab${tab.id === state.activeId ? ' active' : ''}`}
                    title={tab.title}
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
                    <span className="title">{shortTitle(tab.title, tab.url)}</span>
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
