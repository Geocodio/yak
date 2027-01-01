/**
 * What a file does, from its path and its name only, so that it works for any language.
 *
 * shortcut: every repository has the same groups; let a repository name its own when somebody asks for it.
 */
export type FileGroup = 'code' | 'screens' | 'database' | 'tests' | 'docs' | 'settings';

/** The groups in the order a reviewer reads them. */
export const FILE_GROUPS: { key: FileGroup; label: string }[] = [
    { key: 'code', label: 'App code' },
    { key: 'screens', label: 'Screens and text' },
    { key: 'database', label: 'Database' },
    { key: 'tests', label: 'Tests' },
    { key: 'docs', label: 'Docs and examples' },
    { key: 'settings', label: 'Settings and build' },
];

/** The first rule that fits wins: a test of a screen is a test. */
const RULES: [FileGroup, RegExp][] = [
    ['tests', /(^|\/)(tests?|__tests__|specs?|e2e|cypress|fixtures|__snapshots__|\w+(UI)?Tests)\/|[._-](test|spec)s?\.\w+$|(Tests?|Spec)\.(php|swift|java|kt|cs|scala|m)$|(^|\/)test_[^/]+\.py$|_test\.(go|py|rb|dart|c|cpp|exs)$|\.snap$/],
    ['database', /(^|\/)(migrations?|migrate|seed(er)?s|prisma|schema)\/|\.(sql|prisma|xcdatamodel|dbml)(\/|$)|(^|\/)schema\.rb$/],
    ['docs', /(^|\/)(docs?|documentation|examples?|changelog)\/|\.(md|mdx|rst|adoc|txt)$|(^|\/)(readme|license|changelog|contributing)(\.\w+)?$/i],
    ['settings', /(^|\/)(\.github|\.circleci|\.vscode|config|docker|deploy|infra|terraform|\w+\.xcodeproj|\w+\.xcworkspace)\/|(^|\/)(Dockerfile|Makefile|CMakeLists\.txt|Podfile|Package\.swift|Gemfile|Procfile|\.[^/]+)$|\.(lock|toml|ini|cfg|neon|gradle|kts|plist|entitlements|xcconfig|tf|ya?ml)$|(^|\/)(package(-lock)?|composer|tsconfig[^/]*|platformio|library|deno|vercel)\.json$|\.config\.\w+$/],
    ['screens', /\.(tsx|jsx|vue|svelte|astro|css|s[ac]ss|less|html?|blade\.php|twig|erb|haml|hbs|storyboard|xib|strings|xcstrings|stringsdict|svg|png|jpe?g|gif|webp|avif|ico|ttf|otf|woff2?|mp4|pot?)$|\.xcassets\/|(^|\/)(lang|locales?|i18n|translations?|[\w-]+\.lproj|views|screens|layouts?|templates)\//i],
];

export function groupOf(path: string): FileGroup {
    return RULES.find(([, pattern]) => pattern.test(path))?.[0] ?? 'code';
}

export type FolderNode<File> = { kind: 'folder'; name: string; path: string; children: TreeNode<File>[] };
export type TreeNode<File> = FolderNode<File> | { kind: 'file'; name: string; path: string; file: File };

/** Files under their folders. A folder that holds only one other folder is joined with it, so the tree stays flat. */
export function folderTree<File extends { path: string }>(files: File[]): TreeNode<File>[] {
    const root: FolderNode<File> = { kind: 'folder', name: '', path: '', children: [] };
    const folders = new Map<string, FolderNode<File>>([['', root]]);

    const folderAt = (path: string): FolderNode<File> => {
        const known = folders.get(path);

        if (known !== undefined) {
            return known;
        }

        const cut = path.lastIndexOf('/');
        const folder: FolderNode<File> = { kind: 'folder', name: path.slice(cut + 1), path, children: [] };
        folders.set(path, folder);
        folderAt(path.slice(0, Math.max(0, cut))).children.push(folder);

        return folder;
    };

    for (const file of files) {
        const cut = file.path.lastIndexOf('/');
        folderAt(file.path.slice(0, Math.max(0, cut))).children.push({ kind: 'file', name: file.path.slice(cut + 1), path: file.path, file });
    }

    const tidy = (nodes: TreeNode<File>[]): TreeNode<File>[] =>
        nodes
            .map((node) => {
                let joined = node;

                while (joined.kind === 'folder' && joined.children.length === 1 && joined.children[0].kind === 'folder') {
                    joined = { ...joined.children[0], name: `${joined.name}/${joined.children[0].name}` };
                }

                return joined.kind === 'folder' ? { ...joined, children: tidy(joined.children) } : joined;
            })
            .sort((first, second) => (first.kind === second.kind ? (first.name < second.name ? -1 : 1) : first.kind === 'folder' ? -1 : 1));

    return tidy(root.children);
}

/** The files of a tree from top to bottom. */
export const filesOf = <File>(nodes: TreeNode<File>[]): File[] => nodes.flatMap((node) => (node.kind === 'file' ? [node.file] : filesOf(node.children)));

export type FileSection<File> = { key: string; label: string | null; nodes: TreeNode<File>[]; files: File[] };

/** The files as the page lists them, in the tree and in the diffs: by what they do, or as one tree of folders. */
export function sectionsOf<File extends { path: string }>(files: File[], groupBy: 'purpose' | 'folder'): FileSection<File>[] {
    const section = (key: string, label: string | null, ofSection: File[]): FileSection<File> => {
        const nodes = folderTree(ofSection);

        return { key, label, nodes, files: filesOf(nodes) };
    };

    if (groupBy === 'folder') {
        return files.length === 0 ? [] : [section('all', null, files)];
    }

    return FILE_GROUPS.map(({ key, label }) => section(key, label, files.filter(({ path }) => groupOf(path) === key))).filter(({ files: found }) => found.length > 0);
}
