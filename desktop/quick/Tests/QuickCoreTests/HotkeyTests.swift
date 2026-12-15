import Carbon.HIToolbox
import Foundation
import Testing

@testable import QuickCore

struct HotkeyTests {
    private let letterY: (UInt32) -> String? = { $0 == 16 ? "Y" : nil }
    private let command = UInt32(cmdKey)
    private let option = UInt32(optionKey)
    private let control = UInt32(controlKey)
    private let shift = UInt32(shiftKey)

    @Test func theDefaultIsOptionCommandY() {
        #expect(Hotkey.default.keyCode == 16)
        #expect(Hotkey.default.modifiers == option | command)
        #expect(Hotkey.default.isValid)
        #expect(Hotkey.default.label(keyName: letterY) == "⌥⌘Y")
    }

    @Test func theSymbolsComeInTheOrderOfMacOS() {
        let hotkey = Hotkey(keyCode: 16, modifiers: command | shift | option | control)
        #expect(hotkey.label(keyName: letterY) == "⌃⌥⇧⌘Y")
    }

    @Test func specialKeysHaveNames() {
        #expect(Hotkey(keyCode: 49, modifiers: control).label(keyName: letterY) == "⌃Space")
        #expect(Hotkey(keyCode: 36, modifiers: command).label(keyName: letterY) == "⌘Return")
        #expect(Hotkey(keyCode: 96, modifiers: 0).label(keyName: letterY) == "F5")
        #expect(Hotkey(keyCode: 126, modifiers: option).label(keyName: letterY) == "⌥Up Arrow")
    }

    @Test func aKeyWithoutACharacterOrNameShowsItsCode() {
        #expect(Hotkey(keyCode: 10, modifiers: command).label(keyName: letterY) == "⌘Key 10")
    }

    @Test func aLetterAloneIsRefused() {
        #expect(!Hotkey(keyCode: 16, modifiers: 0).isValid)
        #expect(!Hotkey(keyCode: 16, modifiers: shift).isValid)
    }

    @Test(arguments: [UInt32(cmdKey), UInt32(optionKey), UInt32(controlKey)])
    func commandOptionOrControlMakesItValid(modifier: UInt32) {
        #expect(Hotkey(keyCode: 16, modifiers: modifier).isValid)
        #expect(Hotkey(keyCode: 16, modifiers: modifier | UInt32(shiftKey)).isValid)
    }

    @Test func functionKeysAreValidWithoutAModifier() {
        let functionKeyCodes: [UInt32] = [
            122, 120, 99, 118, 96, 97, 98, 100, 101, 109, 103, 111, 105, 107, 113, 106, 64, 79, 80,
        ]
        for keyCode in functionKeyCodes {
            #expect(Hotkey(keyCode: keyCode, modifiers: 0).isValid)
        }
    }

    @Test func unknownModifierBitsAndKeyCodesAreRefused() {
        #expect(!Hotkey(keyCode: 16, modifiers: command | 0x8000).isValid)
        #expect(!Hotkey(keyCode: 500, modifiers: command).isValid)
    }
}

struct HotkeyHoldFilterTests {
    @Test func aPressWhileTheKeyIsHeldIsIgnored() {
        var filter = HotkeyHoldFilter()
        let accepted0 = filter.accepts(pressAt: 0, maxGap: 1)
        #expect(accepted0)
        let acceptedWhileHeld = filter.accepts(pressAt: 0.05, maxGap: 1)
        #expect(!acceptedWhileHeld)
        let acceptedLaterWhileHeld = filter.accepts(pressAt: 0.4, maxGap: 1)
        #expect(!acceptedLaterWhileHeld)
        filter.release()
        let acceptedAfterRelease = filter.accepts(pressAt: 0.5, maxGap: 1)
        #expect(acceptedAfterRelease)
    }

    @Test func aLostReleaseDoesNotBlockTheKeyForLong() {
        var filter = HotkeyHoldFilter()
        let accepted0 = filter.accepts(pressAt: 0, maxGap: 1)
        #expect(accepted0)
        let accepted5 = filter.accepts(pressAt: 5, maxGap: 1)
        #expect(accepted5)
    }

    @Test func theLimitIsTheCallers() {
        var filter = HotkeyHoldFilter()
        let first = filter.accepts(pressAt: 0, maxGap: 0.2)
        let second = filter.accepts(pressAt: 0.3, maxGap: 0.2)
        #expect(first)
        #expect(second)
    }
}

struct SymbolicHotkeyTests {
    private let command = UInt32(cmdKey)
    private let option = UInt32(optionKey)
    private let shift = UInt32(shiftKey)
    private let control = UInt32(controlKey)

    /// Entries as `CopySymbolicHotKeys` gives them: Carbon modifier values.
    private func entry(_ keyCode: Int, _ modifiers: Int, enabled: Bool = true) -> SymbolicHotkey? {
        SymbolicHotkey(keyCode: keyCode, modifiers: modifiers, isEnabled: enabled)
    }

    @Test func spotlightOnOptionCommandSpaceIsTaken() throws {
        let spotlight = try #require(entry(49, 2304))
        #expect(SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: option | command), by: [spotlight]))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: command), by: [spotlight]))
    }

    @Test func shiftCommandSpaceIsNotOptionCommandSpace() throws {
        let other = try #require(entry(49, 768))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: option | command), by: [other]))
        #expect(SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: shift | command), by: [other]))
    }

    @Test func theFunctionBitIsAlwaysSetOnAFunctionKey() throws {
        let f11 = try #require(entry(103, 131072))
        #expect(SymbolicHotkey.isTaken(Hotkey(keyCode: 103, modifiers: 0), by: [f11]))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 103, modifiers: shift), by: [f11]))
    }

    @Test func theFunctionBitCountsOnALetter() throws {
        let fnControlF = try #require(entry(3, 135168))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 3, modifiers: control), by: [fnControlF]))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 3, modifiers: 0), by: [fnControlF]))
    }

    @Test func anArrowIgnoresTheFunctionBitToo() throws {
        let arrow = try #require(entry(126, 131072 | 4096))
        #expect(SymbolicHotkey.isTaken(Hotkey(keyCode: 126, modifiers: control), by: [arrow]))
    }

    @Test func anEntryWithoutAKeyMatchesNothing() throws {
        let none = try #require(entry(65535, 0))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 16, modifiers: command), by: [none]))
    }

    @Test func aDisabledEntryIsNotInTheWay() throws {
        let disabled = try #require(entry(49, 2304, enabled: false))
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: option | command), by: [disabled]))
    }

    @Test func aValueThatIsNotAKeyCodeIsNoEntry() {
        #expect(entry(-1, 0) == nil)
        #expect(entry(49, -5) == nil)
    }
}
