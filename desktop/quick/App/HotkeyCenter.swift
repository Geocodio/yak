import Carbon.HIToolbox
import Foundation
import QuickCore

enum HotkeyProblem: Equatable {
    case takenByAnotherApp
    case notAllowed
}

/// Registers the one global hotkey of the app with Carbon, which needs no permission. A new hotkey replaces the old one
/// only after the system accepted it, so a refused one leaves the old one working.
@MainActor
final class HotkeyCenter {
    var onPress: () -> Void = {}

    private static let signature: OSType = 0x5951_484B  // "YQHK"
    private var reference: EventHotKeyRef?
    private var handlerReference: EventHandlerRef?
    private var registered: Hotkey?
    private var hold = HotkeyHoldFilter()

    init() {
        let kinds = [
            EventTypeSpec(eventClass: OSType(kEventClassKeyboard), eventKind: UInt32(kEventHotKeyPressed)),
            EventTypeSpec(eventClass: OSType(kEventClassKeyboard), eventKind: UInt32(kEventHotKeyReleased)),
        ]
        InstallEventHandler(
            GetApplicationEventTarget(),
            { _, event, userData in
                guard let event, let userData else { return OSStatus(eventNotHandledErr) }
                let kind = GetEventKind(event)
                let center = Unmanaged<HotkeyCenter>.fromOpaque(userData).takeUnretainedValue()
                MainActor.assumeIsolated { center.handle(kind: kind) }
                return noErr
            }, kinds.count, kinds, Unmanaged.passUnretained(self).toOpaque(), &handlerReference)
    }

    /// Makes `hotkey` the global hotkey. Returns nil when it works, or why it does not; then the hotkey that worked
    /// before still does.
    func register(_ hotkey: Hotkey) -> HotkeyProblem? {
        guard hotkey.isValid else { return .notAllowed }
        if hotkey == registered { return nil }
        var newReference: EventHotKeyRef?
        let identifier = EventHotKeyID(signature: Self.signature, id: 1)
        let status = RegisterEventHotKey(
            hotkey.keyCode, hotkey.modifiers, identifier, GetApplicationEventTarget(), 0, &newReference)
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
        } else if hold.accepts(pressAt: ProcessInfo.processInfo.systemUptime) {
            onPress()
        }
    }
}
