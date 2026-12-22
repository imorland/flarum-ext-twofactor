import app from 'flarum/forum/app';
import Component, { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import ItemList from 'flarum/common/utils/ItemList';
import listItems from 'flarum/common/helpers/listItems';
import TwoFactorGridItem from './TwoFactorGridItem';
import Tooltip from 'flarum/common/components/Tooltip';
import TwoFactorEnableModal from './TwoFactorEnableModal';
import TwoFactorDisableConfirmModal from './TwoFactorDisableConfirmModal ';
import TwoFactorChangeDeviceModal from './TwoFactorChangeDeviceModal';
import TwoFactorTestModal from './TwoFactorTestModal';
import TwoFactorRegenerateBackupCodesModal from './TwoFactorRegenerateBackupCodesModal';
import TwoFactorSecurityKeys from './TwoFactorSecurityKeys';
import type Mithril from 'mithril';
import User from 'flarum/common/models/User';

export interface TwoFactorGridAttrs extends ComponentAttrs {
  user: User;
}

export default class TwoFactorGrid extends Component<TwoFactorGridAttrs> {
  user!: User;

  oninit(vnode: Mithril.Vnode<ComponentAttrs, this>) {
    super.oninit(vnode);

    this.user = this.attrs.user;
  }

  view() {
    return (
      <div className="TwoFactorGrid">
        <ul>{listItems(this.twoFactorItems().toArray())}</ul>
      </div>
    );
  }

  twoFactorItems() {
    const items = new ItemList();
    const isSelf = app.session.user?.id() === this.user.id();

    const disableAction = (isSelf || this.user.canDisable2FA()) && this.getDisableAction();
    // The secret is only ever shown to the account's owner.
    const enableAction = isSelf && (
      <Button className="Button Button--primary" onclick={this.enableTwoFactor.bind(this)}>
        {app.translator.trans('ianm-twofactor.forum.security.enable_2fa_button')}
      </Button>
    );

    items.add(
      'status',
      <TwoFactorGridItem
        icon="fas fa-shield-alt"
        title={app.translator.trans('ianm-twofactor.forum.security.two_factor_title')}
        value={
          this.user.twoFactorEnabled()
            ? app.translator.trans('ianm-twofactor.forum.security.two_factor_enabled')
            : app.translator.trans('ianm-twofactor.forum.security.two_factor_disabled')
        }
        action={this.user.twoFactorEnabled() ? disableAction : enableAction}
        helpText={isSelf && !this.user.canDisable2FA() && app.translator.trans('ianm-twofactor.forum.security.cannot_disable')}
      />
    );

    // Only continue to add other items if Two Factor Authentication is enabled
    if (!this.user.twoFactorEnabled()) return items;

    // Both check a code from the signed-in user's own authenticator.
    if (isSelf) {
      items.add(
        'testCode',
        <TwoFactorGridItem
          icon="fas fa-check-double"
          title={app.translator.trans('ianm-twofactor.forum.security.test_code_title')}
          value={app.translator.trans('ianm-twofactor.forum.security.test_code_description')}
          action={
            <Button className="Button" onclick={() => app.modal.show(TwoFactorTestModal)}>
              {app.translator.trans('ianm-twofactor.forum.security.test_code_button')}
            </Button>
          }
        />
      );

      items.add(
        'changeDevice',
        <TwoFactorGridItem
          icon="fas fa-mobile-alt"
          title={app.translator.trans('ianm-twofactor.forum.security.change_device_title')}
          value={app.translator.trans('ianm-twofactor.forum.security.change_device_description')}
          action={
            <Button className="Button" onclick={this.changeDevice.bind(this)}>
              {app.translator.trans('ianm-twofactor.forum.security.change_device_button')}
            </Button>
          }
        />
      );
    }

    const backupCodesRemaining = this.user.backupCodesRemaining();

    // Absent when the viewer may only manage 2FA for others.
    if (backupCodesRemaining !== undefined) {
      items.add(
        'backupCodes',
        <TwoFactorGridItem
          icon="fas fa-key"
          title={app.translator.trans('ianm-twofactor.forum.security.backup_codes_remaining')}
          value={backupCodesRemaining}
          action={
            // The endpoint only ever acts on the signed-in user, not the one this page shows.
            isSelf && (
              <Button className={backupCodesRemaining <= 2 ? 'Button Button--primary' : 'Button'} onclick={this.regenerateBackupCodes.bind(this)}>
                {app.translator.trans('ianm-twofactor.forum.security.regenerate_backup_codes_button')}
              </Button>
            )
          }
        />
      );
    }

    if (isSelf) {
      items.add(
        'securityKeys',
        <TwoFactorGridItem
          icon="fas fa-fingerprint"
          title={app.translator.trans('ianm-twofactor.forum.security_keys.heading')}
          value={<TwoFactorSecurityKeys user={this.user} />}
        />
      );
    }

    // Add other items as needed

    return items;
  }

  getDisableAction() {
    const disableButton = (
      <Button className="Button Button--danger" onclick={this.disableTwoFactor.bind(this)} disabled={!this.user.canDisable2FA()}>
        {app.translator.trans('ianm-twofactor.forum.security.disable_2fa_button')}
      </Button>
    );

    return !this.user.canDisable2FA() ? (
      <Tooltip text={app.translator.trans('ianm-twofactor.forum.security.cannot_disable_tooltip')}>{disableButton}</Tooltip>
    ) : (
      disableButton
    );
  }

  enableTwoFactor() {
    app.modal.show(TwoFactorEnableModal, { onEnabled: this.onTwoFactorEnabled.bind(this), user: this.user });
  }

  onTwoFactorEnabled() {
    m.redraw();
  }

  disableTwoFactor() {
    app.modal.show(TwoFactorDisableConfirmModal, { onDisabled: this.onTwoFactorDisabled.bind(this), user: this.user });
  }

  onTwoFactorDisabled() {
    this.user.pushAttributes({ twoFactorEnabled: false, twoFactorSecurityKeys: [] });
    m.redraw();
  }

  changeDevice() {
    app.modal.show(TwoFactorChangeDeviceModal, {
      user: this.user,
      onDeviceChanged: this.onDeviceChanged.bind(this),
    });
  }

  onDeviceChanged() {
    m.redraw();
  }

  regenerateBackupCodes() {
    app.modal.show(TwoFactorRegenerateBackupCodesModal, { user: this.user });
  }
}
