import app from 'flarum/forum/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import { getAssertion, isSupported, RequestOptionsJSON } from '../../common/utils/securityKeys';

export interface SecurityKeyButtonAttrs extends ComponentAttrs {
  /** The key's answer, to send in place of a code. */
  onAssertion: (assertion: string) => void;
  disabled?: boolean;
}

export default class SecurityKeyButton extends Component<SecurityKeyButtonAttrs> {
  loading = false;

  available(): boolean {
    return isSupported() && (app.session.user?.twoFactorSecurityKeys() || []).length > 0;
  }

  view() {
    if (!this.available()) return null;

    return (
      <Button
        type="button"
        className="Button Button--block SecurityKeyButton"
        icon="fas fa-key"
        loading={this.loading}
        disabled={this.attrs.disabled}
        onclick={() => this.use()}
      >
        {app.translator.trans('ianm-twofactor.forum.security_keys.use_key_button')}
      </Button>
    );
  }

  async use() {
    this.loading = true;
    m.redraw();

    try {
      const { publicKey } = await app.request<{ publicKey: RequestOptionsJSON | null }>({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/users/twofactor/security-keys/assertion-options`,
      });

      if (!publicKey) {
        app.alerts.show({ type: 'error' }, app.translator.trans('ianm-twofactor.forum.security_keys.no_keys'));

        return;
      }

      let assertion: string;

      try {
        assertion = await getAssertion(publicKey);
      } catch (e) {
        app.alerts.show({ type: 'error' }, app.translator.trans('ianm-twofactor.forum.security_keys.cancelled'));

        return;
      }

      this.attrs.onAssertion(assertion);
    } catch (e) {
      // app.request has shown the server's reason.
    } finally {
      this.loading = false;
      m.redraw();
    }
  }
}
