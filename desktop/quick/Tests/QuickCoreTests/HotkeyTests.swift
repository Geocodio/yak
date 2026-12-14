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

    @Test func carbonModifiersBecomeTheFlagsOfTheSystemList() {
        let flags = Hotkey(keyCode: 49, modifiers: command | option | UInt32(controlKey) | UInt32(shiftKey))
            .cocoaModifiers
        #expect(flags == (1 << 20 | 1 << 19 | 1 << 18 | 1 << 17))
    }

    @Test func anEnabledSystemShortcutOnTheSameKeyIsTaken() {
        let spotlight = SymbolicHotkey(keyCode: 49, cocoaModifiers: 1 << 20, isEnabled: true)
        #expect(SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: command), by: [spotlight]))
    }

    @Test func aDisabledOrDifferentShortcutIsNotInTheWay() {
        let disabled = SymbolicHotkey(keyCode: 49, cocoaModifiers: 1 << 20, isEnabled: false)
        let other = SymbolicHotkey(keyCode: 49, cocoaModifiers: 1 << 20 | 1 << 19, isEnabled: true)
        #expect(!SymbolicHotkey.isTaken(Hotkey(keyCode: 49, modifiers: command), by: [disabled, other]))
    }

    @Test func theFunctionKeyFlagOfTheSystemListIsIgnored() {
        let entry = SymbolicHotkey(keyCode: 96, cocoaModifiers: 1 << 23, isEnabled: true)
        #expect(SymbolicHotkey.isTaken(Hotkey(keyCode: 96, modifiers: 0), by: [entry]))
    }
}
