import Form from 'flarum/common/components/Form';
import app from 'flarum/forum/app';
import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Button from 'flarum/common/components/Button';
import Stream from 'flarum/common/utils/Stream';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import TwoFactorCodeInput from './TwoFactorCodeInput';

export interface TwoFactorEnableModalAttrs extends IInternalModalAttrs {
  user: User;
  forced: boolean;
  onEnabled: () => void | null;
}

export default class TwoFactorEnableModal extends Modal<TwoFactorEnableModalAttrs> {
  user!: User;
  // Statuses: 'loading', 'displayQR', 'displayBackupCodes', 'final'
  status: string = 'loading';
  qrCodeUrl: string | null = null;
  backupCodes: Array<string> = [];
  token: Stream<string>;
  code: string | null = null;
  activeTab: string = 'qrcode';
  loading: boolean = false;
  originalHide!: () => void;

  oninit(vnode: Mithril.Vnode<TwoFactorEnableModalAttrs>) {
    super.oninit(vnode);

    this.user = this.attrs.user;

    this.token = Stream('');

    // Save the original hide method
    this.originalHide = this.hide.bind(this);

    // Override dismissibility based on forced mode for this instance
    if (this.attrs.forced) {
      // Override hide to prevent dismissal when forced, unless completed
      this.hide = () => {
        // Allow hiding only when completed (status === 'final')
        if (this.status === 'final') {
          this.originalHide();
        }
      };
    }
  }

  static get isDismissibleViaCloseButton() {
    return true;
  }

  static get isDismissibleViaEscKey() {
    return true;
  }

  static get isDismissibleViaBackdropClick() {
    return true;
  }

  className() {
    return 'TwoFactorEnableModal Modal--small';
  }

  title() {
    return app.translator.trans('ianm-twofactor.forum.security.two_factor_heading');
  }

  oncreate(vnode: Mithril.Vnode<TwoFactorEnableModalAttrs>) {
    super.oncreate(vnode);

    const userId = this.user.id();
    app
      .request({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + `/users/${userId}/twofactor/qrcode`,
      })
      .then((response: any) => {
        this.qrCodeUrl = response.svg;
        this.code = response.code;
        this.status = 'displayQR';
        m.redraw();
      });
  }

  onupdate() {
    const tokenInput = document.querySelector('.TwoFactorEnableModal [name=token]') as HTMLInputElement;
    if (tokenInput && document.activeElement !== tokenInput) {
      tokenInput.focus();
    }
  }

  content() {
    return (
      <div className="Modal-body">
        {this.status === 'loading' && (
          <div className="loading">
            <LoadingIndicator />
            <p>{app.translator.trans('ianm-twofactor.forum.security.loading_qr')}</p>
          </div>
        )}
        {this.status === 'displayQR' && (
          <div>
            {this.attrs.forced && (
              <div>
                <p>{app.translator.trans('ianm-twofactor.forum.user_2fa.alert_message')}</p>
              </div>
            )}
            <div className="tabs">
              <Button
                className={`TwoFactorModal-tab ${this.activeTab === 'qrcode' ? 'active' : ''}`}
                onclick={() => {
                  this.activeTab = 'qrcode';
                  m.redraw();
                }}
              >
                {app.translator.trans('ianm-twofactor.forum.security.qr_tab')}
              </Button>
              <Button
                className={`TwoFactorModal-tab ${this.activeTab === 'manual' ? 'active' : ''}`}
                onclick={() => {
                  this.activeTab = 'manual';
                  m.redraw();
                }}
              >
                {app.translator.trans('ianm-twofactor.forum.security.manual_tab')}
              </Button>
            </div>

            {this.activeTab === 'qrcode' && (
              <div className="qrSection">
                <img className="qrImage" src={this.qrCodeUrl} alt={app.translator.trans('ianm-twofactor.forum.security.qr_code_alt')} />
                <p className="helpText">{app.translator.trans('ianm-twofactor.forum.security.scan_qr_instruction')}</p>
              </div>
            )}

            {this.activeTab === 'manual' && (
              <div className="manualEntrySection">
                <code className="manualEntryCode">{this.code}</code>
                <p className="helpText">{app.translator.trans('ianm-twofactor.forum.security.manual_entry_instruction')}</p>
              </div>
            )}

            <Form>
              <form onsubmit={this.onSubmit.bind(this)}>
                <div className="Form-group">
                  <TwoFactorCodeInput
                    placeholder={app.translator.trans('ianm-twofactor.forum.security.enter_token')}
                    initial={this.token()}
                    onComplete={(code: string) => {
                      this.token(code);
                      this.verifyToken();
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
        )}
        {this.status === 'displayBackupCodes' && (
          <div>
            <p>{app.translator.trans('ianm-twofactor.forum.security.backup_codes')}</p>
            <ul>
              {this.backupCodes.map((code) => (
                <li>
                  <code>{code}</code>
                </li>
              ))}
            </ul>
            <p>{app.translator.trans('ianm-twofactor.forum.security.backup_codes_instruction')}</p>
            <Button
              className="Button Button--primary"
              onclick={() => {
                this.status = 'final';
                m.redraw();
              }}
            >
              {app.translator.trans('ianm-twofactor.forum.security.saved_backup_codes_button')}
            </Button>
          </div>
        )}
        {this.status === 'final' && (
          <div>
            <p>{app.translator.trans('ianm-twofactor.forum.security.two_factor_enabled_confirmation')}</p>
            <Button className="Button Button--primary" onclick={this.finish.bind(this)}>
              {app.translator.trans('ianm-twofactor.forum.security.ok_button')}
            </Button>
          </div>
        )}
      </div>
    );
  }

  verifyToken() {
    if (this.loading) return;

    const token = this.token();
    this.loading = true;

    app
      .request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/users/twofactor/verify',
        body: { token },
        timeout: 15000,
      })
      .then(
        (response: unknown) => {
          const { backupCodes } = response as { backupCodes: string[] };
          this.backupCodes = backupCodes;
          this.attrs.user.pushAttributes({ twoFactorEnabled: true, backupCodesRemaining: backupCodes.length });
          this.status = 'displayBackupCodes';
        },
        // Core's default request error handler has already shown the alert.
        () => {}
      )
      .finally(() => {
        this.loading = false;
        m.redraw();

        // A code completed while the previous one was being checked has not been sent yet.
        if (this.status === 'displayQR' && this.token() !== token) this.verifyToken();
      });
  }

  finish() {
    this.attrs.onEnabled?.();
    this.hide();
  }

  onSubmit(e: any) {
    e.preventDefault();
    this.verifyToken();
  }
}
