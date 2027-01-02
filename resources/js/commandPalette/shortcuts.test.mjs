import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import { createSequenceMatcher, isTypingTarget, keycapsFor, modifierShortcut, reviewModifierShortcut, SHORTCUTS } from './shortcuts.ts';

test('only keys that mean another thing on another page stand in the list twice', () => {
    const joined = Object.values(SHORTCUTS).map((shortcut) => shortcut.keys.join('+'));
    assert.deepEqual(joined.filter((keys, index) => joined.indexOf(keys) !== index), ['G+R', 'N']);
});

test('keys with two meanings do what the open page has', () => {
    const inThread = createSequenceMatcher(1000, (id) => ['openPullRequest', 'openReviews', 'addNote'].includes(id));
    const inReview = createSequenceMatcher(1000, (id) => ['openReviews', 'nextFile'].includes(id));
    assert.deepEqual([inThread('g', 0), inThread('r', 1), inThread('n', 2)], [null, 'openPullRequest', 'addNote']);
    assert.deepEqual([inReview('g', 0), inReview('r', 1), inReview('n', 2)], [null, 'openReviews', 'nextFile']);
});

test('reviewModifierShortcut', () => {
    const press = (key, code, held) => reviewModifierShortcut({ key, code, metaKey: false, ctrlKey: false, altKey: false, shiftKey: false, ...held });
    assert.equal(press('p', 'KeyP', { metaKey: true }), 'findChangedFile');
    assert.equal(press('b', 'KeyB', { ctrlKey: true }), 'toggleSplitDiff');
    assert.equal(press('´', 'KeyE', { altKey: true }), 'toggleUnchangedCode');
    assert.equal(press('Enter', 'Enter', { metaKey: true, shiftKey: true }), 'sendReview');
    assert.equal(press('Enter', 'Enter', { metaKey: true }), null);
    assert.equal(press('P', 'KeyP', { metaKey: true, shiftKey: true }), null);
    assert.equal(press('p', 'KeyP', {}), null);
});

test('a single key never equals the first key of a sequence', () => {
    const entries = Object.values(SHORTCUTS);
    const firstKeys = entries.filter((shortcut) => shortcut.keys.length > 1 && shortcut.keys[0] !== 'mod').map((shortcut) => shortcut.keys[0]);
    for (const shortcut of entries.filter((entry) => entry.keys.length === 1)) {
        assert.ok(!firstKeys.includes(shortcut.keys[0]), shortcut.keys[0]);
    }
});

test('sequence matcher', () => {
    const matcher = createSequenceMatcher(1000);
    assert.equal(matcher('[', 0), 'toggleSidebar');
    assert.equal(matcher('g', 0), null);
    assert.equal(matcher('p', 500), 'openPreview');
    assert.equal(matcher('g', 0), null);
    assert.equal(matcher('p', 2000), null);
    assert.equal(matcher('g', 0), null);
    assert.equal(matcher('x', 100), null);
    assert.equal(matcher('p', 200), null);
    assert.equal(matcher('?', 0), 'showShortcuts');
});

test('isTypingTarget', () => {
    for (const tagName of ['INPUT', 'TEXTAREA', 'SELECT']) {
        assert.equal(isTypingTarget({ tagName }), true);
    }
    assert.equal(isTypingTarget({ tagName: 'DIV', isContentEditable: true }), true);
    assert.equal(isTypingTarget({ tagName: 'BUTTON' }), false);
    assert.equal(isTypingTarget(null), false);
});

test('keycapsFor swaps mod per platform', () => {
    assert.deepEqual(keycapsFor('openPalette', true), ['⌘', 'K']);
    assert.deepEqual(keycapsFor('openPalette', false), ['Ctrl', 'K']);
    assert.deepEqual(keycapsFor('newThread', true), ['⌘', '⇧', 'O']);
    assert.deepEqual(keycapsFor('newThread', false), ['Ctrl', 'Shift', 'O']);
});

test('modifierShortcut', () => {
    const press = (key, held) => modifierShortcut({ key, metaKey: false, ctrlKey: false, altKey: false, shiftKey: false, ...held });
    assert.equal(press('k', { metaKey: true }), 'openPalette');
    assert.equal(press('j', { metaKey: true }), 'askYak');
    assert.equal(press('J', { metaKey: true, shiftKey: true }), null);
    assert.equal(press('O', { ctrlKey: true, shiftKey: true }), 'newThread');
    assert.equal(press('o', { metaKey: true, shiftKey: true }), 'newThread');
    assert.equal(press('o', { metaKey: true }), null);
    assert.equal(press('O', { shiftKey: true }), null);
    assert.equal(press('O', { ctrlKey: true, altKey: true, shiftKey: true }), null);
});

test('a second key that is itself a first key restarts the sequence', () => {
    const matcher = createSequenceMatcher(1000);
    assert.equal(matcher('g', 0), null);
    assert.equal(matcher('g', 100), null);
    assert.equal(matcher('p', 200), 'openPreview');
});

function sourceFiles(directory) {
    return readdirSync(directory).flatMap((name) => {
        const path = join(directory, name);

        return statSync(path).isDirectory() ? sourceFiles(path) : /\.(ts|tsx)$/.test(name) ? [path] : [];
    });
}

// `ShortcutListener` itself handles these two.
const BOUND_BY_LISTENER = ['openPalette', 'askYak'];

test('every other shortcut is bound by an action', () => {
    const sources = sourceFiles(fileURLToPath(new URL('..', import.meta.url))).filter((path) => !path.endsWith('commandPalette/shortcuts.ts')).map((path) => readFileSync(path, 'utf8'));
    for (const id of Object.keys(SHORTCUTS).filter((key) => !BOUND_BY_LISTENER.includes(key))) {
        assert.ok(
            sources.some((source) => new RegExp(`[sS]hortcut:\\s*['"]${id}['"]`).test(source)),
            `${id} has no action`,
        );
    }
});

/** Listeners that read keys no shortcut can carry: Escape to dismiss, the scroll keys a reader uses, the keys that move the focus, and keys inside a dialog, where shortcuts are off. */
const KEYDOWN_LISTENER_ALLOWLIST = [
    'ask/AskConversation.tsx',
    'commandPalette/ShortcutListener.tsx',
    'components/automations/board/Inspector.tsx',
    'components/settings/FontPicker.tsx',
    'components/shared/TranscriptOverlay.tsx',
    'components/shell/WhatsNewCard.tsx',
    'components/tasks/MediaLightbox.tsx',
    'components/threads/conversation/useStickToBottom.ts',
    'land/LandYak.tsx',
    'lib/pointerFocus.ts',
    'pages/Reviews/Show.tsx',
    'threads/dock/ConversationResizeHandle.tsx',
    'threads/dock/PanelFrameBridge.tsx',
    'threads/notes/NotesTray.tsx',
    'threads/output/useNoteModeKeys.ts',
    'threads/panels/changes/DiffViewer.tsx',
    'threads/panels/preview/VariantsView.tsx',
    'threads/panels/review/ReviewPanel.tsx',
];

test('no component binds a keydown listener of its own outside the allowlist', () => {
    const root = fileURLToPath(new URL('..', import.meta.url));
    const offenders = sourceFiles(root)
        .filter((path) => !/\.test\./.test(path))
        .filter((path) => /addEventListener\(\s*['"]keydown['"]/.test(readFileSync(path, 'utf8')))
        .map((path) => path.slice(root.length))
        .filter((path) => !KEYDOWN_LISTENER_ALLOWLIST.includes(path));
    assert.deepEqual(offenders, [], `${offenders.join(', ')} binds keydown directly. Add an entry to SHORTCUTS in commandPalette/shortcuts.ts and bind it through an action's shortcut instead.`);
});
