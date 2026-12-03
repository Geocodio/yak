import SwiftUI
import WebKit
import YakKit

/// The in-app frame of a Deployments or PR reviews page: a flat header with Back, the page's name and the instance, a
/// refresh and an open-in-browser button, and under it the web page or the state that stands in for it.
struct WebPageFrameView: View {
    let model: WebPageFrameModel
    let instanceID: UUID
    let instanceName: String
    let version: String
    let isOffline: Bool
    /// Leaves the frame: the drawer on a compact phone, the empty detail on a wide screen.
    let close: () -> Void
    let openBrowser: (URL) -> Void
    /// Opens a thread of this instance in the app.
    let openThread: (String) -> Void

    @Environment(\.previewDefaults) private var defaults

    private var presentation: WebPageFramePresentation { model.presentation }
    /// Back is a step inside the frame: a step in its own history, or back to the page still shown after a gone page.
    private var hasStepBack: Bool { model.canGoBack || model.canReturnToShownPage }
    private var areaName: String { WebPageFrameView.name(of: model.route.area) }

    var body: some View {
        VStack(spacing: 0) {
            WebPageFrameHeader(
                title: model.detailTitle ?? areaName, areaName: areaName, instanceName: instanceName,
                canGoBack: hasStepBack,
                isLoading: presentation == .loading || presentation == .slow,
                back: { hasStepBack ? model.goBack() : close() }, refresh: { model.refresh() },
                openBrowser: model.webURL.map { url in { openBrowser(url) } })
            ZStack {
                WebPageFrameWebView(
                    model: model,
                    dataStore: { PreviewWebData.store(for: instanceID, purpose: .embed, defaults: defaults) },
                    version: version
                )
                .opacity(presentation == .page ? 1 : 0)
                .allowsHitTesting(presentation == .page)
                .accessibilityHidden(presentation != .page)
                if presentation != .page {
                    stateView.background(Color.yakBackground)
                }
            }
        }
        .background(Color.yakBackground)
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier("webPage.frame")
        .task { model.begin() }
        .onChange(of: model.pendingRequest, initial: true) { _, pending in
            guard let pending else { return }
            model.requestHandled(serial: pending.serial)
            switch pending.request {
            case .openThread(let id): openThread(id)
            case .openBrowser(let url): openBrowser(url)
            }
        }
        .onChange(of: isOffline, initial: true) { model.connectivityChanged(isOnline: !isOffline) }
    }

    static func name(of area: WebPageArea) -> String {
        switch area {
        case .deployments: String(localized: "webPage.area.deployments")
        case .prReviews: String(localized: "webPage.area.prReviews")
        }
    }

    // MARK: States

    @ViewBuilder private var stateView: some View {
        switch presentation {
        case .page: EmptyView()
        case .loading, .slow:
            VStack(spacing: 12) {
                ProgressView().accessibilityHidden(true)
                Text("webPage.loading \(areaName)").font(.yak(.subheadline, .medium)).foregroundStyle(Color.yakMuted)
                    .multilineTextAlignment(.center).fixedSize(horizontal: false, vertical: true)
                if presentation == .slow {
                    Text("webPage.slow").font(.yak(.subheadline, .medium)).foregroundStyle(Color.yakMuted)
                        .multilineTextAlignment(.center).fixedSize(horizontal: false, vertical: true)
                    RetryButton(identifier: "webPage.retry") { model.retry() }.frame(maxWidth: 240)
                }
            }
            .padding(24).frame(maxWidth: .infinity, maxHeight: .infinity)
            .accessibilityElement(children: .contain)
            .accessibilityIdentifier(presentation == .slow ? "webPage.slow" : "webPage.loading")
        case .couldNotOpen:
            StateMessage(
                title: Text("webPage.error.title \(areaName)"), detail: Text("webPage.error.body"),
                systemImage: "arrow.clockwise", identifier: "webPage.error",
                actions: { RetryButton(identifier: "webPage.retry") { model.retry() } })
        case .offline:
            StateMessage(
                title: Text("load.offline.title"), detail: Text("webPage.offline.body \(areaName)"),
                systemImage: "wifi.slash", identifier: "webPage.offline", actions: { EmptyView() })
        case .signedOut:
            StateMessage(
                title: Text("webPage.signedOut.title"), detail: Text("webPage.signedOut.body"),
                systemImage: "person.crop.circle.badge.exclamationmark", identifier: "webPage.signedOut",
                actions: { RetryButton(identifier: "webPage.retry") { model.retry() } })
        case .refused:
            StateMessage(
                title: Text("webPage.refused.title \(areaName)"), detail: Text("webPage.refused.body \(areaName)"),
                systemImage: "lock", identifier: "webPage.refused", actions: { EmptyView() })
        case .notFound:
            StateMessage(
                title: Text("webPage.notFound.title"), detail: Text("webPage.notFound.body"),
                systemImage: "questionmark.folder", identifier: "webPage.notFound", actions: { EmptyView() })
        case .notOffered:
            StateMessage(
                title: Text("webPage.notOffered.title \(areaName)"), detail: Text("webPage.notOffered.body"),
                systemImage: "exclamationmark.triangle", identifier: "webPage.notOffered", actions: { EmptyView() })
        case .updateNeeded:
            StateMessage(
                title: Text("load.update.title"), detail: Text("webPage.update.body \(areaName)"),
                systemImage: "exclamationmark.triangle", identifier: "webPage.updateNeeded",
                actions: {
                    if let url = model.webURL {
                        Button {
                            openBrowser(url)
                        } label: {
                            Text("webPage.openInBrowser").fixedSize(horizontal: false, vertical: true)
                        }
                        .buttonStyle(SecondaryButtonStyle()).accessibilityIdentifier("webPage.updateOpenInBrowser")
                    }
                })
        }
    }
}

/// The frame's header, as board H1 draws it: Back, the page's name over the instance's, and the two actions.
private struct WebPageFrameHeader: View {
    let title: String
    /// VoiceOver names the area, then the page's own title (a deployment's address reads as a value, not a label).
    let areaName: String
    let instanceName: String
    let canGoBack: Bool
    let isLoading: Bool
    let back: () -> Void
    let refresh: () -> Void
    let openBrowser: (() -> Void)?

    @Environment(\.dynamicTypeSize) private var dynamicTypeSize

    /// At accessibility sizes the name gets a row of its own, so it keeps the whole width and never breaks inside a word.
    var body: some View {
        Group {
            if dynamicTypeSize.isAccessibilitySize {
                VStack(alignment: .leading, spacing: 0) {
                    HStack(spacing: 0) {
                        backButton
                        Spacer(minLength: 0)
                        actionButtons
                    }
                    titleBlock.padding(.horizontal, Design.Space.large).padding(.bottom, Design.Space.compact)
                }
            } else {
                HStack(spacing: 0) {
                    backButton
                    titleBlock.padding(.horizontal, Design.Space.compact)
                    actionButtons
                }
            }
        }
        .padding(.horizontal, 4)
        .frame(minHeight: Design.Size.bar)
        .background(Color.yakBackground)
        .overlay(alignment: .bottom) {
            ZStack(alignment: .leading) {
                Rectangle().fill(Color.primary.opacity(0.12)).frame(height: Design.Space.hairline)
                if isLoading {
                    Rectangle().fill(Color.yakAction).frame(height: Design.Size.loadingBar)
                        .containerRelativeFrame(.horizontal) { width, _ in width / 3 }
                }
            }
        }
    }

    private var backButton: some View {
        Button(action: back) {
            Image(systemName: "chevron.left").font(.yak(.body, .semibold))
                .frame(minWidth: Design.Size.control, minHeight: Design.Size.control)
                .contentShape(.rect)
        }
        .foregroundStyle(.primary)
        .accessibilityLabel(canGoBack ? "webPage.back" : "shell.threads")
        .accessibilityIdentifier("webPage.back")
    }

    private var titleBlock: some View {
        VStack(alignment: .leading, spacing: 0) {
            Text(verbatim: title).font(.yak(.subheadline, .semibold))
            Text(verbatim: instanceName).font(.yak(.footnote, .medium)).foregroundStyle(Color.yakMuted)
        }
        .fixedSize(horizontal: false, vertical: true)
        .frame(maxWidth: .infinity, alignment: .leading)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text(verbatim: areaName))
        .accessibilityValue(Text(verbatim: title == areaName ? instanceName : "\(title), \(instanceName)"))
        .accessibilityAddTraits(.isHeader)
        .accessibilityIdentifier("webPage.title")
    }

    @ViewBuilder private var actionButtons: some View {
        Button(action: refresh) {
            Image(systemName: "arrow.clockwise").font(.yak(.body))
                .frame(minWidth: Design.Size.control, minHeight: Design.Size.control)
                .contentShape(.rect)
        }
        .foregroundStyle(.primary)
        .accessibilityLabel("webPage.refresh")
        .accessibilityIdentifier("webPage.refresh")
        if let openBrowser {
            Button(action: openBrowser) {
                Image(systemName: "arrow.up.right.square").font(.yak(.body))
                    .frame(minWidth: Design.Size.control, minHeight: Design.Size.control)
                    .contentShape(.rect)
            }
            .foregroundStyle(.primary)
            .accessibilityLabel("webPage.openInBrowser")
            .accessibilityIdentifier("webPage.openInBrowser")
        }
    }
}
