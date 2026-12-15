import { jest } from '@jest/globals';
import { base64urlToBuffer, bufferToBase64url, getAssertion, createCredential, isSupported } from '../../../src/common/utils/securityKeys';

const bytes = (...values) => new Uint8Array(values).buffer;

describe('base64url', () => {
  test('round-trips binary data without padding', () => {
    const buffer = bytes(0, 250, 251, 252, 253, 254, 255);
    const encoded = bufferToBase64url(buffer);

    expect(encoded).toEqual('APr7_P3-_w');
    expect(Array.from(new Uint8Array(base64urlToBuffer(encoded)))).toEqual([0, 250, 251, 252, 253, 254, 255]);
  });
});

describe('with WebAuthn in the browser', () => {
  let get;
  let create;

  beforeEach(() => {
    get = jest.fn();
    create = jest.fn();
    global.window.PublicKeyCredential = function () {};
    Object.defineProperty(global.navigator, 'credentials', { value: { get, create }, configurable: true });
  });

  afterEach(() => {
    delete global.window.PublicKeyCredential;
    delete global.navigator.credentials;
  });

  test('is supported', () => {
    expect(isSupported()).toBe(true);
  });

  test('asks the key for an assertion, and sends it in the form the server reads', async () => {
    get.mockResolvedValue({
      rawId: bytes(1, 2, 3),
      response: { clientDataJSON: bytes(4), authenticatorData: bytes(5), signature: bytes(6) },
    });

    const assertion = await getAssertion({ challenge: 'AQID', rpId: 'example.com', allowCredentials: [{ id: 'BAU', type: 'public-key' }] });

    const publicKey = get.mock.calls[0][0].publicKey;
    expect(Array.from(new Uint8Array(publicKey.challenge))).toEqual([1, 2, 3]);
    expect(Array.from(new Uint8Array(publicKey.allowCredentials[0].id))).toEqual([4, 5]);
    expect(publicKey.rpId).toEqual('example.com');

    expect(JSON.parse(assertion)).toEqual({ type: 'webauthn', id: 'AQID', clientDataJSON: 'BA', authenticatorData: 'BQ', signature: 'Bg' });
  });

  test('asks the key to register, and returns what the server reads', async () => {
    create.mockResolvedValue({ response: { clientDataJSON: bytes(7), attestationObject: bytes(8) } });

    const credential = await createCredential({
      challenge: 'AQID',
      user: { id: 'Mg', name: 'normal', displayName: 'Normal' },
      excludeCredentials: [{ id: 'BAU', type: 'public-key' }],
    });

    const publicKey = create.mock.calls[0][0].publicKey;
    expect(Array.from(new Uint8Array(publicKey.challenge))).toEqual([1, 2, 3]);
    expect(Array.from(new Uint8Array(publicKey.user.id))).toEqual([50]);
    expect(Array.from(new Uint8Array(publicKey.excludeCredentials[0].id))).toEqual([4, 5]);
    expect(publicKey.user.name).toEqual('normal');

    expect(credential).toEqual({ clientDataJSON: 'Bw', attestationObject: 'CA' });
  });
});

test('is not supported without WebAuthn', () => {
  expect(isSupported()).toBe(false);
});
