// Modern BBCode editor behaviour:
// - Pure selectionStart/selectionEnd (wraps selected text cleanly)
// - Multi-editor & Livewire-morph safe (per-editor state via WeakMap,
//   dispatches 'input' events so wire:model stays in sync)
// - Keyboard shortcuts inside editor textareas: Ctrl/Cmd+B/I/U/K
// - Native <dialog> prompts via window.layer.prompt (no browser blocking dialogs)
//
// Delegated listeners in site.js dispatch data-bbcode-action /
// data-bbcode-alterfont events here. External callers: upload.js ->
// clearContent() / doInsert(), attachment iframe -> parent.tag_extimage().
(function () {
    if (!document.querySelector('[data-bbcode-editor]')) { return; }

    var states = new WeakMap();
    var lastContainer = null;

    function resolveContainer(trigger) {
        if (trigger && trigger.closest) {
            var c = trigger.closest('[data-bbcode-editor]');
            if (c) {
                lastContainer = c;
                return c;
            }
        }
        if (lastContainer && document.contains(lastContainer)) {
            return lastContainer;
        }
        var first = document.querySelector('[data-bbcode-editor]');
        if (first) { lastContainer = first; }
        return first;
    }

    function getState(container) {
        var st = states.get(container);
        if (!st) {
            st = { stack: [], open: {} };
            states.set(container, st);
        }
        return st;
    }

    function getTextarea(container) {
        if (!container) { return null; }
        var ta = container.querySelector('textarea');
        if (ta) { return ta; }
        var formName = container.getAttribute('data-form');
        var textName = container.getAttribute('data-text');
        var form = formName && document.forms[formName];
        return form && textName ? form.elements[textName] || null : null;
    }

    function getToolbarControl(container, name) {
        if (!container || !name) { return null; }
        if (/^[a-z0-9_-]+$/i.test(name)) {
            var el = container.querySelector('[name="' + name + '"]');
            if (el) { return el; }
        }
        var formName = container.getAttribute('data-form');
        var form = formName && document.forms[formName];
        return form ? form.elements[name] || null : null;
    }

    function notifyInput(ta) {
        ta.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function updateTagCount(container) {
        var st = getState(container);
        var btn = getToolbarControl(container, 'tagcount');
        if (btn) {
            btn.value = 'Close last, Open ' + st.stack.length;
        }
    }

    function insertInto(container, openTag, closeTag, isSingle) {
        var ta = getTextarea(container);
        if (!ta) { return false; }

        var isClose = false;
        var val = ta.value;
        var start = typeof ta.selectionStart === 'number' ? ta.selectionStart : val.length;
        var end = typeof ta.selectionEnd === 'number' ? ta.selectionEnd : val.length;
        var selected = val.slice(start, end);

        var insertion;
        var cursorStart;
        var cursorEnd;
        if (closeTag && selected.length > 0) {
            insertion = openTag + selected + closeTag;
            cursorStart = start + openTag.length;
            cursorEnd = cursorStart + selected.length;
        } else {
            insertion = openTag;
            cursorStart = start + openTag.length;
            cursorEnd = cursorStart;
            if (isSingle) { isClose = true; }
        }

        ta.value = val.slice(0, start) + insertion + val.slice(end);
        ta.focus();
        if (typeof ta.setSelectionRange === 'function') {
            ta.setSelectionRange(cursorStart, cursorEnd);
        }
        notifyInput(ta);
        return isClose;
    }

    function selectedText(container) {
        var ta = getTextarea(container);
        if (!ta || typeof ta.selectionStart !== 'number') { return ''; }
        return ta.value.slice(ta.selectionStart, ta.selectionEnd);
    }

    function singleLineSelection(container) {
        return selectedText(container).replace(/[\r\n]+/g, ' ');
    }

    function openPrompt(container, opts, onOk) {
        if (window.layer && typeof window.layer.prompt === 'function') {
            window.layer.prompt(opts, onOk, function () {
                var ta = getTextarea(container);
                if (ta) { ta.focus(); }
            });
        }
    }

    window.cstat = function (trigger) {
        var c = resolveContainer(trigger);
        if (c) { updateTagCount(c); }
    };

    window.doInsert = function (openTag, closeTag, isSingle, trigger) {
        var c = resolveContainer(trigger);
        return c ? insertInto(c, openTag, closeTag || '', !!isSingle) : false;
    };

    window.add_code = function (code, trigger) {
        var c = resolveContainer(trigger);
        if (c) { insertInto(c, code, '', false); }
    };

    window.clearContent = function (trigger) {
        var c = resolveContainer(trigger);
        var ta = getTextarea(c);
        if (!ta) { return; }
        ta.value = '';
        notifyInput(ta);
    };

    window.closeall = function (trigger) {
        var c = resolveContainer(trigger);
        if (!c) { return; }
        var st = getState(c);
        if (st.stack.length > 0) {
            var tag = st.stack.pop();
            insertInto(c, '[/' + tag + ']', '', false);
            if (tag !== 'color' && tag !== 'font' && tag !== 'size') {
                var btn = getToolbarControl(c, tag);
                if (btn) { btn.value = tag.toUpperCase(); }
                st.open[tag] = false;
            }
            updateTagCount(c);
            return;
        }
        updateTagCount(c);
        var ta = getTextarea(c);
        if (ta) { ta.focus(); }
    };

    window.simpletag = function (tag, trigger) {
        var c = resolveContainer(trigger);
        if (!c || !tag) { return; }
        if (selectedText(c).length > 0) {
            insertInto(c, '[' + tag + ']', '[/' + tag + ']', false);
            return;
        }
        var st = getState(c);
        if (!st.open[tag]) {
            if (insertInto(c, '[' + tag + ']', '[/' + tag + ']', true)) {
                st.open[tag] = true;
                var btn = getToolbarControl(c, tag);
                if (btn && btn.value.slice(-1) !== '*') { btn.value += '*'; }
                st.stack.push(tag);
                updateTagCount(c);
            }
        } else {
            var idx = st.stack.lastIndexOf(tag);
            if (idx === -1) {
                st.open[tag] = false;
                return;
            }
            while (st.stack.length > idx) {
                var removed = st.stack.pop();
                insertInto(c, '[/' + removed + ']', '', false);
                if (removed !== 'color' && removed !== 'font' && removed !== 'size') {
                    var rbtn = getToolbarControl(c, removed);
                    if (rbtn) { rbtn.value = removed.toUpperCase(); }
                    st.open[removed] = false;
                }
            }
            updateTagCount(c);
        }
    };

    window.alterfont = function (val, tag, trigger) {
        var c = resolveContainer(trigger);
        if (!c || !val || val === '0' || !tag) { return; }
        var st = getState(c);
        if (insertInto(c, '[' + tag + '=' + val + ']', '[/' + tag + ']', true)) {
            st.stack.push(tag);
        }
        var sel = getToolbarControl(c, tag);
        if (sel && typeof sel.selectedIndex === 'number') { sel.selectedIndex = 0; }
        updateTagCount(c);
    };

    window.tag_url = function (promptUrl, promptTitle, promptError, trigger) {
        var c = resolveContainer(trigger);
        if (!c) { return; }
        var sel = singleLineSelection(c);
        openPrompt(c, {
            title: 'URL',
            errorPrefix: promptError || '',
            fields: [
                { name: 'url', label: promptUrl || 'URL', value: 'https://', required: true, disallowBareScheme: true, type: 'url' },
                { name: 'title', label: promptTitle || 'Title', value: sel, required: true }
            ]
        }, function (vals) {
            insertInto(c, '[url=' + vals.url.trim() + ']' + vals.title + '[/url]', '', false);
        });
    };

    window.tag_image = function (promptImageUrl, promptError, trigger) {
        var c = resolveContainer(trigger);
        if (!c) { return; }
        openPrompt(c, {
            title: 'IMG',
            label: promptImageUrl || 'Image URL',
            value: 'https://',
            required: true,
            disallowBareScheme: true,
            type: 'url',
            errorPrefix: promptError || ''
        }, function (url) {
            insertInto(c, '[img]' + url.trim() + '[/img]', '', false);
        });
    };

    window.tag_list = function (promptEnterItem, promptError, trigger) {
        var c = resolveContainer(trigger);
        if (!c) { return; }
        var sel = selectedText(c);
        if (/[\r\n]/.test(sel)) {
            var formatted = sel.split(/\r?\n/).map(function (line) {
                return line.trim() !== '' && !/^\s*\[\*\]/.test(line) ? '[*]' + line : line;
            }).join('\n');
            insertInto(c, formatted, '', false);
            return;
        }
        openPrompt(c, {
            title: 'List',
            label: promptEnterItem || 'List item',
            value: sel,
            required: true,
            errorPrefix: promptError || ''
        }, function (item) {
            insertInto(c, '[*]' + item, '', false);
        });
    };

    window.tag_email = function (promptEmail, promptError, trigger) {
        var c = resolveContainer(trigger);
        if (!c) { return; }
        openPrompt(c, {
            title: 'Email',
            label: promptEmail || 'Email',
            value: singleLineSelection(c),
            required: true,
            type: 'email',
            errorPrefix: promptError || ''
        }, function (email) {
            insertInto(c, '[email]' + email.trim() + '[/email]', '', false);
        });
    };

    window.tag_extimage = function (content, trigger) {
        var c = resolveContainer(trigger);
        if (c) { insertInto(c, content, '', false); }
    };

    window.winop = function (trigger) {
        var c = resolveContainer(trigger);
        if (!c) { return; }
        var form = c.getAttribute('data-form') || '';
        var text = c.getAttribute('data-text') || '';
        window.open(
            '/web/moresmilies?form=' + encodeURIComponent(form) + '&text=' + encodeURIComponent(text),
            'mywin',
            'height=500,width=500,resizable=no,scrollbars=yes'
        );
    };

    document.addEventListener('focusin', function (e) {
        var c = e.target && e.target.closest ? e.target.closest('[data-bbcode-editor]') : null;
        if (c) { lastContainer = c; }
    });

    document.addEventListener('keydown', function (e) {
        if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey) { return; }
        var ta = e.target;
        if (!ta || ta.tagName !== 'TEXTAREA') { return; }
        var c = ta.closest('[data-bbcode-editor]');
        if (!c) { return; }
        var key = (e.key || '').toLowerCase();
        if (key === 'b' || key === 'i' || key === 'u') {
            e.preventDefault();
            window.simpletag(key, c);
        } else if (key === 'k') {
            e.preventDefault();
            var urlBtn = c.querySelector('[data-bbcode-action="tag_url"]');
            window.tag_url(
                urlBtn ? urlBtn.getAttribute('data-prompt1') : null,
                urlBtn ? urlBtn.getAttribute('data-prompt2') : null,
                urlBtn ? urlBtn.getAttribute('data-prompt3') : null,
                c
            );
        }
    });
})();
