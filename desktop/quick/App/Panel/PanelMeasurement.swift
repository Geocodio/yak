import AppKit
import Foundation

/// Measures how long the hotkey window takes from the press to the first character in its text view. It is part of
/// release builds, and runs only with the argument `--measure-quick-window` and either the environment variable
/// `YAK_QUICK_MEASURE=1` or the defaults key `allowQuickMeasurement`, so no one starts it by accident.
@MainActor
enum PanelMeasurement {
    static let runs = 20

    static var isRequested: Bool {
        CommandLine.arguments.contains("--measure-quick-window")
            && (ProcessInfo.processInfo.environment["YAK_QUICK_MEASURE"] == "1"
                || UserDefaults.standard.bool(forKey: "allowQuickMeasurement"))
    }

    /// Opens and closes the panel through `TaskPanel.toggle()`, which the hotkey calls, sends a key to the panel and
    /// waits until the text view holds it. Prints the minimum, median and maximum in milliseconds.
    static func run(panel: TaskPanel) async {
        var milliseconds: [Double] = []
        for _ in 0..<runs {
            let start = ContinuousClock.now
            panel.toggle()
            panel.send(keyEvent(windowNumber: panel.windowNumber))
            while panel.typedText.isEmpty, ContinuousClock.now - start < .seconds(1) { await Task.yield() }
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
            "runs \(runs): first \(format(milliseconds[0])) ms, min \(format(sorted[0])) ms, "
            + "median \(format((sorted[runs / 2 - 1] + sorted[runs / 2]) / 2)) ms, max \(format(sorted[runs - 1])) ms\n"
        FileHandle.standardOutput.write(Data(line.utf8))
    }

    private static func keyEvent(windowNumber: Int) -> NSEvent {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [], timestamp: ProcessInfo.processInfo.systemUptime,
            windowNumber: windowNumber, context: nil, characters: "a", charactersIgnoringModifiers: "a",
            isARepeat: false, keyCode: 0)!
    }
}
