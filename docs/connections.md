# Connections

A connection lets Yak read tools and data from another system in your threads: an analytics database, an error tracker, a chat tool. Each one is a remote MCP server that Yak calls from Yak itself, except [Yak telemetry](#yaks-own-telemetry), which Yak reads inside its own process. Open **Settings > Connections** to see them.

![The Connections page with a connection that works, one that each person signs in to and one that needs attention](screenshot-connections.png)

Yak calls a connection from the server, not from the sandbox. Tokens and sign-ins stay in Yak, and no sandbox ever holds one.

## Add a connection

Admins add connections with **Add a connection**.

1. Give it a name and the address of the MCP server. The address must use `https`.
2. Choose how Yak signs in: with the service (OAuth), with a token you paste, or not at all.
3. Choose **Whose account**: one shared account for everybody, or each person signs in.
4. Choose who may use it, and whether it holds sensitive data.

Yak checks the server, lists its tools and turns on the tools that say they only read. A tool that changes something in the other system stays off until an admin turns it on by name.

A change to a connection or its tools reaches an open thread with its next message. While background agents of the thread still work, it waits for the first message after they are done.

Only admins see the address of a connection. A new address signs everybody out of that connection, so no token goes to a host the person did not sign in to.

Servers on a private, loopback, link-local or metadata address are refused, also when the address is written inside an IPv6 address. To allow a host on your own network, list it in `YAK_CONNECTIONS_PRIVATE_HOSTS`. Yak does not follow redirects, and it refuses a name whose address changes between the check and the call.

## Whose account Yak uses

- **One shared account.** Everybody's threads read with the same sign-in. An admin signs in once.
- **Each person signs in.** Yak reads with the account of the person whose turn is running. In a sub-thread that is the person who wrote the text it works on: the brief, a message or an answer. A turn that has no person, such as a Sentry alert or a message from somebody without a Yak account, can use shared accounts only, also in the sub-threads it starts. The same holds for a turn that goes on with the work of two people, such as a joint test of one person that sends back the part of another.

When the person has not signed in yet, the call fails with a short sentence and the thread shows a card, for example "Priya must sign in to Metabase", with a button for Priya. A person who loses access is refused at the next call.

After the person signs in, or chooses **Make private and continue**, the thread goes on by itself. Yak sends the thread a short text of its own, the way it sends a message between threads:

- An idle thread starts a new turn with it. A running turn of the same person receives it at once. Behind the turn or the waiting message of another person it waits for its own turn. A waiting message of the same person takes the news along instead.
- The turn uses the accounts of the person whose request asked for the connection, as long as that person may still write in the thread and use the connection. When another person presses the button, this holds only while the last turn of the thread is of the person who asked. Yak checks this again when the turn starts. In every other case the turn runs in nobody's name. Whoever presses the button never lends their own accounts.
- A sign-in to a personal account goes on only with the requests of the person who signed in. A sign-in to a shared account goes on with the requests of everybody who waited for it.
- A paused or blocked thread keeps the text until it goes on. **Do not read** sends nothing.

The thread shows the line "A connection is ready", never the text itself.

## Who may use it

**Everyone** means all people in Yak and all automations. **Chosen people** limits it to the people you pick. An automation uses the connections of the person who turned it on.

A thread that works in a public repo keeps its connections for a turn when all three hold:

- a person started the thread, or a person with write access to the repo pressed **Turn on** above the message box of a thread that was started from outside
- only people with write access to the repo take part
- the turn comes from a person's message, not from an alert or an automation

A turn that goes on after a connection card or a **Connect GitHub** card counts like the turn that asked for the card. When another thread asked for it, the turn runs without connections.

Shared connections count too. When one of these does not hold, the turn runs without connections and the thread shows that they are off, with the reason. That turn makes no new connection calls. The thread keeps one Claude session, so results an earlier person turn read through a connection stay in it and can shape what the turn writes. See [Public repos](public-repos.md).

Connections that a person turned on stay on until somebody presses **Turn off**. They work from the next turn that a person starts.

The thread of a Sentry alert is the one exception: it can use the tools of the Sentry connection that only read from its first turn, without a click, as long as only people with write access take part. This needs Sentry as a connection in Settings, with one shared account and open to everyone, because an alert has no person to sign in as. Yak knows the connection by its address (`sentry.dev` or `sentry.io`) or by the name Sentry.

## Sensitive data

Turn on **Sensitive data** for a connection that holds customer or production data. Then:

- The first call in a thread makes the thread private, and the thread family stays that way. The person who asked and the people who took part keep it when they may use the connection. Sub-threads and follow-up threads inherit the rule.
- If people who may not use the connection can see the thread, Yak does not call. It asks on the thread: **Make private and continue** removes them, **Do not read** leaves the connection alone. Only the owner of the thread can make it private, and only when they may use the connection. Otherwise the card says who must do what. Everybody who takes part can choose **Do not read**.
- Threads that used the connection before you marked it as sensitive stay as they are until the next use. Yak tells you how many of them are open.
- After that the thread can be shared only with people who may use the connection.
- Files the thread shared with the team open only for people who may use the connection, also files shared before the read. A turn without a person, such as one started from Slack, also leaves personal accounts alone in sub-threads.
- Removing the connection, or turning it off, opens nothing: what threads read from it stays closed to people who could not use it.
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

## Yak's own telemetry

**Yak telemetry** reads the traces, logs and metrics of this Yak, so you can ask in a thread "which routes of Yak are slow, and why?". The row appears by itself when the server has `TELEMETRY_UI_METRICS_URL`, `TELEMETRY_UI_TEMPO_URL` and `TELEMETRY_UI_LOKI_URL`, which the Ansible setup writes. It is the same data as the **System** page.

It starts turned off, with **Sensitive data** on, because a trace can hold the address of a private thread. An admin turns it on. Yak then checks the three stores and allows the tools. All of them only read, and the tool that places a monitor is never offered, also when `TELEMETRY_UI_MCP_WRITE` is on.

Yak reads it inside its own process, with no MCP address and no token of its own. The other rules of a connection hold: who may use it, sensitive data, the log of calls, and the limits on calls, time and answer size.

- You cannot edit or remove the row. Turn it off instead. When the server loses the three settings, the row goes, and it comes back as it was.
- When a store does not answer, the call gets one sentence, such as "Yak could not reach Yak telemetry.", and **Check connection** names the store.
- telemetryd supports part of TraceQL and PromQL. It refuses the rest and says what it does not support. See [COMPATIBILITY.md](https://github.com/cboxdk/telemetryd/blob/main/COMPATIBILITY.md).

## Servers outside connections

Servers from the host's MCP file or from the command line tool still work, but their tokens are in every sandbox and Yak cannot say who used them. The bottom of the page lists every server whose token still reaches sandboxes.

Add the same server as a connection with the same name, and the old one is left out of the sandbox file. When the connection has rules of its own (sensitive data, chosen people, personal accounts or a list of allowed tools), the old one also stays out while the connection is turned off and after you remove it. To use the server of the host again, give it another name in the file. Linear without such rules is the one exception: its old entry stays until the connection has read its tools.

Sentry is one of these servers. It stays a server of the host with its token in every sandbox, and a Sentry alert has no person, so the sensitive-data rule does not apply to it. Keep sensitive data out of Sentry reads, or add Sentry as a connection.

Linear is a connection too. It uses the Linear sign-in you already made, and you change it in its own settings.
