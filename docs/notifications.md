# Notifications

Yak reaches you through push notifications on your phone or computer, Slack direct messages, and email. Use this page to turn push on, choose what it covers, and see who hears about what.

## Push notifications

Push works on any browser or installed web app you turn it on for. Each of those is a "device" on the Notifications page. This is separate from the paired computers on the Devices page (see [Teleport](teleport.md)).

### Turn push on

1. Open Settings > Notifications.
2. Optional: install Yak as an app. The "Install Yak as an app" section at the bottom of the page shows how. Installed, Yak opens in its own window with its own icon.
3. Choose **Turn on for this device**. Your browser asks for permission. Allow it.

![The Notifications settings page with the four event toggles and a list of devices](screenshot-notifications.png)

If the page shows "Push is not set up on this server", the server has no VAPID keys. Ask whoever runs Yak to set them up. See [Setup](setup.md).

### Mac app

Yak for Mac shows notifications through Yak Quick. See [Yak for Mac](mac-app.md).

### iPhone and iPad

Safari tabs cannot receive push on iOS. Add Yak to your Home Screen and open it from the icon:

1. Open Yak in Safari (other iOS browsers cannot add web apps) and tap Share.
2. Tap **Add to Home Screen** and then **Add**.
3. Open Yak from the Home Screen icon, go to Settings > Notifications and choose **Turn on for this device**.

This needs iOS 16.4 or later. If the button does not appear, check that notifications are allowed for Yak in iOS Settings.

### What to push

These switches apply to every device you turned push on for. All start on.

| Toggle | You get a push when | Sent to |
|---|---|---|
| Needs you | Yak asks you a question; a thread is blocked by a usage limit, an exposed credential or a failed sandbox rebuild; a turn fails; a turn is stopped by the runaway guard; an event waits for you on a thread that is on a paired computer; a sub-thread escalates to its parent; a merge you armed paused, was held, failed or expired | The person who last drove the thread. Blocks also go to the thread's owner. Waiting events go to the owner. |
| Turn finished | Yak finishes a turn | The person who started that turn |
| High usage | A main thread and its sub-threads cross a usage mark: every 50 turns or every 12 sub-threads (defaults) | The owner of the main thread |
| Your request started | Yak begins a request you had waiting in a thread with other people | The person who sent the request |
| Mentions | Somebody mentions you in a comment | The person mentioned |
| Decisions | Your work waits for a decision, or the team made one about it | The people whose requests it is about |
| Pull requests and CI | Yak opens a pull request, or its CI fails or passes | The thread's owner |

Yak skips a push when you have that thread open at the moment, and for a thread you cannot see. A push about a private thread shows its title and message like any other. Only a private thread that read a connection with [sensitive data](connections.md#sensitive-data) says just "Private thread. Open Yak to read it." The same goes for a Live Activity on a phone: it hides the title and the step only for such a thread. A usage limit, an invalid token or an expiring token on one of your Claude accounts also pushes to you, regardless of these toggles (see [Claude accounts](claude-accounts.md)).

### Your devices

The "Your devices" list shows every browser or installed app you turned push on for.

- **Pause**: the switch on a device stops pushes to it without removing it.
- **Send a test**: sends a test push to that device. The row shows "Test sent" or "Test failed".
- **Remove**: forgets the device. Turn push on again from that browser to add it back.

If a device's last push failed, the row says so.

## Slack and email

- **Slack direct messages**: a switch on your Profile page. When on, Yak messages you in Slack when a task you started needs an answer, has a PR ready or failed. It applies to tasks that start from Linear, the dashboard, email and automation. Slack tasks reach you through the Slack thread, and GitHub tasks through the pull request. Mentions in Slack threads are not affected. A direct message about a private thread shows its title and the full message, because it goes only to people who can open the thread. Account problems (usage limit, invalid or expiring token) also use this switch for the Slack message.
- **Email**: account problems, events waiting on a paired computer, high usage, a sub-thread that hit its usage limit, and "ready for review" for a thread with sub-threads also arrive by email at your sign-in address. Each email links to the thread or the settings page. An email about a private thread shows its title and content like any other, unless the thread read a connection with [sensitive data](connections.md#sensitive-data).
- **Extra email addresses**: the "Email to Yak" card on your Profile page lists the addresses Yak accepts forwarded email from. Add an address and confirm it from the email Yak sends there. These addresses start tasks. They do not receive notifications. See [Channels](channels.md).

## Who is told

| Event | Who |
|---|---|
| A question from Yak | The person who last drove the thread |
| A question at the end of a reply | The person whose request it was. It shows under "Needs you" and sends no push of its own |
| A turn finishes or fails | The person who started the turn and everyone who steered it |
| A thread is blocked (usage limit, exposed credential, failed rebuild) | The last driver and the owner |
| Usage limit on an account | The account's owner (admins for a Yak account) and the last driver |
| Invalid, expired or expiring token | The account's owner |
| Pull request opened, CI result | The thread's owner |
| Yak's check has a question, needs you or is done | The people who get the thread's other messages. Once for each, never for every round |
| A teammate reviewed the pull request, or wrote on it | The people who get the thread's other messages. One message for a review, however many comments it has |
| A merge that waits paused, was held, failed or expired, or its pull request is ready to merge | The person who armed it (push, and a Slack direct message, or an email without one or when Slack does not take it). A merge that went through pushes them too. See [Merge a pull request](threads.md#merge-a-pull-request) |
| All pull requests of a stack open and green, its walkthroughs recorded and its joint test passed | Everyone who asked for work in it, once (push, Slack, email). New work can send it again. Sub-threads send no finished or pull request messages of their own. |
| Stack usage mark | The stack's owner |

## Needs you in the sidebar

The Threads sidebar starts with the group "Needs you". A thread is there when Yak asked you a question, also at the end of a reply, or when it is blocked ("Your token stopped working" or "Blocked"). "Your turn" follows, with pull requests to review or to merge and finished work that waits for what you want next. The number on the Threads icon counts the threads in "Needs you" and those that wait for your review. See [Threads](threads.md).
