import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import LogInModal from 'flarum/forum/components/LogInModal';
import RequestError from 'flarum/common/utils/RequestError';
import Stream from 'flarum/common/utils/Stream';
import extendLogInModal, { useSecurityKey } from '../../../src/forum/extendLogInModal';

// Stands in for another extension's onerror hook, registered before this one as
// flectar/flarum-turnstile is (it resets its widget there).
const otherExtensionOnerror = jest.fn();

beforeAll(() => {
  bootstrapForum();
  app.boot();

  extend(LogInModal.prototype, 'onerror', otherExtensionOnerror);
  extendLogInModal();
  flarum.reg.add('core', 'forum/components/LogInModal', LogInModal);
});

beforeEach(() => {
  otherExtensionOnerror.mockClear();
});

function modal() {
  const modal = Object.create(LogInModal.prototype);

  modal.identification = Stream('uitest');
  modal.password = Stream('secret');
  modal.remember = Stream(false);
  modal.twoFactorToken = Stream('');
  modal.twoFactorRequired = false;
  modal.onready = () => {};

  return modal;
}

function validationError(detail, pointer, meta) {
  const error = new RequestError(422, '', { url: '/login' }, {});
  error.response = { errors: [{ status: '422', code: 'validation_error', detail, source: { pointer: `/data/attributes/${pointer}` }, meta }] };
  error.alert = { type: 'error', content: [detail] };

  return error;
}

describe('LogInModal with two-factor authentication', () => {
  test('asks for the 2FA token, without an error, when one is required', () => {
    const logIn = modal();

    logIn.onerror(validationError('two_factor_required', 'twoFactorToken'));

    expect(logIn.twoFactorRequired).toBe(true);
    expect(logIn.alertAttrs).toBeFalsy();
    expect(otherExtensionOnerror).toHaveBeenCalledTimes(1);
  });

  test('says the 2FA token is incorrect, and clears it, when it is wrong', () => {
    const logIn = modal();
    logIn.twoFactorRequired = true;
    logIn.twoFactorToken('000000');
    const error = validationError('two_factor_incorrect', 'twoFactorToken');

    logIn.onerror(error);

    expect(error.alert.content).toEqual(app.translator.trans('ianm-twofactor.forum.log_in.two_factor_incorrect_message'));
    expect(logIn.alertAttrs).toBe(error.alert);
    expect(logIn.twoFactorToken()).toEqual('');
    expect(otherExtensionOnerror).toHaveBeenCalledTimes(1);
  });

  test('goes back to the login fields when told to restart', () => {
    const logIn = modal();
    logIn.twoFactorRequired = true;
    logIn.twoFactorToken('123456');
    logIn.loading = true;
    const error = validationError('two_factor_restart', 'twoFactorToken');

    logIn.onerror(error);

    expect(logIn.twoFactorRequired).toBe(false);
    expect(logIn.twoFactorToken()).toEqual('');
    expect(logIn.identification()).toEqual('uitest');
    expect(error.alert.content).toEqual(app.translator.trans('ianm-twofactor.forum.log_in.two_factor_restart_message'));
    expect(logIn.alertAttrs).toBe(error.alert);
    expect(otherExtensionOnerror).toHaveBeenCalledTimes(1);
  });

  test.each([
    ['asking for the token', 'two_factor_required', false],
    ['the token was incorrect', 'two_factor_incorrect', true],
  ])('draws the 2FA field enabled before core focuses it, when %s', (_, detail, twoFactorRequired) => {
    const logIn = modal();
    logIn.twoFactorRequired = twoFactorRequired;
    logIn.loading = true;
    const steps = [];
    const redrawSync = jest
      .spyOn(m.redraw, 'sync')
      .mockImplementation(() => steps.push(`render, loading=${logIn.loading}, twoFactor=${logIn.fields().has('twoFactor')}`));
    const field = {
      length: 1,
      filter: () => field,
      first: () => field,
      trigger(event) {
        if (event === 'focus') steps.push('focus');
        return field;
      },
    };
    logIn.$ = (selector) => {
      expect(selector).toContain('twoFactorToken');
      return field;
    };

    logIn.onerror(validationError(detail, 'twoFactorToken'));
    redrawSync.mockRestore();

    expect(steps).toEqual(['render, loading=false, twoFactor=true', 'focus']);
  });

  test('shows other validation errors, such as a failed captcha, unchanged', () => {
    const logIn = modal();
    const error = validationError("We couldn't verify if you're a robot or not.", 'turnstileToken');

    logIn.onerror(error);

    expect(error.alert.content).toEqual(["We couldn't verify if you're a robot or not."]);
    expect(logIn.alertAttrs).toBe(error.alert);
    expect(logIn.twoFactorRequired).toBe(false);
    expect(otherExtensionOnerror).toHaveBeenCalledTimes(1);
  });

  test('leaves wrong login details to core', () => {
    const logIn = modal();
    const error = new RequestError(401, '', { url: '/login' }, {});
    error.alert = { type: 'error', content: 'The default message' };

    logIn.onerror(error);

    expect(error.alert.content).toEqual(app.translator.trans('core.forum.log_in.invalid_login_message'));
    expect(otherExtensionOnerror).toHaveBeenCalledTimes(1);
  });
});

describe('submitting the 2FA token automatically', () => {
  function typeToken(logIn, value) {
    const field = logIn.fields().get('twoFactor');
    const input = field.children.find((child) => child && child.attrs && child.attrs.name === 'twoFactorToken');

    input.attrs.oninput({ currentTarget: { value }, target: { value } });
  }

  function twoFactorModal(extraParams = {}) {
    const logIn = modal();
    logIn.twoFactorRequired = true;
    logIn.onsubmit = jest.fn();
    const loginParams = logIn.loginParams.bind(logIn);
    logIn.loginParams = () => ({ ...loginParams(), ...extraParams });

    return logIn;
  }

  test('submits once six digits are entered', () => {
    const logIn = twoFactorModal();

    typeToken(logIn, '123456');

    expect(logIn.onsubmit).toHaveBeenCalledTimes(1);
  });

  test('waits for a captcha that has not been completed yet', () => {
    const logIn = twoFactorModal({ turnstileToken: null });

    typeToken(logIn, '123456');

    expect(logIn.onsubmit).not.toHaveBeenCalled();
  });

  test('submits once the captcha has been completed', () => {
    const logIn = twoFactorModal({ turnstileToken: 'abc' });

    typeToken(logIn, '123456');

    expect(logIn.onsubmit).toHaveBeenCalledTimes(1);
  });
});

describe('using a security key', () => {
  const challenge = { challenge: 'AQID', rpId: 'localhost', allowCredentials: [{ id: 'BAU', type: 'public-key' }] };
  const required = () => validationError('two_factor_required', 'twoFactorToken', { securityKey: { publicKey: challenge } });
  const bytes = (...values) => new Uint8Array(values).buffer;
  let get;

  beforeEach(() => {
    get = jest.fn().mockResolvedValue({
      rawId: bytes(4, 5),
      response: { clientDataJSON: bytes(1), authenticatorData: bytes(2), signature: bytes(3) },
    });
    global.window.PublicKeyCredential = function () {};
    Object.defineProperty(global.navigator, 'credentials', { value: { get }, configurable: true });
  });

  afterEach(() => {
    delete global.window.PublicKeyCredential;
    delete global.navigator.credentials;
  });

  function keyModal() {
    const logIn = modal();
    logIn.onsubmit = jest.fn();
    logIn.onerror(required());

    return logIn;
  }

  test('is offered when the user has keys', () => {
    const logIn = keyModal();

    expect(logIn.securityKeyOptions).toEqual(challenge);
    expect(logIn.fields().has('securityKey')).toBe(true);
  });

  test('is not offered when the user has none', () => {
    const logIn = modal();
    logIn.onerror(validationError('two_factor_required', 'twoFactorToken'));

    expect(logIn.fields().has('securityKey')).toBe(false);
  });

  test('is not offered when the browser has no WebAuthn', () => {
    const logIn = keyModal();
    delete global.window.PublicKeyCredential;

    expect(logIn.fields().has('securityKey')).toBe(false);
  });

  test("sends the key's answer in place of a code", async () => {
    const logIn = keyModal();

    await useSecurityKey(logIn);

    expect(logIn.onsubmit).toHaveBeenCalledTimes(1);
    expect(JSON.parse(logIn.loginParams().twoFactorToken)).toEqual({ type: 'webauthn', id: 'BAU', clientDataJSON: 'AQ', authenticatorData: 'Ag', signature: 'Aw' });
    expect(logIn.twoFactorToken()).toEqual('');
  });

  test('says so, without submitting, when the key is not used', async () => {
    const logIn = keyModal();
    get.mockRejectedValue(new Error('NotAllowedError'));

    await useSecurityKey(logIn);

    expect(logIn.onsubmit).not.toHaveBeenCalled();
    expect(logIn.alertAttrs.content).toEqual(app.translator.trans('ianm-twofactor.forum.security_keys.cancelled'));
    expect(logIn.loading).toBe(false);
  });

  test('leaves the modal free for a captcha that holds the submission', async () => {
    const logIn = keyModal();
    logIn.onsubmit = jest.fn(() => expect(logIn.loading).toBe(false));

    await useSecurityKey(logIn);

    expect(logIn.onsubmit).toHaveBeenCalledTimes(1);
  });

  test('sends a code typed after a key answer that was never sent', async () => {
    const logIn = keyModal();
    await useSecurityKey(logIn);

    const field = logIn.fields().get('twoFactor');
    const input = field.children.find((child) => child && child.attrs && child.attrs.name === 'twoFactorToken');
    input.attrs.oninput({ currentTarget: { value: '12' }, target: { value: '12' } });

    expect(logIn.loginParams().twoFactorToken).toEqual('12');
  });

  test('takes the new challenge that comes with a wrong answer', async () => {
    const logIn = keyModal();
    await useSecurityKey(logIn);

    const next = { ...challenge, challenge: 'BAUG' };
    logIn.onerror(validationError('two_factor_incorrect', 'twoFactorToken', { securityKey: { publicKey: next } }));

    expect(logIn.securityKeyOptions).toEqual(next);
    expect(logIn.loginParams().twoFactorToken).toEqual('');
  });
});
