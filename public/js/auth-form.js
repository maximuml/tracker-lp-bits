// Auth form behaviour, previously emitted per-page by
// App\Support\Form::passwordHashJs() / passwordChallengeJs() as inline
// nonce'd scripts. Configuration now lives on the <form> element's
// data-* attributes so this file can be a static 'self'-allowed asset.
//
// Modes (data-auth-form):
//   hash      — signup/security forms: validate + copy password into the
//               hidden hash-name field, then submit.
//   challenge — usercp security confirm: challenge-response via
//               /api/challenge (nxCrypto = WebCrypto + pure-JS fallback),
//               argon2id users fall back to plaintext submit over HTTPS.
//
// Lookups go through theForm.elements rather than querySelector: legacy
// rowsHtml emits stray table markup that makes the HTML parser foster-
// parent inputs outside the <form> element while keeping them
// form-associated. form.elements sees them; descendant selectors don't.
// Submission is intercepted on the form's submit event: a submit button
// associated via form="" dispatches it even when it lives outside the
// <form> element, and Enter inside an input hits the same path instead
// of bypassing the validate/fill-hidden-fields pipeline.
//
// Validation failures render inline (.nx-field__error[role="alert"]) so
// the auth layout does not need layer.js and never blocks on browser dialogs.
(function () {
    var forms = document.querySelectorAll('form[data-auth-form]');
    Array.prototype.forEach.call(forms, function (theForm) {
        theForm.addEventListener('submit', function (event) {
            // handle() finishes with theForm.submit(), which does not
            // re-fire this event, so there is no loop.
            event.preventDefault();
            handle(theForm);
        });
        theForm.addEventListener('input', function () {
            clearError(theForm);
        });
    });

    function clearError(theForm) {
        if (theForm._nxAuthErr && theForm._nxAuthErr.parentNode) {
            theForm._nxAuthErr.parentNode.removeChild(theForm._nxAuthErr);
        }
        theForm._nxAuthErr = null;
        Array.prototype.forEach.call(theForm.elements, function (el) {
            if (el.getAttribute && el.getAttribute('data-auth-invalid') === '1') {
                el.removeAttribute('aria-invalid');
                el.removeAttribute('data-auth-invalid');
            }
        });
    }

    function showError(theForm, message, field) {
        clearError(theForm);
        var msg = message || 'Invalid input';
        if (!field && window.layer && typeof window.layer.alert === 'function') {
            window.layer.alert(msg);
            return;
        }
        var err = document.createElement('p');
        err.className = 'nx-field__error';
        err.setAttribute('role', 'alert');
        err.setAttribute('data-auth-form-error', '');
        err.textContent = msg;
        theForm._nxAuthErr = err;
        if (field) {
            field.setAttribute('aria-invalid', 'true');
            field.setAttribute('data-auth-invalid', '1');
            var anchor = (field.parentNode && field.parentNode.classList && field.parentNode.classList.contains('nx-pw-wrap'))
                ? field.parentNode
                : field;
            if (anchor.parentNode) {
                anchor.parentNode.insertBefore(err, anchor.nextSibling);
            } else {
                theForm.insertBefore(err, theForm.firstChild);
            }
            if (typeof field.focus === 'function') { field.focus(); }
        } else {
            theForm.insertBefore(err, theForm.firstChild);
        }
    }

    function byName(theForm, name) {
        var el = theForm.elements.namedItem(name);
        return el instanceof Element ? el : null;
    }

    function byClass(theForm, cls) {
        var found = null;
        Array.prototype.forEach.call(theForm.elements, function (el) {
            if (!found && el.classList && el.classList.contains(cls)) found = el;
        });
        return found;
    }

    function handle(theForm) {
        var d = theForm.dataset;

        if (d.authForm === 'challenge') {
            if (byName(theForm, 'response') === null) {
                theForm.submit();
                return;
            }
            var cu = byName(theForm, d.usernameName);
            var cp = byClass(theForm, d.passwordClass);
            challengeLogin(cu ? cu.value : '', cp ? cp.value : '', theForm);
            return;
        }

        var usernameEl = byName(theForm, d.usernameName);
        var passwordEl = byClass(theForm, d.passwordClass);
        var passwordConfirmEl = byClass(theForm, d.passwordConfirmClass);
        var password = passwordEl ? passwordEl.value : '';

        if (d.passwordRequired === '1') {
            // UX-audit-3 №15: thresholds come from the server-rendered data
            // attributes (PasswordSetup constants), not a hardcoded copy —
            // a server-side policy change must not split the two checks.
            var minLength = parseInt(d.minLength || '6', 10);
            var maxLength = parseInt(d.maxLength || '40', 10);
            if (password.length < minLength) { showError(theForm, d.tipShort, passwordEl); return; }
            if (password.length > maxLength) { showError(theForm, d.tipLong, passwordEl); return; }
        }
        if (usernameEl && usernameEl.value === password) {
            showError(theForm, d.tipEqualUsername, passwordEl);
            return;
        }
        if (passwordConfirmEl && password !== passwordConfirmEl.value) {
            showError(theForm, d.tipUnmatched, passwordConfirmEl);
            return;
        }
        if (password !== '') {
            // Send plaintext password over HTTPS so the server can use
            // argon2id. Client-side SHA256 hashing prevented argon2id
            // upgrades.
            byName(theForm, d.passwordHashName).value = password;
            var passAgainHidden = byName(theForm, d.passwordConfirmClass);
            if (passAgainHidden) {
                passAgainHidden.value = passwordConfirmEl ? passwordConfirmEl.value : password;
            }
        }
        theForm.submit();
    }

    async function challengeLogin(username, password, theForm) {
        try {
            const challengeResponse = await fetch('/api/challenge', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({ username: username })
            });

            const challengeData = await challengeResponse.json();
            if (challengeData.ret !== 0) {
                showError(theForm, challengeData.msg, null);
                return;
            }

            // For argon2id users, send plaintext password (over HTTPS) since
            // the server-side hash cannot be computed client-side.
            if (challengeData.data.passhash_algo === 'argon2id') {
                byName(theForm, 'response').value = '';
                var oldPwd = byName(theForm, 'oldpassword');
                if (oldPwd) oldPwd.remove();
                var hiddenInput = document.createElement('input');
                hiddenInput.type = 'hidden';
                hiddenInput.name = 'oldpassword';
                hiddenInput.value = password;
                theForm.appendChild(hiddenInput);
                theForm.submit();
                return;
            }

            const clientHashedPassword = await nxCrypto.sha256(password);

            const serverSideHash = await nxCrypto.sha256(challengeData.data.secret + clientHashedPassword);

            const clientResponse = await nxCrypto.hmacSha256(serverSideHash, challengeData.data.challenge);
            byName(theForm, 'response').value = clientResponse;
            theForm.submit();
        } catch (error) {
            console.error(error);
            showError(theForm, error && error.message ? error.message : String(error), null);
        }
    }
})();
