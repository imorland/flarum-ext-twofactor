import Component, { ComponentAttrs } from 'flarum/common/Component';
import type User from 'flarum/common/models/User';
import type { SecurityKeyJSON } from '../../common/securityKeyTypes';
export interface TwoFactorSecurityKeysAttrs extends ComponentAttrs {
    user: User;
}
export default class TwoFactorSecurityKeys extends Component<TwoFactorSecurityKeysAttrs> {
    removing: number | null;
    keys(): SecurityKeyJSON[];
    view(): JSX.Element;
    remove(key: SecurityKeyJSON): Promise<void>;
}
