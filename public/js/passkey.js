const Passkey = (() => {
    const apiUrl = '/ajax';

    const supported = () => {
        return window.PublicKeyCredential;
    }

    const conditionalSupported = () => {
        return supported() && PublicKeyCredential.isConditionalMediationAvailable;
    }

    const isCMA = async () => {
        return await PublicKeyCredential.isConditionalMediationAvailable();
    }

    const getArgs = async (type) => {
        const getArgsParams = new URLSearchParams();
        getArgsParams.set('action', type === 'create' ? 'getPasskeyCreateArgs' : 'getPasskeyGetArgs');

        const response = await fetch(apiUrl, {
            method: 'POST',
            body: getArgsParams,
        });
        const data = await response.json();
        if (data.ret !== 0) {
            throw new Error(data.msg);
        }

        const options = data.data.options;
        recursiveBase64StrToArrayBuffer(options);
        return {
            challengeId: data.data.challengeId,
            options: options,
        };
    }

    const createRegistration = async () => {
        const args = await getArgs('create');

        const cred = await navigator.credentials.create(args.options);

        const processCreateParams = new URLSearchParams();
        processCreateParams.set('action', 'processPasskeyCreate');
        processCreateParams.set('params[challengeId]', args.challengeId);
        processCreateParams.set('params[transports]', cred.response.getTransports ? cred.response.getTransports() : null)
        processCreateParams.set('params[clientDataJSON]', cred.response.clientDataJSON ? arrayBufferToBase64(cred.response.clientDataJSON) : null);
        processCreateParams.set('params[attestationObject]', cred.response.attestationObject ? arrayBufferToBase64(cred.response.attestationObject) : null);

        const response = await fetch(apiUrl, {
            method: 'POST',
            body: processCreateParams,
        });
        const data = await response.json();
        if (data.ret !== 0) {
            throw new Error(data.msg);
        }
    }

    let abortController;

    const checkRegistration = async (conditional, showLoading) => {
        if (abortController) {
            abortController.abort()
            abortController = null;
        }
        if (!conditional) showLoading();
        const args = await getArgs('get');
        const options = args.options;
        if (conditional) {
            abortController = new AbortController();
            options.signal = abortController.signal;
            options.mediation = 'conditional';
        }

        const cred = await navigator.credentials.get(options);

        if (conditional) showLoading();

        const processGetParams = new URLSearchParams();
        processGetParams.set('action', 'processPasskeyGet');
        processGetParams.set('params[challengeId]', args.challengeId);
        processGetParams.set('params[id]', cred.rawId ? arrayBufferToBase64(cred.rawId) : null);
        processGetParams.set('params[clientDataJSON]', cred.response.clientDataJSON ? arrayBufferToBase64(cred.response.clientDataJSON) : null);
        processGetParams.set('params[authenticatorData]', cred.response.authenticatorData ? arrayBufferToBase64(cred.response.authenticatorData) : null);
        processGetParams.set('params[signature]', cred.response.signature ? arrayBufferToBase64(cred.response.signature) : null);
        processGetParams.set('params[userHandle]', cred.response.userHandle ? arrayBufferToBase64(cred.response.userHandle) : null);

        const response = await fetch(apiUrl, {
            method: 'POST',
            body: processGetParams,
        });
        const data = await response.json();
        if (data.ret !== 0) {
            throw new Error(data.msg);
        }
    }

    const deleteRegistration = async (credentialId) => {
        const deleteParams = new URLSearchParams();
        deleteParams.set('action', 'deletePasskey');
        deleteParams.set('params[credentialId]', credentialId);

        const response = await fetch(apiUrl, {
            method: 'POST',
            body: deleteParams,
        });
        const data = await response.json();
        if (data.ret !== 0) {
            throw new Error(data.msg);
        }
    }

    const recursiveBase64StrToArrayBuffer = (obj) => {
        let prefix = '=?BINARY?B?';
        let suffix = '?=';
        if (typeof obj === 'object') {
            for (let key in obj) {
                if (typeof obj[key] === 'string') {
                    let str = obj[key];
                    if (str.substring(0, prefix.length) === prefix && str.substring(str.length - suffix.length) === suffix) {
                        str = str.substring(prefix.length, str.length - suffix.length);

                        let binary_string = window.atob(str);
                        let len = binary_string.length;
                        let bytes = new Uint8Array(len);
                        for (let i = 0; i < len; i++) {
                            bytes[i] = binary_string.charCodeAt(i);
                        }
                        obj[key] = bytes.buffer;
                    }
                } else {
                    recursiveBase64StrToArrayBuffer(obj[key]);
                }
            }
        }
    }

    const arrayBufferToBase64 = (buffer) => {
        let binary = '';
        let bytes = new Uint8Array(buffer);
        let len = bytes.byteLength;
        for (let i = 0; i < len; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return window.btoa(binary);
    }

    // WebAuthn forbids IP addresses as rpId — passkeys can never work when
    // the site is reached over a bare IPv4/IPv6 host. localhost is allowed.
    const ipHost = () => {
        const host = window.location.hostname;
        return /^\d{1,3}(\.\d{1,3}){3}$/.test(host) || host.includes(':');
    }

    return {
        supported: supported,
        conditionalSupported: conditionalSupported,
        createRegistration: createRegistration,
        checkRegistration: checkRegistration,
        deleteRegistration: deleteRegistration,
        isCMA: isCMA,
        ipHost: ipHost,
    }
})();

// layer.js is not loaded on the auth layout — disable the button while
// the WebAuthn prompt is open and render failures inline.
const showPasskeyError = (btn, message) => {
    const msg = message || 'Passkey error';
    if (!btn || !btn.parentNode) {
        if (window.layer && typeof window.layer.alert === 'function') {
            window.layer.alert(msg);
        }
        return;
    }
    let err = btn.parentNode.querySelector('[data-passkey-error]');
    if (!err) {
        err = document.createElement('p');
        err.className = 'nx-field__error';
        err.setAttribute('role', 'alert');
        err.setAttribute('data-passkey-error', '');
        btn.insertAdjacentElement('afterend', err);
    }
    err.textContent = msg;
};

const clearPasskeyError = (btn) => {
    const err = btn && btn.parentNode ? btn.parentNode.querySelector('[data-passkey-error]') : null;
    if (err) err.remove();
};

const startPasskeyLogin = (conditional) => {
    const btn = document.getElementById('passkey_login');
    clearPasskeyError(btn);
    if (btn) btn.disabled = true;
    Passkey.checkRegistration(conditional, () => {}).then(() => {
        const returnto = new URLSearchParams(location.search).get('returnto') || '';
        let target = '/index.php';
        try {
            const url = new URL(returnto, location.origin);
            if (url.origin === location.origin) target = url.href;
        } catch (e) { /* invalid URL — keep default target */ }
        location.href = target;
    }).catch((e) => {
        if (conditional || e.name === 'NotAllowedError' || e.name === 'AbortError' || e.name === 'NotSupportedError') {
            return;
        }
        showPasskeyError(btn, e.message);
    }).finally(() => {
        if (btn) btn.disabled = false;
    });
};

document.addEventListener('DOMContentLoaded', function () {
    const btn = document.getElementById('passkey_login');
    if (!btn) return;
    if (Passkey.ipHost()) {
        btn.addEventListener('click', () => {
            showPasskeyError(btn, btn.dataset.passkeyIpHost || 'Passkeys cannot work over a bare IP address');
        });
        btn.style.opacity = '0.55';
        btn.style.cursor = 'not-allowed';
        btn.setAttribute('aria-disabled', 'true');
        btn.title = btn.dataset.passkeyIpHost || '';
        return;
    }
    if (Passkey.conditionalSupported()) {
        Passkey.isCMA().then(async (isCMA) => {
            if (isCMA) startPasskeyLogin(true);
        });
    }
    btn.addEventListener('click', () => {
        if (!Passkey.supported()) {
            showPasskeyError(btn, btn.dataset.passkeyNotSupported || 'Passkey not supported');
        } else {
            startPasskeyLogin(false);
        }
    });
});
