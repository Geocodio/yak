import SwiftUI
import UIKit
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

    let webView: WKWebView
    private weak var model: ShellModel?
    private var observations: [NSKeyValueObservation] = []
    private var downloads: [WKDownload: URL] = [:]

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
        webView = WKWebView(frame: .zero, configuration: configuration)
        super.init()
        if model.kind == .yak {
            configuration.userContentController.add(WeakMessageHandler(self), name: Self.handlerName)
            configuration.userContentController.addUserScript(
                WKUserScript(source: Self.keepsScale, injectionTime: .atDocumentEnd, forMainFrameOnly: true))
        }
        webView.navigationDelegate = self
        webView.uiDelegate = self
        webView.allowsBackForwardNavigationGestures = true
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
                MainActor.assumeIsolated { model?.colorChanged(view.themeColor?.cgColor) }
            },
            webView.observe(\.isLoading) { [weak model] view, _ in
                MainActor.assumeIsolated { model?.loadingChanged(view.isLoading) }
            },
        ]
    }

    func load(_ request: URLRequest) { webView.load(request) }

    func reload() { webView.reload() }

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
        let trigger: ShellLinks.Trigger = action.navigationType == .linkActivated ? .tap : .automatic
        let route = model.links.route(url, on: model.kind, from: action.sourceFrame.request.url, trigger: trigger)
        guard route == .stay else {
            if route != .ignore { model.onRoute(route, url) }
            return .cancel
        }
        return model.mayShow(url, method: action.request.httpMethod) ? .allow : .cancel
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse) async
        -> WKNavigationResponsePolicy
    {
        let http = response.response as? HTTPURLResponse
        if response.isForMainFrame, let http, let url = http.url, let model,
            !model.mayShow(status: http.statusCode, of: url)
        {
            return .cancel
        }
        let disposition = http?.value(forHTTPHeaderField: "Content-Disposition")?.lowercased() ?? ""
        return response.canShowMIMEType && !disposition.hasPrefix("attachment") ? .allow : .download
    }

    func webView(_ webView: WKWebView, didCommit navigation: WKNavigation!) { model?.pageShown(webView.url) }

    func webView(
        _ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: any Error
    ) {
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
        let source = action.sourceFrame.request.url
        switch model.links.route(url, on: model.kind, from: source, trigger: .newWindow) {
        case .stay: model.open(url)
        case .ignore: break
        case let route: model.onRoute(route, url)
        }
        return nil
    }

    func webView(
        _ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo
    ) async {
        _ = await ask(message, hasCancel: false)
    }

    func webView(
        _ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo
    ) async -> Bool {
        await ask(message, hasCancel: true) != nil
    }

    func webView(
        _ webView: WKWebView, runJavaScriptTextInputPanelWithPrompt prompt: String, defaultText: String?,
        initiatedByFrame frame: WKFrameInfo
    ) async -> String? {
        await ask(prompt, hasCancel: true, text: defaultText ?? "")
    }

    func webView(
        _ webView: WKWebView, decideMediaCapturePermissionsFor origin: WKSecurityOrigin, initiatedBy frame: WKFrameInfo,
        type: WKMediaCaptureType
    ) async -> WKPermissionDecision { .prompt }

    /// Nil when the person cancelled or no dialog could show, else the typed text.
    private func ask(_ message: String, hasCancel: Bool, text: String? = nil) async -> String? {
        guard let presenter else { return nil }
        return await withCheckedContinuation { continuation in
            let dialog = UIAlertController(title: nil, message: message, preferredStyle: .alert)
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

// MARK: Messages of the web app

extension ShellWebPage: WKScriptMessageHandler {
    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        guard message.frameInfo.isMainFrame, let model, let source = message.frameInfo.request.url,
            ShellLinks.isSameOrigin(source, model.links.instanceURL),
            (message.body as? [String: Any])?["type"] as? String == "openSettings"
        else { return }
        model.onOpenSettings()
    }
}

/// The content controller keeps its handlers, so the web view would keep itself without this.
private final class WeakMessageHandler: NSObject, WKScriptMessageHandler {
    private weak var target: (any WKScriptMessageHandler)?

    init(_ target: any WKScriptMessageHandler) { self.target = target }

    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        target?.userContentController(controller, didReceive: message)
    }
}
