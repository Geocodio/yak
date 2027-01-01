import AVFoundation
import SwiftUI
import VisionKit
import YakKit

/// Scans the QR code on the dashboard. Anything that is not a valid pairing link is ignored and
/// scanning goes on. Without a usable camera it explains why and offers the address route.
struct ScanCodeView: View {
    /// A found code is being paired. The camera stays, and looks for the next code when the pairing ended.
    let isPaused: Bool
    let onLink: (PairingLink) -> Void
    let onEnterAddress: () -> Void

    @State private var isScannerAvailable =
        DataScannerViewController.isSupported && DataScannerViewController.isAvailable
    @State private var isCameraDenied = false
    /// The place of the found code in the picture.
    @State private var code: CGRect?
    @State private var hasLight = AVCaptureDevice.default(for: .video)?.hasTorch ?? false
    @State private var isLightOn = false
    /// Hands over the found code once the frame has closed on it.
    @State private var handover: Task<Void, Never>?
    @Environment(\.scenePhase) private var scenePhase
    @Environment(\.openURL) private var openURL
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        Group {
            if isScannerAvailable { scanner } else { unavailable }
        }
        .navigationBarTitleDisplayMode(.inline)
        .toolbar {
            if isScannerAvailable, hasLight {
                ToolbarItem(placement: .primaryAction) {
                    Toggle(
                        "scan.light", systemImage: isLightOn ? "flashlight.on.fill" : "flashlight.off.fill",
                        isOn: $isLightOn)
                }
            }
        }
        .onChange(of: isLightOn) { _, isOn in setLight(isOn) }
        .onChange(of: isPaused) { _, isPaused in
            if !isPaused { code = nil }
        }
        // iOS turns the light off when the app leaves the screen.
        .onChange(of: scenePhase) { _, phase in if phase == .background { isLightOn = false } }
        .onDisappear {
            handover?.cancel()
            if isLightOn { setLight(false) }
        }
        .task {
            if DataScannerViewController.isSupported, AVCaptureDevice.authorizationStatus(for: .video) == .notDetermined
            {
                _ = await AVCaptureDevice.requestAccess(for: .video)
                isScannerAvailable = DataScannerViewController.isAvailable
            }
            isCameraDenied = AVCaptureDevice.authorizationStatus(for: .video) == .denied
        }
        .sensoryFeedback(.impact(weight: .light), trigger: code) { _, code in code != nil }
    }

    private var scanner: some View {
        ZStack(alignment: .bottom) {
            CodeScanner(
                isPaused: isPaused,
                onLink: { link, place in
                    code = place
                    // The frame closes on the code before the question comes.
                    handover = Task {
                        try? await Task.sleep(for: .milliseconds(reduceMotion ? 0 : 450))
                        guard !Task.isCancelled else { return }
                        onLink(link)
                    }
                }, onFailure: { isScannerAvailable = false }
            )
            .overlay { frame }
            .ignoresSafeArea()
            .accessibilityLabel(Text("scan.cameraLabel"))
            VStack(spacing: 10) {
                Text("scan.hint").padding(.horizontal, 18).padding(.vertical, 12)
                    .frame(maxWidth: .infinity).scannerGlass()
                Button(action: onEnterAddress) {
                    Text("scan.enterAddress").font(.yak(.headline)).padding(.horizontal, 18).padding(.vertical, 12)
                        .frame(maxWidth: .infinity)
                }
                .buttonStyle(.plain).scannerGlass(isInteractive: true)
            }
            .multilineTextAlignment(.center)
            .frame(maxWidth: 420)
            .padding(24)
            .opacity(code == nil ? 1 : 0)
            .animation(.easeOut(duration: 0.2), value: code == nil)
        }
    }

    /// Four corners in the middle of the picture, which close around the code.
    private var frame: some View {
        GeometryReader { picture in
            let side = min(250, min(picture.size.width, picture.size.height) * 0.6)
            let middle = CGRect(
                x: (picture.size.width - side) / 2, y: (picture.size.height - side) / 2 - 20, width: side, height: side)
            let place = code ?? middle
            ScanCorners()
                .stroke(
                    code == nil ? Color.white : Color(.sRGB, red: 0.953, green: 0.78, blue: 0.4),
                    style: StrokeStyle(lineWidth: code == nil ? 3.5 : 5, lineCap: .round)
                )
                .frame(width: place.width, height: place.height)
                .position(x: place.midX, y: place.midY)
                .animation(reduceMotion ? nil : .bouncy(duration: 0.35), value: code)
        }
        .allowsHitTesting(false)
        .accessibilityHidden(true)
    }

    private var unavailable: some View {
        LandPage {
            VStack(spacing: 22) {
                LandMessage(title: "scan.unavailable.title", detail: "scan.unavailable.body")
                VStack(spacing: 10) {
                    if isCameraDenied {
                        Button("settings.notify.openSettings") {
                            if let url = URL(string: UIApplication.openSettingsURLString) { openURL(url) }
                        }
                        .buttonStyle(PrimaryButtonStyle())
                        Button("scan.enterAddress", action: onEnterAddress).buttonStyle(LandButtonStyle())
                    } else {
                        Button("scan.enterAddress", action: onEnterAddress).buttonStyle(PrimaryButtonStyle())
                    }
                }
            }
        }
    }

    private func setLight(_ isOn: Bool) {
        guard let camera = AVCaptureDevice.default(for: .video), camera.hasTorch else { return }
        do {
            try camera.lockForConfiguration()
            camera.torchMode = isOn ? .on : .off
            camera.unlockForConfiguration()
        } catch { isLightOn = false }
    }
}

/// The four rounded corners of a square.
private struct ScanCorners: Shape {
    func path(in rect: CGRect) -> Path {
        let arm = min(rect.width, rect.height) * 0.2
        let radius = arm / 2
        var path = Path()
        for turn in 0..<4 {
            var corner = Path()
            corner.move(to: CGPoint(x: 0, y: arm))
            corner.addLine(to: CGPoint(x: 0, y: radius))
            corner.addQuadCurve(to: CGPoint(x: radius, y: 0), control: .zero)
            corner.addLine(to: CGPoint(x: arm, y: 0))
            let isRight = turn == 1 || turn == 2
            let isLow = turn >= 2
            path.addPath(
                corner,
                transform: CGAffineTransform(
                    a: isRight ? -1 : 1, b: 0, c: 0, d: isLow ? -1 : 1, tx: isRight ? rect.maxX : rect.minX,
                    ty: isLow ? rect.maxY : rect.minY))
        }
        return path
    }
}

private struct CodeScanner: UIViewControllerRepresentable {
    let isPaused: Bool
    let onLink: (PairingLink, CGRect) -> Void
    let onFailure: () -> Void

    func makeCoordinator() -> Coordinator { Coordinator(onLink: onLink, onFailure: onFailure) }

    func makeUIViewController(context: Context) -> DataScannerViewController {
        let scanner = DataScannerViewController(
            recognizedDataTypes: [.barcode(symbologies: [.qr])], qualityLevel: .balanced,
            recognizesMultipleItems: false, isHighFrameRateTrackingEnabled: false, isHighlightingEnabled: false)
        scanner.delegate = context.coordinator
        return scanner
    }

    func updateUIViewController(_ scanner: DataScannerViewController, context: Context) {
        if context.coordinator.isPaused, !isPaused { context.coordinator.gate.open() }
        context.coordinator.isPaused = isPaused
        guard !scanner.isScanning else { return }
        do { try scanner.startScanning() } catch { onFailure() }
    }

    static func dismantleUIViewController(_ scanner: DataScannerViewController, coordinator: Coordinator) {
        scanner.stopScanning()
    }

    @MainActor final class Coordinator: NSObject, DataScannerViewControllerDelegate {
        let onLink: (PairingLink, CGRect) -> Void
        let onFailure: () -> Void
        var isPaused = false
        var gate = ScanGate()

        init(onLink: @escaping (PairingLink, CGRect) -> Void, onFailure: @escaping () -> Void) {
            self.onLink = onLink
            self.onFailure = onFailure
        }

        func dataScanner(
            _ scanner: DataScannerViewController,
            becameUnavailableWithError error: DataScannerViewController.ScanningUnavailable
        ) {
            onFailure()
        }

        func dataScanner(
            _ scanner: DataScannerViewController, didAdd items: [RecognizedItem], allItems: [RecognizedItem]
        ) {
            report(items)
        }

        func dataScanner(
            _ scanner: DataScannerViewController, didUpdate items: [RecognizedItem], allItems: [RecognizedItem]
        ) {
            report(items)
        }

        func dataScanner(
            _ scanner: DataScannerViewController, didRemove items: [RecognizedItem], allItems: [RecognizedItem]
        ) {
            for case .barcode(let barcode) in items {
                if let payload = barcode.payloadStringValue { gate.left(payload, at: .now) }
            }
        }

        private func report(_ items: [RecognizedItem]) {
            for case .barcode(let barcode) in items {
                guard let payload = barcode.payloadStringValue, let url = URL(string: payload),
                    let link = PairingLink(url: url), gate.accepts(payload, at: .now)
                else { continue }
                let corners = [
                    barcode.bounds.topLeft, barcode.bounds.topRight, barcode.bounds.bottomLeft,
                    barcode.bounds.bottomRight,
                ]
                onLink(link, ScanFrame.around(corners))
                return
            }
        }
    }
}

/// Lets one code through at a time. A code whose card the person closed counts again only after it was out of the
/// picture, so the card does not come straight back.
struct ScanGate {
    /// The camera loses a code for a moment when the hand shakes.
    private static let awaySeconds: TimeInterval = 1

    private var isOpen = true
    private var last: String?
    private var leftAt: Date?

    mutating func open() { isOpen = true }

    mutating func left(_ code: String, at now: Date) { if code == last { leftAt = now } }

    mutating func accepts(_ code: String, at now: Date) -> Bool {
        let wasAway = leftAt.map { now.timeIntervalSince($0) >= Self.awaySeconds } ?? false
        if code == last, !isOpen || !wasAway {
            leftAt = nil
            return false
        }
        guard isOpen else { return false }
        isOpen = false
        last = code
        leftAt = nil
        return true
    }
}

enum ScanFrame {
    /// The square around a code, with a little air.
    static func around(_ corners: [CGPoint]) -> CGRect {
        guard let left = corners.map(\.x).min(), let right = corners.map(\.x).max(),
            let top = corners.map(\.y).min(), let bottom = corners.map(\.y).max()
        else { return .zero }
        let side = max(right - left, bottom - top) * 1.2
        return CGRect(x: (left + right - side) / 2, y: (top + bottom - side) / 2, width: side, height: side)
    }
}

extension View {
    fileprivate func scannerGlass(isInteractive: Bool = false) -> some View {
        #if os(visionOS)
            glassBackgroundEffect()
        #else
            glassEffect(isInteractive ? .regular.interactive() : .regular)
        #endif
    }
}
