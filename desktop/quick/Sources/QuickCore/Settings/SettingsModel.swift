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
    public let waitingCount: Int

    public init(installation: UUID, name: String, waitingCount: Int) {
        self.installation = installation
        self.name = name
        self.waitingCount = waitingCount
    }

    public var message: String {
        waitingCount == 1
            ? String(localized: "1 task has not started yet. Signing out loses it.")
            : String(localized: "\(waitingCount) tasks have not started yet. Signing out loses them.")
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

    @ObservationIgnored private let sessions: QuickSessions
    @ObservationIgnored private let settings: QuickSettings
    @ObservationIgnored private let loginItem: any LoginItemControl
    @ObservationIgnored private let registerHotkey: (Hotkey) -> HotkeyProblem?

    /// `registerHotkey` makes a hotkey the global one and says why it could not; the old one then still works.
    public init(
        sessions: QuickSessions, settings: QuickSettings, loginItem: any LoginItemControl,
        registerHotkey: @escaping (Hotkey) -> HotkeyProblem?
    ) {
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
        guard new != hotkey else {
            hotkeyProblem = nil
            return
        }
        let problem = new.isValid ? registerHotkey(new) : .notAllowed
        hotkeyProblem = problem
        guard problem == nil else { return }
        settings.hotkey = new
        hotkey = new
    }

    /// The result of registering the stored hotkey at launch, so the window shows a hotkey that did not take.
    public func reportHotkeyProblem(_ problem: HotkeyProblem?) { hotkeyProblem = problem }

    public var hotkeyMessage: String? {
        hotkeyProblem == nil ? nil : String(localized: "Another app uses this hotkey. Pick a different one.")
    }

    // MARK: Open at login

    public var opensAtLogin: Bool { loginItemState == .enabled }

    /// Reads the system again, for when the person changed it in System Settings.
    public func refreshLoginItem() {
        loginItemState = loginItem.state
    }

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
            ? String(localized: "Allow Yak Quick in System Settings, General, Login Items.") : nil
    }

    // MARK: Signing out

    /// Signs out at once, or sets `signOutQuestion` when tasks that have not started would be lost.
    public func signOut(_ id: UUID) async {
        guard let installation = installations.first(where: { $0.id == id }) else { return }
        notice = nil
        let waitingCount = await sessions.session(id)?.outbox()?.items().count ?? 0
        if waitingCount > 0 {
            signOutQuestion = SignOutQuestion(installation: id, name: installation.name, waitingCount: waitingCount)
            return
        }
        await perform(id)
    }

    public func confirmSignOut() async {
        guard let question = signOutQuestion else { return }
        signOutQuestion = nil
        await perform(question.installation)
    }

    public func cancelSignOut() { signOutQuestion = nil }

    /// With no answer from the server, the Mac is removed here only; Yak still lists it until the person removes it.
    private func perform(_ id: UUID) async {
        let health = sessions.health(id)
        let couldNotTellServer = health == .offline || health == .notAnswering
        do {
            try await sessions.remove(id)
            notice =
                couldNotTellServer
                ? String(localized: "Removed from this Mac. You can also remove it in Yak under Settings, Devices.")
                : nil
        } catch {
            notice = String(localized: "Could not sign out. Try again.")
        }
    }
}
