import AppKit
import Carbon.HIToolbox
import QuickCore
import SwiftUI

/// The hotkey as key caps. A click starts listening: the next key with a modifier (or a function key) is the new
/// hotkey, Escape cancels. The window of this app is the key window while listening, so no other app sees the key.
struct HotkeyField: View {
    let hotkey: Hotkey
    let choose: (Hotkey) -> Void

    @State private var isListening = false
    @State private var monitor: Any?

    var body: some View {
        Button {
            isListening ? stopListening() : startListening()
        } label: {
            if isListening {
                Text("Press the new hotkey")
                    .font(.system(size: 12))
                    .foregroundStyle(Theme.textMuted)
                    .padding(.horizontal, 8)
                    .frame(height: 22)
                    .overlay(RoundedRectangle(cornerRadius: 5).stroke(Theme.accent, lineWidth: 1.5))
            } else {
                HStack(spacing: 4) {
                    ForEach(Array(Self.caps(of: hotkey).enumerated()), id: \.offset) { _, cap in
                        Text(cap)
                            .font(.system(size: 12))
                            .foregroundStyle(Theme.textMuted)
                            .padding(.horizontal, 5)
                            .frame(minWidth: 22, minHeight: 22)
                            .background(Theme.panel, in: RoundedRectangle(cornerRadius: 5))
                            .overlay(RoundedRectangle(cornerRadius: 5).stroke(Theme.secondaryButtonBorder))
                    }
                }
            }
        }
        .buttonStyle(.plain)
        .accessibilityLabel(Text("New task hotkey"))
        .accessibilityValue(Text(hotkey.label))
        .accessibilityHint(Text("Press to choose a different hotkey"))
        .onDisappear { stopListening() }
    }

    /// The modifier symbols and then the key, each in its own cap.
    static func caps(of hotkey: Hotkey) -> [String] {
        let label = hotkey.label
        let symbols = label.prefix { "⌃⌥⇧⌘".contains($0) }
        return symbols.map(String.init) + [String(label.dropFirst(symbols.count))]
    }

    private func startListening() {
        isListening = true
        monitor = NSEvent.addLocalMonitorForEvents(matching: .keyDown) { event in
            MainActor.assumeIsolated { handle(event) } ? nil : event
        }
    }

    private func stopListening() {
        isListening = false
        if let monitor { NSEvent.removeMonitor(monitor) }
        monitor = nil
    }

    /// True when the key was meant for the field and goes no further.
    private func handle(_ event: NSEvent) -> Bool {
        guard isListening else { return false }
        let flags = event.modifierFlags.intersection(.deviceIndependentFlagsMask)
        var modifiers: UInt32 = 0
        if flags.contains(.command) { modifiers |= UInt32(cmdKey) }
        if flags.contains(.option) { modifiers |= UInt32(optionKey) }
        if flags.contains(.control) { modifiers |= UInt32(controlKey) }
        if flags.contains(.shift) { modifiers |= UInt32(shiftKey) }
        let candidate = Hotkey(keyCode: UInt32(event.keyCode), modifiers: modifiers)
        switch HotkeyListening.outcome(for: candidate, isOwnShortcut: CommandKey.shortcut(for: event) != nil) {
        case .choose(let hotkey):
            stopListening()
            choose(hotkey)
            return true
        case .cancel:
            stopListening()
            return true
        case .leave:
            stopListening()
            return false
        case .ignore: return true
        case .pass: return false
        }
    }
}
