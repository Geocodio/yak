import AppKit
import Carbon.HIToolbox
import Foundation
import QuickCore

enum HotkeyProblem: Equatable {
    case takenByAnotherApp
    case notAllowed
}

private let hotkeySignature: OSType = 0x5951_484B  // "YQHK"
private let hotkeyIdentifier: UInt32 = 1

/// Registers the one global hotkey of the app with Carbon, which needs no permission. A new hotkey replaces the old one
/// only after the system accepted it, so a refused one leaves the old one working.
///
/// What it can tell: the registration is exclusive, so a key that another app registered exclusively is refused
/// (`takenByAnotherApp`), and so is a key that an enabled shortcut of macOS itself uses. What it cannot tell: an app
/// that registered the same key without the exclusive option is not detected, and our exclusive registration then
/// takes the key from it: the Carbon header says an exclusive registration stops normal registrants from receiving it.
/// An app that watches keys by another means (an event tap) is not detected and still sees the key.
@MainActor
final class HotkeyCenter {
    var onPress: () -> Void = {}

    private let systemShortcuts: () -> [SymbolicHotkey]
    private nonisolated(unsafe) var reference: EventHotKeyRef?
    private nonisolated(unsafe) var handlerReference: EventHandlerRef?
    private var handlerStatus: OSStatus = noErr
    private var registered: Hotkey?
    private var hold = HotkeyHoldFilter()

    init(systemShortcuts: @escaping () -> [SymbolicHotkey] = SymbolicHotkey.system) {
        self.systemShortcuts = systemShortcuts
        let kinds = [
            EventTypeSpec(eventClass: OSType(kEventClassKeyboard), eventKind: UInt32(kEventHotKeyPressed)),
            EventTypeSpec(eventClass: OSType(kEventClassKeyboard), eventKind: UInt32(kEventHotKeyReleased)),
        ]
        var installed: EventHandlerRef?
        handlerStatus = OSStatus(eventInternalErr)
        let status = InstallEventHandler(
            GetApplicationEventTarget(),
            { _, event, userData in
                guard let event, let userData else { return OSStatus(eventNotHandledErr) }
                var identifier = EventHotKeyID()
                let status = GetEventParameter(
                    event, EventParamName(kEventParamDirectObject), EventParamType(typeEventHotKeyID), nil,
                    MemoryLayout<EventHotKeyID>.size, nil, &identifier)
                guard status == noErr, identifier.signature == hotkeySignature, identifier.id == hotkeyIdentifier
                else { return OSStatus(eventNotHandledErr) }
                let kind = GetEventKind(event)
                let center = Unmanaged<HotkeyCenter>.fromOpaque(userData).takeUnretainedValue()
                MainActor.assumeIsolated { center.handle(kind: kind) }
                return noErr
            }, kinds.count, kinds, Unmanaged.passUnretained(self).toOpaque(), &installed)
        handlerStatus = status
        handlerReference = installed
    }

    deinit {
        if let reference { UnregisterEventHotKey(reference) }
        if let handlerReference { RemoveEventHandler(handlerReference) }
    }

    /// Makes `hotkey` the global hotkey. Returns nil when it works, or why it does not; then the hotkey that worked
    /// before still does.
    func register(_ hotkey: Hotkey) -> HotkeyProblem? {
        guard hotkey.isValid, handlerStatus == noErr else { return .notAllowed }
        if hotkey == registered { return nil }
        if SymbolicHotkey.isTaken(hotkey, by: systemShortcuts()) { return .takenByAnotherApp }
        var newReference: EventHotKeyRef?
        let identifier = EventHotKeyID(signature: hotkeySignature, id: hotkeyIdentifier)
        let status = RegisterEventHotKey(
            hotkey.keyCode, hotkey.modifiers, identifier, GetApplicationEventTarget(),
            OptionBits(kEventHotKeyExclusive), &newReference)
        guard status == noErr, let newReference else {
            return status == OSStatus(eventHotKeyExistsErr) ? .takenByAnotherApp : .notAllowed
        }
        if let reference { UnregisterEventHotKey(reference) }
        reference = newReference
        registered = hotkey
        return nil
    }

    func unregister() {
        if let reference { UnregisterEventHotKey(reference) }
        reference = nil
        registered = nil
        hold.release()
    }

    private func handle(kind: UInt32) {
        if kind == UInt32(kEventHotKeyReleased) {
            hold.release()
            return
        }
        // A held key stays quiet for as long as one repeat delay of the system, with some room.
        let maxGap = NSEvent.keyRepeatDelay * 1.5 + 0.1
        if hold.accepts(pressAt: ProcessInfo.processInfo.systemUptime, maxGap: maxGap) { onPress() }
    }
}
