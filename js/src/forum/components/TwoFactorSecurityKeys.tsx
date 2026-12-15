import app from 'flarum/forum/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import humanTime from 'flarum/common/helpers/humanTime';
import type User from 'flarum/common/models/User';
import { isSupported } from '../../common/utils/securityKeys';
import type { SecurityKeyJSON } from '../../common/securityKeyTypes';

export interface TwoFactorSecurityKeysAttrs extends ComponentAttrs {
  user: User;
}

export default class TwoFactorSecurityKeys extends Component<TwoFactorSecurityKeysAttrs> {
  removing: number | null = null;

  keys(): SecurityKeyJSON[] {
    return this.attrs.user.twoFactorSecurityKeys() || [];
  }

  view() {
    const keys = this.keys();

    return (
      <div className="TwoFactorSecurityKeys">
        <p className="helpText">{app.translator.trans('ianm-twofactor.forum.security_keys.help')}</p>

        {keys.length ? (
          <ul className="TwoFactorSecurityKeys-list">
            {keys.map((key) => (
              <li className="TwoFactorSecurityKeys-key" key={key.id}>
                <span className="TwoFactorSecurityKeys-name">{key.name}</span>
                <span className="TwoFactorSecurityKeys-meta">
                  {app.translator.trans('ianm-twofactor.forum.security_keys.added_on', { date: humanTime(new Date(key.createdAt)) })}
                  {' · '}
                  {key.lastUsedAt
                    ? app.translator.trans('ianm-twofactor.forum.security_keys.last_used', { date: humanTime(new Date(key.lastUsedAt)) })
                    : app.translator.trans('ianm-twofactor.forum.security_keys.never_used')}
                </span>
                <Button className="Button Button--danger Button--small" loading={this.removing === key.id} onclick={() => this.remove(key)}>
                  {app.translator.trans('ianm-twofactor.forum.security_keys.remove_button')}
                </Button>
              </li>
            ))}
          </ul>
        ) : (
          <p className="TwoFactorSecurityKeys-empty">{app.translator.trans('ianm-twofactor.forum.security_keys.none')}</p>
        )}

        {isSupported() ? (
          <Button
            className="Button"
            icon="fas fa-plus"
            onclick={() => app.modal.show(() => import('./TwoFactorAddSecurityKeyModal'), { user: this.attrs.user })}
          >
            {app.translator.trans('ianm-twofactor.forum.security_keys.add_button')}
          </Button>
        ) : (
          <p className="helpText">{app.translator.trans('ianm-twofactor.forum.security_keys.unsupported')}</p>
        )}
      </div>
    );
  }

  async remove(key: SecurityKeyJSON) {
    if (!confirm(app.translator.trans('ianm-twofactor.forum.security_keys.confirm_remove', { name: key.name }, true) as string)) return;

    this.removing = key.id;

    try {
      await app.request({
        method: 'DELETE',
        url: `${app.forum.attribute('apiUrl')}/users/twofactor/security-keys/${key.id}`,
      });

      this.attrs.user.pushAttributes({ twoFactorSecurityKeys: this.keys().filter((other) => other.id !== key.id) });
      app.alerts.show({ type: 'success' }, app.translator.trans('ianm-twofactor.forum.security_keys.removed_confirmation'));
    } catch (e) {
      // app.request has shown the server's reason.
    } finally {
      this.removing = null;
      m.redraw();
    }
  }
}
