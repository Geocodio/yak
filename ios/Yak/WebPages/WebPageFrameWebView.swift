import SwiftUI
import UIKit
import WebKit
import YakKit

#if canImport(os)
    import os
#endif

/// The web view of a page frame. The model owns the page, so the frame keeps its history while SwiftUI makes the view
/// again.
struct WebPageFrameWebView: UIViewRepresentable {
    let model: WebPageFrameModel
    let dataStore: () -> WKWebsiteDataStore
    let version: String
    @Environment(\.colorScheme) private var colorScheme

    func makeUIView(context: Context) -> WKWebView {
        if let existing = model.page as? WebPageFramePageView { return existing.webView }
        let page = WebPageFramePageView(model: model, dataStore: dataStore(), version: version)
        model.attach(page)
        return page.webView
    }

    func updateUIView(_ webView: WKWebView, context: Context) {
        webView.overrideUserInterfaceStyle = colorScheme == .dark ? .dark : .light
    }
}

/// Records when a finger touches the web view, and gets in the way of nothing: the touch goes on to the page.
private final class FrameTouchRecorder: UIGestureRecognizer, UIGestureRecognizerDelegate {
    var onTouch: () -> Void = {}

    override init(target: Any?, action: Selector?) {
        super.init(target: target, action: action)
        cancelsTouchesInView = false
        delaysTouchesBegan = false
        delaysTouchesEnded = false
        delegate = self
    }

    override func touchesBegan(_ touches: Set<UITouch>, with event: UIEvent) {
        onTouch()
        state = .failed
    }

    func gestureRecognizer(
        _ gestureRecognizer: UIGestureRecognizer, shouldRecognizeSimultaneouslyWith other: UIGestureRecognizer
    ) -> Bool { true }
}

/// The web view of a page frame and everything it reports. It accepts messages only from the main frame on the
/// instance's origin, and the page may navigate only to the redeem and to the pages of the two areas.
@MainActor
final class WebPageFramePageView: NSObject, WebPageFramePage, WKNavigationDelegate, WKUIDelegate, WKScriptMessageHandler
{
    let webView: WKWebView
    private weak var model: WebPageFrameModel?
    private let policy: EmbedNavigationPolicy
    private var observations: [NSKeyValueObservation] = []

    init(model: WebPageFrameModel, dataStore: WKWebsiteDataStore, version: String) {
        self.model = model
        policy = model.policy
        let configuration = WKWebViewConfiguration()
        configuration.websiteDataStore = dataStore
        configuration.limitsNavigationsToAppBoundDomains = false
        WebMedia.configure(configuration)
        configuration.applicationNameForUserAgent = "YakApp/\(version) (embed)"
        webView = WKWebView(frame: .zero, configuration: configuration)
        super.init()
        configuration.userContentController.add(
            WeakScriptHandler(self), contentWorld: .page, name: WebConversationPageView.handlerName)
        webView.navigationDelegate = self
        webView.uiDelegate = self
        webView.allowsBackForwardNavigationGestures = false
        webView.allowsLinkPreview = false
        #if DEBUG
            webView.isInspectable = true
        #endif
        let color = UIColor(Color.yakBackground)
        webView.backgroundColor = color
        webView.scrollView.backgroundColor = color
        webView.underPageBackgroundColor = color
        webView.accessibilityIdentifier = "webPage.page"
        webView.pageZoom = WebPageZoom.value(for: webView.traitCollection.preferredContentSizeCategory)
        webView.registerForTraitChanges([UITraitPreferredContentSizeCategory.self]) { (view: WKWebView, _) in
            view.pageZoom = WebPageZoom.value(for: view.traitCollection.preferredContentSizeCategory)
        }
        let recorder = FrameTouchRecorder(target: nil, action: nil)
        recorder.onTouch = { [weak model] in MainActor.assumeIsolated { model?.touched() } }
        webView.addGestureRecognizer(recorder)
        observations = [
            webView.observe(\.canGoBack) { [weak model] view, _ in
                MainActor.assumeIsolated { model?.backStateChanged(canGoBack: view.canGoBack) }
            },
            webView.observe(\.url) { [weak model] view, _ in
                MainActor.assumeIsolated { model?.addressChanged(view.url) }
            },
        ]
    }

    // MARK: WebPageFramePage

    func loadRedeem(_ request: URLRequest) { webView.load(request) }

    /// Only an `/app/embed/` page of the two areas is loaded, whoever asks.
    func load(_ url: URL) {
        guard policy.isInstanceOrigin(url), WebPageRoute.route(for: url, policy: policy) != nil,
            url.path.hasPrefix(EmbedNavigationPolicy.embedPathPrefix)
        else { return }
        webView.load(URLRequest(url: url))
    }

    func reload() { webView.reload() }

    func stopLoading() { webView.stopLoading() }

    func goBack() { webView.goBack() }

    func deliver(_ message: EmbedAppMessage) {
        guard let dictionary = message.dictionary() else { return }
        webView.callAsyncJavaScript(
            "window.__yakEmbed?.receive(m)", arguments: ["m": dictionary], in: nil, in: .page
        ) { _ in }
    }

    // MARK: Messages

    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        let frame = message.frameInfo
        let origin = frame.securityOrigin
        guard frame.isMainFrame, policy.isInstanceOrigin(scheme: origin.protocol, host: origin.host, port: origin.port)
        else { return Self.log("A page message from another frame or origin was refused") }
        do {
            let decoded = try EmbedPageMessage.decode(
                message.body, instanceURL: policy.instanceURL, allowsLoopbackHTTP: policy.allowsLoopbackHTTP)
            model?.receive(decoded)
        } catch {
            Self.log("A page message was refused: \(type(of: error))")
        }
    }

    // MARK: Navigation

    func webView(
        _ webView: WKWebView, decidePolicyFor navigationAction: WKNavigationAction
    ) async -> WKNavigationActionPolicy {
        let type = navigationAction.navigationType
        let target = navigationAction.targetFrame
        let decision = WebPageLink.navigation(
            url: navigationAction.request.url, method: navigationAction.request.httpMethod,
            isMainFrame: target?.isMainFrame ?? navigationAction.sourceFrame.isMainFrame,
            isUserInitiated: type == .linkActivated || type == .formSubmitted, policy: policy,
            isRedeemPending: model?.isRedeemPending ?? false)
        switch decision {
        case .allow:
            guard target != nil else { return .cancel }
            if navigationAction.request.url?.path == EmbedRedeem.redeemPath { model?.consumeRedeemPending() }
            return .allow
        case .cancel: return .cancel
        case .loadInFrame(let route):
            model?.open(route: route)
            return .cancel
        case .openLink(let url):
            model?.request(.openBrowser(url))
            return .cancel
        case .openThread(let id):
            model?.request(.openThread(id))
            return .cancel
        }
    }

    func webView(
        _ webView: WKWebView, decidePolicyFor navigationResponse: WKNavigationResponse
    ) async -> WKNavigationResponsePolicy {
        guard let url = navigationResponse.response.url,
            let status = (navigationResponse.response as? HTTPURLResponse)?.statusCode,
            let outcome = policy.outcome(
                ofResponseFrom: url, status: status, isMainFrame: navigationResponse.isForMainFrame)
        else { return .allow }
        model?.navigationFailed(outcome, url: url)
        return .cancel
    }

    func webView(_ webView: WKWebView, didCommit navigation: WKNavigation!) { model?.navigationCommitted() }

    func webView(
        _ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: any Error
    ) {
        report(error)
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: any Error) {
        report(error)
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) { model?.pageProcessEnded() }

    private func report(_ error: any Error) {
        let nsError = error as NSError
        // WebKit's own "frame load interrupted" follows a response the app cancelled.
        guard nsError.domain == NSURLErrorDomain, nsError.code != NSURLErrorCancelled else { return }
        model?.navigationFailed(.networkError)
    }

    // MARK: Windows

    /// A script's request for a new window opens a page of the two areas in the frame and nothing else; no window is
    /// made, and no other address (the redeem path least of all) is opened from here.
    func webView(
        _ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration,
        for navigationAction: WKNavigationAction, windowFeatures: WKWindowFeatures
    ) -> WKWebView? {
        let type = navigationAction.navigationType
        let decision = WebPageLink.navigation(
            url: navigationAction.request.url, method: navigationAction.request.httpMethod, isMainFrame: true,
            isUserInitiated: type == .linkActivated || type == .formSubmitted, policy: policy)
        switch decision {
        case .loadInFrame(let route): model?.open(route: route)
        case .allow:
            if let url = navigationAction.request.url, let route = WebPageRoute.route(for: url, policy: policy) {
                model?.open(route: route)
            }
        default: break
        }
        return nil
    }

    func webView(
        _ webView: WKWebView, decideMediaCapturePermissionsFor origin: WKSecurityOrigin,
        initiatedBy frame: WKFrameInfo, type: WKMediaCaptureType
    ) async -> WKPermissionDecision { .deny }

    private static func log(_ message: String) {
        #if canImport(os)
            Logger(subsystem: "Yak", category: "WebPageFrame").error("\(message, privacy: .public)")
        #endif
    }
}
