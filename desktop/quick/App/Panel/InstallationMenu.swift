import QuickCore
import SwiftUI
import YakKit

/// The name of the Yak the task goes to, as a menu of every installation. It shows only with more than one.
struct InstallationMenu: View {
    let source: any PanelSource

    var body: some View {
        if source.installations.count > 1 {
            Menu {
                ForEach(source.installations) { installation in
                    Toggle(
                        installation.name,
                        isOn: Binding(
                            get: { installation.id == source.installation.id },
                            set: { _ in Task { await source.choose(installation: installation) } }))
                }
            } label: {
                HStack(spacing: 6) {
                    Text(verbatim: source.installation.name)
                    Image(systemName: "chevron.down").font(.system(size: 11, weight: .semibold))
                }
                .font(.system(size: 13, weight: .medium))
                .foregroundStyle(Color(nsColor: Theme.quickMuted))
                .padding(.horizontal, 9)
                .frame(height: 30)
                .contentShape(Rectangle())
            }
            .menuStyle(.button)
            .buttonStyle(.plain)
            .menuIndicator(.hidden)
            .fixedSize()
            .disabled(source.isLocked)
            .accessibilityLabel(Text("Yak installation"))
            .accessibilityValue(Text(verbatim: source.installation.name))
        }
    }
}
