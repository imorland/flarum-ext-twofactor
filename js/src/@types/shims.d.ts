import User from 'flarum/common/models/User';
import type { SecurityKeyJSON } from '../common/securityKeyTypes';

declare module 'flarum/common/models/User' {
  export default interface User {
    mustEnable2FA: () => boolean;
    twoFactorEnabled: () => boolean | undefined;
    canDisable2FA: () => boolean | undefined;
    backupCodesRemaining: () => number | undefined;
    twoFactorSecurityKeys: () => SecurityKeyJSON[] | undefined;
  }
}
