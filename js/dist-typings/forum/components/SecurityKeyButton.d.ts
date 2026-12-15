import Component, { ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
export interface SecurityKeyButtonAttrs extends ComponentAttrs {
    /** The key's answer, to send in place of a code. */
    onAssertion: (assertion: string) => void;
    disabled?: boolean;
}
export default class SecurityKeyButton extends Component<SecurityKeyButtonAttrs> {
    loading: boolean;
    removed: boolean;
    onremove(vnode: Mithril.VnodeDOM<SecurityKeyButtonAttrs, this>): void;
    available(): boolean;
    view(): JSX.Element | null;
    use(): Promise<void>;
}
