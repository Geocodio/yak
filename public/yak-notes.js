(function () {
    if (window.__yakNotes) {
        return;
    }
    window.__yakNotes = true;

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

    function send(message) {
        window.parent.postMessage(message, '*');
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

        if (event.source !== window.parent || !data || typeof data !== 'object') {
            return;
        }
        if (data.type === 'yak.notes.mode') {
            setMode(data.on === true);
        } else if (data.type === 'yak.notes.track' && Array.isArray(data.anchors)) {
            tracked = data.anchors.filter(function (entry) {
                return entry && typeof entry.key === 'string' && isValidAnchor(entry.anchor);
            }).slice(0, 500);
            report();
        } else if (data.type === 'yak.notes.scrollTo' && isFiniteNumber(data.x) && isFiniteNumber(data.y)) {
            window.scrollTo(data.x, data.y);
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

    window.addEventListener('keydown', function (event) {
        if ((event.key === 'n' || event.key === 'N') && !event.ctrlKey && !event.metaKey && !event.altKey && !isEditable(event.target)) {
            send({ type: 'yak.notes.key', key: 'n' });
        } else if (event.key === 'Escape' && noteMode) {
            send({ type: 'yak.notes.key', key: 'Escape' });
        }
    }, true);

    window.addEventListener('scroll', function (event) {
        if (event.target === document) {
            send({ type: 'yak.notes.scroll', x: window.scrollX, y: window.scrollY });
        }
        scheduleReport();
    }, true);

    window.addEventListener('resize', scheduleReport);

    function start() {
        new ResizeObserver(scheduleReport).observe(document.documentElement);
        new MutationObserver(scheduleReport).observe(document.documentElement, {
            subtree: true,
            childList: true,
            attributes: true,
            characterData: true,
        });
        send({ type: 'yak.notes.ready', version: 1 });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
}());
