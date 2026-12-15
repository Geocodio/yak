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
    case noListsNotAnswering(String)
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
    case refusedByYak(String)
    case filesNotMoved, filesMissing, windowChanged
    case tooManyFiles(names: [String], maximum: Int)
    case filesWhileStarting
    case fileStillReading(String)
    case notSaved

    public var text: String {
        switch self {
        case .stillLoading: String(localized: "Still loading your repositories. Keep writing, nothing is lost.")
        case .offline: String(localized: "You are offline. Yak starts this when you are back online.")
        case .notAnswering(let name):
            String(localized: "\(name) does not answer. Yak keeps trying and starts this when it is back.")
        case .noLists:
            String(localized: "You are offline, and your repositories have not loaded yet. Your text is kept.")
        case .noListsNotAnswering(let name):
            String(localized: "\(name) does not answer, and your repositories have not loaded yet. Your text is kept.")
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
        case .refusedByYak(let reason): reason
        case .filesNotMoved: String(localized: "Your files could not be moved. Add them again.")
        case .filesMissing: String(localized: "Some of your files are missing. Add them again.")
        case .windowChanged: String(localized: "The window changed before Start. Press Start again.")
        case .filesWhileStarting: String(localized: "The task is starting. Add that file to the next one.")
        case .fileStillReading(let name): String(localized: "\(name) is still being read.")
        case .tooManyFiles(let names, let maximum):
            switch (maximum, names.count) {
            case (1, 1): String(localized: "A task takes 1 file. \(names[0]) was not added.")
            case (1, _):
                String(
                    localized:
                        "A task takes 1 file. \(names.count) files were not added: \(names.joined(separator: ", ")).")
            case (_, 1): String(localized: "A task takes up to \(maximum) files. \(names[0]) was not added.")
            default:
                String(
                    localized:
                        "A task takes up to \(maximum) files. \(names.count) files were not added: \(names.joined(separator: ", "))."
                )
            }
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
        case .noLists, .noListsNotAnswering: .tryAgain
        case .repositoryGone, .branchGone, .accountUnusable, .accountGone, .missingRepository, .refusedRepository: .pick
        case .signedOut: .signIn
        case .appTooOld: .updateApp
        case .serverTooOld: .checkAgain
        case .notSaved: .copyText
        case .stillLoading, .offline, .notAnswering, .missingText, .setupFailed, .refusedByYak, .filesNotMoved,
            .filesMissing, .windowChanged, .tooManyFiles, .filesWhileStarting, .fileStillReading:
            nil
        }
    }

    /// True when Start does nothing until the person has acted. The plain notices do not stop a task: it waits in the
    /// outbox.
    var blocksStart: Bool {
        if case .refusedByYak = self { return false }
        return isProblem
    }

    /// The notice for what the window shows now, or nil. The first match wins, in this order: not saved, signed out,
    /// too old, a choice that is pinned (refused, or gone), a choice the lists no longer hold, something missing after
    /// Start was pressed, no lists, offline, not answering, still loading. Only lists that Yak answered in this run
    /// (`listsAreFresh`) may say that a choice is gone: the lists on disk are cut and may be old.
    public static func resolve(
        health: InstallationHealth, installationName: String, options: NewThreadOptions?, hasWaitedLong: Bool,
        form: NewThreadForm, hasText: Bool = true, startWasPressed: Bool, saveFailed: Bool, pinned: PanelNotice? = nil,
        listsAreFresh: Bool = true, goneWork: PanelNotice? = nil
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
            if let notice = choiceNotice(options: options, form: form, listsAreFresh: listsAreFresh) { return notice }
            if let goneWork { return goneWork }
            if startWasPressed {
                if !hasText { return .missingText }
                if form.repo == nil { return .missingRepository }
            }
        }
        switch (health, options == nil) {
        case (.offline, true): return .noLists
        case (.notAnswering, true): return .noListsNotAnswering(installationName)
        case (.offline, false): return .offline
        case (.notAnswering, false): return .notAnswering(installationName)
        default: break
        }
        if hasWaitedLong, options == nil || health == .starting { return .stillLoading }
        return nil
    }

    private static func choiceNotice(options: NewThreadOptions, form: NewThreadForm, listsAreFresh: Bool)
        -> PanelNotice?
    {
        func isListed(_ slug: String) -> Bool { options.repos.contains { $0.slug == slug } }
        if listsAreFresh, let repo = form.repo, !isListed(repo) { return .repositoryGone(repo) }
        if let id = form.accountID {
            if let account = options.picker.accounts.first(where: { $0.id == id }) {
                if !account.usable { return .accountUnusable(account.name) }
            } else if listsAreFresh {
                return .accountGone
            }
        }
        if let repo = form.repo, options.repos.first(where: { $0.slug == repo })?.setupStatus == "failed" {
            return .setupFailed(repo)
        }
        var seen: Set<String> = form.repo.map { [$0] } ?? []
        for extra in form.extraRepositories {
            if !seen.insert(extra.repo).inserted {
                return .refusedRepository(
                    extra.repo, reason: String(localized: "\(extra.repo) is listed twice. Remove one of them."))
            }
            if listsAreFresh, !isListed(extra.repo) { return .repositoryGone(extra.repo) }
        }
        return nil
    }
}
