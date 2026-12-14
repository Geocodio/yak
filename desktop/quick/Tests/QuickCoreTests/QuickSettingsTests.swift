import Carbon.HIToolbox
import Foundation
import Testing

@testable import QuickCore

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
        #expect(!settings.opensAtLogin)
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

    @Test func opensAtLoginIsStored() {
        let defaults = makeDefaults()
        QuickSettings(defaults: defaults).opensAtLogin = true
        #expect(QuickSettings(defaults: defaults).opensAtLogin)
    }
}
