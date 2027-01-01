import SwiftUI

/// The colors of words that stand on the front of the land, which is dark at every time of day.
extension Color {
    static let onLand = Color(.sRGB, red: 0.957, green: 0.945, blue: 0.918)
    static let onLandMuted = Color(.sRGB, red: 0.737, green: 0.792, blue: 0.824)
    static let onLandFill = Color.white.opacity(0.13)
}

/// A screen in the land: the yak on the summit, and below it what there is to say and to do. Everything scrolls as one
/// when large text needs more room than the screen has.
struct LandPage<Words: View>: View {
    var isPassing = false
    var isHazy = false
    var countdown: Double?
    /// Where the land goes when it hands over to a page.
    var arrival: LandArrival?
    /// The land stands high, with words from the leading edge and the actions at the bottom.
    var isHigh = false
    /// The land and the words are on their way out.
    var isLeaving = false
    @ViewBuilder let words: Words

    @Environment(\.dynamicTypeSize) private var dynamicTypeSize

    var body: some View {
        GeometryReader { frame in
            let size = CGSize(
                width: frame.size.width + frame.safeAreaInsets.leading + frame.safeAreaInsets.trailing,
                height: frame.size.height + frame.safeAreaInsets.top + frame.safeAreaInsets.bottom)
            let side = isHigh ? frame.safeAreaInsets : EdgeInsets()
            let place =
                isHigh
                ? LandPlace(
                    summit: CGPoint(x: side.leading + frame.size.width / 2, y: max(150, size.height * 0.31)),
                    scale: 0.75
                )
                : LandPlace.cover(size, hasLargeText: dynamicTypeSize.isAccessibilitySize)
            let above = place.summit.y + 34 * place.scale
            let below = (isHigh ? 16 : 24) + frame.safeAreaInsets.bottom
            ScrollView {
                words
                    .foregroundStyle(Color.onLand)
                    .frame(
                        maxWidth: isHigh || dynamicTypeSize.isAccessibilitySize ? 420 : 300,
                        minHeight: isHigh ? max(0, size.height - above - below) : 0
                    )
                    .padding(.leading, side.leading + 24)
                    .padding(.trailing, side.trailing + 24)
                    .padding(.top, above)
                    .padding(.bottom, below)
                    .opacity(isLeaving ? 0 : 1)
                    .frame(maxWidth: .infinity, minHeight: size.height, alignment: .top)
                    .background {
                        LiveLand(
                            place: arrival?.place ?? place, isPassing: isPassing, isHazy: isHazy, countdown: countdown,
                            hasYak: false, isArriving: arrival != nil
                        )
                        .opacity(isLeaving ? 0 : 1)
                    }
                    .overlay(alignment: .topLeading) {
                        // The yak stays until the yak of the page stands in the same place.
                        YakOnSummit(place: arrival?.place ?? place)
                            .opacity(isLeaving && arrival?.hasYak != true ? 0 : 1)
                    }
            }
            .scrollBounceBehavior(.basedOnSize)
            // The land goes up to the edge under a bar, without the band that iOS puts there for scrolled words.
            #if !os(visionOS)
                .scrollEdgeEffectHidden(true, for: .all)
            #endif
            .ignoresSafeArea()
        }
    }
}
