import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
export default class TwoFactorTestModal extends Modal<IInternalModalAttrs> {
    token: string;
    result: 'passed' | 'failed' | 'incomplete' | null;
    loading: boolean;
    attempt: number;
    refocus: boolean;
    className(): string;
    title(): string | any[];
    onupdate(vnode: Mithril.VnodeDOM<IInternalModalAttrs, this>): void;
    input(): HTMLInputElement | null;
    content(): JSX.Element;
    renderForm(): JSX.Element;
    renderPassed(): JSX.Element;
    onsubmit(e: SubmitEvent): void;
    test(): Promise<void> | undefined;
    isInvalidToken(error: RequestError): boolean;
    retry(): void;
}
