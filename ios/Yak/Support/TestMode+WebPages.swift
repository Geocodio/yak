#if DEBUG
    import Foundation

    extension TestMode {
        /// `-yakTestWebPageFailAfter <seconds>` lets a Deployments or PR reviews page load that long before it fails, so a
        /// test can look at the slow state without racing the timeout of a slow machine.
        static func pageFailAfter(in defaults: UserDefaults = .standard) -> Duration? {
            value("yakTestWebPageFailAfter", in: defaults).flatMap(Double.init).map { .seconds($0) }
        }
    }
#endif
