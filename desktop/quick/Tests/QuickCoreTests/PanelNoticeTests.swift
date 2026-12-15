import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

struct NoticeRow: Sendable, CustomTestStringConvertible {
    let notice: PanelNotice
    let text: String
    let action: PanelAction?
    let isProblem: Bool
    var testDescription: String { "\(notice)" }
}

private let noticeTable: [NoticeRow] = [
    // C2
    NoticeRow(
        notice: .stillLoading, text: "Still loading your repositories. Keep writing, nothing is lost.", action: nil,
        isProblem: false),
    // C4, C10
    NoticeRow(
        notice: .offline, text: "You are offline. Yak starts this when you are back online.", action: nil,
        isProblem: false),
    // C5
    NoticeRow(
        notice: .notAnswering("Example"),
        text: "Example does not answer. Yak keeps trying and starts this when it is back.", action: nil,
        isProblem: false),
    // C6
    NoticeRow(
        notice: .noLists, text: "You are offline, and your repositories have not loaded yet. Your text is kept.",
        action: .tryAgain, isProblem: true),
    NoticeRow(
        notice: .noListsNotAnswering("Example"),
        text: "Example does not answer, and your repositories have not loaded yet. Your text is kept.",
        action: .tryAgain, isProblem: true),
    NoticeRow(notice: .refusedByYak("The branch is gone."), text: "The branch is gone.", action: nil, isProblem: true),
    // C7
    NoticeRow(
        notice: .repositoryGone("example/old"), text: "example/old is no longer in Yak. Pick another repository.",
        action: .pick, isProblem: true),
    NoticeRow(
        notice: .branchGone("try-new-hero"),
        text: "try-new-hero is no longer open in Yak. Pick another or start a new branch.", action: .pick,
        isProblem: true),
    NoticeRow(
        notice: .accountUnusable("Work"), text: "Work cannot be used right now. Pick another account.", action: .pick,
        isProblem: true),
    NoticeRow(
        notice: .accountGone, text: "The account you picked is gone. Pick another account.", action: .pick,
        isProblem: true),
    // C8
    NoticeRow(
        notice: .signedOut("Example"),
        text: "Example needs you to sign in again. Your text and waiting tasks are kept.", action: .signIn,
        isProblem: true),
    // C9
    NoticeRow(
        notice: .appTooOld("Example"), text: "Example needs a newer version of this app.", action: .checkAgain,
        isProblem: true),
    NoticeRow(
        notice: .serverTooOld("Example"),
        text: "Example needs an update before this app works with it. Ask the person who runs it.",
        action: .checkAgain, isProblem: true),
    // W7
    NoticeRow(notice: .missingRepository, text: "Pick a repository first.", action: .pick, isProblem: true),
    NoticeRow(notice: .missingText, text: "Write what you want done first.", action: nil, isProblem: true),
    // W3
    NoticeRow(
        notice: .setupFailed("example/web"), text: "Setup failed. Open Yak to try again.", action: nil,
        isProblem: true),
    NoticeRow(
        notice: .refusedRepository("example/web", reason: nil),
        text: "Yak did not accept example/web for this task. Pick another repository.", action: .pick,
        isProblem: true),
    NoticeRow(
        notice: .refusedRepository("example/web", reason: "The branch is protected."),
        text: "The branch is protected.", action: .pick, isProblem: true),
    // W8
    NoticeRow(
        notice: .notSaved, text: "There is no space left on this Mac, so the task could not be saved.",
        action: .copyText, isProblem: true),
]

private let options = panelOptions()
private let form = NewThreadForm(options: options, saved: nil, lastUsedRepo: nil, linkRepo: nil)

private func resolve(
    health: InstallationHealth = .ready, options: NewThreadOptions? = options, hasWaitedLong: Bool = false,
    form: NewThreadForm = form, hasText: Bool = true, startWasPressed: Bool = false, saveFailed: Bool = false,
    pinned: PanelNotice? = nil
) -> PanelNotice? {
    PanelNotice.resolve(
        health: health, installationName: "Example", options: options, hasWaitedLong: hasWaitedLong, form: form,
        hasText: hasText, startWasPressed: startWasPressed, saveFailed: saveFailed, pinned: pinned)
}

struct PanelNoticeTests {
    @Test(arguments: noticeTable) func notice(_ row: NoticeRow) {
        #expect(row.notice.text == row.text)
        #expect(row.notice.action == row.action)
        #expect(row.notice.isProblem == row.isProblem)
    }

    @Test func nothingIsSaidWhenAllIsWell() {
        #expect(resolve() == nil)
    }

    @Test func theHealthOfTheInstallationSpeaksWhenNothingElseDoes() {
        #expect(resolve(health: .offline) == .offline)
        #expect(resolve(health: .notAnswering) == .notAnswering("Example"))
        #expect(resolve(health: .signedOut) == .signedOut("Example"))
        #expect(resolve(health: .appTooOld) == .appTooOld("Example"))
        #expect(resolve(health: .serverTooOld) == .serverTooOld("Example"))
    }

    @Test func withoutListsTheOfflineNoticeBecomesNoLists() {
        #expect(resolve(health: .offline, options: nil) == .noLists)
        #expect(resolve(health: .notAnswering, options: nil) == .noListsNotAnswering("Example"))
    }

    @Test func stillLoadingShowsOnlyAfterAWhileAndOnlyWithoutLists() {
        #expect(resolve(health: .starting, options: nil) == nil)
        #expect(resolve(health: .ready, options: nil, hasWaitedLong: true) == .stillLoading)
        #expect(resolve(health: .starting, options: nil, hasWaitedLong: true) == .stillLoading)
        #expect(resolve(health: .ready, options: options, hasWaitedLong: true) == nil)
        #expect(resolve(health: .starting, options: options, hasWaitedLong: true) == .stillLoading)
    }

    @Test func firstMatchWins() {
        let gone = PanelNotice.accountGone
        #expect(resolve(health: .signedOut, saveFailed: true) == .notSaved)
        #expect(resolve(health: .signedOut, pinned: gone) == .signedOut("Example"))
        #expect(resolve(health: .appTooOld, pinned: gone) == .appTooOld("Example"))
        #expect(resolve(health: .offline, pinned: gone) == gone)
        #expect(resolve(health: .offline, options: nil, pinned: gone) == gone)
        #expect(resolve(health: .offline, startWasPressed: true, pinned: gone) == gone)
    }

    @Test func aRepositoryThatIsNoLongerListedIsNamed() {
        let gone = NewThreadForm(
            options: options, saved: NewThreadDraft(repo: "example/old", mode: "fix"), lastUsedRepo: nil, linkRepo: nil)
        // The form falls back to a listed repository by itself; the model keeps the one that was picked.
        var kept = gone
        kept.selectRepository("example/old", options: options)
        #expect(resolve(form: kept) == .repositoryGone("example/old"))
    }

    @Test func anUnusableAccountAndASetupThatFailedAreNamed() {
        let unusable = ClaudeAccount(
            id: LenientID("1"), name: "Work", kind: "team", isDefault: true, usable: false, status: "limit")
        let noAccount = panelOptions(accounts: [unusable])
        let unusableForm = NewThreadForm(options: noAccount, saved: nil, lastUsedRepo: nil, linkRepo: nil)
        #expect(resolve(options: noAccount, form: unusableForm) == .accountUnusable("Work"))
        let failing = panelOptions(failedSetup: ["example/web"])
        let failedForm = NewThreadForm(options: failing, saved: nil, lastUsedRepo: "example/web", linkRepo: nil)
        #expect(resolve(options: failing, form: failedForm) == .setupFailed("example/web"))
    }

    @Test func missingThingsShowOnlyAfterStartWasPressed() {
        let noRepository = NewThreadForm(options: panelOptions(repos: []), saved: nil, lastUsedRepo: nil, linkRepo: nil)
        #expect(resolve(options: panelOptions(repos: []), form: noRepository) == nil)
        #expect(
            resolve(options: panelOptions(repos: []), form: noRepository, startWasPressed: true) == .missingRepository)
        #expect(resolve(hasText: false, startWasPressed: true) == .missingText)
        #expect(resolve(hasText: false) == nil)
    }
}
