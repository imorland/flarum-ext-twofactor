import FormModal, { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Stream from 'flarum/common/utils/Stream';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';
export interface TwoFactorAddSecurityKeyModalAttrs extends IFormModalAttrs {
    user: User;
}
export default class TwoFactorAddSecurityKeyModal extends FormModal<TwoFactorAddSecurityKeyModalAttrs> {
    name: Stream<string>;
    token: Stream<string>;
    closed: boolean;
    oninit(vnode: Mithril.Vnode<TwoFactorAddSecurityKeyModalAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<TwoFactorAddSecurityKeyModalAttrs, this>): void;
    className(): string;
    title(): string | any[];
    content(): JSX.Element;
    onsubmit(e: SubmitEvent): void;
    add(token?: string): Promise<void>;
}
