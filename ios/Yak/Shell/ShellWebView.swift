import SwiftUI
import UIKit
import UIKit.UIGestureRecognizerSubclass
import WebKit
import YakKit

struct ShellWebView: UIViewRepresentable {
    let model: ShellModel
    let dataStore: WKWebsiteDataStore

    func makeUIView(context: Context) -> WKWebView {
        if let existing = model.page as? ShellWebPage { return existing.webView }
        let page = ShellWebPage(model: model, dataStore: dataStore)
        model.page = page
        return page.webView
    }

    func updateUIView(_ webView: WKWebView, context: Context) {}
}

/// The web view of a Yak and everything it reports to its model.
@MainActor
final class ShellWebPage: NSObject, ShellPage {
    /// The name the web app looks for to offer "App settings".
    static let handlerName = "yakApp"

    /// iOS zooms in on a text field with small letters, which pushes the send button off the screen. A largest scale of 1
    /// stops that, and `ignoresViewportScaleLimits` keeps the zoom with two fingers.
    private static let keepsScale = """
        const viewport = document.querySelector('meta[name=viewport]');
        if (viewport && !viewport.content.includes('maximum-scale')) { viewport.content += ', maximum-scale=1'; }
        """

    /// Tells the web app what this app can do and, in a pane's window, which pane to show. It runs before the page's own
    /// scripts on every load. `PaneWindow` lets only small letters into the name.
    private static func introduction(of model: ShellModel) -> String {
        var lines: [String] = []
        if UIApplication.shared.supportsMultipleScenes { lines.append("window.yakAppOpensPanes = true;") }
        if let pane = model.pane { lines.append("window.name = '\(pane.windowName)';") }
        return lines.joined(separator: "\n")
    }

    /// The page says that it shows before its scripts have drawn anything. `summit` is set by `Land.tsx`.
    private static let findsLand = """
        const end = performance.now() + 1500;
        while (performance.now() < end) {
            const land = document.querySelector('[data-testid=start-land][data-summit-x]');
            if (land) {
                const edge = land.getBoundingClientRect();
                const { summitX, summitY, scale } = land.dataset;
                const [x, y] = [edge.left + Number(summitX), edge.top + Number(summitY)];
                // Around the summit lies only what holds the whole column, unless a part of the page covers the yak.
                const column = document.querySelector('[data-testid=start-screen]');
                const isCovered = !document.elementFromPoint(x, y - 20)?.contains(column);
                return { x, y, scale: Number(scale), isCovered };
            }
            const app = document.getElementById('app');
            if (app ? app.childElementCount > 0 : document.readyState !== 'loading') { return null; }
            await new Promise((done) => setTimeout(done, 30));
        }
        return null;
        """

    let webView: WKWebView
    private weak var model: ShellModel?
    private var observations: [NSKeyValueObservation] = []
    private var downloads: [WKDownload: URL] = [:]
    /// WebKit reports a click by a script as a tap, so a tap counts only right after a touch.
    private var taps = RecentTouchGate()
    /// Lets one page leave the app after a touch. It is used up only then, because a tapped link can redirect first.
    private var exits = RecentTouchGate()
    /// The next load comes from a tapped link. A tap on a link within the page starts none.
    private var isTapNext = false
    /// While a tapped link loads, its server may redirect to another site, but not for ever.
    private var tapLoadsUntil: ContinuousClock.Instant?
    /// No question about leaving the app shows while one is open, or after a "no" until the next page.
    private var asksToLeave = true

    init(model: ShellModel, dataStore: WKWebsiteDataStore) {
        self.model = model
        let configuration = WKWebViewConfiguration()
        configuration.websiteDataStore = dataStore
        // The server redeems a code only for a user agent that names the app.
        configuration.applicationNameForUserAgent = "YakApp/\(DeviceDescription.appVersion())"
        configuration.allowsInlineMediaPlayback = true
        configuration.ignoresViewportScaleLimits = true
        // The web app opens some windows after it asked the server. A preview runs the code of a branch and may not.
        configuration.preferences.javaScriptCanOpenWindowsAutomatically = model.kind == .yak
        webView =
            model.kind == .yak
            ? BarlessWebView(frame: .zero, configuration: configuration)
            : WKWebView(frame: .zero, configuration: configuration)
        super.init()
        if model.kind == .yak {
            configuration.userContentController.add(WeakMessageHandler(self), name: Self.handlerName)
            configuration.userContentController.addUserScript(
                WKUserScript(
                    source: Self.introduction(of: model), injectionTime: .atDocumentStart, forMainFrameOnly: true))
            configuration.userContentController.addUserScript(
                WKUserScript(source: Self.keepsScale, injectionTime: .atDocumentEnd, forMainFrameOnly: true))
        }
        webView.navigationDelegate = self
        webView.uiDelegate = self
        webView.allowsBackForwardNavigationGestures = true
        let recorder = TouchRecorder(target: nil, action: nil)
        recorder.onTouch = { [weak self] in
            self?.taps.touched(at: .now)
            self?.exits.touched(at: .now)
        }
        webView.addGestureRecognizer(recorder)
        // The web app keeps clear of the edges by itself.
        webView.scrollView.contentInsetAdjustmentBehavior = model.kind == .yak ? .never : .automatic
        let background = UIColor(Color.yakBackground)
        webView.isOpaque = false
        webView.backgroundColor = background
        webView.scrollView.backgroundColor = background
        webView.accessibilityIdentifier = model.kind == .yak ? "shell.page" : "over.page"
        #if DEBUG
            webView.isInspectable = true
        #endif
        observations = [
            webView.observe(\.url) { [weak model] view, _ in
                MainActor.assumeIsolated { model?.addressChanged(view.url) }
            },
            webView.observe(\.themeColor) { [weak model] view, _ in
                MainActor.assumeIsolated {
                    model?.colorChanged(view.themeColor?.cgColor)
                    // It shows below the page above the keyboard. A light page can be on a dark phone.
                    view.backgroundColor = view.themeColor ?? background
                    view.scrollView.backgroundColor = view.themeColor ?? background
                }
            },
            webView.observe(\.estimatedProgress) { [weak model] view, _ in
                MainActor.assumeIsolated { model?.progressChanged(view.estimatedProgress) }
            },
            webView.observe(\.isLoading) { [weak model] view, _ in
                MainActor.assumeIsolated { model?.loadingChanged(view.isLoading) }
            },
        ]
    }

    func landOfPage() async -> LandArrival? {
        // A page that hangs or is replaced may never answer, and the cover waits for this.
        await firstAnswer(within: .seconds(2)) { [webView] in
            let answer = try? await webView.callAsyncJavaScript(Self.findsLand, in: nil, contentWorld: .defaultClient)
            return LandArrival(answer: answer ?? nil)
        }
    }

    func load(_ request: URLRequest) {
        // WebKit only scrolls when the address on screen, with its fragment, is asked again.
        if request.httpMethod == "GET", request.url?.fragment() != nil,
            webView.backForwardList.currentItem?.url == request.url
        {
            webView.reload()
        } else {
            webView.load(request)
        }
    }

    func reload() { webView.reload() }

    private func isTrusted(_ frame: WKFrameInfo, in model: ShellModel) -> Bool {
        model.links.isTrusted(source: frame.request.url, isMainFrame: frame.isMainFrame)
    }

    private func route(
        _ action: WKNavigationAction, to url: URL, in model: ShellModel, trigger: ShellLinks.Trigger
    ) -> ShellLinks.Route {
        var used = exits
        let followsTouch =
            used.takesAction(at: .now) || (trigger != .newWindow && (tapLoadsUntil.map { .now < $0 } ?? false))
        let isTrusted = isTrusted(action.sourceFrame, in: model)
        let route = model.links.route(
            url, on: model.kind, isTrusted: isTrusted, trigger: trigger, followsTouch: followsTouch)
        if route == .otherApp {
            exits = used
            tapLoadsUntil = nil
        }
        if route == .ignore, action.navigationType == .linkActivated, Self.isAssisted,
            model.links.route(url, on: model.kind, isTrusted: isTrusted, trigger: trigger, followsTouch: true)
                == .otherApp
        {
            askToLeave(for: url, title: dialogTitle(for: action.sourceFrame), in: model)
        }
        return route
    }

    /// VoiceOver and Switch Control open a link without a touch, which looks the same as a click by a script.
    private static var isAssisted: Bool { UIAccessibility.isVoiceOverRunning || UIAccessibility.isSwitchControlRunning }

    private func askToLeave(for url: URL, title: String?, in model: ShellModel) {
        guard asksToLeave else { return }
        asksToLeave = false
        Task {
            let address = url.host() ?? url.absoluteString
            guard await ask(String(localized: "dialog.leave \(address)"), hasCancel: true, title: title) != nil else {
                return
            }
            asksToLeave = true
            model.onRoute(.otherApp, url)
        }
    }

    /// The view controller on top, for a dialog or the share sheet.
    private var presenter: UIViewController? {
        var top = webView.window?.rootViewController
        while let next = top?.presentedViewController, !next.isBeingDismissed { top = next }
        return top
    }
}

// MARK: Navigation

extension ShellWebPage: WKNavigationDelegate {
    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction) async -> WKNavigationActionPolicy {
        guard let url = action.request.url, let model else { return .cancel }
        if action.shouldPerformDownload { return .download }
        // Without a target the link asks for a new window, which `createWebViewWith` routes.
        guard let target = action.targetFrame else { return .allow }
        guard target.isMainFrame else { return ShellLinks.allowsFrame(url) ? .allow : .cancel }
        let isTap = action.navigationType == .linkActivated && taps.takesAction(at: .now)
        let route = self.route(action, to: url, in: model, trigger: isTap ? .tap : .automatic)
        isTapNext = false
        guard route == .stay else {
            if route != .ignore { model.onRoute(route, url) }
            return .cancel
        }
        guard model.mayShow(url, method: action.request.httpMethod) else { return .cancel }
        isTapNext = isTap
        return .allow
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse) async
        -> WKNavigationResponsePolicy
    {
        let http = response.response as? HTTPURLResponse
        if response.isForMainFrame, let http, let url = http.url, let model,
            !model.mayShow(
                status: http.statusCode, of: url,
                isUpdating: http.value(forHTTPHeaderField: "X-Yak-Updating") != nil)
        {
            return .cancel
        }
        let disposition = http?.value(forHTTPHeaderField: "Content-Disposition")?.lowercased() ?? ""
        return response.canShowMIMEType && !disposition.hasPrefix("attachment") ? .allow : .download
    }

    func webView(_ webView: WKWebView, didStartProvisionalNavigation navigation: WKNavigation!) {
        tapLoadsUntil = isTapNext ? .now + .seconds(30) : nil
        isTapNext = false
    }

    func webView(_ webView: WKWebView, didCommit navigation: WKNavigation!) {
        asksToLeave = true
        tapLoadsUntil = nil
        model?.pageShown(webView.url)
    }

    func webView(
        _ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: any Error
    ) {
        tapLoadsUntil = nil
        // A load that the app or a newer load stopped is not a failure.
        let error = error as NSError
        guard error.domain == NSURLErrorDomain, error.code != NSURLErrorCancelled else { return }
        model?.loadFailed(error.userInfo[NSURLErrorFailingURLErrorKey] as? URL)
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) { model?.pageEnded() }

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
    }
}

// MARK: Windows, dialogs and the camera

extension ShellWebPage: WKUIDelegate {
    func webView(
        _ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration,
        for action: WKNavigationAction, windowFeatures: WKWindowFeatures
    ) -> WKWebView? {
        guard let url = action.request.url, let model else { return nil }
        switch route(action, to: url, in: model, trigger: .newWindow) {
        case .stay: model.open(url)
        case .ignore: break
        case let route: model.onRoute(route, url)
        }
        return nil
    }

    func webView(
        _ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo
    ) async {
        _ = await ask(message, hasCancel: false, title: dialogTitle(for: frame))
    }

    func webView(
        _ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo
    ) async -> Bool {
        await ask(message, hasCancel: true, title: dialogTitle(for: frame)) != nil
    }

    func webView(
        _ webView: WKWebView, runJavaScriptTextInputPanelWithPrompt prompt: String, defaultText: String?,
        initiatedByFrame frame: WKFrameInfo
    ) async -> String? {
        await ask(prompt, hasCancel: true, title: dialogTitle(for: frame), text: defaultText ?? "")
    }

    func webView(
        _ webView: WKWebView, decideMediaCapturePermissionsFor origin: WKSecurityOrigin, initiatedBy frame: WKFrameInfo,
        type: WKMediaCaptureType
    ) async -> WKPermissionDecision { .prompt }

    /// A dialog of a page that is not the Yak's names that page, so it does not look like a question of the app.
    private func dialogTitle(for frame: WKFrameInfo) -> String? {
        guard let model, !isTrusted(frame, in: model) else { return nil }
        let host = frame.request.url?.host() ?? ""
        return host.isEmpty ? String(localized: "dialog.framedPage") : host
    }

    /// Nil when the person cancelled or no dialog could show, else the typed text.
    private func ask(_ message: String, hasCancel: Bool, title: String? = nil, text: String? = nil) async -> String? {
        guard let presenter else { return nil }
        return await withCheckedContinuation { continuation in
            let dialog = UIAlertController(title: title, message: message, preferredStyle: .alert)
            if let text { dialog.addTextField { $0.text = text } }
            if hasCancel {
                dialog.addAction(
                    UIAlertAction(title: String(localized: "common.cancel"), style: .cancel) { _ in
                        continuation.resume(returning: nil)
                    })
            }
            dialog.addAction(
                UIAlertAction(title: String(localized: "common.ok"), style: .default) { [weak dialog] _ in
                    continuation.resume(returning: dialog?.textFields?.first?.text ?? "")
                })
            presenter.present(dialog, animated: true)
        }
    }
}

// MARK: Downloads

extension ShellWebPage: WKDownloadDelegate {
    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse, suggestedFilename: String) async
        -> URL?
    {
        let folder = FileManager.default.temporaryDirectory.appending(path: "Downloads/\(UUID().uuidString)")
        do { try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true) } catch {
            return nil
        }
        let name = suggestedFilename.replacing("/", with: "-")
        let file = folder.appending(path: name.isEmpty ? "download" : name)
        downloads[download] = file
        return file
    }

    func downloadDidFinish(_ download: WKDownload) {
        guard let file = downloads.removeValue(forKey: download), let presenter else { return }
        let sheet = UIActivityViewController(activityItems: [file], applicationActivities: nil)
        sheet.popoverPresentationController?.sourceView = webView
        sheet.popoverPresentationController?.sourceRect = CGRect(
            x: webView.bounds.midX, y: webView.bounds.midY, width: 1, height: 1)
        sheet.popoverPresentationController?.permittedArrowDirections = []
        sheet.completionWithItemsHandler = { _, _, _, _ in
            try? FileManager.default.removeItem(at: file.deletingLastPathComponent())
        }
        presenter.present(sheet, animated: true)
    }

    func download(_ download: WKDownload, didFailWithError error: any Error, resumeData: Data?) {
        if let file = downloads.removeValue(forKey: download) {
            try? FileManager.default.removeItem(at: file.deletingLastPathComponent())
        }
        guard (error as NSError).code != NSURLErrorCancelled else { return }
        Task { _ = await ask(String(localized: "download.failed"), hasCancel: false) }
    }
}

/// What `work` answers, or nil when that takes longer than `limit`. It does not wait for work that ignores a cancel.
@MainActor
func firstAnswer<Answer: Sendable>(within limit: Duration, of work: @escaping @MainActor () async -> Answer?) async
    -> Answer?
{
    await withCheckedContinuation { continuation in
        var waiting: CheckedContinuation<Answer?, Never>? = continuation
        func finish(_ answer: Answer?) {
            waiting?.resume(returning: answer)
            waiting = nil
        }
        Task { finish(await work()) }
        Task {
            try? await Task.sleep(for: limit)
            finish(nil)
        }
    }
}

// MARK: Messages of the web app

extension ShellWebPage: WKScriptMessageHandler {
    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        guard message.frameInfo.isMainFrame, let model, let source = message.frameInfo.request.url,
            ShellLinks.isSameOrigin(source, model.links.instanceURL), let message = ShellMessage(message.body)
        else { return }
        model.onMessage(message)
    }
}

/// Without the bar of arrows above the keyboard. It covers the lowest button of a sheet and takes room that a folded phone
/// does not have. A tap beside the field closes the keyboard.
private final class BarlessWebView: WKWebView {
    #if !os(visionOS)
        override var inputAccessoryView: UIView? { nil }
    #endif
}

/// Sees every touch on the web view and takes none.
private final class TouchRecorder: UIGestureRecognizer, UIGestureRecognizerDelegate {
    var onTouch: () -> Void = {}

    override init(target: Any?, action: Selector?) {
        super.init(target: target, action: action)
        cancelsTouchesInView = false
        delaysTouchesEnded = false
        delegate = self
    }

    override func touchesBegan(_ touches: Set<UITouch>, with event: UIEvent) { onTouch() }

    /// A tap reaches the page when the finger goes up, which can be long after it went down.
    override func touchesEnded(_ touches: Set<UITouch>, with event: UIEvent) {
        onTouch()
        state = .failed
    }

    override func touchesCancelled(_ touches: Set<UITouch>, with event: UIEvent) { state = .failed }

    func gestureRecognizer(
        _ gestureRecognizer: UIGestureRecognizer, shouldRecognizeSimultaneouslyWith other: UIGestureRecognizer
    ) -> Bool { true }
}

/// The content controller keeps its handlers, so the web view would keep itself without this.
private final class WeakMessageHandler: NSObject, WKScriptMessageHandler {
    private weak var target: (any WKScriptMessageHandler)?

    init(_ target: any WKScriptMessageHandler) { self.target = target }

    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        target?.userContentController(controller, didReceive: message)
    }
}
