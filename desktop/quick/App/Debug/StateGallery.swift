#if DEBUG
    import AppKit
    import QuickCore
    import SwiftUI
    import YakKit

    /// Every state of the hotkey window with fixed data, light and dark. `-gallery` opens a window with all of them;
    /// `-renderStates <folder>` writes each one to a PNG next to the Connect states.
    @MainActor
    enum StateGallery {
        static var isRequested: Bool { CommandLine.arguments.contains("-gallery") }

        private static let installations = [
            Instance(
                url: URL(string: "https://yak.example.com")!, name: "Example", userName: "Sam", lastUsedAt: Date()),
            Instance(
                url: URL(string: "https://yak.example.org")!, name: "Sample", userName: "Sam", lastUsedAt: Date()),
        ]

        private static var options: NewThreadOptions { options(longNames: false) }

        private static func options(longNames: Bool) -> NewThreadOptions {
            func repository(_ name: String, status: String = "ready", step: String? = nil) -> NewThreadRepository {
                NewThreadRepository(slug: "example/\(name)", name: name, setupStatus: status, setupStep: step)
            }
            let work = ClaudeAccount(
                id: LenientID("1"),
                name: longNames ? "The shared account of the whole platform engineering organization" : "Work",
                kind: "team", isDefault: true, defaultModel: "opus", usable: true,
                status: "ok")
            let personal = ClaudeAccount(
                id: LenientID("2"), name: "Personal", kind: "personal", isDefault: false, usable: false,
                status: "Limit reached, free again at 19:00")
            return NewThreadOptions(
                repos: [
                    repository("web"), repository("api"),
                    repository("docs", status: "running", step: "Copying the files"),
                    repository("legacy", status: "failed"),
                ],
                picker: AccountPicker(accounts: [work, personal], defaultsByRepo: [:]),
                defaultRepo: "example/web",
                models: [
                    ModelFamily(
                        family: "opus",
                        latest: ModelChoice(
                            value: "opus",
                            label: longNames ? "Opus 5.5 with the extended context window preview" : "Opus 5.5",
                            description: ""),
                        older: []),
                    ModelFamily(
                        family: "sonnet", latest: ModelChoice(value: "sonnet", label: "Sonnet 5.5", description: ""),
                        older: []),
                ])
        }

        /// A form without a repository, for the states that ask for one.
        private static var formWithoutRepository: NewThreadForm {
            var form = NewThreadForm(options: nil, saved: nil, lastUsedRepo: nil, linkRepo: nil)
            form.selectAccount(LenientID("1"))
            form.selectModel("opus", families: options.models)
            return form
        }

        private struct Entry {
            var name: String
            var text = "Fix the footer on the pricing page"
            var hasLists = true
            var notice: PanelNotice?
            var startLabel = StartLabel.start
            var canStart = true
            var withoutRepository = false
            var longNames = false
            var list: ((PanelUIState, FixedPanelSource) -> Void)?
            /// Adds files to the window; the scene waits a moment so they are read.
            var files: (@MainActor (PanelFiles, FixedPanelSource) -> Void)?
            var work: WorkAnswer?
        }

        /// What the list of work gets from Yak in a scene.
        private enum WorkAnswer { case list, never, failure }

        private static var entries: [Entry] {
            [
                Entry(name: "w1-empty", text: ""),
                Entry(
                    name: "w3-repositories", text: "Fix the footer on @",
                    list: { ui, source in
                        let text = source.text
                        ui.open(.mention(RepositoryMention.find(in: text, caret: text.endIndex)!))
                    }),
                Entry(name: "w5-account", list: { ui, _ in ui.open(.accountAndModel) }),
                Entry(
                    name: "w7-missing", text: "Fix the footer", notice: .missingRepository, withoutRepository: true),
                Entry(name: "w8-disk", notice: .notSaved),
                Entry(name: "c1-first", text: "Fix the footer", hasLists: false),
                Entry(name: "c2-slow", hasLists: false, notice: .stillLoading),
                Entry(name: "c3-refresh"),
                Entry(name: "c4-offline", notice: .offline, startLabel: .startLater),
                Entry(name: "c5-down", notice: .notAnswering("Example"), startLabel: .startLater),
                Entry(name: "c6-no-lists", hasLists: false, notice: .noLists, canStart: false),
                Entry(
                    name: "c7-gone", notice: .repositoryGone("example/old-site"), withoutRepository: true),
                Entry(name: "c8-sign-in", notice: .signedOut("Example"), canStart: false),
                Entry(name: "c9-version", notice: .appTooOld("Example"), canStart: false),
                Entry(name: "x-yak-too-old", notice: .serverTooOld("Example"), canStart: false),
                Entry(
                    name: "x-no-lists-not-answering", hasLists: false, notice: .noListsNotAnswering("Example"),
                    canStart: false),
                Entry(name: "x-long-names", longNames: true),
                Entry(
                    name: "x-repositories-full", text: "Fix the footer in @example/web and @",
                    list: { ui, source in
                        var form = source.form
                        for name in ["api", "docs", "site", "mobile", "tools"] {
                            form.addExtraRepository("example/\(name)", role: "changes")
                        }
                        source.form = form
                        let text = source.text
                        ui.open(.mention(RepositoryMention.find(in: text, caret: text.endIndex)!))
                    }),
                Entry(name: "x-account-unusable", notice: .accountUnusable("Personal")),
                Entry(
                    name: "x-long-text",
                    text: (1...10).map { "Line \($0) of a long description of the problem." }.joined(separator: "\n")),
                Entry(name: "x-repositories-from-button", list: { ui, _ in ui.open(.repositories) }),
                Entry(name: "w4-work", list: { ui, _ in ui.open(.work) }, work: .list),
                Entry(
                    name: "x-work-picked",
                    list: { ui, source in
                        var form = source.form
                        form.selectWork(
                            ContinuedWork(pullRequest: 412, branch: "fix-footer-links", title: "Fix the footer links"))
                        source.form = form
                        ui.open(.work)
                    }, work: .list),
                Entry(name: "x-work-loading", list: { ui, _ in ui.open(.work) }, work: .never),
                Entry(name: "x-work-failed", list: { ui, _ in ui.open(.work) }, work: .failure),
                Entry(name: "w6-files", files: { files, _ in addSampleFiles(to: files) }),
                Entry(
                    name: "x-files-too-many",
                    files: { files, source in
                        source.fileLimits = FileLimits(maxFiles: 1, maxFileBytes: 10_485_760)
                        files.add([sampleFile("notes.txt", bytes: 3_000), sampleFile("log.txt", bytes: 5_000)])
                    }),
            ]
        }

        private static let sampleWork = """
            {"defaultBranch":"main","branches":[{"name":"try-new-hero","thread":null}],"hasMore":false,
             "pullRequests":[
              {"repo":"example/web","number":412,"title":"Fix the footer links","url":"https://example.test/pull/412",
               "branch":"fix-footer-links","isDraft":false,"isMine":true,"isFork":false,"author":"sam",
               "failedChecks":0,"thread":null},
              {"repo":"example/web","number":408,"title":"Move the sign-up form","url":"https://example.test/pull/408",
               "branch":"move-sign-up","isDraft":false,"isMine":true,"isFork":false,"author":"sam","failedChecks":1,
               "thread":{"id":"t1","isVisible":true,"title":"Sign-up form","lastActiveAt":null,
                         "owner":{"name":"Sam Lee","firstName":"Sam"},"request":"none"}}]}
            """

        /// A file of this size in the temporary folder; it is sparse, so a large one costs no disk.
        private static func sampleFile(_ name: String, bytes: Int) -> URL {
            let folder = FileManager.default.temporaryDirectory.appending(path: "yak-quick-gallery")
            try? FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            let url = folder.appending(path: name)
            FileManager.default.createFile(atPath: url.path, contents: nil)
            if let handle = try? FileHandle(forWritingTo: url) {
                try? handle.truncate(atOffset: UInt64(bytes))
                try? handle.close()
            }
            return url
        }

        /// The chips of board W6: a file that is ready, one that is too large and one that is being prepared. The files
        /// are read one after the other, and the one that never finishes comes last.
        private static func addSampleFiles(to files: PanelFiles) {
            files.add([
                sampleFile("screenshot.png", bytes: 1_200_000), sampleFile("export.zip", bytes: 12_000_000),
                sampleFile("recording.mov", bytes: 2_000_000),
            ])
        }

        private static func source(for entry: Entry) -> FixedPanelSource {
            let fixed = makeSource(for: entry)
            switch entry.work {
            case .list?: fixed.workList = try? JSONDecoder().decode(OpenWorkList.self, from: Data(sampleWork.utf8))
            case .failure?: fixed.workFailure = .network(.timedOut)
            case .never?, nil: break
            }
            fixed.heldFileNames = ["recording.mov"]
            return fixed
        }

        private static func makeSource(for entry: Entry) -> FixedPanelSource {
            let lists = options(longNames: entry.longNames)
            return FixedPanelSource(
                text: entry.text, options: entry.hasLists ? lists : nil,
                form: entry.withoutRepository
                    ? formWithoutRepository
                    : NewThreadForm(
                        options: lists, saved: nil, lastUsedRepo: "example/web", linkRepo: nil),
                notice: entry.notice, startLabel: entry.startLabel, canStart: entry.canStart && entry.hasLists,
                installations: installations)
        }

        static var scenes: [DebugScene] {
            entries.map { entry in
                let view = GalleryPanelView(source: source(for: entry), configure: entry.list, files: entry.files)
                return DebugScene(
                    name: "quick-window-\(entry.name)",
                    size: PanelCardView.windowSize(cardHeight: TaskPanel.cardHeight),
                    view: AnyView(EmptyView()), appKitView: view, settle: { view.settle() })
            }
        }

        static var isFocusCheckRequested: Bool { CommandLine.arguments.contains("-focuscheck") }

        /// Opens the real panel with every control, sends Tab and Shift-Tab as key events to it, and prints where the
        /// keyboard went each time. It starts no session and types into no other app.
        static func runFocusCheck() async -> TaskPanel {
            let fixed = source(for: entries.first { $0.name == "c3-refresh" }!)
            let panel = TaskPanel(source: fixed)
            panel.show()
            var line: [String] = []
            func key(_ code: UInt16, _ characters: String, shift: Bool = false) async {
                panel.send(
                    NSEvent.keyEvent(
                        with: .keyDown, location: .zero, modifierFlags: shift ? .shift : [],
                        timestamp: ProcessInfo.processInfo.systemUptime, windowNumber: panel.windowNumber,
                        context: nil, characters: characters, charactersIgnoringModifiers: characters,
                        isARepeat: false, keyCode: code)!)
                try? await Task.sleep(for: .milliseconds(150))
            }
            func click(_ point: NSPoint) async {
                for type in [NSEvent.EventType.leftMouseDown, .leftMouseUp] {
                    panel.send(
                        NSEvent.mouseEvent(
                            with: type, location: point, modifierFlags: [],
                            timestamp: ProcessInfo.processInfo.systemUptime, windowNumber: panel.windowNumber,
                            context: nil, eventNumber: 0, clickCount: 1, pressure: 1)!)
                }
                try? await Task.sleep(for: .milliseconds(200))
            }
            func state() -> String { "\(panel.focusSummary) list=\(panel.isListOpen) model=\(fixed.form.model ?? "-")" }
            try? await Task.sleep(for: .milliseconds(300))
            line.append("start: \(state())")
            for _ in 0..<4 { await key(48, "\t") }
            line.append("after 4 Tab: \(state())")
            await key(49, " ")
            line.append("after Space: \(state())")
            await key(125, "")
            await key(125, "")
            await key(36, "\r")
            line.append("after Down, Down, Return: \(state())")
            await key(48, "\t", shift: true)
            await key(48, "\t", shift: true)
            line.append("after 2 Shift-Tab: \(state())")
            // The repository list keeps its filter focused: a letter goes there and not into the task.
            await key(49, " ")
            let textBefore = fixed.text
            await key(13, "w")
            line.append(
                "Space on repository, then w: filter=\(panel.filterText) text unchanged: \(fixed.text == textBefore)")
            await key(53, "\u{1b}")
            await click(NSPoint(x: 215, y: 113))
            let textAfterClick = fixed.text
            await key(13, "q")
            line.append(
                "click on repository, then q: filter=\(panel.filterText) text unchanged: \(fixed.text == textAfterClick)"
            )
            // However the list that a click opened closes, the next character lands in the task text.
            func typesIntoText(_ how: String) async {
                await key(7, "x")
                line.append(
                    "\(how), then x: list=\(panel.isListOpen) repository=\(fixed.form.repo ?? "-") "
                        + "text ends with x: \(fixed.text.hasSuffix("x"))")
            }
            await key(53, "\u{1b}")
            await typesIntoText("q, Escape")
            await click(NSPoint(x: 215, y: 113))
            await key(13, "w")
            await key(36, "\r")
            await typesIntoText("click on repository, w, Return")
            await click(NSPoint(x: 215, y: 113))
            await click(NSPoint(x: 120, y: 170))
            await typesIntoText("click on repository, click on a row")
            // A click on Change takes the keyboard for a moment only: the next character lands in the text.
            await click(NSPoint(x: 119, y: 113))
            try? await Task.sleep(for: .milliseconds(150))
            await key(0, "z")
            line.append("after click and z: mode=\(fixed.form.mode) text ends with z: \(fixed.text.hasSuffix("z"))")
            // Text that is still composing reaches the model when the window closes.
            if let textView = panel.textViewForChecks {
                textView.setMarkedText(
                    "ab", selectedRange: NSRange(location: 2, length: 0),
                    replacementRange: NSRange(location: NSNotFound, length: 0))
                let before = fixed.text
                panel.close()
                line.append("composing text kept on close: \(fixed.text == before + "ab")")
                panel.show()
                textView.setMarkedText(
                    "cd", selectedRange: NSRange(location: 2, length: 0),
                    replacementRange: NSRange(location: NSNotFound, length: 0))
                await panel.flush()
                line.append("composing text kept on flush: \(fixed.text.hasSuffix("cd"))")
                // Composing in the middle: the text is kept in place and the caret stays after it.
                panel.clearText()
                textView.insertText("one two", replacementRange: NSRange(location: NSNotFound, length: 0))
                textView.setSelectedRange(NSRange(location: 3, length: 0))
                textView.setMarkedText(
                    "ef", selectedRange: NSRange(location: 2, length: 0),
                    replacementRange: NSRange(location: NSNotFound, length: 0))
                await panel.flush()
                line.append(
                    "composing in the middle kept on flush: \(fixed.text == "oneef two") "
                        + "caret after it: \(textView.selectedRange().location == 5)")
            }
            FileHandle.standardOutput.write(Data((line.joined(separator: "\n") + "\n").utf8))
            return panel
        }

        /// The window of `-gallery`: every state, light then dark, one under the other.
        static func show() -> NSWindow {
            let stack = NSStackView()
            stack.orientation = .vertical
            stack.alignment = .leading
            stack.spacing = 0
            for entry in entries {
                for appearance in [NSAppearance.Name.aqua, .darkAqua] {
                    let view = GalleryPanelView(source: source(for: entry), configure: entry.list, files: entry.files)
                    view.appearance = NSAppearance(named: appearance)
                    view.translatesAutoresizingMaskIntoConstraints = false
                    stack.addArrangedSubview(view)
                }
            }
            let scroll = NSScrollView()
            scroll.documentView = stack
            scroll.hasVerticalScroller = true
            let window = NSWindow(
                contentRect: NSRect(x: 0, y: 0, width: 880, height: 800),
                styleMask: [.titled, .closable, .resizable], backing: .buffered, defer: false)
            window.title = "Yak Quick states"
            window.contentView = scroll
            window.makeKeyAndOrderFront(nil)
            return window
        }
    }

    /// One state of the window on the desktop of the boards. It sizes itself from its content, as the window does.
    final class GalleryPanelView: NSView {
        private let ui = PanelUIState()
        private let files: PanelFiles
        private let content: QuickPanelContent
        private var cardHeight = TaskPanel.cardHeight
        private var widthConstraint: NSLayoutConstraint?
        private var heightConstraint: NSLayoutConstraint?

        @MainActor
        init(
            source: FixedPanelSource, configure: ((PanelUIState, FixedPanelSource) -> Void)?,
            files addFiles: (@MainActor (PanelFiles, FixedPanelSource) -> Void)? = nil
        ) {
            files = PanelFiles(sink: source)
            content = QuickPanelContent(source: source, ui: ui, files: files, cardHeight: cardHeight)
            super.init(frame: content.frame)
            wantsLayer = true
            content.frame = bounds
            addSubview(content)
            configure?(ui, source)
            addFiles?(files, source)
            ui.onHeight = { [weak self] height in
                DispatchQueue.main.async { MainActor.assumeIsolated { self?.heightChanged(height) } }
            }
            let width = widthAnchor.constraint(equalToConstant: frame.width)
            let height = heightAnchor.constraint(equalToConstant: frame.height)
            NSLayoutConstraint.activate([width, height])
            widthConstraint = width
            heightConstraint = height
        }

        @available(*, unavailable) required init?(coder: NSCoder) { fatalError() }

        @MainActor private func heightChanged(_ height: CGFloat) {
            guard height > 0, height != cardHeight else { return }
            cardHeight = height
            content.setCardHeight(height)
            let size = PanelCardView.windowSize(cardHeight: height)
            setFrameSize(size)
            heightConstraint?.constant = size.height
            content.frame = bounds
        }

        /// Runs the main loop until the content has reported its height, and returns the size of the window.
        @MainActor func settle() -> CGSize {
            // Files are read and lists are asked for off the main thread; give them a moment.
            RunLoop.current.run(until: Date().addingTimeInterval(0.4))
            var previous: CGFloat = -1
            for _ in 0..<20 {
                layoutSubtreeIfNeeded()
                RunLoop.current.run(until: Date().addingTimeInterval(0.05))
                if cardHeight == previous { break }
                previous = cardHeight
            }
            return frame.size
        }

        override func viewDidChangeEffectiveAppearance() {
            super.viewDidChangeEffectiveAppearance()
            effectiveAppearance.performAsCurrentDrawingAppearance {
                layer?.backgroundColor = Theme.quickBackdrop.cgColor
            }
        }

        override func viewDidMoveToWindow() {
            super.viewDidMoveToWindow()
            viewDidChangeEffectiveAppearance()
        }
    }
#endif
