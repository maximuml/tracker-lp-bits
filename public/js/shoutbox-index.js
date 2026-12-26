/**
 * Index-page shoutbox helpers — DOM-only concerns the Livewire
 * component cannot own: BBCode toolbar cursor insertion (plus the
 * `input` event wire:model needs to see DOM writes), the collapsed
 * mentions badge, long-message clamp toggling, @nick reply and avatar
 * fallbacks. All bindings are delegated on document so Livewire morph
 * cannot detach them.
 *
 * The full legacy script (ajax actions + polling + SSE) is loaded only
 * by the standalone /web/shoutbox document.
 */

var SHOUT_LANG_DATA = window.SHOUT_LANG || {};

function shoutboxT(key, fallback) {
    return SHOUT_LANG_DATA[key] || fallback;
}

function shoutboxWrap(tag, form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    var start = '[' + tag + ']';
    var end = '[/' + tag + ']';
    shoutboxInsertAt(ta, start, end);
    ta.focus();
}

function shoutboxPrompt(opts, onOk, onCancel) {
    if (window.layer && typeof window.layer.prompt === 'function') {
        window.layer.prompt(opts, onOk, onCancel);
        return;
    }
    var multi = Array.isArray(opts.fields) && opts.fields.length > 0;
    var specs = multi ? opts.fields : [{
        name: 'value',
        label: opts.label || '',
        value: opts.value || '',
        required: !!opts.required,
        disallowBareScheme: !!opts.disallowBareScheme,
        type: opts.type || 'text'
    }];
    var dlg = document.createElement('dialog');
    dlg.className = 'nx-modal';
    dlg.setAttribute('data-shout-prompt', '1');
    var hdr = document.createElement('div');
    hdr.className = 'nx-modal__hdr';
    var ttl = document.createElement('span');
    ttl.className = 'nx-modal__title';
    ttl.textContent = opts.title || 'Input';
    var closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'nx-modal__close';
    closeBtn.setAttribute('aria-label', 'Close');
    closeBtn.textContent = '\u00d7';
    closeBtn.addEventListener('click', function () { dlg.close(); });
    hdr.appendChild(ttl);
    hdr.appendChild(closeBtn);
    dlg.appendChild(hdr);

    var body = document.createElement('div');
    body.className = 'nx-modal__body';
    var form = document.createElement('form');
    form.className = 'nx-modal__form';
    form.setAttribute('novalidate', '');
    var inputs = [];
    var idPrefix = 'nx-shout-prompt-' + Date.now() + '-';
    specs.forEach(function (spec, i) {
        var field = document.createElement('div');
        field.className = 'nx-field';
        var id = idPrefix + i;
        if (spec.label) {
            var lbl = document.createElement('label');
            lbl.className = 'nx-field__label';
            lbl.setAttribute('for', id);
            lbl.textContent = spec.label;
            field.appendChild(lbl);
        }
        var inp = document.createElement('input');
        inp.className = 'nx-field__input';
        inp.id = id;
        inp.type = spec.type || 'text';
        inp.value = spec.value !== undefined && spec.value !== null ? String(spec.value) : '';
        if (spec.placeholder) { inp.placeholder = spec.placeholder; }
        if (spec.required) { inp.required = true; }
        field.appendChild(inp);
        form.appendChild(field);
        inputs.push({ el: inp, spec: spec });
    });
    body.appendChild(form);
    dlg.appendChild(body);

    var btns = document.createElement('div');
    btns.className = 'nx-modal__btns nx-modal__btns--right';
    var settled = false;
    function submit() {
        var values = {};
        for (var i = 0; i < inputs.length; i++) {
            var item = inputs[i];
            var val = item.el.value.trim();
            var empty = val === '' || (item.spec.disallowBareScheme && /^https?:\/\/$/i.test(val));
            if (item.spec.required && empty) {
                item.el.focus();
                return;
            }
            values[item.spec.name] = item.el.value;
        }
        settled = true;
        dlg.close();
        if (onOk) { onOk(multi ? values : inputs[0].el.value); }
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
    form.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229 && e.target && e.target.tagName === 'INPUT') {
            e.preventDefault();
            submit();
        }
    });
    var okBtn = document.createElement('button');
    okBtn.type = 'button';
    okBtn.className = 'nx-modal__btn';
    okBtn.textContent = 'OK';
    okBtn.addEventListener('click', submit);
    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'nx-modal__btn';
    cancelBtn.textContent = 'Cancel';
    cancelBtn.addEventListener('click', function () { dlg.close(); });
    btns.appendChild(okBtn);
    btns.appendChild(cancelBtn);
    dlg.appendChild(btns);
    dlg.addEventListener('close', function () {
        if (dlg.parentNode) { dlg.parentNode.removeChild(dlg); }
        if (!settled && onCancel) { onCancel(); }
    });
    document.body.appendChild(dlg);
    if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
    if (inputs.length > 0) {
        inputs[0].el.focus();
        if (inputs[0].el.value) { inputs[0].el.select(); }
    }
}

function shoutboxSpoiler(form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    shoutboxPrompt({
        title: 'Spoiler',
        label: shoutboxT('spoilerTitle', 'Spoiler title (optional):'),
        value: ''
    }, function (title) {
        var clean = (title || '').trim();
        var start = clean ? '[spoiler=' + clean + ']' : '[spoiler]';
        shoutboxInsertAt(ta, start, '[/spoiler]');
        ta.focus();
    }, function () { ta.focus(); });
}

function shoutboxQuote(form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    shoutboxPrompt({
        title: 'Quote',
        label: shoutboxT('quoteAuthor', 'Quote author (optional):'),
        value: ''
    }, function (author) {
        var clean = (author || '').trim();
        var start = clean ? '[quote=' + clean + ']' : '[quote]';
        shoutboxInsertAt(ta, start, '[/quote]');
        ta.focus();
    }, function () { ta.focus(); });
}

function shoutboxLink(form, field) {
    var ta = document.forms[form].elements[field];
    if (!ta) { return; }
    var sel = typeof ta.selectionStart === 'number'
        ? ta.value.substring(ta.selectionStart, ta.selectionEnd)
        : '';
    shoutboxPrompt({
        title: 'URL',
        fields: [
            { name: 'url', label: shoutboxT('url', 'URL:'), value: '', placeholder: 'https://', required: true, disallowBareScheme: true, type: 'url' },
            { name: 'text', label: shoutboxT('linkText', 'Link text (optional):'), value: sel }
        ]
    }, function (vals) {
        var url = (vals.url || '').trim();
        if (!url) { return; }
        var text = (vals.text || '').trim() || url;
        var ins = '[url=' + url + ']' + text + '[/url]';
        if (typeof ta.selectionStart !== 'undefined') {
            var ss = ta.selectionStart;
            var se = ta.selectionEnd;
            ta.value = ta.value.substring(0, ss) + ins + ta.value.substring(se);
            ta.setSelectionRange(ss + ins.length, ss + ins.length);
        } else {
            ta.value += ins;
        }
        shoutboxNotify(ta);
        ta.focus();
    }, function () { ta.focus(); });
}

function shoutboxNotify(ta) {
    // wire:model only syncs on a real input event — DOM-level writes must re-fire it.
    ta.dispatchEvent(new Event('input', { bubbles: true }));
}

function shoutboxInsertAt(ta, before, after) {
    if (typeof ta.selectionStart !== 'undefined') {
        var ss = ta.selectionStart;
        var se = ta.selectionEnd;
        var sel = ta.value.substring(ss, se);
        var ins = before + sel + after;
        ta.value = ta.value.substring(0, ss) + ins + ta.value.substring(se);
        if (sel === '') {
            ta.setSelectionRange(ss + before.length, ss + before.length);
        } else {
            ta.setSelectionRange(ss, ss + ins.length);
        }
    } else {
        ta.value += before + after;
    }
    shoutboxNotify(ta);
}

function shoutReply(nick) {
    try {
        var input = document.forms && document.forms['shbox'] && document.forms['shbox'].shbox_text;
        if (!input) { return false; }
        var prefix = '@' + nick + ', ';
        var val = input.value || '';
        if (val.indexOf(prefix) !== 0) {
            input.value = prefix + val;
            shoutboxNotify(input);
        }
        input.focus();
        try { input.setSelectionRange(input.value.length, input.value.length); } catch (e) {}
    } catch (e) {}
    return false;
}

function shoutboxToggleEmoji(form, field) {
    var panel = document.getElementById('shoutbox-emoji-panel');
    if (!panel) { return; }
    panel.style.display = (panel.style.display === 'none' || panel.style.display === '') ? 'block' : 'none';
}

// Delegated bindings — document-level so Livewire morph cannot detach them.
document.addEventListener('click', function (e) {
    var link = e.target && e.target.closest ? e.target.closest('a[data-nick]') : null;
    if (link) {
        shoutReply(link.getAttribute('data-nick') || '');
        e.preventDefault();
        return;
    }

    var toggle = e.target && e.target.closest ? e.target.closest('.shout-msg-toggle') : null;
    if (toggle) {
        var msg = toggle.previousSibling;
        while (msg && msg.nodeType === 3) { msg = msg.previousSibling; }
        if (msg) {
            var clamped = msg.classList.toggle('shout-msg-clamped');
            toggle.textContent = clamped ? toggle.getAttribute('data-off') : toggle.getAttribute('data-on');
        }
        e.preventDefault();
        return;
    }

    var t = e.target;
    if (!t || !t.closest) { return; }
    var tool = t.closest('button[data-shout-tool]');
    if (tool) {
        var kind = tool.getAttribute('data-shout-tool');
        var form = tool.getAttribute('data-form');
        var field = tool.getAttribute('data-field');
        if (kind === 'wrap') {
            shoutboxWrap(tool.getAttribute('data-tag'), form, field);
        } else if (kind === 'spoiler') {
            shoutboxSpoiler(form, field);
        } else if (kind === 'quote') {
            shoutboxQuote(form, field);
        } else if (kind === 'link') {
            shoutboxLink(form, field);
        } else if (kind === 'emoji') {
            shoutboxToggleEmoji(form, field);
        }
        e.preventDefault();
    }
});

document.addEventListener('error', function (e) {
    var img = e.target;
    if (img && img.tagName === 'IMG' && img.classList && img.classList.contains('shout-avatar')) {
        var fb = img.getAttribute('data-fallback');
        if (fb && img.src.indexOf(fb) === -1) {
            try {
                var u = new URL(fb, window.location.href);
                if (u.protocol === 'http:' || u.protocol === 'https:') { img.src = u.href; }
            } catch (err) { /* not a URL — ignore */ }
        }
    }
}, true);

// Collapsed mentions badge: while the Livewire card is closed, count
// shoutrow-mentions-me rows added since the collapse. Clicking the
// badge dispatches 'shoutbox-expand' back to the component.
(function () {
    if (window.self !== window.top) { return; }

    var panel = document.getElementById('kshoutbox');
    var badge = document.getElementById('shoutbox-mentions');
    if (!panel || !badge) { return; }

    var mentionBaseline = -1;

    function isCollapsed() {
        return panel.classList.contains('nx-hidden');
    }

    function shoutMentionCount() {
        return panel.querySelectorAll('.shoutrow-mentions-me').length;
    }

    function shoutCollapseScan() {
        if (!isCollapsed()) {
            badge.hidden = true;
            mentionBaseline = -1;
            return;
        }
        if (mentionBaseline < 0) { mentionBaseline = shoutMentionCount(); return; }
        var delta = shoutMentionCount() - mentionBaseline;
        if (delta > 0) {
            badge.hidden = false;
            badge.textContent = shoutboxT('newMentions', '%d new mentions').replace('%d', String(delta));
        } else {
            badge.hidden = true;
        }
    }

    badge.addEventListener('click', function () {
        if (isCollapsed() && window.Livewire && typeof window.Livewire.dispatch === 'function') {
            window.Livewire.dispatch('shoutbox-expand');
        }
    });

    // Capture the mention baseline at the moment the panel collapses — a
    // scan-scheduled capture would let mentions arriving between collapse
    // and the first scan slip into the baseline unseen.
    if (typeof MutationObserver !== 'undefined') {
        var observer = new MutationObserver(function () {
            mentionBaseline = isCollapsed() ? shoutMentionCount() : -1;
            badge.hidden = true;
        });
        observer.observe(panel, { attributes: true, attributeFilter: ['class'] });
    }

    // Livewire poll morphs in new rows — scan shortly after each render
    // cycle is pointless to time exactly, so use the same poll interval
    // plus a slow safety scan. The shout BroadcastChannel carries refresh
    // pings from other tabs/the iframe — scan on those too.
    if (window.Livewire && typeof window.Livewire.hook === 'function') {
        try {
            window.Livewire.hook('morph.updated', function () {
                setTimeout(shoutCollapseScan, 0);
            });
        } catch (e) {}
    }
    if (typeof BroadcastChannel !== 'undefined') {
        try {
            new BroadcastChannel('nx-shout-shoutbox').addEventListener('message', function () {
                shoutCollapseScan();
            });
        } catch (e) {}
    }
    setInterval(shoutCollapseScan, 15000);

    shoutCollapseScan();
})();

// Livewire confirm dialogs render as inert <dialog> markup; promote them
// to modal so the native focus trap applies. Escape is kept in sync via
// wire:keydown.escape.window — suppress the native cancel default, which
// would close the dialog while Livewire still considers it open.
(function () {
    function promote(node) {
        if (node.nodeType !== 1) { return; }
        var list = [];
        if (node.matches && node.matches('dialog.nx-modal')) { list.push(node); }
        if (node.querySelectorAll) {
            list = list.concat([].slice.call(node.querySelectorAll('dialog.nx-modal')));
        }
        list.forEach(function (dlg) {
            if (!dlg.open) {
                try { dlg.showModal(); } catch (e) {}
            }
        });
    }

    new MutationObserver(function (records) {
        records.forEach(function (r) {
            [].forEach.call(r.addedNodes, promote);
        });
    }).observe(document.body, { childList: true, subtree: true });

    document.addEventListener('cancel', function (e) {
        if (e.target && e.target.matches && e.target.matches('dialog.nx-modal:not([data-shout-prompt])')) {
            e.preventDefault();
        }
    }, true);
})();
