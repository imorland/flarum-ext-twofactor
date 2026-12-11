{{--
    $securityKeyOptions: a challenge issued with the page, or
    $securityKeyLogin: get one by sending the form's identification and password to the log in route first.
--}}
<p class="form-group TwoFactor-securityKey" hidden
    @if (! empty($securityKeyOptions)) data-security-key-options="{{ json_encode($securityKeyOptions) }}" @endif
    @if (! empty($securityKeyLogin)) data-security-key-login data-home="{{ $url->to('forum')->base() }}" @endif>
    <button type="button" class="button">{{ $translator->trans('ianm-twofactor.views.log_in.use_security_key_button') }}</button>
    <span class="TwoFactor-securityKeyError" role="alert" hidden
        data-failed="{{ $translator->trans('ianm-twofactor.views.log_in.security_key_failed') }}"
        data-invalid-login="{{ $translator->trans('core.views.log_in.invalid_login_message') }}"
        data-too-many="{{ $translator->trans('core.views.log_in.too_many_attempts_message') }}"></span>
</p>
<script>
    (function () {
        var block = document.currentScript.previousElementSibling;
        var form = block.closest('form');

        if (! window.PublicKeyCredential || ! navigator.credentials || ! form) return;
        if (! block.dataset.securityKeyOptions && ! block.hasAttribute('data-security-key-login')) return;

        var error = block.querySelector('.TwoFactor-securityKeyError');

        function showError(message) {
            error.textContent = message;
            error.hidden = false;
        }

        function decode(value) {
            value = value.replace(/-/g, '+').replace(/_/g, '/');
            while (value.length % 4) value += '=';
            return Uint8Array.from(atob(value), function (c) { return c.charCodeAt(0); });
        }

        function encode(buffer) {
            var bytes = new Uint8Array(buffer), binary = '';
            for (var i = 0; i < bytes.length; i++) binary += String.fromCharCode(bytes[i]);
            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        }

        // Resolves with a challenge, or with null once the outcome has been dealt with.
        function challenge() {
            if (block.dataset.securityKeyOptions) {
                return Promise.resolve(JSON.parse(block.dataset.securityKeyOptions).publicKey);
            }

            // The whole form, so that "Remember me" and any captcha response go too.
            var body = {};
            new FormData(form).forEach(function (value, name) {
                if (name !== 'csrfToken' && name !== 'twoFactorToken') body[name] = value;
            });

            return fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': form.elements.csrfToken.value },
                body: JSON.stringify(body)
            }).then(function (response) {
                // An account without 2FA is logged in by this request.
                if (response.ok) {
                    window.location.href = block.dataset.home;
                    return null;
                }

                if (response.status === 401) throw error.dataset.invalidLogin;
                if (response.status === 429) throw error.dataset.tooMany;

                return response.json().then(function (data) {
                    var first = data.errors && data.errors[0];
                    if (first && first.meta && first.meta.securityKey) return first.meta.securityKey.publicKey;

                    // 2FA without keys: the form's own submit says what's needed.
                    form.submit();
                    return null;
                });
            });
        }

        block.hidden = false;

        block.querySelector('button').addEventListener('click', function () {
            error.hidden = true;

            challenge().then(function (options) {
                if (! options) return;

                options.challenge = decode(options.challenge);
                (options.allowCredentials || []).forEach(function (credential) { credential.id = decode(credential.id); });

                return navigator.credentials.get({ publicKey: options }).then(function (credential) {
                    form.elements.twoFactorToken.value = JSON.stringify({
                        type: 'webauthn',
                        id: encode(credential.rawId),
                        clientDataJSON: encode(credential.response.clientDataJSON),
                        authenticatorData: encode(credential.response.authenticatorData),
                        signature: encode(credential.response.signature)
                    });

                    form.submit();
                });
            }).catch(function (message) {
                showError(typeof message === 'string' ? message : error.dataset.failed);
            });
        });
    })();
</script>
