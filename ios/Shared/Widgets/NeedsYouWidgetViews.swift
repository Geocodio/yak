import SwiftUI
import WidgetKit
import YakKit

/// The home screen and lock screen views of both widgets. They read a finished `WidgetDisplay`; every rule about what
/// shows is decided in YakKit before they run.

extension WidgetDisplay {
    fileprivate var headerColor: Color { kind == .running ? WidgetChrome.success : WidgetChrome.accent }

    fileprivate var smallHeader: LocalizedStringResource {
        kind == .running ? WidgetStrings.runningHeader : WidgetStrings.needsYouHeader
    }

    fileprivate var mediumHeader: LocalizedStringResource {
        kind == .running
            ? WidgetStrings.runningHeader(on: instanceName) : WidgetStrings.needsYouHeader(on: instanceName)
    }

    fileprivate var emptySentence: LocalizedStringResource {
        kind == .running ? WidgetStrings.runningEmpty : WidgetStrings.needsYouEmpty
    }

    /// The lock screen tile hides its title with `.privacySensitive()`, so its label leaves the title out too.
    var lockSummaryLabel: LocalizedStringResource {
        count == 0 || kind == .running
            ? summaryLabel : WidgetStrings.a11yNeedsYouLock(count: countLabel, instance: instanceName)
    }

    fileprivate var summaryLabel: LocalizedStringResource {
        let first = rows.first?.title.spoken ?? ""
        if kind == .running {
            return count == 0
                ? WidgetStrings.a11yRunningNone(instance: instanceName)
                : WidgetStrings.a11yRunning(count: countLabel, instance: instanceName)
        }
        return count == 0
            ? WidgetStrings.a11yNeedsYouNone(instance: instanceName)
            : WidgetStrings.a11yNeedsYou(count: countLabel, instance: instanceName, first: first)
    }
}

/// The yak's head and the name of the list.
private struct WidgetHeader: View {
    let title: LocalizedStringResource
    let color: Color

    var body: some View {
        HStack(spacing: 6) {
            Image(.yakHead).resizable().widgetAccentedRenderingMode(.desaturated).scaledToFit().frame(height: 24)
                .accessibilityHidden(true)
            Text(title).font(.footnote.weight(.semibold)).foregroundStyle(color).widgetLines(1)
        }
    }
}

extension WidgetDisplay {
    /// The small list of what needs the person stands on the land. Everything with more to read has a plain ground.
    func standsOnLand(_ size: WidgetFamilySize) -> Bool {
        kind == .needsYou && size == .small && state == .content
    }
}

/// What is behind a widget.
struct WidgetGround: View {
    let display: WidgetDisplay
    let size: WidgetFamilySize
    let now: Date

    var body: some View {
        if display.standsOnLand(size) {
            GeometryReader { tile in
                let place = place(in: tile.size)
                StillLand(time: .at(now)) { _ in place }
                    .overlay {
                        if !display.rows.isEmpty {
                            // The words start above the front of the land, where the sky can be light.
                            let front = LandPalette.of(.at(now)).front
                            LinearGradient(
                                colors: [front.color(0.8), front.color(0)], startPoint: .leading, endPoint: .trailing)
                        }
                    }
                    .overlay(alignment: .topLeading) { if display.rows.isEmpty { YakOnSummit(place: place) } }
            }
        } else {
            WidgetChrome.background
        }
    }

    private func place(in size: CGSize) -> LandPlace {
        display.rows.isEmpty
            ? LandPlace(summit: CGPoint(x: size.width / 2, y: size.height * 0.6), scale: 0.5)
            : LandPlace(summit: CGPoint(x: size.width, y: size.height * 0.34), scale: 0.36)
    }
}

// MARK: Small

struct WidgetSmallView: View {
    let display: WidgetDisplay
    let now: Date
    @ScaledMetric(relativeTo: .largeTitle) private var countSize = 44
    /// The tinted and clear home screens take the land away.
    @Environment(\.showsWidgetContainerBackground) private var hasGround

    private var isOnLand: Bool { hasGround && display.standsOnLand(.small) }

    var body: some View {
        if display.state != .content {
            WidgetStateView(state: display.state, family: .small)
        } else if display.rows.isEmpty, display.kind == .needsYou {
            Text(display.emptySentence).font(.footnote.weight(.semibold)).widgetLines(2)
                .multilineTextAlignment(.center)
                .foregroundStyle(isOnLand ? AnyShapeStyle(Color.onLand) : AnyShapeStyle(.primary))
                .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: hasGround ? .bottom : .center)
                .accessibilityElement(children: .ignore)
                .accessibilityLabel(Text(display.summaryLabel))
                .accessibilityHint(Text(WidgetStrings.opensYak))
        } else {
            VStack(alignment: .leading, spacing: 2) {
                WidgetHeader(
                    title: display.smallHeader, color: isOnLand ? Color.onLand : display.headerColor)
                Text(verbatim: display.countLabel).font(.system(size: countSize, weight: .bold).monospacedDigit())
                    .kerning(-1).widgetLines(1).minimumScaleFactor(0.5)
                Spacer(minLength: 0)
                if let row = display.rows.first {
                    WidgetRowTitleText(title: row.title).font(.footnote.weight(.medium)).widgetLines(2)
                        .privacySensitive()
                    display.detail(of: row, isLast: true, now: now).font(.caption.weight(.medium))
                        .foregroundStyle(
                            isOnLand
                                ? AnyShapeStyle(Color.onLandMuted)
                                : display.isStale ? AnyShapeStyle(.tertiary) : AnyShapeStyle(.secondary)
                        )
                        .widgetLines(2)
                } else {
                    Text(display.emptySentence).font(.footnote).foregroundStyle(.secondary).widgetLines(2)
                }
            }
            .foregroundStyle(isOnLand ? AnyShapeStyle(Color.onLand) : AnyShapeStyle(.primary))
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(Text(display.summaryLabel))
            .accessibilityHint(Text(display.link == nil ? WidgetStrings.opensYak : WidgetStrings.opensThread))
        }
    }
}

// MARK: Medium

struct WidgetMediumView: View {
    let display: WidgetDisplay
    let now: Date
    @Environment(\.dynamicTypeSize) private var textSize

    private var visibleRows: Int {
        switch textSize {
        case ...DynamicTypeSize.large: 3
        case ...DynamicTypeSize.xxLarge: 2
        default: 1
        }
    }

    var body: some View {
        if display.state != .content {
            WidgetStateView(state: display.state, family: .medium)
        } else {
            VStack(alignment: .leading, spacing: 6) {
                HStack {
                    WidgetHeader(title: display.mediumHeader, color: display.headerColor)
                    Spacer(minLength: 8)
                    Text(verbatim: display.countLabel).font(.footnote).foregroundStyle(.secondary)
                }
                if display.rows.isEmpty {
                    Text(display.emptySentence).font(.subheadline).foregroundStyle(.secondary)
                        .frame(maxWidth: .infinity, maxHeight: .infinity)
                } else {
                    // Fewer rows when the text size makes them taller, so none is clipped.
                    rowStack(Array(display.rows.prefix(visibleRows)))
                }
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
        }
    }

    private func rowStack(_ rows: [WidgetRowContent]) -> some View {
        VStack(alignment: .leading, spacing: 0) {
            ForEach(rows) { row in
                Link(destination: row.link) {
                    HStack(spacing: 8) {
                        WidgetDot(dot: row.dot)
                        VStack(alignment: .leading, spacing: 0) {
                            WidgetRowTitleText(title: row.title).font(.subheadline.weight(.medium)).widgetLines(1)
                            detailLine(row: row, isLast: row.id == rows.last?.id)
                        }
                        Spacer(minLength: 0)
                        if let date = row.lastActivityAt {
                            Text(WidgetStrings.age(from: date, to: now)).font(.caption.monospacedDigit())
                                .foregroundStyle(.secondary)
                        }
                    }
                    .frame(minHeight: 34, alignment: .leading)
                    .foregroundStyle(.primary)
                }
                .tint(.primary)
                .accessibilityElement(children: .ignore)
                .accessibilityLabel(Text(verbatim: "\(row.title.spoken). \(detailSpoken(row))"))
                .accessibilityHint(Text(WidgetStrings.opensThread))
            }
            Spacer(minLength: 0)
        }
    }

    private func detailLine(row: WidgetRowContent, isLast: Bool) -> some View {
        Text(verbatim: display.detailText(of: row, isLast: isLast, now: now))
            .font(.caption.weight(.medium)).foregroundStyle(display.isStale && isLast ? .tertiary : .secondary)
            .widgetLines(1)
    }

    private func detailSpoken(_ row: WidgetRowContent) -> String {
        if let detail = row.detail, !detail.isEmpty { return detail }
        return String(localized: display.kind == .running ? WidgetStrings.working : WidgetStrings.reason(row.reason))
    }
}

// MARK: Lock screen

struct WidgetRectangularView: View {
    let display: WidgetDisplay

    var body: some View {
        if display.state != .content {
            WidgetStateView(state: display.state, family: .accessoryRectangular)
        } else {
            VStack(alignment: .leading, spacing: 1) {
                HStack(spacing: 4) {
                    WidgetDot(dot: .accent)
                    Text(lockHeadline).font(.footnote.weight(.semibold)).widgetLines(1)
                }
                if let row = display.rows.first {
                    WidgetRowTitleText(title: row.title).font(.caption.weight(.medium)).foregroundStyle(.secondary)
                        .widgetLines(2)
                        .privacySensitive()
                }
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(Text(display.lockSummaryLabel))
        }
    }

    private var lockHeadline: LocalizedStringResource {
        switch display.count {
        case 0: WidgetStrings.lockNone
        case 1: WidgetStrings.lockOne
        default: WidgetStrings.lockMany(display.countLabel)
        }
    }
}

struct WidgetCircularView: View {
    let display: WidgetDisplay

    var body: some View {
        if display.state != .content {
            WidgetStateView(state: display.state, family: .accessoryCircular)
        } else {
            ZStack {
                AccessoryWidgetBackground()
                Color.clear
                VStack(spacing: 0) {
                    Text(verbatim: display.countLabel).font(.title2.bold()).minimumScaleFactor(0.5).widgetLines(1)
                    Text(WidgetStrings.brand).font(.caption)
                }
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity)
            .accessibilityElement(children: .ignore)
            .accessibilityLabel(Text(display.summaryLabel))
        }
    }
}

// MARK: States

/// Why a widget shows no list: nothing paired, a removed or unpaired instance, or no data yet.
struct WidgetStateView: View {
    let state: WidgetState
    let family: WidgetFamilySize

    var body: some View {
        Group {
            switch family {
            case .small, .medium:
                ZStack {
                    Color.clear
                    VStack(spacing: 8) {
                        Image(.yakHead).resizable().widgetAccentedRenderingMode(.desaturated).scaledToFit().frame(
                            height: 44
                        ).accessibilityHidden(true)
                        Text(WidgetStrings.stateText(state)).font(.footnote).multilineTextAlignment(.center)
                            .foregroundStyle(.secondary)
                    }
                }
                .frame(maxWidth: .infinity, maxHeight: .infinity)
            case .accessoryRectangular:
                Text(WidgetStrings.stateShort(state)).font(.footnote.weight(.semibold)).widgetLines(1)
                    .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
            case .accessoryCircular:
                ZStack {
                    AccessoryWidgetBackground()
                    Color.clear
                    VStack(spacing: 0) {
                        if case .instanceMissing = state {
                            Text(verbatim: "?").font(.title2.bold())
                        } else if case .noInstance = state {
                            Image(systemName: "bubble.left.and.text.bubble.right")
                        } else if case .needsPairing = state {
                            Image(systemName: "exclamationmark.bubble")
                        }
                        if let caption = WidgetStrings.stateCircular(state) {
                            Text(caption).font(.caption).widgetLines(1).minimumScaleFactor(0.6)
                        }
                        Text(WidgetStrings.brand).font(.caption)
                    }
                }
                .frame(maxWidth: .infinity, maxHeight: .infinity)
            }
        }
        .accessibilityElement(children: .ignore)
        .accessibilityLabel(Text(WidgetStrings.stateText(state)))
        .accessibilityHint(Text(WidgetStrings.opensYak))
    }
}

/// The view for one family; the widgets and the debug gallery both use it.
struct WidgetBody: View {
    let display: WidgetDisplay
    let size: WidgetFamilySize
    let now: Date

    var body: some View {
        switch size {
        case .small: WidgetSmallView(display: display, now: now)
        case .medium: WidgetMediumView(display: display, now: now)
        case .accessoryRectangular: WidgetRectangularView(display: display)
        case .accessoryCircular: WidgetCircularView(display: display)
        }
    }
}

/// A line limit that grows by one line at the larger text sizes, so a title or a label is never cut off by the
/// size alone; a tile still shows only what fits.
private struct WidgetLines: ViewModifier {
    let lines: Int
    @Environment(\.dynamicTypeSize) private var textSize

    func body(content: Content) -> some View {
        content.lineLimit(textSize > .large ? lines + 1 : lines)
    }
}

extension View {
    fileprivate func widgetLines(_ lines: Int) -> some View { modifier(WidgetLines(lines: lines)) }
}
