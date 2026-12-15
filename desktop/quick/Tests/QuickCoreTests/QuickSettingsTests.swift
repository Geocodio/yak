import Carbon.HIToolbox
import Foundation
import Testing

@testable import QuickCore
@testable import YakKit

struct QuickSettingsTests {
    private func makeDefaults() -> UserDefaults {
        let suite = "quick-settings-tests-\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite)!
        defaults.removePersistentDomain(forName: suite)
        return defaults
    }

    @Test func nothingStoredGivesTheDefaults() {
        let settings = QuickSettings(defaults: makeDefaults())
        #expect(settings.hotkey == .default)
    }

    @Test func aHotkeyIsStoredAndRead() {
        let defaults = makeDefaults()
        let hotkey = Hotkey(keyCode: 49, modifiers: UInt32(controlKey))
        QuickSettings(defaults: defaults).hotkey = hotkey
        #expect(QuickSettings(defaults: defaults).hotkey == hotkey)
    }

    @Test func aBrokenStoredValueGivesTheDefault() {
        let defaults = makeDefaults()
        defaults.set(Data("not json".utf8), forKey: QuickSettings.hotkeyKey)
        #expect(QuickSettings(defaults: defaults).hotkey == .default)
        defaults.set("a string", forKey: QuickSettings.hotkeyKey)
        #expect(QuickSettings(defaults: defaults).hotkey == .default)
    }

    @Test func aStoredHotkeyThatIsNotValidGivesTheDefault() {
        let defaults = makeDefaults()
        let letterAlone = try! JSONEncoder().encode(Hotkey(keyCode: 16, modifiers: 0))
        defaults.set(letterAlone, forKey: QuickSettings.hotkeyKey)
        #expect(QuickSettings(defaults: defaults).hotkey == .default)
    }

    @Test func aHotkeyThatIsNotValidIsNotStored() {
        let defaults = makeDefaults()
        let settings = QuickSettings(defaults: defaults)
        let valid = Hotkey(keyCode: 49, modifiers: UInt32(controlKey))
        settings.hotkey = valid
        settings.hotkey = Hotkey(keyCode: 16, modifiers: 0)
        #expect(settings.hotkey == valid)
    }
}

@MainActor private final class FakeLoginItem: LoginItemControl {
    var state: LoginItemState
    var failure: (any Error)?
    private(set) var calls: [String] = []

    init(_ state: LoginItemState) { self.state = state }

    func enable() throws {
        calls.append("enable")
        if let failure { throw failure }
        state = .enabled
    }

    func disable() throws {
        calls.append("disable")
        if let failure { throw failure }
        state = .disabled
    }
}

private struct LoginRefused: Error {}

@MainActor struct SettingsModelTests {
    private let control = UInt32(controlKey)

    private func makeDefaults() -> UserDefaults {
        let suite = "settings-model-tests-\(UUID().uuidString)"
        let defaults = UserDefaults(suiteName: suite)!
        defaults.removePersistentDomain(forName: suite)
        return defaults
    }

    private func makeModel(
        defaults: UserDefaults, loginItem: FakeLoginItem = FakeLoginItem(.disabled),
        register: @escaping (Hotkey) -> HotkeyProblem? = { _ in nil }
    ) -> SettingsModel {
        let sessions = QuickSessions(
            instances: InstanceStore(defaults: Memory(), tokens: InMemoryTokenStore(), now: { Date() }),
            tokens: InMemoryTokenStore(), defaults: Memory(),
            makeEnvironment: { fatalError("no session starts here") }, networkUpdates: { AsyncStream { _ in } })
        return SettingsModel(
            sessions: sessions, settings: QuickSettings(defaults: defaults), loginItem: loginItem,
            registerHotkey: register)
    }

    @Test func aNewHotkeyIsRegisteredAndStored() {
        let defaults = makeDefaults()
        let model = makeModel(defaults: defaults)
        let hotkey = Hotkey(keyCode: 49, modifiers: control)
        model.chooseHotkey(hotkey)
        #expect(model.hotkey == hotkey)
        #expect(model.hotkeyProblem == nil)
        #expect(QuickSettings(defaults: defaults).hotkey == hotkey)
    }

    @Test func aHotkeyThatCannotBeRegisteredKeepsTheOldOne() {
        let defaults = makeDefaults()
        let model = makeModel(defaults: defaults, register: { _ in .takenByAnotherApp })
        model.chooseHotkey(Hotkey(keyCode: 49, modifiers: control))
        #expect(model.hotkey == .default)
        #expect(QuickSettings(defaults: defaults).hotkey == .default)
        #expect(model.hotkeyProblem == .takenByAnotherApp)
        #expect(model.hotkeyMessage == "Another app uses this hotkey. Pick a different one.")
    }

    @Test func aGoodHotkeyClearsTheProblem() {
        var answers: [HotkeyProblem?] = [.takenByAnotherApp, nil]
        let model = makeModel(defaults: makeDefaults(), register: { _ in answers.removeFirst() })
        model.chooseHotkey(Hotkey(keyCode: 49, modifiers: control))
        model.chooseHotkey(Hotkey(keyCode: 50, modifiers: control))
        #expect(model.hotkeyProblem == nil)
        #expect(model.hotkeyMessage == nil)
        #expect(model.hotkey.keyCode == 50)
    }

    @Test func aHotkeyThatIsNotAllowedSaysSo() {
        let model = makeModel(defaults: makeDefaults())
        model.chooseHotkey(Hotkey(keyCode: 16, modifiers: 0))
        #expect(model.hotkeyProblem == .notAllowed)
        #expect(model.hotkey == .default)
    }

    @Test func openAtLoginShowsTheStateOfTheSystem() {
        let item = FakeLoginItem(.enabled)
        let model = makeModel(defaults: makeDefaults(), loginItem: item)
        #expect(model.opensAtLogin)
        item.state = .disabled
        model.refreshLoginItem()
        #expect(!model.opensAtLogin)
    }

    @Test func switchingOpenAtLoginCallsTheSystem() {
        let item = FakeLoginItem(.disabled)
        let model = makeModel(defaults: makeDefaults(), loginItem: item)
        model.setOpensAtLogin(true)
        #expect(model.opensAtLogin)
        model.setOpensAtLogin(false)
        #expect(!model.opensAtLogin)
        #expect(item.calls == ["enable", "disable"])
    }

    @Test func theLoginItemIsRegisteredOnTheFirstRunOnly() {
        let defaults = makeDefaults()
        let item = FakeLoginItem(.disabled)
        QuickSettings(defaults: defaults).registerLoginItemOnFirstRun(item)
        #expect(item.state == .enabled)
        try? item.disable()
        QuickSettings(defaults: defaults).registerLoginItemOnFirstRun(item)
        #expect(item.state == .disabled)
        #expect(item.calls == ["enable", "disable"])
    }

    @Test func aRefusedFirstRegistrationIsNotTriedAgain() {
        let defaults = makeDefaults()
        let item = FakeLoginItem(.disabled)
        item.failure = LoginRefused()
        QuickSettings(defaults: defaults).registerLoginItemOnFirstRun(item)
        item.failure = nil
        QuickSettings(defaults: defaults).registerLoginItemOnFirstRun(item)
        #expect(item.state == .disabled)
    }

    @Test func aRefusedLoginItemShowsWhatTheSystemHas() {
        let item = FakeLoginItem(.disabled)
        item.failure = LoginRefused()
        let model = makeModel(defaults: makeDefaults(), loginItem: item)
        model.setOpensAtLogin(true)
        #expect(!model.opensAtLogin)
        #expect(model.loginItemMessage == "macOS did not allow it. Check System Settings, General, Login Items.")
    }

    @Test func aLoginItemThatNeedsApprovalIsOffAndSaysWhere() {
        let model = makeModel(defaults: makeDefaults(), loginItem: FakeLoginItem(.needsApproval))
        #expect(!model.opensAtLogin)
        #expect(model.loginItemMessage == "Allow this app in System Settings, General, Login Items.")
    }

    @Test func pickingTheStoredHotkeyAgainRegistersItAfterALaunchFailure() {
        var registered: [Hotkey] = []
        let model = makeModel(
            defaults: makeDefaults(),
            register: {
                registered.append($0)
                return nil
            })
        model.reportHotkeyProblem(.takenByAnotherApp)
        model.chooseHotkey(.default)
        #expect(registered == [.default])
        #expect(model.hotkeyProblem == nil)
    }

    @Test func pickingTheWorkingHotkeyAgainRegistersNothing() {
        var calls = 0
        let model = makeModel(
            defaults: makeDefaults(),
            register: { _ in
                calls += 1
                return nil
            })
        model.chooseHotkey(.default)
        #expect(calls == 0)
    }

    @Test func aHotkeyThatIsNotAllowedHasItsOwnText() {
        let model = makeModel(defaults: makeDefaults())
        model.chooseHotkey(Hotkey(keyCode: 16, modifiers: 0))
        #expect(
            model.hotkeyMessage == "This hotkey cannot be used. Pick one with Command, Option or Control.")
    }

    @Test func aLoginItemThatTurnedOnClearsTheFailure() {
        let item = FakeLoginItem(.disabled)
        item.failure = LoginRefused()
        let model = makeModel(defaults: makeDefaults(), loginItem: item)
        model.setOpensAtLogin(true)
        #expect(model.loginItemMessage != nil)
        item.state = .enabled
        model.refreshLoginItem()
        #expect(model.loginItemMessage == nil)
    }
}

struct HotkeyListeningTests {
    private let command = UInt32(cmdKey)

    @Test func aKeyWithAModifierIsChosen() {
        let hotkey = Hotkey(keyCode: 16, modifiers: command)
        #expect(HotkeyListening.outcome(for: hotkey, isOwnShortcut: false) == .choose(hotkey))
    }

    @Test func aFunctionKeyAloneIsChosen() {
        let hotkey = Hotkey(keyCode: 96, modifiers: 0)
        #expect(HotkeyListening.outcome(for: hotkey, isOwnShortcut: false) == .choose(hotkey))
    }

    @Test func aKeyWithoutAStrongModifierIsIgnoredAndListeningGoesOn() {
        #expect(HotkeyListening.outcome(for: Hotkey(keyCode: 16, modifiers: 0), isOwnShortcut: false) == .ignore)
        let shift = Hotkey(keyCode: 16, modifiers: UInt32(shiftKey))
        #expect(HotkeyListening.outcome(for: shift, isOwnShortcut: false) == .ignore)
    }

    @Test func escapeCancelsAndTabLeavesTheField() {
        #expect(HotkeyListening.outcome(for: Hotkey(keyCode: 53, modifiers: 0), isOwnShortcut: false) == .cancel)
        #expect(
            HotkeyListening.outcome(for: Hotkey(keyCode: 48, modifiers: 0), isOwnShortcut: false) == .leave)
    }

    @Test func shiftTabAlsoLeavesTheField() {
        let backwards = Hotkey(keyCode: 48, modifiers: UInt32(shiftKey))
        #expect(HotkeyListening.outcome(for: backwards, isOwnShortcut: false) == .leave)
    }

    @Test func theShortcutsOfTheAppGoToTheApp() {
        let close = Hotkey(keyCode: 13, modifiers: command)
        #expect(HotkeyListening.outcome(for: close, isOwnShortcut: true) == .pass)
    }
}
