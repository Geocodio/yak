import SwiftUI
import YakKit

/// The setup runs, the one list the Tasks screen used to carry that has no thread and no page of its own in the app. It
/// lives on the web, so the row opens it in the in-app browser. Setup runs sit on the Runs tab of each repository, so the
/// row opens the repository list, the best address that exists for all of them. (Pull request reviews have their tile in
/// the drawer.)
struct SettingsWebSection: View {
    let instanceURL: URL
    /// True only in the app's Debug test mode, where the instance may be the test server on plain http at 127.0.0.1.
    let allowsLoopbackHTTP: Bool
    @State private var browserLink: BrowserLink?

    var body: some View {
        Section {
            row("settings.web.setup", path: "repos", identifier: "settings.web.setup")
        } header: {
            Text("settings.web.header").font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
        }
        .sheet(item: $browserLink) { BrowserSheet(url: $0.url).ignoresSafeArea() }
    }

    @ViewBuilder private func row(_ title: LocalizedStringKey, path: String, identifier: String) -> some View {
        if let url = pageURL(path) {
            Button {
                browserLink = BrowserLink(url: url)
            } label: {
                HStack {
                    Text(title)
                    Spacer(minLength: 8)
                    Image(systemName: "arrow.up.right").font(.yak(.footnote, .semibold))
                        .foregroundStyle(Color.yakMuted).accessibilityHidden(true)
                }
                .frame(minHeight: 44, alignment: .leading)
            }
            .foregroundStyle(.primary)
            .accessibilityIdentifier(identifier)
        }
    }

    /// The page on the instance, if it passes the link rule. The test mode's loopback server is taken too.
    private func pageURL(_ path: String) -> URL? {
        let address = instanceURL.appending(path: path)
        if let safe = WebLinkRule.safeURL(address.absoluteString) { return safe }
        return allowsLoopbackHTTP && address.host() == "127.0.0.1" ? address : nil
    }
}
