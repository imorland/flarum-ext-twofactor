import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from 'flarum/forum/app';
import RequestError from 'flarum/common/utils/RequestError';
import TwoFactorTestModal from '../../../src/forum/components/TwoFactorTestModal';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => {
  jest.restoreAllMocks();
});

function modal(token = '123456') {
  return Object.create(TwoFactorTestModal.prototype, {
    token: { value: token, writable: true },
    result: { value: null, writable: true },
    loading: { value: false, writable: true },
    attempt: { value: 0, writable: true },
    refocus: { value: false, writable: true },
  });
}

function validationError(detail) {
  const error = new RequestError(422, '', {}, {});
  error.response = { errors: [{ status: '422', code: 'validation_error', detail, source: { pointer: '/data/attributes/token' } }] };

  return error;
}

describe('TwoFactorTestModal', () => {
  test('sends the code to be re-verified', async () => {
    const request = jest.spyOn(app, 'request').mockResolvedValue({ success: true, backupCodes: [] });
    const testModal = modal();

    await testModal.test();

    expect(request).toHaveBeenCalledTimes(1);
    expect(request.mock.calls[0][0].url).toMatch(/\/users\/twofactor\/verify$/);
    expect(request.mock.calls[0][0].body).toEqual({ token: '123456', reVerify: true });
    expect(testModal.result).toBe('passed');
  });

  test('says a wrong code was not accepted, and clears and refocuses the input, without an alert', async () => {
    const error = validationError('The token is invalid.');
    jest.spyOn(app, 'request').mockRejectedValue(error);
    const testModal = modal();

    await testModal.test();

    expect(testModal.result).toBe('failed');
    expect(testModal.token).toBe('');
    expect(testModal.attempt).toBe(1);
    expect(testModal.refocus).toBe(true);
    expect(testModal.loading).toBe(false);
    expect(app.request.mock.calls[0][0].errorHandler(error)).toBeUndefined();
  });

  test('leaves other validation errors, such as 2FA having been turned off, to the default alert', async () => {
    const error = validationError('Two-factor authentication is not enabled');
    jest.spyOn(app, 'request').mockRejectedValue(error);
    const testModal = modal();

    await testModal.test();

    expect(testModal.result).toBeNull();
    expect(app.request.mock.calls[0][0].errorHandler(error)).toBe(false);
  });

  test('leaves too many attempts to the default alert', async () => {
    const error = new RequestError(429, '', {}, {});
    jest.spyOn(app, 'request').mockRejectedValue(error);
    const testModal = modal();

    await testModal.test();

    expect(testModal.result).toBeNull();
    expect(app.request.mock.calls[0][0].errorHandler(error)).toBe(false);
  });

  test.each(['', '12345', '12a456', '1234567'])('does not send %j, which is not a 6-digit code', (token) => {
    const request = jest.spyOn(app, 'request');
    const testModal = modal(token);

    testModal.test();

    expect(request).not.toHaveBeenCalled();
    expect(testModal.result).toBe('incomplete');
  });

  test('does not send a second request while one is running', () => {
    const request = jest.spyOn(app, 'request');
    const testModal = modal();
    testModal.loading = true;

    testModal.test();

    expect(request).not.toHaveBeenCalled();
  });
});
