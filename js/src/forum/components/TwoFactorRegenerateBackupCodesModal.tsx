import Form from 'flarum/common/components/Form';
import app from 'flarum/forum/app';
import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Button from 'flarum/common/components/Button';
import Stream from 'flarum/common/utils/Stream';
import User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import TwoFactorCodeInput from './TwoFactorCodeInput';

export interface TwoFactorRegenerateBackupCodesModalAttrs extends IInternalModalAttrs {
  user: User;
}

export default class TwoFactorRegenerateBackupCodesModal extends Modal<TwoFactorRegenerateBackupCodesModalAttrs> {
  status: 'verify' | 'displayBackupCodes' = 'verify';
  backupCodes: Array<string> = [];
  token!: Stream<string>;
  loading: boolean = false;

  oninit(vnode: Mithril.Vnode<TwoFactorRegenerateBackupCodesModalAttrs, this>) {
    super.oninit(vnode);

    this.token = Stream('');
  }

  className() {
    return 'TwoFactorRegenerateBackupCodesModal Modal--small';
  }

  title() {
    return app.translator.trans('ianm-twofactor.forum.security.regenerate_backup_codes_heading');
  }

  content() {
    return <div className="Modal-body">{this.status === 'verify' ? this.renderVerify() : this.renderBackupCodes()}</div>;
  }

  renderVerify() {
    return (
      <div>
        <p>{app.translator.trans('ianm-twofactor.forum.security.regenerate_backup_codes_message')}</p>
        <Form>
          <form onsubmit={this.onsubmit.bind(this)}>
            <div className="Form-group">
              <TwoFactorCodeInput
                placeholder={app.translator.trans('ianm-twofactor.forum.security.enter_current_token')}
                initial={this.token()}
                onComplete={(code: string) => {
                  this.token(code);
                  this.regenerate();
                }}
              />
            </div>
            <div className="Form-group">
              <Button type="submit" className="Button Button--primary" loading={this.loading}>
                {app.translator.trans('ianm-twofactor.forum.security.regenerate_backup_codes_button')}
              </Button>
            </div>
          </form>
        </Form>
      </div>
    );
  }

  renderBackupCodes() {
    return (
      <div>
        <p>{app.translator.trans('ianm-twofactor.forum.security.new_backup_codes')}</p>
        <ul>
          {this.backupCodes.map((code) => (
            <li>
              <code>{code}</code>
            </li>
          ))}
        </ul>
        <p>{app.translator.trans('ianm-twofactor.forum.security.backup_codes_instruction')}</p>
        <Button className="Button Button--primary" onclick={this.hide.bind(this)}>
          {app.translator.trans('ianm-twofactor.forum.security.saved_backup_codes_button')}
        </Button>
      </div>
    );
  }

  onsubmit(e: SubmitEvent) {
    e.preventDefault();
    this.regenerate();
  }

  regenerate() {
    if (this.loading) return;

    this.loading = true;

    app
      .request<{ backupCodes: string[] }>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/users/twofactor/backup-codes',
        body: { token: this.token() },
      })
      .then(
        ({ backupCodes }) => {
          this.backupCodes = backupCodes;
          this.status = 'displayBackupCodes';
          this.attrs.user.pushAttributes({ backupCodesRemaining: backupCodes.length });
        },
        () => {}
      )
      .finally(() => {
        this.loading = false;
        m.redraw();
      });
  }
}
