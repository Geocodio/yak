import SwiftUI
import YakKit

/// One Yak in a card: its tile, its name and a line about it.
struct YakCard<Trailing: View>: View {
    let name: String
    let url: URL?
    let detail: String
    @ViewBuilder var trailing: Trailing

    var body: some View {
        HStack(spacing: 13) {
            InstanceTintTile(name: name, host: url?.host(), tint: nil, size: 44).accessibilityHidden(true)
            VStack(alignment: .leading, spacing: 2) {
                Text(name).font(.yak(.headline))
                Text(detail).font(.yak(.subheadline)).foregroundStyle(Color.yakMuted)
            }
            Spacer(minLength: 8)
            trailing
        }
        .padding(14)
        .background(Color.yakCard, in: .rect(cornerRadius: 18))
        .overlay { RoundedRectangle(cornerRadius: 18).strokeBorder(Color.yakFill) }
        .accessibilityElement(children: .combine)
    }
}

/// What a screen in the land says: a title and one line below it.
struct LandMessage: View {
    let title: LocalizedStringKey
    var detail: LocalizedStringKey?

    var body: some View {
        VStack(spacing: 6) {
            Text(title).font(.yak(.title2, .bold)).accessibilityAddTraits(.isHeader)
            if let detail { Text(detail).foregroundStyle(Color.onLandMuted) }
        }
        .fixedSize(horizontal: false, vertical: true)
        .multilineTextAlignment(.center)
    }
}
