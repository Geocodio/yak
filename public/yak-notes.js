(function () {
    if (window.__yakNotes) {
        return;
    }
    window.__yakNotes = true;

    var thisScript = document.currentScript;
    var parentOrigin = (thisScript && thisScript.getAttribute('data-yak-parent')) || '*';

    var SKIPPED_TAGS = { SCRIPT: true, STYLE: true, NOSCRIPT: true, TEMPLATE: true };
    var BLOCKED_EVENTS = [
        'click', 'dblclick', 'contextmenu', 'auxclick',
        'pointerdown', 'pointerup', 'pointerover', 'pointerout', 'pointerenter', 'pointerleave', 'pointermove',
        'mousedown', 'mouseup', 'mouseover', 'mouseout', 'mouseenter', 'mouseleave', 'mousemove',
    ];
    var TAG_PATTERN = /^[a-z][a-z0-9-]{0,31}$/;
    var ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;

    var noteMode = false;
    var tracked = [];
    var reportScheduled = false;
    var hoveredElement = null;
    var POINTER_EVERY_MS = 66;
    var pointerReports = false;
    var isPointerOut = false;
    var pointerLastAt = 0;
    var pointerTimer = null;
    var pointerPending = null;

    // The page of an idea opens by itself while the person may be writing a message, so it takes the cursor only once they are in it.
    if (window.name === 'yak-idea-page') {
        var focusElement = HTMLElement.prototype.focus;

        HTMLElement.prototype.focus = function () {
            if (document.hasFocus()) {
                focusElement.apply(this, arguments);
            }
        };
    }

    var firstError = null;

    // The first thing that went wrong in the page, for a page that stays empty. A script that does not load has no message.
    window.addEventListener('error', function (event) {
        var element = event.target;

        if (firstError !== null || (element !== window && element.tagName !== 'SCRIPT')) {
            return;
        }
        firstError = element === window ? String(event.message) : 'Could not load the script ' + String(element.src).split(/[?#]/)[0];
    }, true);

    window.addEventListener('unhandledrejection', function (event) {
        if (firstError === null) {
            firstError = String(event.reason);
        }
    });

    function send(message) {
        window.parent.postMessage(message, parentOrigin);
    }

    function collectText(node) {
        var text = '';

        for (var child = node.firstChild; child; child = child.nextSibling) {
            if (child.nodeType === 1) {
                if (!SKIPPED_TAGS[child.tagName.toUpperCase()]) {
                    text += collectText(child);
                }
            } else if (child.nodeType === 3) {
                text += child.data;
            }
        }

        return text;
    }

    function startOfText(element) {
        var collapsed = collectText(element).replace(/\s+/g, ' ').trim();

        return Array.from(collapsed).slice(0, 80).join('');
    }

    function documentRect(element) {
        var box = element.getBoundingClientRect();

        return { x: box.left + window.scrollX, y: box.top + window.scrollY, width: box.width, height: box.height };
    }

    function attributeSelector(value) {
        return '[data-yak-id="' + String(value).replace(/["\\]/g, '\\$&') + '"]';
    }

    function findOnly(selector, element) {
        try {
            var matches = document.querySelectorAll(selector);

            return matches.length === 1 && matches[0] === element;
        } catch (error) {
            return false;
        }
    }

    function pathSelector(element) {
        if (element === document.documentElement) {
            return 'html';
        }
        if (element === document.body) {
            return 'body';
        }
        var steps = [];

        for (var node = element; node && node !== document.body; node = node.parentElement) {
            var position = 1;
            for (var sibling = node.previousElementSibling; sibling; sibling = sibling.previousElementSibling) {
                if (sibling.tagName === node.tagName) {
                    position++;
                }
            }
            steps.unshift(node.tagName.toLowerCase() + ':nth-of-type(' + position + ')');
        }

        return 'body > ' + steps.join(' > ');
    }

    function selectorFor(element) {
        if (element === document.documentElement || element === document.body) {
            return pathSelector(element);
        }
        var yakId = element.getAttribute('data-yak-id');

        if (yakId && findOnly(attributeSelector(yakId), element)) {
            return attributeSelector(yakId);
        }
        if (element.id && findOnly('#' + CSS.escape(element.id), element)) {
            return '#' + CSS.escape(element.id);
        }

        return pathSelector(element);
    }

    function anchorFor(element) {
        return {
            id: element.getAttribute('data-yak-id') || null,
            selector: selectorFor(element),
            tag: element.tagName.toLowerCase(),
            text: startOfText(element),
            path: pathSelector(element),
        };
    }

    function textStillMatches(element, anchor) {
        return anchor.text === '' || startOfText(element).indexOf(anchor.text) === 0;
    }

    function resolve(anchor) {
        var found = null;

        if (anchor.id) {
            found = document.querySelector(attributeSelector(anchor.id));
        }
        if (!found || !textStillMatches(found, anchor)) {
            try {
                found = document.querySelector(anchor.selector);
            } catch (error) {
                found = null;
            }
        }
        if (found && textStillMatches(found, anchor)) {
            return found;
        }
        if (anchor.text === '') {
            return null;
        }

        var sameTag = document.getElementsByTagName(anchor.tag);
        for (var index = 0; index < sameTag.length; index++) {
            if (textStillMatches(sameTag[index], anchor)) {
                return sameTag[index];
            }
        }

        return null;
    }

    function report() {
        var items = tracked.map(function (entry) {
            var element = resolve(entry.anchor);

            return { key: entry.key, rect: element ? documentRect(element) : null };
        });
        send({ type: 'yak.notes.rects', items: items });
    }

    function scheduleReport() {
        if (reportScheduled || tracked.length === 0) {
            return;
        }
        reportScheduled = true;

        var run = function () {
            reportScheduled = false;
            report();
        };

        if (document.hidden || document.visibilityState === 'hidden') {
            setTimeout(run, 50);
        } else {
            requestAnimationFrame(run);
        }
    }

    function clamp(value) {
        return Math.min(1, Math.max(0, Math.round(value * 10000) / 10000));
    }

    function sendPointer(pending) {
        var element = pending.element;

        if (!element.isConnected) {
            return;
        }
        var box = element.getBoundingClientRect();

        isPointerOut = true;
        pointerLastAt = Date.now();
        send({
            type: 'yak.notes.pointer',
            anchor: anchorFor(element),
            x: box.width > 0 ? clamp((pending.clientX - box.left) / box.width) : 0,
            y: box.height > 0 ? clamp((pending.clientY - box.top) / box.height) : 0,
            mode: noteMode ? 'note' : 'point',
        });
    }

    function flushPointer() {
        pointerTimer = null;

        if (pointerPending && pointerReports) {
            var pending = pointerPending;
            pointerPending = null;
            sendPointer(pending);
        }
    }

    function reportPointerGone() {
        if (pointerTimer !== null) {
            clearTimeout(pointerTimer);
            pointerTimer = null;
        }
        pointerPending = null;

        if (isPointerOut) {
            isPointerOut = false;
            send({ type: 'yak.notes.pointer', anchor: null, x: 0, y: 0, mode: noteMode ? 'note' : 'point' });
        }
    }

    function setMode(on) {
        noteMode = on;
        hoveredElement = null;
        document.documentElement.style.cursor = on ? 'crosshair' : '';
    }

    function isValidAnchor(anchor) {
        return !!anchor
            && typeof anchor.selector === 'string' && anchor.selector.length <= 1024
            && typeof anchor.tag === 'string' && TAG_PATTERN.test(anchor.tag)
            && typeof anchor.text === 'string' && anchor.text.length <= 200
            && (anchor.id === null || anchor.id === undefined || (typeof anchor.id === 'string' && ID_PATTERN.test(anchor.id)));
    }

    function isFiniteNumber(value) {
        return typeof value === 'number' && isFinite(value);
    }

    window.addEventListener('message', function (event) {
        var data = event.data;

        if (event.source !== window.parent || (parentOrigin !== '*' && event.origin !== parentOrigin) || !data || typeof data !== 'object') {
            return;
        }
        if (data.type === 'yak.notes.mode') {
            setMode(data.on === true);
        } else if (data.type === 'yak.notes.share') {
            pointerReports = data.pointer === true;

            if (!pointerReports) {
                reportPointerGone();
            }
        } else if (data.type === 'yak.notes.track' && Array.isArray(data.anchors)) {
            tracked = data.anchors.filter(function (entry) {
                return entry && typeof entry.key === 'string' && isValidAnchor(entry.anchor);
            }).slice(0, 500);
            report();
        } else if (data.type === 'yak.notes.scrollTo' && isFiniteNumber(data.x) && isFiniteNumber(data.y)) {
            window.scrollTo(data.x, data.y);
        }
    });

    window.addEventListener('pointermove', function (event) {
        if (!pointerReports || !(event.target instanceof Element)) {
            return;
        }
        pointerPending = { element: event.target, clientX: event.clientX, clientY: event.clientY };

        if (pointerTimer !== null) {
            return;
        }
        var wait = pointerLastAt + POINTER_EVERY_MS - Date.now();

        if (wait <= 0) {
            flushPointer();
        } else {
            pointerTimer = setTimeout(flushPointer, wait);
        }
    }, true);

    window.addEventListener('pointerleave', function (event) {
        if (pointerReports && (event.target === document.documentElement || event.target === document)) {
            reportPointerGone();
        }
    }, true);

    window.addEventListener('blur', function () {
        if (pointerReports) {
            reportPointerGone();
        }
    });

    BLOCKED_EVENTS.forEach(function (type) {
        window.addEventListener(type, function (event) {
            if (!noteMode) {
                return;
            }
            if (event.cancelable) {
                event.preventDefault();
            }
            event.stopImmediatePropagation();

            if (!(event.target instanceof Element)) {
                return;
            }
            if (type === 'click') {
                send({ type: 'yak.notes.pick', anchor: anchorFor(event.target), rect: documentRect(event.target) });
            } else if (type === 'mousemove' && event.target !== hoveredElement) {
                hoveredElement = event.target;
                send({ type: 'yak.notes.hover', rect: event.target === document.documentElement ? null : documentRect(event.target) });
            }
        }, true);
    });

    function isEditable(element) {
        if (!(element instanceof Element)) {
            return false;
        }

        return element.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(element.tagName);
    }

    var isTyping = false;

    // From the first change a person makes in a field until they leave it, so that nothing replaces the page under them.
    function setTyping(on) {
        if (on !== isTyping) {
            isTyping = on;
            send({ type: 'yak.notes.typing', on: on });
        }
    }

    window.addEventListener('input', function (event) {
        if (event.isTrusted && event.target === document.activeElement && isEditable(event.target)) {
            setTyping(true);
        }
    }, true);

    window.addEventListener('focusout', function () {
        setTyping(false);
    }, true);

    window.addEventListener('keydown', function (event) {
        if ((event.key === 'n' || event.key === 'N') && !event.ctrlKey && !event.metaKey && !event.altKey && !isEditable(event.target)) {
            send({ type: 'yak.notes.key', key: 'n' });
        } else if (event.key === 'Escape' && noteMode) {
            send({ type: 'yak.notes.key', key: 'Escape' });
        }
    }, true);

    // After a click in the page the keys go to it. The viewer around it gets the ones that the page has no use for.
    window.addEventListener('keydown', function (event) {
        if (event.defaultPrevented || noteMode || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey || isEditable(event.target)) {
            return;
        }
        var isArrow = event.key === 'ArrowLeft' || event.key === 'ArrowRight';

        if (event.key === 'Escape' || (isArrow && document.documentElement.scrollWidth <= window.innerWidth)) {
            send({ type: 'yak.notes.turn', key: event.key });
        }
    });

    var sentHeight = null;
    var heightScheduled = false;

    // Content that arrives after the page loaded changes the height without a scroll or a resize. A page that animates reports at most ten times a second.
    function scheduleHeight() {
        if (heightScheduled) {
            return;
        }
        heightScheduled = true;
        setTimeout(function () {
            heightScheduled = false;
            if (document.documentElement.scrollHeight !== sentHeight) {
                sendScroll();
            }
        }, 100);
    }

    function sendScroll() {
        sentHeight = document.documentElement.scrollHeight;
        send({
            type: 'yak.notes.scroll',
            x: window.scrollX,
            y: window.scrollY,
            maxY: Math.max(0, sentHeight - window.innerHeight),
            pageHeight: sentHeight,
        });
    }

    window.addEventListener('scroll', function (event) {
        if (event.target === document) {
            sendScroll();
        }
        scheduleReport();
    }, true);

    window.addEventListener('resize', function () {
        sendScroll();
        scheduleReport();
    });

    var lastPath = null;

    function sendLocation() {
        var path = location.pathname + location.search;

        if (path !== lastPath) {
            lastPath = path;
            send({ type: 'yak.notes.location', path: path });
        }
    }

    ['pushState', 'replaceState'].forEach(function (name) {
        var original = history[name];

        history[name] = function () {
            var result = original.apply(this, arguments);
            sendLocation();

            return result;
        };
    });

    window.addEventListener('popstate', sendLocation);

    var EMPTY_AFTER_MS = 5000;
    var EMPTY_CHECK_MS = 1000;

    // Nothing to see: no text, and no element that draws something by itself. A page in doubt counts as drawn.
    function isPageEmpty() {
        if (!document.body) {
            return false;
        }
        if (document.body.innerText.trim() !== '') {
            return false;
        }

        return !Array.prototype.some.call(document.body.querySelectorAll('*'), function (element) {
            var box = element.getBoundingClientRect();

            if (box.width === 0 || box.height === 0) {
                return false;
            }
            if (element.shadowRoot || element.matches('img, svg, canvas, video, audio, iframe, object, embed, input, button, textarea, select')) {
                return true;
            }
            var style = getComputedStyle(element);

            return style.backgroundImage !== 'none' || style.boxShadow !== 'none' || parseFloat(style.borderTopWidth) > 0 || parseFloat(style.borderBottomWidth) > 0 || (style.backgroundColor !== 'rgba(0, 0, 0, 0)' && style.backgroundColor !== 'transparent');
        });
    }

    function watchEmptyPage() {
        setTimeout(function check(isReported) {
            var isEmpty = isPageEmpty();

            if (isEmpty !== Boolean(isReported)) {
                send({ type: 'yak.notes.empty', on: isEmpty, error: firstError === null ? null : firstError.slice(0, 300) });
            }
            if (isEmpty) {
                setTimeout(check, EMPTY_CHECK_MS, true);
            }
        }, EMPTY_AFTER_MS, false);
    }

    function start() {
        var onChange = function () {
            scheduleReport();
            scheduleHeight();
        };
        new ResizeObserver(onChange).observe(document.documentElement);
        // The `load` of a picture does not bubble, so it is caught on the way down.
        document.addEventListener('load', scheduleHeight, true);
        window.addEventListener('load', scheduleHeight);
        new MutationObserver(onChange).observe(document.documentElement, {
            subtree: true,
            childList: true,
            attributes: true,
            characterData: true,
        });
        send({ type: 'yak.notes.ready', version: 1 });
        sendLocation();
        sendScroll();
        if (document.readyState === 'complete') {
            watchEmptyPage();
        } else {
            window.addEventListener('load', watchEmptyPage);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}());
