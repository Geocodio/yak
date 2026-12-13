# Connections

A connection lets Yak read tools and data from another system in your threads: an analytics database, an error tracker, a chat tool. Each one is a remote MCP server that Yak calls from Yak itself. Open **Settings > Connections** to see them.

Yak calls a connection from the server, not from the sandbox. Tokens and sign-ins stay in Yak, and no sandbox ever holds one.

## Add a connection

Admins add connections with **Add a connection**.

1. Give it a name and the address of the MCP server. The address must use `https`.
2. Choose how Yak signs in: with the service (OAuth), with a token you paste, or not at all.
3. Choose **Whose account**: one shared account for everybody, or each person signs in.
4. Choose who may use it, and whether it holds sensitive data.

Yak checks the server, lists its tools and turns on the tools that say they only read. A tool that changes something in the other system stays off until an admin turns it on by name.

Only admins see the address of a connection. A new address signs everybody out of that connection, so no token goes to a host the person did not sign in to.

Servers on a private, loopback, link-local or metadata address are refused. To allow a host on your own network, list it in `YAK_CONNECTIONS_PRIVATE_HOSTS`. Yak does not follow redirects, and it refuses a name whose address changes between the check and the call.

## Whose account Yak uses

- **One shared account.** Everybody's threads read with the same sign-in. An admin signs in once.
- **Each person signs in.** Yak reads with the account of the person whose turn is running. In a sub-thread that is the person who asked for it. A turn that has no person, such as a Sentry alert, can use shared accounts only.

When the person has not signed in yet, the call fails with a short sentence and the thread shows a card, for example "Priya must sign in to Metabase", with a button for Priya. A person who loses access is refused at the next call.

## Who may use it

**Everyone** means all people in Yak and all automations. **Chosen people** limits it to the people you pick. An automation uses the connections of the person who turned it on.

## Sensitive data

Turn on **Sensitive data** for a connection that holds customer or production data. Then:

- The first call in a thread makes the thread private, and the thread family stays that way. Sub-threads and follow-up threads inherit the rule.
- If people who may not use the connection can see the thread, Yak does not call. It asks on the thread: **Make private and continue** removes them, **Do not read** leaves the connection alone.
- After that the thread can be shared only with people who may use the connection.
- Files the thread shared with the team open only for people who may use the connection, also files shared before the read. A turn without a person, such as one started from Slack, also leaves personal accounts alone in sub-threads.
- Yak logs every call, also the checks of an automation: who, which thread, which tool and the query, with secrets removed. The row is written before the request is sent, so a call that is cut short still shows. The result is not stored. The last uses show on the connection's row.
- Other threads can read the text of such a thread only when everybody who sees the current thread may use the connection.

The prompt of such a thread, and the instructions for pull request descriptions, titles and commit messages, tell Yak never to write values, names or rows from the connection, and to describe a finding in general words. Every answer of a sensitive connection starts with the same rule, so a turn that is already running sees it. This is an instruction to the model, not a technical block. Review the text of a pull request that came from a sensitive thread before you merge it.

## What a call does

- One call is answered once, even if the runner restarts and sends it again.
- Answers are cut at 64 KB of text. A page of HTML, a 401, a timeout and a server that does not answer each give the thread one short sentence.
- At most 60 calls a minute per connection. A call that gets no answer in 90 seconds is answered with a sentence.
- A 401, or a 403 that says the token is invalid, marks that sign-in as broken. Any other refusal counts for that call only, so one person's refusal never switches off a shared account.

## Yak's own tools

Yak always offers two read-only tools for other threads: `find_threads` and `read_thread`. They find a thread by words of its title, by its pull request (link or number) or by its issue key, and return only threads the person can open. A private thread is included only when everybody who sees the current thread can open it. Answers stay under 32 KB and secrets are removed.

## Servers outside connections

Servers from the host's MCP file or from the command line tool still work, but their tokens are in every sandbox and Yak cannot say who used them. They are listed at the bottom of the page. Add the same server as a connection and, once the connection has read its tools, it takes over: the old one is left out of the sandbox file.

Sentry is one of these servers. It stays a server of the host with its token in every sandbox, and a Sentry alert has no person, so the sensitive-data rule does not apply to it. Keep sensitive data out of Sentry reads, or add Sentry as a connection.

Linear is a connection too. It uses the Linear sign-in you already made, and you change it in its own settings.
