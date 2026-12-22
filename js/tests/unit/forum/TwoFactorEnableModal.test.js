import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from 'flarum/forum/app';
import RequestError from 'flarum/common/utils/RequestError';
import Stream from 'flarum/common/utils/Stream';
import TwoFactorEnableModal from '../../../src/forum/components/TwoFactorEnableModal';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => {
  jest.restoreAllMocks();
});

function modal(token = '000000') {
  const modal = Object.create(TwoFactorEnableModal.prototype);

  modal.status = 'displayQR';
  modal.loading = false;
  modal.token = Stream(token);
  modal.backupCodes = [];
  modal.attrs = { user: { pushAttributes: jest.fn() } };

  return modal;
}

function deferred() {
  let resolve, reject;
  const promise = new Promise((res, rej) => {
    resolve = res;
    reject = rej;
  });

  return { promise, resolve, reject };
}

function wrongCodeError() {
  return new RequestError(422, '', { url: '/api/users/twofactor/verify' }, {});
}

const settled = () => new Promise((resolve) => setTimeout(resolve, 0));

function findSubmitButton(vnode) {
  if (!vnode || typeof vnode !== 'object') return null;
  if (Array.isArray(vnode)) return vnode.map(findSubmitButton).find(Boolean) || null;
  if (vnode.attrs?.type === 'submit') return vnode;

  return findSubmitButton(vnode.children);
}

describe('TwoFactorEnableModal', () => {
  test('the Verify button submits the form, without a click handler of its own', () => {
    const enable = modal();
    enable.attrs = { user: {} };
    enable.activeTab = 'qrcode';

    const button = findSubmitButton(enable.content());

    expect(button).not.toBeNull();
    expect(button.attrs.onclick).toBeUndefined();
  });

  test('submitting the form sends the code once', async () => {
    const request = jest.spyOn(app, 'request').mockReturnValue(Promise.reject(wrongCodeError()));
    const enable = modal();

    enable.onSubmit({ preventDefault() {} });
    await settled();

    expect(request).toHaveBeenCalledTimes(1);
  });

  test('a wrong code shows no alert of its own, and can be retried', async () => {
    const request = jest.spyOn(app, 'request').mockReturnValue(Promise.reject(wrongCodeError()));
    const show = jest.spyOn(app.alerts, 'show');
    const enable = modal();

    enable.verifyToken();
    await settled();

    expect(show).not.toHaveBeenCalled();
    expect(enable.loading).toBe(false);

    enable.verifyToken();
    await settled();

    expect(request).toHaveBeenCalledTimes(2);
  });

  test('the same code is not sent again while it is being checked', async () => {
    const pending = deferred();
    const request = jest.spyOn(app, 'request').mockReturnValue(pending.promise);
    const enable = modal();

    enable.verifyToken();
    enable.verifyToken();
    pending.reject(wrongCodeError());
    await settled();

    expect(request).toHaveBeenCalledTimes(1);
  });

  test('a code corrected while the previous one was being checked is sent afterwards', async () => {
    const pending = deferred();
    const request = jest
      .spyOn(app, 'request')
      .mockReturnValueOnce(pending.promise)
      .mockReturnValueOnce(Promise.resolve({ backupCodes: ['abc'] }));
    const enable = modal('000000');

    enable.verifyToken();
    enable.token('123456');
    enable.verifyToken();
    pending.reject(wrongCodeError());
    await settled();
    await settled();

    expect(request).toHaveBeenCalledTimes(2);
    expect(request.mock.calls[1][0].body).toEqual({ token: '123456' });
    expect(enable.status).toBe('displayBackupCodes');
    expect(enable.attrs.user.pushAttributes).toHaveBeenCalledWith({ twoFactorEnabled: true, backupCodesRemaining: 1 });
  });
});
