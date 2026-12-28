var uploadOfferSelect = document.querySelector('select[name="offer"]');
if (uploadOfferSelect) {
    // The select value is server-meaningful on submit (voter notification,
    // offer finalization) — track the last state the user actually confirmed
    // so a canceled overwrite can restore it instead of leaving the form
    // pointing at an offer whose data was never applied.
    var lastConfirmedOffer = uploadOfferSelect.value;
    uploadOfferSelect.addEventListener("change", function () {
        var id = this.value;
        if (id == 0) {
            lastConfirmedOffer = id;
            return;
        }
        nativePost("/web/offers/show", { id: id }, function (response) {
            if (response.ret != 0) {
                if (window.layer && typeof window.layer.alert === 'function') {
                    window.layer.alert(response.msg || 'Request failed');
                }
                return;
            }
            // UX-audit-3 №5: applying an offer overwrites the title, the
            // description (clearContent empties the editor) and the category.
            // Ask first when any of them holds user-typed content.
            // Stale responses are dropped entirely: if the user has already
            // moved to another offer, this response must neither prompt nor
            // revert — the newer selection owns the form state.
            if (uploadOfferSelect.value !== id) {
                return;
            }
            var descrEl = document.querySelector('textarea[name="descr"]');
            var nameNow = document.getElementById("name");
            var hasTyped = (descrEl && descrEl.value.trim() !== '') || (nameNow && nameNow.value.trim() !== '');
            if (hasTyped) {
                var message = uploadOfferSelect.getAttribute('data-overwrite-confirm') || 'Replace the current text with the offer data?';
                if (!window.confirm(message)) {
                    uploadOfferSelect.value = lastConfirmedOffer;
                    return;
                }
            }
            var nameEl = document.getElementById("name");
            if (nameEl) nameEl.value = response.data.name;
            clearContent();
            doInsert(response.data.descr, '', false);
            var catEl = document.getElementById("browsecat");
            if (catEl) {
                catEl.disabled = false;
                catEl.value = response.data.category;
                catEl.dispatchEvent(new Event('change'));
            }
            lastConfirmedOffer = id;
        });
    });
}

var uploadComposeForm = document.getElementById("compose");
if (uploadComposeForm) {
    var syncRelationRows = function () {
        var typeSelect = uploadComposeForm.querySelector("select[name=type]");
        var mode = typeSelect ? typeSelect.getAttribute("data-mode") : null;
        var value = typeSelect ? typeSelect.value : '0';
        document.querySelectorAll("[relation]").forEach(function (el) { el.style.display = 'none'; });
        if (mode && parseInt(value, 10) > 0) {
            document.querySelectorAll('[relation="mode_' + mode + '"]').forEach(function (el) { el.style.display = ''; });
        }
    };
    uploadComposeForm.addEventListener("change", function (e) {
        if (!e.target || !e.target.matches("select[name=type]")) return;
        syncRelationRows();
    });
    // After a failed POST the form is re-rendered with the chosen category
    // still selected — the relation rows must be visible again on load.
    syncRelationRows();

    var uploadSubmitBtn = document.getElementById("qr");
    var uploadIdleLabel = uploadSubmitBtn ? uploadSubmitBtn.textContent : null;
    uploadComposeForm.addEventListener("submit", function () {
        if (!uploadSubmitBtn || uploadSubmitBtn.disabled) { return; }
        uploadSubmitBtn.disabled = true;
        uploadSubmitBtn.classList.add("is-processing");
        uploadSubmitBtn.setAttribute("aria-busy", "true");
        var label = uploadSubmitBtn.querySelector(".nx-upload__btn-text");
        if (label) {
            label.textContent = uploadSubmitBtn.getAttribute("data-processing-label") || "Processing…";
        }
    });
    window.addEventListener("pageshow", function (event) {
        if (event.persisted && uploadSubmitBtn) {
            uploadSubmitBtn.disabled = false;
            uploadSubmitBtn.classList.remove("is-processing");
            uploadSubmitBtn.removeAttribute("aria-busy");
            var label = uploadSubmitBtn.querySelector(".nx-upload__btn-text");
            if (label && uploadIdleLabel !== null) { label.textContent = uploadIdleLabel; }
        }
    });
} else {
    document.querySelectorAll("[relation]").forEach(function (el) { el.style.display = 'none'; });
}

// Description draft, kept in this browser per user until the upload succeeds
// (site.js drops it then) or it expires.
(function () {
    var form = document.getElementById('compose');
    var key = form ? form.getAttribute('data-draft-key') : null;
    if (!key) { return; }

    var MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
    var notice = document.getElementById('descr-draft');
    var discardBtn = document.getElementById('descr-draft-discard');
    var timer = null;
    var ready = false;
    var lastText = '';

    function field() { return form.elements.descr; }

    function setText(text) {
        field().value = text;
        field().dispatchEvent(new Event('input', { bubbles: true }));
    }

    function readDraft() {
        try {
            var draft = JSON.parse(localStorage.getItem(key) || 'null');
            if (!draft || typeof draft.text !== 'string') { return ''; }
            if (Date.now() - draft.savedAt > MAX_AGE_MS) {
                localStorage.removeItem(key);
                return '';
            }
            return draft.text;
        } catch (e) { return ''; }
    }

    // Writes only real changes, so an idle tab never overwrites a newer
    // draft saved by another one.
    function save() {
        clearTimeout(timer);
        var text = field().value;
        if (!ready || text === lastText) { return; }
        try {
            if (text.trim() === '') {
                localStorage.removeItem(key);
            } else {
                localStorage.setItem(key, JSON.stringify({ text: text, savedAt: Date.now() }));
            }
            lastText = text;
        } catch (e) {}
    }

    function init() {
        if (ready) { return; }
        lastText = field().value;
        ready = true;
        var draft = lastText.trim() === '' ? readDraft() : '';
        if (draft !== '') {
            lastText = draft;
            setText(draft);
            if (notice) { notice.hidden = false; }
        }
    }

    // Livewire resets the textarea to the server value when it boots, so the
    // draft goes in after that; `load` covers a page where it did not start.
    document.addEventListener('livewire:initialized', init);
    window.addEventListener('load', init);

    form.addEventListener('input', function (e) {
        if (e.target !== field()) { return; }
        // Once the text is edited, "Discard" would also delete the new typing.
        if (ready && notice && field().value !== lastText) { notice.hidden = true; }
        clearTimeout(timer);
        timer = setTimeout(save, 500);
    });
    // Not on `submit`: Ctrl+Enter calls form.submit(), which skips that event.
    window.addEventListener('pagehide', function () {
        save();
        try { sessionStorage.setItem('nx-upload-draft-left', key); } catch (e) {}
    });

    if (discardBtn) {
        discardBtn.addEventListener('click', function () {
            setText('');
            save();
            field().focus();
        });
    }
})();
