# Datasets

A dataset is large data that your tests or your app need, such as a test database or a search index. Yak downloads it, keeps it current, and gives every thread and preview of the repository its own copy. A copy shares the disk space of the original, so ten threads do not need ten times the space.

Use a dataset when the data is too large for the repository and too slow to download in every sandbox. For small fixtures, commit the files or download them in `.yak/setup.sh`.

![The Dataset section of a repository that waits for approval, with the logins and the disk space it asks for](screenshot-dataset.png)

## How it works

1. The repository names the data and a download command in `.yak/config.yml`.
2. An admin of Yak approves it once, with the logins and the disk space it asks for.
3. Yak runs the command in a sandbox of its own and keeps the result.
4. Each thread and preview starts with its own copy at the folder you chose.
5. Yak runs the command again every 24 hours, or as often as you set. New data replaces the old only after the command ended well.

What gets a copy:

| Sandbox | Data |
|---|---|
| Threads and sub-threads | Yes, the dataset of the thread's primary repository |
| Previews | Yes |
| Other repositories in a [multi-repo thread](multi-repo.md) | No |
| PR reviews and repository setup | No |
| Anything in a [public repository](#public-repositories) | No |

A sandbox can change its own copy. Those changes reach no other sandbox, and they are gone when the sandbox gets newer data.

A missing or failed dataset never stops a sandbox from starting. The sandbox then starts without the data, or with the data it had.

## Set up a dataset

You need write access to the repository, and an admin of Yak for the approval.

1. **Write the download command.** Add a script such as `.yak/data.sh` that fills the folder `$YAK_DATA_DIR`. Start from the [example](#an-example-command).
2. **Make it executable.** Run `git update-index --add --chmod=+x .yak/data.sh`.
3. **Declare the dataset** in `.yak/config.yml`:

   ```yaml
   version: 1
   data:
     name: test database
     mount_path: /data/database
     command: .yak/data.sh
     secrets: [DATABASE_TOKEN]
     size_gb: 50
   ```

4. **Merge both files.** Yak reads the default branch only, so a branch cannot change what runs or which logins it gets.
5. **Save the logins.** An admin adds a value for each name in `secrets` under **Settings > Dataset logins**. Skip this when the download needs no login.
6. **Approve it.** An admin opens the repository's settings, then **Dataset**, checks the request and chooses **Approve and download**.
7. **Wait for the first download.** The section shows how long it runs and how much is in the folder. When it says **Up to date**, start a new thread.
8. **Check it.** Ask Yak in the thread to list the files in `/data/database`.

Then point your tests or your app at the folder, for example with an environment variable in the test setup. Tell Yak about it in `AGENTS.md`, so it knows that the data is there and what it is for.

### The settings

| Key | What to choose |
|---|---|
| `name` | A name for people. Required. |
| `mount_path` | The folder in the sandbox, inside `/workspace`, `/data`, `/mnt` or `/srv`. Required. Choose a folder that the repository does not track, such as `/data/database`. A folder that covers tracked files makes them show as deleted in the diff. |
| `command` | The download command. It runs from a checkout of the default branch. |
| `secrets` | Up to 10 login names that the command needs. |
| `size_gb` | The most disk space the data may use. Without it there is no limit. Leave room for a second copy of your largest file, because a safe script downloads the new one next to the old one. |
| `check_every_hours` | How often Yak runs the command, from 1 to 168. Default 24. |

[Repository config](repo-config.md#configyml) has the exact rules for each key. The [S3 form](#read-from-an-s3-store) uses `prefix` and `version_key` in place of `command`.

## The download command

Yak runs the command in a copy of the repository's sandbox, so it has the tools that [setup](repositories.md#the-setup-task) installed. The command gets:

- `YAK_DATA_DIR`: the folder to fill. It still holds the data of the last run.
- Each login in `secrets`, as an environment variable with that name.
- `YAK_DATA_VERSIONS`: empty for now. It is kept for a later feature, together with the `version_file` key.

### An example command

This script downloads one file and does nothing when the file did not change. It expects a small checksum file next to the data, as `sha256sum test.sqlite > test.sqlite.sha256` makes it.

```bash
#!/usr/bin/env bash
set -euo pipefail

source_url=${SOURCE_URL:-https://downloads.example.com/database}
file=test.sqlite

# curl reads the token from its input, so the token is not in the process list.
download() {
  printf 'header = "Authorization: Bearer %s"\n' "$DATABASE_TOKEN" |
    curl --config - --fail --silent --show-error --retry 3 "$source_url/$1" --output "$2"
}

cd "$YAK_DATA_DIR"

# A run that was cut off can leave half a file.
rm -f -- *.partial

download "$file.sha256" checksum.partial

if [ -f "$file" ] && cmp -s checksum.partial "$file.sha256"; then
  rm checksum.partial
  echo "Nothing changed."
  exit 0
fi

download "$file" "$file.partial"
echo "$(cut -d ' ' -f 1 checksum.partial)  $file.partial" | sha256sum --check --quiet

# The checksum goes last: if the run stops before it, the next run downloads again.
mv "$file.partial" "$file"
mv checksum.partial "$file.sha256"
echo "Downloaded a new $file."
```

### Rules for the command

- **End with 0 only when the data is complete.** Any other exit code counts as a failure, and sandboxes keep the data they have.
- **Expect to be stopped at any moment.** Download to a temporary name, check the file, then rename it. The next run starts in the same folder.
- **Do not trust the size of a file.** A half file can have its full size. Compare a checksum or the modification time.
- **Finish fast when nothing changed,** and leave unchanged files alone. Yak compares the path, size and time of every file. A file that you write again counts as new data, also with the same content.
- **Remove files that are no longer wanted.** Yak keeps what is in the folder.
- **Stop every process that you start.**
- **Print a short last line that says what went wrong.** Admins see it in the message about a failed download.

### Try it on your computer

Run the command twice against an empty folder. The first run must fill it, and the second must finish fast and change nothing:

```bash
mkdir -p /tmp/data
export YAK_DATA_DIR=/tmp/data DATABASE_TOKEN=...
.yak/data.sh && .yak/data.sh
```

## Approve a dataset

Only an admin of Yak who can open the repository can approve its dataset. The repository list and the settings menu show a badge when one waits. The **Dataset** section shows everything that the repository asks for.

Check these before you approve:

- **The logins.** Every repository can ask for every saved login, and your approval is the only check. Approve a name only when this repository should have it. After that, everyone who can merge to the default branch can change the command that uses it.
- **The access of each login.** Use one that only reads, and only this data.
- **The data itself.** Everyone who can start a thread in the repository can read it, and so can Claude. Do not approve real customer data that they should not see.
- **The disk space.** It is taken from the disk that all sandboxes share. When that disk is 80% full (the default limit), Yak pauses all dataset updates.
- **The command.** Read the script on the default branch.

You approve exactly what the page shows. When the repository later asks for other logins or more space, updates wait until an admin approves again. A new value for a login, a smaller size or a changed script needs no new approval.

**Turn off** stops updates and a download that runs now. Sandboxes keep the data they have.

## Logins

Admins manage logins under **Settings > Dataset logins**. The page lists every saved login, who asks for it, and names that a repository asks for but nobody saved yet.

- **Add.** The name must match the one in `secrets`: capital letters, digits and underscores. The value is one line.
- **Replace.** Yak encrypts each value and never shows it again. Updates use the new value from the next download on.
- **Remove.** Repositories that ask for it get no new data until you add it again. They keep the data they have.

Only the download gets a login. Threads and previews never do. Yak replaces login values in the output of the command before it stores it.

When you replace a login because it leaked, turn the dataset off first. That stops a download that still uses the old value.

A login with the status **On the server** comes from an environment variable of the server. Choose **Move into Yak** to manage it here. See [Logins in the server's environment](operations.md#logins-in-the-servers-environment).

## What each status means

| Status | What it means | What to do |
|---|---|---|
| **Needs approval** | Nobody approved the dataset yet, or it asks for something new. | An admin checks the request and approves it. |
| **Missing login** | A login in `secrets` has no value, or Yak can no longer read it. For the S3 form: the server has no store set up. | An admin adds a value under **Settings > Dataset logins**, and the download starts within a minute. For the S3 form, an operator [sets up the store](operations.md#s3-form). |
| **Queued** | The first download starts within a minute. | Wait. |
| **Updating** | The command runs now. | Wait. Sandboxes use the data they have. |
| **Up to date** | The last run ended well. | Nothing. **Update now** runs the command at once. |
| **Failed** | The last run did not end well. | See [When a download fails](#when-a-download-fails). |
| **Paused** | The server has too little free disk space. | An admin frees space. Yak goes on by itself. |
| **Off** | An admin turned updates off. | An admin approves it again to turn it on. |
| **Blocked** | The repository is public and the data needs a login. | See [Public repositories](#public-repositories). |
| **Removed** | The `data` block is gone from the default branch. | Nothing. Sandboxes keep the last data. Put the block back to get updates again. |

## When a download fails

The **Dataset** section shows the reason and, for admins, the end of the output. Yak tries again after 10 minutes, then after an hour, then at the normal interval. **Retry now** tries at once.

| Reason | Usual cause |
|---|---|
| The command stopped with an error. | Read the output. Often a login that no longer works, a wrong address, or a script that is not executable (`Permission denied`). `No space left on device` means that the data needs a larger `size_gb`. |
| The command finished, but the folder is empty. | The script wrote to another folder than `$YAK_DATA_DIR`. |
| The command ran longer than 720 minutes. | The download is too slow or it hangs. An operator can raise the [limit](operations.md#limits-and-keep-rules). |
| The data sandbox could not be started. | A problem on the server. See [Troubleshooting](troubleshooting.md#datasets-are-not-attached). |

Yak tells admins by Slack and email when a first download fails, or when a dataset had no successful check for 7 days. It sends one message, and no second one until a download succeeds.

### The data is not in my sandbox

- **The sandbox runs since before the download.** Data changes only when a sandbox starts. Start a new thread, or wait until this one stopped and starts again.
- **The thread's primary repository is another one.** Only the primary repository brings its dataset.
- **The repository is public.** See the next section.
- **The first download did not end yet.** The **Dataset** section shows its status.

## Public repositories

Sandboxes of a public repository get no dataset, also when the data needs no login (see [Public repos](public-repos.md) for the other limits). Download public test data in `.yak/setup.sh` instead.

A public repository cannot get approval for a dataset with a login. When a private repository with such a dataset becomes public, Yak stops the updates, and each sandbox loses the data at its next start. Yak keeps the data itself. Make the repository private again to use it.

While Yak does not know yet whether a repository is public, it treats it as public. Yak asks GitHub every minute until it knows.

## Read from an S3 store

When your data is already in an S3-compatible store, you can leave out the script:

```yaml
version: 1
data:
  name: test database
  mount_path: /data/database
  prefix: datasets/database
  version_key: datasets/database/CURRENT
  size_gb: 50
```

`version_key` is a small object whose first line is the current version, such as `2026-12-01`. Yak then copies everything under `datasets/database/2026-12-01/`. To publish new data, upload the new folder first and change `CURRENT` last.

All repositories share one store, which an operator [sets up on the server](operations.md#s3-form). This form takes no `secrets`: the approval shows the S3 store with its folder in place of login names.

## Good to know

- One repository has one dataset, in one folder. A command can fill several subfolders.
- Every branch gets the same data.
- Deleting the repository from Yak deletes its data.
- Operators find the limits, the server commands and the cleanup rules in [Operations](operations.md#datasets).
