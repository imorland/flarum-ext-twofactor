import app from 'flarum/forum/app';
import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Button from 'flarum/common/components/Button';
import Form from 'flarum/common/components/Form';
import Icon from 'flarum/common/components/Icon';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
import TwoFactorCodeInput from './TwoFactorCodeInput';

// The server's detail for a code that doesn't match; other 422s (such as 2FA
// having been turned off meanwhile) are left to the default alert.
const INVALID_TOKEN = 'The token is invalid.';

export default class TwoFactorTestModal extends Modal<IInternalModalAttrs> {
  token: string = '';
  result: 'passed' | 'failed' | 'incomplete' | null = null;
  loading: boolean = false;
  // The input keeps its own value, so it is replaced to clear it.
  attempt: number = 0;
  refocus: boolean = false;

  className() {
    return 'TwoFactorTestModal Modal--small';
  }

  title() {
    return app.translator.trans('ianm-twofactor.forum.security.test_code_heading');
  }

  onupdate(vnode: Mithril.VnodeDOM<IInternalModalAttrs, this>) {
    super.onupdate(vnode);

    if (this.refocus) {
      this.refocus = false;
      this.input()?.focus();
    }
  }

  input(): HTMLInputElement | null {
    return this.element?.querySelector('.TwoFactorTestModal-input input') ?? null;
  }

  content() {
    return <div className="Modal-body">{this.result === 'passed' ? this.renderPassed() : this.renderForm()}</div>;
  }

  renderForm() {
    return (
      <div>
        <p>{app.translator.trans('ianm-twofactor.forum.security.test_code_message')}</p>
        {(this.result === 'failed' || this.result === 'incomplete') && (
          <p className="TwoFactorTestModal-result TwoFactorTestModal-result--failed" role="alert">
            <Icon name="fas fa-times-circle" />{' '}
            {this.result === 'failed'
              ? app.translator.trans('ianm-twofactor.forum.security.test_code_failed')
              : app.translator.trans('ianm-twofactor.forum.security.test_code_incomplete')}
          </p>
        )}
        <Form>
          <form onsubmit={this.onsubmit.bind(this)}>
            <div className="Form-group TwoFactorTestModal-input">
              <TwoFactorCodeInput
                key={this.attempt}
                autofocus
                disabled={this.loading}
                placeholder={app.translator.trans('ianm-twofactor.forum.security.enter_token')}
                onComplete={(code: string) => {
                  this.token = code;
                  this.test();
                }}
              />
            </div>
            <div className="Form-group">
              <Button type="submit" className="Button Button--primary" loading={this.loading}>
                {app.translator.trans('ianm-twofactor.forum.security.verify_button')}
              </Button>
            </div>
          </form>
        </Form>
      </div>
    );
  }

  renderPassed() {
    return (
      <div>
        <p className="TwoFactorTestModal-result TwoFactorTestModal-result--passed" role="status">
          <Icon name="fas fa-check-circle" /> {app.translator.trans('ianm-twofactor.forum.security.test_code_passed')}
        </p>
        <Button className="Button Button--primary" onclick={() => this.hide()}>
          {app.translator.trans('ianm-twofactor.forum.security.ok_button')}
        </Button>
      </div>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    this.token = this.input()?.value ?? '';
    this.test();
  }

  test() {
    if (this.loading) return;

    if (!/^\d{6}$/.test(this.token.trim())) {
      this.result = 'incomplete';
      this.retry();
      return;
    }

    this.loading = true;
    m.redraw();

    return app
      .request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/users/twofactor/verify',
        body: { token: this.token.trim(), reVerify: true },
        errorHandler: (error: RequestError) => (this.isInvalidToken(error) ? undefined : false),
      })
      .then(
        () => {
          this.result = 'passed';
        },
        (error: RequestError) => {
          this.result = this.isInvalidToken(error) ? 'failed' : null;
          this.retry();
        }
      )
      .finally(() => {
        this.loading = false;
        m.redraw();
      });
  }

  isInvalidToken(error: RequestError): boolean {
    return error?.status === 422 && error.response?.errors?.[0]?.detail === INVALID_TOKEN;
  }

  retry() {
    this.token = '';
    this.attempt++;
    this.refocus = true;
    m.redraw();
  }
}
