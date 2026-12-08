/**
 * window.layer compatibility shim — replaces layer.js v3.5.1 (24 KB +
 * its injected theme css) with native <dialog> elements. Covers the
 * subset legacy pages call:
 *   layer.alert(msg, opts?, yes?)            — Info dialog, OK button
 *   layer.confirm(msg, opts, yes)            — OK/Cancel
 *   layer.prompt(opts, yes, cancel?)         — Native <dialog> text prompt(s)
 *   layer.open({type:1, title, content, btn, btnAlign, yes})
 *                                            — content is a DOM Node
 *     (element or <template>.content fragment) cloned into the body
 *   layer.open({type:2, title, content:url, area:[w,h]}) — iframe
 *   layer.load(2, {shade}) / layer.closeAll('loading')   — spinner
 *   layer.close(index)
 * HTML strings are never re-parsed (CodeQL js/xss-through-dom): string
 * content renders as text — callers pass <template>.content instead.
 * A yes/callback returning false keeps the dialog open.
 */
(function () {
    var OPTS = window.nexusLayerOptions || {};
    var seq = 0;
    var dialogs = {};
    var loaders = [];

    function opt(section, key, fallback) {
        var s = OPTS[section];
        var v = s ? s[key] : undefined;
        return v !== undefined && v !== null ? v : fallback;
    }

    function mk(tag, cls, text) {
        var el = document.createElement(tag);
        if (cls) { el.className = cls; }
        if (text !== undefined) { el.textContent = text; }
        return el;
    }

    function closeDlg(dlg) {
        if (dlg && dlg.open) { dlg.close(); }
    }

    function register(dlg) {
        var idx = ++seq;
        dlg.setAttribute('data-nx-layer-index', String(idx));
        dialogs[idx] = dlg;
        dlg.addEventListener('close', function () { delete dialogs[idx]; dlg.remove(); });
        document.body.appendChild(dlg);
        dlg.showModal();
        return idx;
    }

    function shell(title) {
        var dlg = mk('dialog', 'nx-modal');
        var box = mk('div', 'nx-modal__box');
        var header = mk('div', 'nx-modal__header');
        header.appendChild(mk('h2', 'nx-modal__title', title || opt('alert', 'title', 'Info')));
        var x = mk('button', 'nx-modal__close', '×');
        x.type = 'button';
        x.setAttribute('aria-label', opt('labels', 'close', 'Close'));
        x.addEventListener('click', function () { closeDlg(dlg); });
        header.appendChild(x);
        box.appendChild(header);
        var body = mk('div', 'nx-modal__body');
        box.appendChild(body);
        var btns = mk('div', 'nx-modal__btns');
        box.appendChild(btns);
        dlg.appendChild(box);
        return { dlg: dlg, body: body, btns: btns };
    }

    function fillBody(body, content) {
        if (content && typeof content.cloneNode === 'function') {
            body.appendChild(content.cloneNode(true));
        } else if (typeof content === 'string') {
            body.textContent = content;
        }
    }

    function addBtn(btns, label, align, onClick) {
        var b = mk('button', 'nx-modal__btn', label);
        b.type = 'button';
        b.addEventListener('click', onClick);
        btns.appendChild(b);
        btns.className = 'nx-modal__btns nx-modal__btns--' + (align === 'c' ? 'center' : 'right');
    }

    function open(opts) {
        var o = opts || {};
        var s = shell(o.title);
        var idx;
        var btnList = o.btn || [];
        btnList.forEach(function (label, i) {
            addBtn(s.btns, label, o.btnAlign, function () {
                var cb = i === 0 ? o.yes : o['btn' + (i + 1)];
                var res = cb ? cb(idx, s.dlg) : undefined;
                if (res !== false) { closeDlg(s.dlg); }
            });
        });
        if (o.type === 2) {
            var fr = mk('iframe', 'nx-modal__frame');
            fr.src = String(o.content || '');
            if (o.title) { fr.title = o.title; }
            s.body.appendChild(fr);
            if (o.area) {
                s.dlg.style.width = o.area[0];
                s.dlg.style.height = o.area[1] || 'auto';
            }
        } else {
            fillBody(s.body, o.content);
        }
        idx = register(s.dlg);
        return idx;
    }

    window.layer = {
        open: open,
        alert: function (msg, opts, yes) {
            var o = opts || {};
            var idx;
            var s = shell(o.title || opt('alert', 'title', 'Info'));
            fillBody(s.body, typeof msg === 'string' ? msg : String(msg));
            addBtn(s.btns, (o.btn && o.btn[0]) || opt('confirm', 'btn', ['OK'])[0] || 'OK', o.btnAlign, function () {
                var res = yes ? yes(idx) : undefined;
                if (res !== false) { closeDlg(s.dlg); }
            });
            idx = register(s.dlg);
            return idx;
        },
        confirm: function (msg, opts, yes, cancel) {
            var o = opts || {};
            var idx;
            var s = shell(o.title || opt('confirm', 'title', 'Confirm'));
            fillBody(s.body, typeof msg === 'string' ? msg : String(msg));
            var labels = o.btn || opt('confirm', 'btn', ['OK', 'Cancel']);
            addBtn(s.btns, labels[0], o.btnAlign, function () {
                var res = yes ? yes(idx) : undefined;
                if (res !== false) { closeDlg(s.dlg); }
            });
            addBtn(s.btns, labels[1] || opt('alert', 'btn', ['OK', 'Cancel'])[1] || 'Cancel', o.btnAlign, function () {
                var res = cancel ? cancel(idx) : undefined;
                if (res !== false) { closeDlg(s.dlg); }
            });
            idx = register(s.dlg);
            return idx;
        },
        prompt: function (opts, yes, cancel) {
            var o = typeof opts === 'string' ? { title: opts, label: opts } : (opts || {});
            var multi = Array.isArray(o.fields) && o.fields.length > 0;
            var specs = multi ? o.fields : [{
                name: 'value',
                label: o.label || '',
                value: o.value || '',
                placeholder: o.placeholder || '',
                required: !!o.required,
                disallowBareScheme: !!o.disallowBareScheme,
                type: o.type || 'text'
            }];
            var s = shell(o.title || opt('confirm', 'title', 'Input'));
            var form = mk('form', 'nx-modal__form');
            form.setAttribute('novalidate', '');
            var inputs = [];
            var prefix = 'nx-prompt-' + (seq + 1) + '-';

            specs.forEach(function (spec, i) {
                var field = mk('div', 'nx-field');
                var id = prefix + i;
                if (spec.label) {
                    var lbl = mk('label', 'nx-field__label', spec.label);
                    lbl.setAttribute('for', id);
                    field.appendChild(lbl);
                }
                var initVal = spec.value !== undefined && spec.value !== null ? String(spec.value) : '';
                var fieldType = spec.type || 'text';
                var isMultiline = fieldType === 'textarea' || (fieldType === 'text' && /[\r\n]/.test(initVal));
                var inp = mk(isMultiline ? 'textarea' : 'input', 'nx-field__input');
                if (isMultiline) {
                    inp.rows = 2;
                } else {
                    inp.type = fieldType;
                }
                inp.id = id;
                inp.name = spec.name || ('field' + i);
                inp.value = initVal;
                if (spec.placeholder) { inp.placeholder = spec.placeholder; }
                if (spec.required) { inp.required = true; }
                field.appendChild(inp);
                form.appendChild(field);
                inputs.push({ el: inp, spec: spec });
            });

            var errEl = mk('p', 'nx-field__error');
            errEl.setAttribute('role', 'alert');
            errEl.hidden = true;
            form.appendChild(errEl);
            s.body.appendChild(form);

            var idx;
            var settled = false;
            var labels = o.btn || opt('confirm', 'btn', ['OK', 'Cancel']);

            function submit() {
                var missing = [];
                var firstBad = null;
                var values = {};
                inputs.forEach(function (item) {
                    var val = item.el.value.trim();
                    var empty = val === '' || (item.spec.disallowBareScheme && /^https?:\/\/$/i.test(val));
                    item.el.removeAttribute('aria-invalid');
                    if (item.spec.required && empty) {
                        item.el.setAttribute('aria-invalid', 'true');
                        if (!firstBad) { firstBad = item.el; }
                        missing.push(item.spec.label || item.spec.name);
                    }
                    values[item.spec.name] = item.el.value;
                });
                if (missing.length > 0) {
                    errEl.textContent = (o.errorPrefix ? o.errorPrefix + ' ' : '') + missing.join(', ');
                    errEl.hidden = false;
                    if (firstBad) { firstBad.focus(); }
                    return;
                }
                errEl.hidden = true;
                var payload = multi ? values : inputs[0].el.value;
                var res = yes ? yes(payload, idx) : undefined;
                if (res !== false) {
                    settled = true;
                    closeDlg(s.dlg);
                }
            }

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                submit();
            });
            form.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && e.target && e.target.tagName === 'INPUT') {
                    e.preventDefault();
                    submit();
                }
            });
            addBtn(s.btns, labels[0], o.btnAlign, submit);
            addBtn(s.btns, labels[1] || 'Cancel', o.btnAlign, function () {
                settled = true;
                var res = cancel ? cancel(idx) : undefined;
                if (res !== false) { closeDlg(s.dlg); }
            });
            s.dlg.addEventListener('close', function () {
                if (!settled && cancel) {
                    settled = true;
                    cancel(idx);
                }
            });

            idx = register(s.dlg);
            if (inputs.length > 0) {
                inputs[0].el.focus();
                if (inputs[0].el.value) { inputs[0].el.select(); }
            }
            return idx;
        },
        load: function () {
            var dlg = mk('dialog', 'nx-modal nx-modal--loading');
            dlg.setAttribute('aria-label', opt('labels', 'loading', 'Loading...'));
            dlg.appendChild(mk('div', 'nx-modal__spinner'));
            var idx = register(dlg);
            loaders.push(dlg);
            return idx;
        },
        close: function (idx) {
            closeDlg(dialogs[idx]);
        },
        closeAll: function (type) {
            if (type === 'loading') {
                loaders.forEach(closeDlg);
                loaders = [];
                return;
            }
            Object.keys(dialogs).forEach(function (k) { closeDlg(dialogs[k]); });
        }
    };
})();
