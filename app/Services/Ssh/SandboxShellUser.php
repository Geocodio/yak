<?php

namespace App\Services\Ssh;

/**
 * The second Unix user that people's shells run as (`yak ssh`, scp, the web terminal). It has no sudo and no docker
 * group, and it cannot read the folder where the agent keeps its GitHub sign-ins, so a teammate's shell never sees a
 * token the agent holds. It reaches the code through POSIX ACLs that give `dev` and `yak` read and write on every
 * workspace folder, with default entries so a file either one creates stays writable by the other. Docker stays
 * agent-only: the docker group is root-equivalent, so `dev` is never in it.
 */
class SandboxShellUser
{
    public const NAME = 'dev';

    public const UID = 1002;

    /** What a login as the old shell user `yak` prints before it is refused. No double quotes: it sits inside `command="..."`. */
    public const OLD_USER_MESSAGE = 'Yak shells now run as the user dev. Use User dev in your SSH config, or update the yak CLI.';

    /** Folders the agent works in, by path inside the sandbox. */
    public const WORKSPACE_FOLDERS = ['/workspace', '/home/yak/extras', '/home/yak/research', '/home/yak/attachments'];

    /**
     * Writes authorized_keys for `dev` from stdin (`restrict,pty <key>` lines) and a copy for `yak` that refuses with
     * a message, so a client that still says `User yak` fails closed. Runs as root through sudo, and makes the whole
     * sandbox ready for the user each time, which costs nothing once it is. It fails, and so refuses the shell, when
     * the sandbox cannot be made ready.
     *
     * @return list<string>
     */
    public static function syncCommand(string $gitName, string $gitEmail): array
    {
        return ['sh', '-c', 'script="$(printf %s ' . escapeshellarg(base64_encode(self::syncScript($gitName, $gitEmail))) . ' | base64 -d)" && sudo -n sh -c "$script"'];
    }

    public static function syncScript(string $gitName, string $gitEmail): string
    {
        $folders = implode(' ', self::WORKSPACE_FOLDERS);
        $name = escapeshellarg($gitName);
        $email = escapeshellarg($gitEmail);
        $refusal = 'restrict,command="echo ' . self::OLD_USER_MESSAGE . ' >\\&2; exit 1" ';

        return <<<SH
set -e
user=dev
home=/home/dev
command -v setfacl >/dev/null 2>&1 || DEBIAN_FRONTEND=noninteractive apt-get install -y -qq acl >/dev/null 2>&1
command -v setfacl >/dev/null
id "\$user" >/dev/null 2>&1 || useradd -m -u 1002 -s /bin/bash "\$user"
passwd -l "\$user" >/dev/null 2>&1 || true
for group in sudo adm docker; do gpasswd -d "\$user" "\$group" >/dev/null 2>&1 || true; done
# The agent's sign-ins and settings stay owner-only; \$HOME/.gitconfig can hold a git token.
chmod o-w /home/yak
setfacl -m u:dev:--x /home/yak
for entry in /home/yak/.config /home/yak/.ssh /home/yak/.claude; do [ ! -d "\$entry" ] || chmod 700 "\$entry"; done
[ ! -d /home/yak/.config/yak ] || chmod 700 /home/yak/.config/yak
[ ! -e /home/yak/.gitconfig ] || chmod 600 /home/yak/.gitconfig
# Tools read these from yak's .bashrc; a login as dev gets them from here.
printf '%s\\n' 'export AGENT_BROWSER_ENGINE=playwright' 'export PLAYWRIGHT_BROWSERS_PATH=/home/yak/.cache/ms-playwright' > /etc/profile.d/yak-tools.sh
# Shells people opened as yak before dev existed end once, so none of them keeps sudo or the sign-ins.
if [ ! -e /etc/yak/dev-user-ready ]; then
    pkill -HUP -f '^sshd(-session)?: yak(@| \[)' || true
    mkdir -p /etc/yak
    touch /etc/yak/dev-user-ready
fi
for folder in $folders; do
    [ -d "\$folder" ] || continue
    if ! getfacl -p "\$folder" | grep -q '^default:user:dev:'; then
        setfacl -R -m u:dev:rwX,u:yak:rwX "\$folder"
        setfacl -R -d -m u:dev:rwX,u:yak:rwX "\$folder"
    fi
    # A file made with an explicit mode (scp, an editor) gets a mask without write; chmod g+w widens the mask again.
    find "\$folder" -xdev \( -name node_modules -o -name .git \) -prune -o ! -perm -g+w \( -type f -o -type d \) -exec chmod g+w {} + 2>/dev/null || true
done
if ! sudo -u dev -H git config --global --get-all safe.directory >/dev/null 2>&1; then
    sudo -u dev -H git config --global --add safe.directory '*'
    sudo -u dev -H git config --global user.name $name
    sudo -u dev -H git config --global user.email $email
fi
umask 077
install -d -o dev -g dev -m 700 /home/dev/.ssh
cat > /home/dev/.ssh/authorized_keys.new
chown dev:dev /home/dev/.ssh/authorized_keys.new
mv -f /home/dev/.ssh/authorized_keys.new /home/dev/.ssh/authorized_keys
install -d -o yak -g yak -m 700 /home/yak/.ssh
sed 's/^restrict,pty /{$refusal}/' /home/dev/.ssh/authorized_keys > /home/yak/.ssh/authorized_keys.new
chown yak:yak /home/yak/.ssh/authorized_keys.new
mv -f /home/yak/.ssh/authorized_keys.new /home/yak/.ssh/authorized_keys

SH;
    }
}
