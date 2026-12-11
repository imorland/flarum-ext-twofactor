import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Stream from 'flarum/common/utils/Stream';
import User from 'flarum/common/models/User';
import type Mithril from 'mithril';
export interface TwoFactorRegenerateBackupCodesModalAttrs extends IInternalModalAttrs {
    user: User;
}
export default class TwoFactorRegenerateBackupCodesModal extends Modal<TwoFactorRegenerateBackupCodesModalAttrs> {
    status: 'verify' | 'displayBackupCodes';
    backupCodes: Array<string>;
    token: Stream<string>;
    loading: boolean;
    oninit(vnode: Mithril.Vnode<TwoFactorRegenerateBackupCodesModalAttrs, this>): void;
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    renderVerify(): JSX.Element;
    renderBackupCodes(): JSX.Element;
    onsubmit(e: SubmitEvent): void;
    regenerate(): void;
}
