import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from 'flarum/forum/app';
import Stream from 'flarum/common/utils/Stream';
import TwoFactorAddSecurityKeyModal from '../../../src/forum/components/TwoFactorAddSecurityKeyModal';
import TwoFactorSecurityKeys from '../../../src/forum/components/TwoFactorSecurityKeys';
import SecurityKeyButton from '../../../src/forum/components/SecurityKeyButton';
import TwoFactorGrid from '../../../src/forum/components/TwoFactorGrid';

const bytes = (...values) => new Uint8Array(values).buffer;
const deskKey = { id: 1, name: 'Desk key', createdAt: '2026-12-01T10:00:00+00:00', lastUsedAt: null };

let request;
let create;
let get;

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => {
  request = jest.spyOn(app, 'request');
  create = jest.fn().mockResolvedValue({ response: { clientDataJSON: bytes(1), attestationObject: bytes(2) } });
  get = jest.fn().mockResolvedValue({ rawId: bytes(4, 5), response: { clientDataJSON: bytes(1), authenticatorData: bytes(2), signature: bytes(3) } });
  global.window.PublicKeyCredential = function () {};
  Object.defineProperty(global.navigator, 'credentials', { value: { create, get }, configurable: true });
});

afterEach(() => {
  request.mockRestore();
  delete global.window.PublicKeyCredential;
  delete global.navigator.credentials;
});

function fakeUser(keys = [deskKey]) {
  const attributes = { twoFactorSecurityKeys: keys };

  return {
    id: () => '2',
    twoFactorSecurityKeys: () => attributes.twoFactorSecurityKeys,
    pushAttributes: jest.fn((changes) => Object.assign(attributes, changes)),
  };
}

describe('adding a security key', () => {
  function addModal(user) {
    const modal = Object.create(TwoFactorAddSecurityKeyModal.prototype);
    modal.attrs = { user };
    modal.name = Stream('Spare key');
    modal.token = Stream('123456');
    modal.hide = jest.fn();

    return modal;
  }

  test('registers the key with the current code, and lists it', async () => {
    const user = fakeUser();
    const added = { id: 2, name: 'Spare key', createdAt: '2026-12-10T10:00:00+00:00', lastUsedAt: null };
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID', user: { id: 'Mg', name: 'normal', displayName: 'Normal' } } });
    request.mockResolvedValueOnce(added);

    const modal = addModal(user);
    await modal.add();

    expect(request.mock.calls[0][0]).toMatchObject({
      method: 'POST',
      url: expect.stringMatching(/\/users\/twofactor\/security-keys\/options$/),
      body: { token: '123456' },
    });
    expect(request.mock.calls[1][0]).toMatchObject({
      method: 'POST',
      url: expect.stringMatching(/\/users\/twofactor\/security-keys$/),
      body: { name: 'Spare key', credential: { clientDataJSON: 'AQ', attestationObject: 'Ag' } },
    });
    expect(request.mock.calls[1][0].body).not.toHaveProperty('token');
    expect(user.twoFactorSecurityKeys()).toEqual([deskKey, added]);
    expect(modal.hide).toHaveBeenCalled();
  });

  test('can be confirmed with a key already registered instead of a code', async () => {
    const user = fakeUser();
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID', user: { id: 'Mg', name: 'normal', displayName: 'Normal' } } });
    request.mockResolvedValueOnce({ id: 2, name: 'Spare key', createdAt: '2026-12-10T10:00:00+00:00', lastUsedAt: null });

    const modal = addModal(user);
    modal.token = Stream('');
    await modal.add('{"type":"webauthn"}');

    expect(request.mock.calls[0][0].body).toEqual({ token: '{"type":"webauthn"}' });
    expect(modal.hide).toHaveBeenCalled();
  });

  test('stops before the browser prompt when the modal was closed', async () => {
    const user = fakeUser();
    const modal = addModal(user);
    request.mockImplementationOnce(async () => {
      modal.onremove();
      return { publicKey: { challenge: 'AQID', user: { id: 'Mg', name: 'normal', displayName: 'Normal' } } };
    });

    await modal.add();

    expect(create).not.toHaveBeenCalled();
    expect(request).toHaveBeenCalledTimes(1);
    expect(modal.hide).not.toHaveBeenCalled();
  });

  test('keeps a key touched before the modal was closed, without closing another modal', async () => {
    const user = fakeUser();
    const modal = addModal(user);
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID', user: { id: 'Mg', name: 'normal', displayName: 'Normal' } } });
    request.mockResolvedValueOnce({ id: 2, name: 'Spare key', createdAt: '2026-12-10T10:00:00+00:00', lastUsedAt: null });
    create.mockImplementationOnce(async () => {
      modal.onremove();
      return { response: { clientDataJSON: bytes(1), attestationObject: bytes(2) } };
    });

    await modal.add();

    expect(user.twoFactorSecurityKeys()).toHaveLength(2);
    expect(modal.hide).not.toHaveBeenCalled();
  });

  test('stops, and says so, when the key is not used', async () => {
    const user = fakeUser();
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID', user: { id: 'Mg', name: 'normal', displayName: 'Normal' } } });
    create.mockRejectedValue(new Error('NotAllowedError'));

    const modal = addModal(user);
    await modal.add();

    expect(request).toHaveBeenCalledTimes(1);
    expect(modal.alertAttrs.content).toEqual(app.translator.trans('ianm-twofactor.forum.security_keys.cancelled'));
    expect(modal.loading).toBe(false);
    expect(modal.hide).not.toHaveBeenCalled();
  });

  test('keeps the modal open when the server refuses', async () => {
    const user = fakeUser();
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID', user: { id: 'Mg', name: 'normal', displayName: 'Normal' } } });
    request.mockRejectedValueOnce(new Error('422'));

    const modal = addModal(user);
    await modal.add();

    expect(user.twoFactorSecurityKeys()).toEqual([deskKey]);
    expect(modal.loading).toBe(false);
    expect(modal.hide).not.toHaveBeenCalled();
  });
});

describe('the list of keys', () => {
  test('removes a key once confirmed', async () => {
    const user = fakeUser();
    request.mockResolvedValueOnce(undefined);
    global.confirm = jest.fn(() => true);

    const list = Object.create(TwoFactorSecurityKeys.prototype);
    list.attrs = { user };
    await list.remove(deskKey);

    expect(request.mock.calls[0][0]).toMatchObject({ method: 'DELETE', url: expect.stringMatching(/\/users\/twofactor\/security-keys\/1$/) });
    expect(user.twoFactorSecurityKeys()).toEqual([]);
  });

  test('keeps a key when not confirmed', async () => {
    const user = fakeUser();
    global.confirm = jest.fn(() => false);

    const list = Object.create(TwoFactorSecurityKeys.prototype);
    list.attrs = { user };
    await list.remove(deskKey);

    expect(request).not.toHaveBeenCalled();
    expect(user.twoFactorSecurityKeys()).toEqual([deskKey]);
  });
});

describe('the security key button in place of a code', () => {
  function button(keys) {
    app.session.user = fakeUser(keys);

    const component = Object.create(SecurityKeyButton.prototype);
    component.attrs = { onAssertion: jest.fn() };

    return component;
  }

  test('is shown only to users with keys, in browsers that can use them', () => {
    expect(button([deskKey]).available()).toBe(true);
    expect(button([]).available()).toBe(false);

    const unsupported = button([deskKey]);
    delete global.window.PublicKeyCredential;
    expect(unsupported.available()).toBe(false);
  });

  test("gets a challenge, and hands on the key's answer", async () => {
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID', allowCredentials: [{ id: 'BAU', type: 'public-key' }] } });

    const component = button([deskKey]);
    await component.use();

    expect(request.mock.calls[0][0]).toMatchObject({ method: 'POST', url: expect.stringMatching(/\/users\/twofactor\/security-keys\/assertion-options$/) });
    expect(JSON.parse(component.attrs.onAssertion.mock.calls[0][0])).toMatchObject({ type: 'webauthn', id: 'BAU' });
  });

  test('says so when there is no challenge to answer', async () => {
    request.mockResolvedValueOnce({ publicKey: null });
    const show = jest.spyOn(app.alerts, 'show');

    const component = button([deskKey]);
    await component.use();

    expect(component.attrs.onAssertion).not.toHaveBeenCalled();
    expect(show).toHaveBeenCalled();
    show.mockRestore();
  });

  test('stops before the browser prompt when its dialog was closed', async () => {
    let respond;
    request.mockReturnValueOnce(new Promise((resolve) => (respond = resolve)));

    const component = button([deskKey]);
    const using = component.use();
    component.onremove({});
    respond({ publicKey: { challenge: 'AQID' } });
    await using;

    expect(get).not.toHaveBeenCalled();
    expect(component.attrs.onAssertion).not.toHaveBeenCalled();
  });

  test('hands on nothing from a key touched after its dialog was closed', async () => {
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID' } });
    let touch;
    get.mockReturnValueOnce(new Promise((resolve) => (touch = resolve)));

    const component = button([deskKey]);
    const using = component.use();
    await new Promise((resolve) => setTimeout(resolve));
    component.onremove({});
    touch({ rawId: bytes(4, 5), response: { clientDataJSON: bytes(1), authenticatorData: bytes(2), signature: bytes(3) } });
    await using;

    expect(get).toHaveBeenCalled();
    expect(component.attrs.onAssertion).not.toHaveBeenCalled();
  });

  test('hands on nothing when the key is not used', async () => {
    request.mockResolvedValueOnce({ publicKey: { challenge: 'AQID' } });
    get.mockRejectedValue(new Error('NotAllowedError'));
    const show = jest.spyOn(app.alerts, 'show');

    const component = button([deskKey]);
    await component.use();

    expect(component.attrs.onAssertion).not.toHaveBeenCalled();
    expect(show).toHaveBeenCalled();
    show.mockRestore();
  });
});

describe('turning two-factor authentication off', () => {
  test('forgets the keys, which the server has removed', () => {
    const user = fakeUser();

    const grid = Object.create(TwoFactorGrid.prototype);
    grid.user = user;
    grid.onTwoFactorDisabled();

    expect(user.twoFactorSecurityKeys()).toEqual([]);
  });
});
