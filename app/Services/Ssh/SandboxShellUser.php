<?php

namespace App\Services\Ssh;

use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * The second Unix user that people's shells run as (`yak ssh`, scp, the web terminal). It has no sudo and no docker
 * group (the docker group is root-equivalent, so Docker stays agent-only), and it cannot read the folder where the
 * agent keeps its GitHub sign-ins, so a teammate's shell never sees a token the agent holds. It reaches the code
 * through POSIX ACLs that give `dev` and `yak` read and write on every workspace folder, with default entries so a
 * file either one creates stays writable by the other.
 *
 * Root never writes inside a folder that `dev` or `yak` owns. The keys of people live in the root-owned
 * /etc/yak/ssh/keys, which an sshd drop-in names for `dev` only, and `yak` accepts no key at all.
 */
class SandboxShellUser
{
    /** The user people's shells log in as. */
    public const NAME = 'dev';

    public const OLD_USER_MESSAGE = 'Yak shells now run as the user dev. Use User dev in your SSH config, or update the yak CLI.';

    public const MARKER = '/etc/yak/shell-user-ready';

    public const KEYS_FILE = '/etc/yak/ssh/keys';

    /** The exit code of the key write when the sandbox has not been prepared yet. */
    public const NOT_READY = 40;

    /** Seconds a shell open trusts that the sandbox was prepared, before it asks the sandbox again. */
    public const READY_SECONDS = 3600;

    private const LOCK = '/run/yak-shell-user.lock';

    /**
     * Folders the agent works in, by path inside the sandbox.
     *
     * @return list<string>
     */
    public static function workspaceFolders(): array
    {
        return [rtrim((string) config('yak.sandbox.workspace_path', '/workspace'), '/'), '/home/yak/extras', '/home/yak/research', '/home/yak/attachments'];
    }

    /** The cache key that says the sandbox of this thread was prepared. A shell that finds it stale is refused and clears it. */
    public static function readyCacheKey(Thread $thread): string
    {
        return 'shell-user-ready:' . $thread->id;
    }

    /**
     * Runs the one-time setup when the marker is missing. Throws when it fails, so a caller that is about to hand
     * something to a shell treats the sandbox as unsafe.
     */
    public static function ensureReady(SandboxManager $sandboxes, Thread $thread): void
    {
        if ($sandboxes->exec($thread, ['test', '-e', self::MARKER])->successful()) {
            Cache::put(self::readyCacheKey($thread), true, self::READY_SECONDS);

            return;
        }

        self::run($sandboxes, $thread, self::prepareScript((string) config('yak.git_user_name', 'Yak'), (string) config('yak.git_user_email', 'yak@noreply.github.com')), 900);
        Cache::put(self::readyCacheKey($thread), true, self::READY_SECONDS);
    }

    /** Opens the ACLs of new workspace folders and widens the mask of files made with an explicit mode. */
    public static function heal(SandboxManager $sandboxes, Thread $thread): void
    {
        self::run($sandboxes, $thread, self::healScript(), 600);
    }

    /**
     * Replaces the keys of people. A temporary file in the root-owned folder is renamed into place, so an open never
     * sees half a file and two writes never collide. Fails with {@see NOT_READY} when the setup has not run.
     *
     * @return list<string>
     */
    public static function keysCommand(): array
    {
        return self::asRoot(self::keysScript());
    }

    public static function keysScript(): string
    {
        $marker = self::MARKER;
        $keys = self::KEYS_FILE;

        return <<<SH
[ -e {$marker} ] || exit 40
set -e
umask 022
tmp=\$(mktemp /etc/yak/ssh/keys.XXXXXX)
trap 'rm -f "\$tmp"' EXIT
cat > "\$tmp"
chmod 644 "\$tmp"
mv -f "\$tmp" {$keys}

SH;
    }

    /** The sshd drop-in: `dev` takes the root-owned key file, `yak` takes no key and is refused with a message. */
    public static function sshdConfig(): string
    {
        return implode("\n", [
            'Match User dev',
            '    AuthorizedKeysFile ' . self::KEYS_FILE,
            'Match User yak',
            '    AuthorizedKeysFile none',
            '    PermitTTY no',
            '    DisableForwarding yes',
            '    ForceCommand echo ' . self::OLD_USER_MESSAGE . ' >&2; exit 1',
            '',
        ]);
    }

    public static function prepareScript(string $gitName, string $gitEmail): string
    {
        $name = escapeshellarg($gitName);
        $email = escapeshellarg($gitEmail);
        $config = escapeshellarg(self::sshdConfig());
        $marker = self::MARKER;
        $keys = self::KEYS_FILE;
        $lock = self::LOCK;
        $acl = self::aclPass();
        $ownerOnly = escapeshellarg(self::ownerOnlyScript());

        return <<<SH
set -e
cd /
exec 9> {$lock}
flock 9
[ ! -e {$marker} ] || exit 0
if ! command -v setfacl >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq acl </dev/null >&2 || { apt-get update -qq </dev/null >&2 && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq acl </dev/null >&2; }
fi
command -v setfacl >/dev/null
id dev >/dev/null 2>&1 || useradd -m -u 1002 -s /bin/bash dev
passwd -l dev >/dev/null 2>&1 || true
for group in sudo adm docker; do gpasswd -d dev "\$group" >/dev/null 2>&1 || true; done
# Lock out the old shell user first: no key opens a login as yak, then the logins that are open end.
install -d -o root -g root -m 755 /etc/yak /etc/yak/ssh
[ -e {$keys} ] || install -m 644 -o root -g root /dev/null {$keys}
conf=/etc/ssh/sshd_config.d/20-yak-shells.conf
tmp=\$(mktemp /etc/ssh/sshd_config.d/.yak-shells.XXXXXX)
printf '%s' {$config} > "\$tmp"
chmod 644 "\$tmp"
if ! cmp -s "\$tmp" "\$conf"; then
    mv -f "\$tmp" "\$conf"
    sshd -t || { rm -f "\$conf"; exit 1; }
else
    rm -f "\$tmp"
fi
# A running sshd keeps the configuration it started with, so it is reloaded on every run until the marker exists, never only when the file changed.
# A socket-activated sshd that is not running yet reads the file when it starts, and the reload is then a no-op.
systemctl try-reload-or-restart ssh || systemctl try-reload-or-restart sshd
# Everything below that touches a folder a user owns runs as that user, so a link planted there cannot send root elsewhere.
setpriv --reuid=yak --regid=yak --init-groups rm -f /home/yak/.ssh/authorized_keys /home/yak/.ssh/authorized_keys2 || true
setpriv --reuid=dev --regid=dev --init-groups rm -f /home/dev/.ssh/authorized_keys /home/dev/.ssh/authorized_keys2 || true
pkill -HUP -f '^sshd(-session)?: yak(@| \\[)' || true
# The agent's sign-ins and settings stay owner-only; the home folder is only walked through.
setpriv --reuid=yak --regid=yak --init-groups sh -c {$ownerOnly}
for entry in /home/yak/.config /home/yak/.config/yak /home/yak/.ssh; do
    if [ -e "\$entry" ] && { [ -L "\$entry" ] || [ "\$(stat -c %a "\$entry")" != 700 ]; }; then echo "\$entry is not owner-only" >&2; exit 1; fi
done
if [ -e /home/yak/.gitconfig ] && { [ -L /home/yak/.gitconfig ] || [ "\$(stat -c %a /home/yak/.gitconfig)" != 600 ]; }; then echo "/home/yak/.gitconfig is not owner-only" >&2; exit 1; fi
# Tools read these from yak's .bashrc; a login as dev gets them from here.
printf '%s\\n' 'export AGENT_BROWSER_ENGINE=playwright' 'export PLAYWRIGHT_BROWSERS_PATH=/home/yak/.cache/ms-playwright' > /etc/profile.d/yak-tools.sh
if ! sudo -u dev -H git config --global --get-all safe.directory >/dev/null 2>&1; then
    sudo -u dev -H git config --global --add safe.directory '*'
    sudo -u dev -H git config --global user.name {$name}
    sudo -u dev -H git config --global user.email {$email}
fi
{$acl}
touch {$marker}

SH;
    }

    public static function healScript(): string
    {
        $lock = self::LOCK;
        $acl = self::aclPass();

        return <<<SH
set -e
cd /
exec 9> {$lock}
flock 9
{$acl}

SH;
    }

    /** The steps that make the agent's sign-ins owner-only; they run as yak. */
    private static function ownerOnlyScript(): string
    {
        return <<<'SH'
set -e
chmod o-w /home/yak
setfacl -m u:dev:--x /home/yak
for entry in /home/yak/.config /home/yak/.ssh /home/yak/.claude /home/yak/.claude-*; do [ ! -d "$entry" ] || chmod 700 "$entry"; done
[ ! -d /home/yak/.config/yak ] || chmod 700 /home/yak/.config/yak
[ ! -e /home/yak/.gitconfig ] || chmod 600 /home/yak/.gitconfig
SH;
    }

    /**
     * Gives dev and yak access to the workspace folders, once per boot, then only to what changed since the last pass
     * (`find -cnewer` on a stamp), so a turn end never rewrites a whole node_modules. New files inherit the default ACL.
     *
     * The pass runs once as yak and once as dev, each on the entries that user owns, so a link someone planted cannot
     * send a root-owned process to another file. ACL entries are added with -n, so a file or folder with no group access
     * (mode 0600 or 0700) stays owner-only. A file made with an explicit mode that still has group read gets group write
     * again, which widens its mask. The first pass in the prepare script runs before the marker exists, when no dev shell can exist yet.
     */
    private static function aclPass(): string
    {
        $folders = implode(' ', array_map('escapeshellarg', self::workspaceFolders()));
        $inner = escapeshellarg(<<<'SH'
owner=$1; stamp=$2; shift 2
for folder; do
    [ -d "$folder" ] || continue
    if [ -z "$stamp" ]; then
        find "$folder" -xdev -user "$owner" -type f -exec setfacl -n -m u:dev:rwX,u:yak:rwX {} + 2>/dev/null || true
        find "$folder" -xdev -user "$owner" -type d -exec setfacl -n -m u:dev:rwX,u:yak:rwX,d:u:dev:rwX,d:u:yak:rwX {} + 2>/dev/null || true
        find "$folder" -xdev -name .git -prune -o -user "$owner" -perm -g+r ! -perm -g+w \( -type f -o -type d \) -exec chmod g+rwX {} + 2>/dev/null || true
    else
        find "$folder" -xdev -name .git -prune -o -user "$owner" -cnewer "$stamp" -perm -g+r ! -perm -g+w \( -type f -o -type d \) -exec chmod g+rwX {} + 2>/dev/null || true
    fi
done
SH);

        return <<<SH
stamp=/run/yak-acl-heal-stamp
fresh=\$(mktemp /run/.yak-acl-heal.XXXXXX)
chmod 644 "\$fresh"
previous=
[ ! -e "\$stamp" ] || previous="\$stamp"
for owner in yak dev; do
    setpriv --reuid="\$owner" --regid="\$owner" --init-groups sh -c {$inner} sh "\$owner" "\$previous" {$folders}
done
mv -f "\$fresh" "\$stamp"
SH;
    }

    /**
     * @return list<string>
     */
    private static function asRoot(string $script): array
    {
        return ['sh', '-c', 'script="$(printf %s ' . escapeshellarg(base64_encode($script)) . ' | base64 -d)" && sudo -n sh -c "$script"'];
    }

    private static function run(SandboxManager $sandboxes, Thread $thread, string $script, int $timeout): void
    {
        $result = $sandboxes->exec($thread, self::asRoot($script), timeout: $timeout);

        if ($result->failed()) {
            throw new RuntimeException('Preparing the sandbox for shells failed: ' . trim($result->errorOutput()));
        }
    }
}
