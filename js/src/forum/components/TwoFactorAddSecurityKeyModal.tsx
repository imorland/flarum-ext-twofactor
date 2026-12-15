import app from 'flarum/forum/app';
import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Button from 'flarum/common/components/Button';
import Stream from 'flarum/common/utils/Stream';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import { createCredential, CreationOptionsJSON } from '../../common/utils/securityKeys';
import type { SecurityKeyJSON } from '../../common/securityKeyTypes';
import SecurityKeyButton from './SecurityKeyButton';

export interface TwoFactorAddSecurityKeyModalAttrs extends IFormModalAttrs {
  user: User;
}

export default class TwoFactorAddSecurityKeyModal extends FormModal<TwoFactorAddSecurityKeyModalAttrs> {
  name!: Stream<string>;
  token!: Stream<string>;
  closed = false;

  oninit(vnode: Mithril.Vnode<TwoFactorAddSecurityKeyModalAttrs, this>) {
    super.oninit(vnode);

    this.name = Stream('');
    this.token = Stream('');
  }

  onremove(vnode: Mithril.VnodeDOM<TwoFactorAddSecurityKeyModalAttrs, this>) {
    super.onremove(vnode);

    this.closed = true;
  }

  className() {
    return 'TwoFactorAddSecurityKeyModal Modal--small';
  }

  title() {
    return app.translator.trans('ianm-twofactor.forum.security_keys.add_modal_title');
  }

  content() {
    return (
      <div className="Modal-body">
        <div className="Form Form--centered">
          <div className="Form-group">
            <label for="TwoFactorSecurityKey-name">{app.translator.trans('ianm-twofactor.forum.security_keys.name_label')}</label>
            <input
              id="TwoFactorSecurityKey-name"
              className="FormControl"
              name="name"
              maxlength={50}
              placeholder={app.translator.trans('ianm-twofactor.forum.security_keys.name_placeholder')}
              bidi={this.name}
              disabled={this.loading}
            />
          </div>
          <div className="Form-group">
            <label for="TwoFactorSecurityKey-token">{app.translator.trans('ianm-twofactor.forum.security_keys.current_token_label')}</label>
            <input
              id="TwoFactorSecurityKey-token"
              className="FormControl"
              name="token"
              inputmode="numeric"
              autocomplete="one-time-code"
              bidi={this.token}
              disabled={this.loading}
            />
          </div>
          <div className="Form-group">
            <Button
              type="submit"
              className="Button Button--primary Button--block"
              loading={this.loading}
              disabled={!this.name().trim() || !this.token().trim()}
            >
              {app.translator.trans('ianm-twofactor.forum.security_keys.add_submit')}
            </Button>
          </div>
          <div className="Form-group">
            <SecurityKeyButton disabled={this.loading || !this.name().trim()} onAssertion={(assertion: string) => this.add(assertion)} />
          </div>
        </div>
      </div>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();

    this.add();
  }

  async add(token: string = this.token().trim()) {
    this.loading = true;
    this.alertAttrs = null;

    const apiUrl = app.forum.attribute('apiUrl');

    try {
      const { publicKey } = await app.request<{ publicKey: CreationOptionsJSON }>({
        method: 'POST',
        url: `${apiUrl}/users/twofactor/security-keys/options`,
        body: { token },
      });

      if (this.closed) return;

      let credential;

      try {
        credential = await createCredential(publicKey);
      } catch (e) {
        this.alertAttrs = { type: 'error', content: app.translator.trans('ianm-twofactor.forum.security_keys.cancelled') };

        return;
      }

      const key = await app.request<SecurityKeyJSON>({
        method: 'POST',
        url: `${apiUrl}/users/twofactor/security-keys`,
        body: { name: this.name().trim(), credential },
      });

      const user = this.attrs.user;
      user.pushAttributes({ twoFactorSecurityKeys: [...(user.twoFactorSecurityKeys() || []), key] });

      app.alerts.show({ type: 'success' }, app.translator.trans('ianm-twofactor.forum.security_keys.added_confirmation'));
      // Once closed, the modal on screen may be another one.
      if (!this.closed) this.hide();
    } catch (e) {
      // app.request has shown the server's reason.
    } finally {
      this.loading = false;
      m.redraw();
    }
  }
}
