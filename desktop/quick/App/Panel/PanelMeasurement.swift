import AppKit
import Foundation
import YakKit

/// Measures how long the hotkey window takes from the press to the first character in its text view. It is part of
/// release builds, and runs only with the argument `--measure-quick-window` and either the environment variable
/// `YAK_QUICK_MEASURE=1` or the defaults key `allowQuickMeasurement`, so no one starts it by accident.
@MainActor
enum PanelMeasurement {
    static let runs = 20

    /// A source with nothing in it: the measurement starts no session and reads no Keychain.
    static var source: FixedPanelSource {
        FixedPanelSource(
            options: nil,
            installations: [
                Instance(
                    url: URL(string: "https://yak.example.test")!, name: "Example", userName: "", lastUsedAt: Date())
            ])
    }

    static var isRequested: Bool {
        CommandLine.arguments.contains("--measure-quick-window")
            && (ProcessInfo.processInfo.environment["YAK_QUICK_MEASURE"] == "1"
                || UserDefaults.standard.bool(forKey: "allowQuickMeasurement"))
    }

    /// Opens and closes the panel through `TaskPanel.toggle()`, which the hotkey calls, waits until the panel is the key
    /// window, sends a key event to it, waits until the text view holds the character and the layers are committed.
    /// Prints the minimum, median and maximum in milliseconds.
    static func run(panel: TaskPanel) async {
        var milliseconds: [Double] = []
        var keyed = 0
        for _ in 0..<runs {
            let start = ContinuousClock.now
            panel.toggle()
            while !panel.isKeyWindow, ContinuousClock.now - start < .seconds(1) { await Task.yield() }
            if panel.isKeyWindow { keyed += 1 }
            panel.send(keyEvent(windowNumber: panel.windowNumber))
            while panel.typedText.isEmpty, ContinuousClock.now - start < .seconds(1) { await Task.yield() }
            // The character is drawn when the run loop has turned and the pending layer changes are committed.
            await drawn(panel)
            let elapsed = ContinuousClock.now - start
            milliseconds.append(
                Double(elapsed.components.attoseconds) / 1e15 + Double(elapsed.components.seconds) * 1000)
            panel.clearText()
            panel.toggle()
            try? await Task.sleep(for: .milliseconds(250))
        }
        let sorted = milliseconds.sorted()
        let format = { (value: Double) in String(format: "%.1f", value) }
        let line =
            "runs \(runs), key window reached in \(keyed): first \(format(milliseconds[0])) ms, min \(format(sorted[0])) ms, "
            + "median \(format((sorted[runs / 2 - 1] + sorted[runs / 2]) / 2)) ms, max \(format(sorted[runs - 1])) ms\n"
        FileHandle.standardOutput.write(Data(line.utf8))
    }

    private static func drawn(_ panel: TaskPanel) async {
        await withCheckedContinuation { continuation in
            DispatchQueue.main.async {
                MainActor.assumeIsolated {
                    panel.drawNow()
                    CATransaction.begin()
                    CATransaction.setCompletionBlock { continuation.resume() }
                    CATransaction.commit()
                }
            }
        }
    }

    private static func keyEvent(windowNumber: Int) -> NSEvent {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [], timestamp: ProcessInfo.processInfo.systemUptime,
            windowNumber: windowNumber, context: nil, characters: "a", charactersIgnoringModifiers: "a",
            isARepeat: false, keyCode: 0)!
    }
}
