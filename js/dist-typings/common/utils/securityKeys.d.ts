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
    user: {
        id: string;
        name: string;
        displayName: string;
    };
    excludeCredentials?: CredentialDescriptorJSON[];
}
export interface RegistrationJSON {
    clientDataJSON: string;
    attestationObject: string;
}
export declare function isSupported(): boolean;
export declare function base64urlToBuffer(value: string): ArrayBuffer;
export declare function bufferToBase64url(buffer: ArrayBuffer): string;
/**
 * @returns the answer, to send in place of a code
 */
export declare function getAssertion(options: RequestOptionsJSON): Promise<string>;
export declare function createCredential(options: CreationOptionsJSON): Promise<RegistrationJSON>;
