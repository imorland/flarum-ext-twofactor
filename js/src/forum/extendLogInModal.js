import Form from 'flarum/common/components/Form';
import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import Stream from 'flarum/common/utils/Stream';
import Button from 'flarum/common/components/Button';
import { getAssertion, isSupported } from '../common/utils/securityKeys';

export default function extendLogInModal() {
  extend('flarum/forum/components/LogInModal', 'oninit', function (vnode) {
    // Initialize the 2FA token stream
    this.twoFactorToken = Stream('');
    this.twoFactorRequired = false;
    this.securityKeyOptions = null;
    this.securityKeyAssertion = null;
  });

  extend('flarum/forum/components/LogInModal', 'fields', function (items) {
    // Add the 2FA input field to the form
    if (this.twoFactorRequired) {
      items.add(
        'twoFactor',
        <div className="Form-group TwoFactorInput">
          <legend>{app.translator.trans('ianm-twofactor.forum.log_in.two_factor_required_message')}</legend>
          <input
            className="FormControl"
            name="twoFactorToken"
            type="text"
            placeholder={app.translator.trans('ianm-twofactor.forum.log_in.two_factor_placeholder')}
            value={this.twoFactorToken()}
            disabled={this.loading}
            inputmode="numeric"
            pattern="[0-9]*"
            autocomplete="one-time-code"
            oninput={(e) => {
              this.twoFactorToken(e.currentTarget.value);
              this.securityKeyAssertion = null;

              // Submit automatically once a full token is entered, unless a captcha
              // still has to be completed (its token is sent with the login params).
              if (e.target.value.length === 6 && !captchaPending(this.loginParams())) {
                this.onsubmit(new Event('submit'));
              }
            }}
          />
        </div>,
        19
      );

      if (this.securityKeyOptions && isSupported()) {
        items.add(
          'securityKey',
          <div className="Form-group TwoFactorSecurityKey">
            <Button className="Button Button--block" icon="fas fa-key" type="button" loading={this.loading} onclick={() => useSecurityKey(this)}>
              {app.translator.trans('ianm-twofactor.forum.security_keys.use_key_button')}
            </Button>
          </div>,
          18
        );
      }

      items.remove('identification');
      items.remove('password');
      items.remove('remember');
    }
  });

  extend('flarum/forum/components/LogInModal', 'loginParams', function (data) {
    // Add the twoFactorToken to the login params
    data.twoFactorToken = this.securityKeyAssertion || this.twoFactorToken();

    return data;
  });

  override('flarum/forum/components/LogInModal', 'body', function (original) {
    if (this.twoFactorRequired) {
      return <Form className="Form--centered">{this.fields().toArray()}</Form>;
    }

    return original();
  });

  override('flarum/forum/components/LogInModal', 'footer', function (original) {
    if (this.twoFactorRequired) {
      return <div />;
    }

    return original();
  });

  override('flarum/forum/components/LogInModal', 'onerror', function (original, error) {
    const first = error.status === 422 ? error.response?.errors?.[0] : null;
    const detail = first?.detail;

    this.securityKeyAssertion = null;

    // Each challenge works once, so a wrong answer comes with the next one.
    if (detail === 'two_factor_required' || detail === 'two_factor_incorrect') {
      this.securityKeyOptions = first.meta?.securityKey?.publicKey || null;
    }

    if (detail === 'two_factor_required') {
      // Not an error to show: ask for the token instead.
      this.twoFactorRequired = true;
      error.alert = null;
    } else if (detail === 'two_factor_restart') {
      // The code can't be accepted without a new captcha, which the code step hides.
      this.twoFactorRequired = false;
      this.twoFactorToken('');
      this.loading = false;
      m.redraw.sync();

      if (error.alert) {
        error.alert.content = app.translator.trans('ianm-twofactor.forum.log_in.two_factor_restart_message');
      }
    } else if (detail === 'two_factor_incorrect') {
      this.twoFactorToken('');

      if (error.alert) {
        error.alert.content = app.translator.trans('ianm-twofactor.forum.log_in.two_factor_incorrect_message');
      }
    }

    if (detail === 'two_factor_required' || detail === 'two_factor_incorrect') {
      // Core focuses the field while the modal is still loading, when it's disabled.
      this.loading = false;
      m.redraw.sync();
    }

    // Always hand on to the original handler, so core's messages are shown and
    // other extensions' hooks still run (a captcha resets its widget there).
    original(error);

    if (detail === 'two_factor_restart') {
      // Core selects the field the error points at, which has just been removed.
      this.$('[name=password]').trigger('select');
    }
  });
}

export async function useSecurityKey(modal) {
  modal.loading = true;
  modal.alertAttrs = null;
  m.redraw();

  try {
    modal.securityKeyAssertion = await getAssertion(modal.securityKeyOptions);
  } catch (e) {
    modal.loading = false;
    modal.alertAttrs = { type: 'error', content: app.translator.trans('ianm-twofactor.forum.security_keys.cancelled') };
    m.redraw();

    return;
  }

  // A captcha may hold the submission without ever releasing a modal left loading.
  modal.loading = false;
  modal.onsubmit(new Event('submit'));
}

/**
 * Whether the login params include a captcha response (e.g. `turnstileToken`)
 * that has not been completed yet.
 */
function captchaPending(params) {
  return Object.keys(params).some((key) => /captcha|turnstile/i.test(key) && !params[key]);
}
