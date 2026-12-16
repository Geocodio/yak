# Yak for Mac

Yak for Mac is an app for macOS 15 or later on Apple silicon. It shows your Yak in its own window with tabs, starts threads from anywhere with a hotkey, and sends you notifications. It works with one or more Yak installations.

## Install

1. In Yak, go to **Settings > Devices** and choose the download in the **Yak for Mac** card.
2. Open the downloaded disk image and drag Yak to the Applications folder.
3. Open Yak from Applications.

The first time, Yak shows only the **Connect to your Yak** window. Enter the address of your Yak, for example `yak.example.com`, and sign in. The main window opens when you are signed in.

The Mac appears as a device under **Settings > Devices**.

## Yak Quick

Yak Quick is the small app inside Yak that lives in the menu bar. It has no Dock icon.

Press Option+Command+Y in any app, also over a full-screen app, to open a panel. Write a task and send it to a Yak. Escape closes the panel and your text is kept as a draft. To change the hotkey, open Yak Quick's settings from the menu bar. If another app uses the key you pick, settings tell you to pick a different one.

Quitting the main window does not stop Yak Quick. The menu bar icon and the hotkey stay until you quit Yak Quick from the menu bar.

**Open at login** is a switch in Yak Quick's settings. It is the only place that controls it.

## The main window

The main window shows Yak's own pages in tabs. A thread that needs you gets a dot in its tab. Closing the last tab hides the window. Click the Dock icon to bring it back.

## Several installations

You can sign in to more than one Yak, for example one for work and one for a side project. Switch between them in the main window. Notifications name their installation when more than one is signed in.

If a Mac is removed on the Yak side, the main window shows "Signed out of" the installation, with a **Sign in** button.

## Notifications

Yak Quick shows a macOS notification when a thread needs you, for example a question, a plan to approve or a finished task. Clicking it opens the thread in the main window at the right card.

- Allow notifications for Yak Quick in System Settings. If they are denied, Yak Quick's settings say so.
- While you look at a thread page in the main window, Yak holds its notifications back. Other people on the thread still see you there.
- A page that stays hidden for a minute (a background tab, a hidden or minimized window, a covered window) no longer holds them back.

See [Notifications](notifications.md) for push on other devices, Slack and email.

## Updates

Yak checks for updates by itself and downloads them in the background. When one is ready, choose **Restart to update**. Otherwise it installs when you quit Yak with ⌘Q (Yak Quick starts again afterwards), or once the main window has been closed for a day and the Mac has been idle for 10 minutes. Yak never restarts on its own while you work.

## Remove

1. Go to **Settings > Devices** and remove the Mac. This signs the device out of that Yak.
2. Quit Yak and Yak Quick, then drag Yak from Applications to the Trash.

Do this for each installation you signed in to.
