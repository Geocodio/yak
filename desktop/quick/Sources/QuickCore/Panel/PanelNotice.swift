import Foundation
import YakKit

/// What the one button of a notice does.
public enum PanelAction: Equatable, Sendable {
    case pick, signIn, tryAgain, checkAgain, copyText, updateApp
}

/// The one line between the text and the controls. Each case is a state of the boards C1 to C10, W7 and W8, and the
/// words are the boards' words.
public enum PanelNotice: Equatable, Sendable {
    case stillLoading, offline
    case notAnswering(String)
    case noLists
    case repositoryGone(String)
    case branchGone(String)
    case accountUnusable(String)
    case accountGone
    case signedOut(String)
    case appTooOld(String)
    case serverTooOld(String)
    case missingText, missingRepository
    case setupFailed(String)
    case refusedRepository(String, reason: String?)
    case notSaved

    public var text: String {
        switch self {
        case .stillLoading: String(localized: "Still loading your repositories. Keep writing, nothing is lost.")
        case .offline: String(localized: "You are offline. Yak starts this when you are back online.")
        case .notAnswering(let name):
            String(localized: "\(name) does not answer. Yak keeps trying and starts this when it is back.")
        case .noLists:
            String(localized: "You are offline, and your repositories have not loaded yet. Your text is kept.")
        case .repositoryGone(let slug): String(localized: "\(slug) is no longer in Yak. Pick another repository.")
        case .branchGone(let name):
            String(localized: "\(name) is no longer open in Yak. Pick another or start a new branch.")
        case .accountUnusable(let name): String(localized: "\(name) cannot be used right now. Pick another account.")
        case .accountGone: String(localized: "The account you picked is gone. Pick another account.")
        case .signedOut(let name):
            String(localized: "\(name) needs you to sign in again. Your text and waiting tasks are kept.")
        case .appTooOld(let name): String(localized: "\(name) needs a newer version of this app.")
        case .serverTooOld(let name):
            String(localized: "\(name) needs an update before this app works with it. Ask the person who runs it.")
        case .missingText: String(localized: "Write what you want done first.")
        case .missingRepository: String(localized: "Pick a repository first.")
        case .setupFailed: String(localized: "Setup failed. Open Yak to try again.")
        case .refusedRepository(let slug, let reason):
            reason ?? String(localized: "Yak did not accept \(slug) for this task. Pick another repository.")
        case .notSaved: String(localized: "There is no space left on this Mac, so the task could not be saved.")
        }
    }

    /// True when the person has to act: the line is coloured and may carry a button. The others are plain, because the
    /// app solves them alone.
    public var isProblem: Bool {
        switch self {
        case .stillLoading, .offline, .notAnswering: false
        default: true
        }
    }

    public var action: PanelAction? {
        switch self {
        case .noLists: .tryAgain
        case .repositoryGone, .branchGone, .accountUnusable, .accountGone, .missingRepository, .refusedRepository: .pick
        case .signedOut: .signIn
        case .appTooOld: .updateApp
        case .serverTooOld: .checkAgain
        case .notSaved: .copyText
        case .stillLoading, .offline, .notAnswering, .missingText, .setupFailed: nil
        }
    }

    /// True when Start does nothing until the person has acted. The plain notices do not stop a task: it waits in the
    /// outbox.
    var blocksStart: Bool { isProblem }

    /// The notice for what the window shows now, or nil. The first match wins, in this order: not saved, signed out,
    /// too old, a choice that is gone or refused, something missing after Start was pressed, no lists, offline, not
    /// answering, still loading.
    public static func resolve(
        health: InstallationHealth, installationName: String, options: NewThreadOptions?, hasWaitedLong: Bool,
        form: NewThreadForm, hasText: Bool = true, startWasPressed: Bool, saveFailed: Bool, pinned: PanelNotice? = nil
    ) -> PanelNotice? {
        if saveFailed { return .notSaved }
        switch health {
        case .signedOut: return .signedOut(installationName)
        case .appTooOld: return .appTooOld(installationName)
        case .serverTooOld: return .serverTooOld(installationName)
        default: break
        }
        if let pinned { return pinned }
        if let options {
            if let repo = form.repo, !options.repos.contains(where: { $0.slug == repo }) {
                return .repositoryGone(repo)
            }
            if let id = form.accountID, let account = options.picker.accounts.first(where: { $0.id == id }),
                !account.usable
            {
                return .accountUnusable(account.name)
            }
            if let repo = form.repo, options.repos.first(where: { $0.slug == repo })?.setupStatus == "failed" {
                return .setupFailed(repo)
            }
            if startWasPressed {
                if !hasText { return .missingText }
                if form.repo == nil { return .missingRepository }
            }
        }
        switch health {
        case .offline where options == nil, .notAnswering where options == nil: return .noLists
        case .offline: return .offline
        case .notAnswering: return .notAnswering(installationName)
        default: break
        }
        if hasWaitedLong, options == nil || health == .starting { return .stillLoading }
        return nil
    }
}
