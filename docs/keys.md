# Keys and logins

Sometimes Claude needs a key to finish its work: an API key to try a call, a database password to check a query, a login for a tool. Claude can ask you for it, and you decide. A key you share works in that one thread and its sub-threads, and ends when the thread closes.

Never paste a key in the chat. Everyone who sees the thread can read it there, and it stays in the conversation.

## Share a key

When Claude needs a key, the thread asks one question, such as "Let this thread use Cloudflare?", and says what for. The thread also shows under "Needs you", and you get a push notification if those are on.

- **From 1Password.** Yak names the item that fits, and whether Claude can see the key. Press **Approve**.
- **Another item, field or website.** Open **Details**.
- **Paste a key.** Press **Paste a key instead** under Details, or use the box right away when you have no vault connected. It goes to Yak's encrypted store, not to the conversation.
- **Decline.** Claude goes on without the key and tells you what it could not do.

Only the person who asked for the work can answer. Your teammates see that the thread waits for you, but not the names in your vault. An automation, or other work that nobody asked for, cannot ask for a key.

### Several values from one item

One approval can bring everything that a tool needs. Give the fields of the item names that are close to the variables, and Yak finds them:

| Tool | Fields in the item | Can Claude see the key? |
| --- | --- | --- |
| Cloudflare CLI | the API token, `account id` | No |
| Laravel Cloud CLI | the API token | No |
| ElevenLabs API | the API key | No |
| AWS CLI | `secret access key`, `access key id` | Yes, it signs each request with the key |
| MySQL CLI | `password`, `server`, `username` | Yes, it does not use web requests |

Claude sees the values that come along, such as the account id. The card names each one. Beside a hidden key, Yak refuses one that can hold a secret, such as a password field or an address with a login. In a sub-thread in a public repo they are left out, unless you approved the key there. When Yak finds no value for one of them, the card says so, and you choose a field or approve without it.

## Hidden and visible keys

**A hidden key** is one that Claude never sees. Claude gets a stand-in that starts with `yaksec-`. Yak puts the real key in when a request leaves for one of the websites on the card, and takes it out of the answer. The stand-in is worth nothing anywhere else.

The card always shows the websites. Check them before you approve. Under Details you can change two things:

- **Only send it to.** The exact websites. Yak refuses the key for every other one. Choose only websites you trust with this key: what Claude sends there, the website gets.
- **Use it for.** With "Only my messages" the key pauses while Yak works for somebody else in the thread. If a teammate wrote after Claude asked for the key, write a message yourself once you shared it. A program that a teammate's request left running in the same sandbox can still use the key while Yak works for you, so do not choose a powerful key for a thread with people you do not trust. With "Everyone who writes here" the key works for all messages.

**A visible key** is one that Claude gets as it is, because hiding it cannot work: a database password, an SSH key, a login form. The card says so, and why. A sandbox can reach the whole internet, so a text that tricks Claude could make it send a visible key somewhere. Share a key that you can replace, with as few rights as possible.

For a visible key, Yak:

- takes it out of what the thread shows. A key that is shorter than 8 characters, or shorter than 12 when it has letters only, stays, because it would also match normal text. Of a key with several lines, such as a certificate or a kubeconfig, Yak recognises the long parts that look random, what follows a name such as `password:` or `token:`, and the password in an address such as `mysql://user:password@host`. A password that a file holds in base64, such as in an `.npmrc` or a Docker config, counts in both forms. The same goes for the passwords in a `.netrc`, a `.pgpass`, a `redis.conf`, a `userlist.txt`, and in XML and PHP settings. The stored Claude session still has what Claude saw, and [teleport](teleport.md) takes that along
- stops a push when a commit holds it. Yak checks each push it makes itself, and the ones that Claude makes. The repository's own Git hooks still run. This catches mistakes: it does not stop a push that goes around Git's hooks on purpose

It does not check files that Claude shares in the thread.

### What a hidden key cannot do

Yak puts a hidden key in headers, in Basic auth, and in the address of a request over https. It does not work:

- in the query of a request under a name that is not one for a key, such as `text`. Names such as `key`, `token` and `access_token` work
- twice in the address of a request, or in an address when the request also signs in another way: with a header, another token in the query or a token in the path. A key there could end up in public text. Yak does not look in the body of the request
- in the body of a request, on a WebSocket, or in a signed request such as those of AWS
- in a Docker container inside the sandbox, or in Claude's browser
- with a tool that brings its own list of trusted certificates and ignores the usual settings (`SSL_CERT_FILE`, `NODE_EXTRA_CA_CERTS`, `REQUESTS_CA_BUNDLE`)
- with a key that is shorter than 8 characters or has several lines

Yak recognises the key in an answer as it is, in an address, in JSON and in base64. A website that changes the key in another way and sends it back would show it.

Claude asks for a visible key when one of these gets in its way.

## Take a key back

The Overview panel lists the keys of a thread under "Allowed in this thread", with who shared each one. On a phone the list is in the menu of the thread. Press the cross to remove a key. You can remove your own keys, and the owner of the thread can remove all of them. When you delete your account, your keys end too.

A hidden key stops within a few seconds. A visible key is gone from Claude's next command, but Claude may have seen it. Replace the key at its service if you are not sure.

When the main thread closes, its keys stop working and Yak deletes them. A visible key stays encrypted in Yak for as long as Yak keeps the Claude session of the closed thread (30 days, see [Operations](operations.md)), because the session holds the key too: Yak must recognise it in the final push, and when the thread opens again. It no longer works in the thread. Claude asks again.

## Connect 1Password

Yak reads your vault with a 1Password service account. 1Password does not let a service account into your Private, Personal or Employee vault, so you use a separate one.

1. In 1Password, make a vault, for example "Yak". Put only items there that Yak may ask you for.
2. In 1Password, open Developer, then Service Accounts. Make one that can only read that vault.
3. In Yak, open Settings, "1Password", and paste the token.

Yak accepts a token that reaches exactly one vault. It cannot see whether the token may also change items, so choose reading only when you make it. If 1Password does not offer you service accounts, ask your 1Password admin to allow them, or paste keys in the thread.

Yak stores the token encrypted and gives it to nobody, also not to Claude. It uses it to list the names of the items and fields, and to get the one field you approve. When the token expires or is removed, the card and the settings page say so.

A team can share one vault: each person makes a token for it and connects it for themselves.

## Public repos

Keys work in [public repos](public-repos.md) too. Strangers can write issues and comments there that Claude reads, so the card warns you more strongly before you share a visible key. A visible key that you share in a private thread does not reach a sub-thread in a public repo. Yak also stops Claude from writing it into the request, a message or a copied file for such a sub-thread, or for a separate thread. When the thread has a visible key that the other thread does not know, only text and pictures come along: a zip, a PDF or an Office file stays behind. Yak does not find a key that a picture shows.

## For operators

- Hidden keys need a broker with this feature. Run the playbook with `--tags yak-broker` after you update Yak. Until then a card that hides a key says that the server cannot do it, and shares nothing.
- The broker makes a certificate on its first start, `secret-proxy-ca.pem` in the home folder of the `yak-broker` user (`YAK_BROKER_SECRET_CA_DIR` sets another folder). Only sandboxes trust it. Keep the file private: it holds the key too. If you delete it and restart the broker, sandboxes get the new one with their next turn.
- The image holds the `op` command line tool of 1Password. The Yak container must reach `*.1password.com`.
- [Architecture](architecture.md#credentials) describes how a key travels.
