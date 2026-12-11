/**
 * WebAuthn options travel as JSON with base64url strings where the browser wants binary.
 */
export interface CredentialDescriptorJSON {
  id: string;
  type: 'public-key';
  transports?: AuthenticatorTransport[];
}

export interface RequestOptionsJSON extends Omit<PublicKeyCredentialRequestOptions, 'challenge' | 'allowCredentials'> {
  challenge: string;
  allowCredentials?: CredentialDescriptorJSON[];
}

export interface CreationOptionsJSON extends Omit<PublicKeyCredentialCreationOptions, 'challenge' | 'user' | 'excludeCredentials'> {
  challenge: string;
  user: { id: string; name: string; displayName: string };
  excludeCredentials?: CredentialDescriptorJSON[];
}

export interface RegistrationJSON {
  clientDataJSON: string;
  attestationObject: string;
}

export function isSupported(): boolean {
  return typeof window !== 'undefined' && !!window.PublicKeyCredential && !!navigator.credentials;
}

export function base64urlToBuffer(value: string): ArrayBuffer {
  const base64 = value
    .replace(/-/g, '+')
    .replace(/_/g, '/')
    .padEnd(Math.ceil(value.length / 4) * 4, '=');

  return Uint8Array.from(atob(base64), (char) => char.charCodeAt(0)).buffer;
}

export function bufferToBase64url(buffer: ArrayBuffer): string {
  let binary = '';
  new Uint8Array(buffer).forEach((byte) => (binary += String.fromCharCode(byte)));

  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function descriptors(list?: CredentialDescriptorJSON[]): PublicKeyCredentialDescriptor[] | undefined {
  return list?.map((credential) => ({ ...credential, id: base64urlToBuffer(credential.id) }));
}

/**
 * @returns the answer, to send in place of a code
 */
export async function getAssertion(options: RequestOptionsJSON): Promise<string> {
  const credential = (await navigator.credentials.get({
    publicKey: { ...options, challenge: base64urlToBuffer(options.challenge), allowCredentials: descriptors(options.allowCredentials) },
  })) as PublicKeyCredential;

  const response = credential.response as AuthenticatorAssertionResponse;

  return JSON.stringify({
    type: 'webauthn',
    id: bufferToBase64url(credential.rawId),
    clientDataJSON: bufferToBase64url(response.clientDataJSON),
    authenticatorData: bufferToBase64url(response.authenticatorData),
    signature: bufferToBase64url(response.signature),
  });
}

export async function createCredential(options: CreationOptionsJSON): Promise<RegistrationJSON> {
  const credential = (await navigator.credentials.create({
    publicKey: {
      ...options,
      challenge: base64urlToBuffer(options.challenge),
      user: { ...options.user, id: base64urlToBuffer(options.user.id) },
      excludeCredentials: descriptors(options.excludeCredentials),
    },
  })) as PublicKeyCredential;

  const response = credential.response as AuthenticatorAttestationResponse;

  return {
    clientDataJSON: bufferToBase64url(response.clientDataJSON),
    attestationObject: bufferToBase64url(response.attestationObject),
  };
}
