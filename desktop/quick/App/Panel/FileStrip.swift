import QuickCore
import SwiftUI

/// The files of the task, one chip each: a document while ready, a ring while preparing, a warning when the file is too
/// large or cannot be read. Each chip has its own remove button; a ready one opens in Quick Look.
struct FileStrip: View {
    let files: PanelFiles
    let ui: PanelUIState

    var body: some View {
        let items = files.items
        if !items.isEmpty {
            ScrollView(.horizontal, showsIndicators: false) {
                HStack(spacing: 8) {
                    ForEach(items) { file in
                        FileChip(
                            file: file, onPreview: { ui.onPreview(file) },
                            onRemove: {
                                Task { await files.remove(file) }
                                ui.focusText()
                            })
                    }
                }
                .padding(.horizontal, 14)
            }
            .scrollBounceBehavior(.basedOnSize)
            .frame(height: 40)
            .padding(.bottom, 12)
        }
    }
}

private struct FileChip: View {
    let file: PanelFile
    let onPreview: () -> Void
    let onRemove: () -> Void

    private var isFailure: Bool { file.state == .tooLarge || file.state == .unreadable }

    private var detail: String {
        switch file.state {
        case .preparing: String(localized: "Preparing")
        case .tooLarge: String(localized: "Too large for this Yak")
        case .unreadable: String(localized: "Cannot be read")
        case .ready:
            file.byteCount.map { ByteCountFormatter.string(fromByteCount: Int64($0), countStyle: .file) }
                ?? file.reference ?? ""
        }
    }

    var body: some View {
        HStack(spacing: 8) {
            icon.frame(width: 16, height: 16)
            VStack(alignment: .leading, spacing: 0) {
                Text(verbatim: file.name)
                    .font(.system(size: 13.5, weight: .medium))
                    .lineLimit(1)
                    .truncationMode(.middle)
                Text(verbatim: detail)
                    .font(.system(size: 12.5))
                    .foregroundStyle(Color(nsColor: Theme.quickMuted))
                    .lineLimit(1)
            }
            .frame(maxWidth: 220, alignment: .leading)
            .contentShape(Rectangle())
            .onTapGesture { if file.state == .ready { onPreview() } }
            Button(action: onRemove) {
                Image(systemName: "xmark").font(.system(size: 11, weight: .medium))
            }
            .buttonStyle(.plain)
            .foregroundStyle(Color(nsColor: Theme.quickMuted))
            .frame(width: 24, height: 24)
            .accessibilityLabel(Text("Remove \(file.name)"))
        }
        .foregroundStyle(Color(nsColor: Theme.quickText))
        .padding(.leading, 10)
        .padding(.trailing, 6)
        .frame(height: 40)
        .background(
            RoundedRectangle(cornerRadius: 9).fill(
                Color(nsColor: isFailure ? Theme.quickFailureFill : Theme.quickBadgeFill))
        )
        .fixedSize()
        .accessibilityElement(children: .contain)
    }

    @ViewBuilder private var icon: some View {
        switch file.state {
        case .preparing: SpinnerArc().foregroundStyle(Color(nsColor: Theme.quickMuted))
        case .tooLarge, .unreadable:
            Image(systemName: "exclamationmark.triangle").font(.system(size: 15)).foregroundStyle(Theme.failure)
        case .ready:
            Image(systemName: "doc").font(.system(size: 15)).foregroundStyle(Color(nsColor: Theme.quickMuted))
        }
    }
}
