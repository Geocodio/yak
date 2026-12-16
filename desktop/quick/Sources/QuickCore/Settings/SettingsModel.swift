import Foundation
import Observation
import YakKit

/// What the system says about starting the app at login.
public enum LoginItemState: Equatable, Sendable {
    case enabled, disabled
    /// Registered, but the person has to allow it in System Settings.
    case needsApproval
}

/// The login item of the app (`SMAppService.mainApp` in the app). The system holds the truth, so nothing is stored.
@MainActor
public protocol LoginItemControl {
    var state: LoginItemState { get }
    func enable() throws
    func disable() throws
}

/// The question before signing out of an installation that still holds tasks which have not started.
public struct SignOutQuestion: Equatable, Sendable {
    public let installation: UUID
    public let name: String
    /// Nil when the stored tasks cannot be read; the question is asked all the same.
    public let waitingCount: Int?
    /// The installation holds text that was typed or set aside and not started.
    public let hasDraft: Bool

    public init(installation: UUID, name: String, waitingCount: Int?, hasDraft: Bool = false) {
        self.installation = installation
        self.name = name
        self.waitingCount = waitingCount
        self.hasDraft = hasDraft
    }

    public var message: String {
        switch (waitingCount, hasDraft) {
        case (0?, true): String(localized: "Signing out removes the text you typed for \(name).")
        case (nil, false): String(localized: "Some tasks may not have started yet. Signing out loses them.")
        case (nil, true):
            String(
                localized:
                    "Some tasks may not have started yet. Signing out removes them and the text you typed for \(name)."
            )
        case (1?, false): String(localized: "1 task has not started yet. Signing out loses it.")
        case (1?, true):
            String(localized: "Signing out removes 1 waiting task and the text you typed for \(name).")
        case (let count?, false): String(localized: "\(count) tasks have not started yet. Signing out loses them.")
        case (let count?, true):
            String(localized: "Signing out removes \(count) waiting tasks and the text you typed for \(name).")
        }
    }
}

/// The state of the Settings window: the hotkey, open at login, and the installations with their sign-out.
@MainActor @Observable
public final class SettingsModel {
    public private(set) var hotkey: Hotkey
    public private(set) var hotkeyProblem: HotkeyProblem?
    public private(set) var loginItemState: LoginItemState
    public private(set) var signOutQuestion: SignOutQuestion?
    public private(set) var notice: String?
    public private(set) var failedToSwitchLoginItem = false
    /// True when the person turned notifications off for this app in System Settings.
    public private(set) var notificationsAreOff = false

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let settings: QuickSettings
    @ObservationIgnored private let loginItem: any LoginItemControl
    @ObservationIgnored private let registerHotkey: (Hotkey) -> HotkeyProblem?
    @ObservationIgnored private let notifications: (any NotificationPosting)?

    /// `registerHotkey` makes a hotkey the global one and says why it could not; the old one then still works.
    public init(
        sessions: QuickSessions, settings: QuickSettings, loginItem: any LoginItemControl,
        registerHotkey: @escaping (Hotkey) -> HotkeyProblem?, notifications: (any NotificationPosting)? = nil
    ) {
        self.notifications = notifications
        self.sessions = sessions
        self.settings = settings
        self.loginItem = loginItem
        self.registerHotkey = registerHotkey
        hotkey = settings.hotkey
        loginItemState = loginItem.state
    }

    public var installations: [Instance] { sessions.installations }
    public var defaultInstallation: UUID? { sessions.defaultInstallation?.id }

    // MARK: Hotkey

    public func chooseHotkey(_ new: Hotkey) {
        // The hotkey that is stored but did not register at launch is registered again when it is picked.
        guard new != hotkey || hotkeyProblem != nil else { return }
        let problem = new.isValid ? registerHotkey(new) : .notAllowed
        hotkeyProblem = problem
        guard problem == nil else { return }
        settings.hotkey = new
        hotkey = new
    }

    /// The result of registering the stored hotkey at launch, so the window shows a hotkey that did not take.
    public func reportHotkeyProblem(_ problem: HotkeyProblem?) { hotkeyProblem = problem }

    public var hotkeyMessage: String? {
        switch hotkeyProblem {
        case nil: nil
        case .takenByAnotherApp?: String(localized: "Another app uses this hotkey. Pick a different one.")
        case .notAllowed?: String(localized: "This hotkey cannot be used. Pick one with Command, Option or Control.")
        }
    }

    // MARK: Open at login

    public var opensAtLogin: Bool { loginItemState == .enabled }

    /// Reads the system again, for when the person changed it in System Settings.
    public func refreshLoginItem() {
        loginItemState = loginItem.state
        if loginItemState == .enabled { failedToSwitchLoginItem = false }
    }

    /// Reads the notification permission again, for when the person changed it in System Settings.
    public func refreshNotifications() async {
        guard let notifications else { return }
        notificationsAreOff = await notifications.permission() == .denied
    }

    public func openNotificationSettings() { notifications?.openSystemSettings() }

    public func setOpensAtLogin(_ isOn: Bool) {
        do {
            if isOn { try loginItem.enable() } else { try loginItem.disable() }
            failedToSwitchLoginItem = false
        } catch {
            failedToSwitchLoginItem = true
        }
        refreshLoginItem()
    }

    public var loginItemMessage: String? {
        if failedToSwitchLoginItem {
            return String(localized: "macOS did not allow it. Check System Settings, General, Login Items.")
        }
        return loginItemState == .needsApproval
            ? String(localized: "Allow this app in System Settings, General, Login Items.") : nil
    }

    // MARK: Signing out

    /// Signs out at once, or sets `signOutQuestion` when tasks that have not started would be lost.
    public func signOut(_ id: UUID) async {
        guard let installation = installations.first(where: { $0.id == id }) else { return }
        notice = nil
        let waitingCount = await sessions.waitingTaskCount(id)
        let hasDraft = await sessions.hasDraft(id)
        if hasDraft, waitingCount == 0 {
            signOutQuestion = SignOutQuestion(
                installation: id, name: installation.name, waitingCount: 0, hasDraft: true)
            return
        }
        if waitingCount != 0 {
            signOutQuestion = SignOutQuestion(
                installation: id, name: installation.name, waitingCount: waitingCount, hasDraft: hasDraft)
            return
        }
        await perform(id)
    }

    /// The alert hands over the question it showed: it may have cleared `signOutQuestion` by closing before this runs.
    public func confirmSignOut(_ question: SignOutQuestion) async {
        signOutQuestion = nil
        await perform(question.installation)
    }

    public func cancelSignOut() { signOutQuestion = nil }

    /// The notice appears when Yak could not be told, so it still lists this Mac.
    private func perform(_ id: UUID) async {
        do {
            let didServerRemove = try await sessions.removeReportingServer(id)
            notice =
                didServerRemove
                ? nil
                : String(localized: "Removed from this Mac. You can also remove it in Yak under Settings, Devices.")
        } catch {
            notice = String(localized: "Could not sign out. Try again.")
        }
    }
}
